<?php
/**
 * DOM guard injection.
 *
 * The tag-level passes in Blocker only ever see the HTML WordPress sent, so a
 * tracker that a page builder, lazy-loader or tag manager builds in the browser
 * loads no matter what the visitor chose. This prints a small script at the very
 * top of `<head>` that intercepts the assignment of a URL to a `<script>` or
 * `<iframe>` and parks it in the same `data-surecookie-*` shape the PHP blocker
 * produces, so consentManager.js restores it on accept with no extra plumbing.
 *
 * Injected into the buffer rather than hooked onto `wp_head`, because a theme or
 * plugin can print a tag manager into `<head>` before any hook fires; the only
 * reliable "first" is the top of the finished document.
 *
 * The payload is consent-agnostic (patterns only), so it is safe to serve from a
 * full-page cache. The guard reads the consent cookie itself at runtime.
 *
 * @package SureCookie\Inc\Modules\ScriptBlocking
 * @since   1.4.0
 */

namespace SureCookie\Inc\Modules\ScriptBlocking;

use SureCookie\Inc\Functions\ConsentState;
use SureCookie\Inc\Functions\Settings;
use SureCookie\Inc\Modules\GoogleConsentMode\Whitelist_Handler;
use SureCookie\Inc\Traits\GetInstance;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Dom_Guard class.
 *
 * @since 1.4.0
 */
class Dom_Guard {
	use GetInstance;

	/**
	 * Cached guard source, read once per request.
	 *
	 * @var string|null
	 */
	private ?string $source = null;

	/**
	 * Insert the guard at the top of `<head>`.
	 *
	 * @since 1.4.0
	 * @param string       $buffer  Page HTML.
	 * @param Blocker|null $blocker The instance that ran the tag passes, by default the shared one.
	 * @return string
	 */
	public function inject( string $buffer, ?Blocker $blocker = null ): string {
		/**
		 * Filter whether the client-side DOM guard runs.
		 *
		 * The guard wraps the native `src` accessors, so this is the kill switch
		 * for a site where that conflicts with another plugin.
		 *
		 * @since 1.4.0
		 * @param bool $enabled Whether to inject the guard. Default true.
		 */
		if ( ! apply_filters( 'surecookie_dom_guard_enabled', true ) ) {
			return $buffer;
		}

		$wire = $this->wire( ( $blocker ?? Blocker::get_instance() )->guard_maps() );
		if ( $wire['q'] === [] ) {
			return $buffer;
		}

		$source = $this->source();
		if ( $source === '' ) {
			return $buffer;
		}

		// Match the opening <head> tag with its attributes, so the guard lands
		// immediately inside it and ahead of every other tag on the page.
		if ( preg_match( '/<head\b[^>]*>/i', $buffer, $match, PREG_OFFSET_CAPTURE ) !== 1 ) {
			return $buffer;
		}

		// Site identity and the admin's per-address rules, byte-identical for every visitor, so
		// the block stays cacheable. The guard applies the rules per URL, as gate() does.
		$payload = array_merge(
			ConsentState::reader_names(),
			$wire,
			Resource_Categories::for_guard(),
			[
				'e' => Blocking_Surface::skippable_categories(),
				'm' => (string) Settings::get( 'consent_model' ),
				// Set when the browser will re-resolve the consent model for the
				// visitor actually reading this page, so the guard holds the
				// permissive side of `m` until then (#1125).
				'v' => Utils::is_consent_decision_provisional(),
				'r' => (int) Settings::get( 'consent_renewed_at' ),
				// Patterns Google Consent Mode manages. Pro's guard exempts these
				// from a hold on the server (`is_gcm_managed`), so the browser has
				// to as well, or a held Google tag stays parked after Accept All
				// while the server has already released it (surecookie-pro#522).
				// Empty unless GCM whitelisting is on, so it costs nothing on a
				// site that does not use it.
				'g' => array_values( (array) ( Whitelist_Handler::get_instance()->get_whitelisted_scripts()['patterns'] ?? [] ) ),
				// Core prefixes plus the host they belong to, so the guard spares
				// core exactly as Blocker::is_core_asset() does. The host is sent,
				// not read from `location`: on a domain-mapped install (WPML
				// domain-per-language) the two would disagree about which is ours.
				'c' => array_values( array_map( static fn( array $b ): string => $b[1], Blocker::core_bases() ) ),
				'h' => (string) ( Blocker::core_bases()[0][0] ?? '' ),
			]
		);

		$config = wp_json_encode(
			$payload,
			// HEX_TAG keeps a pattern from closing the script tag; slashes stay
			// unescaped because every pattern is a URL fragment and `\/` would
			// add roughly half a kilobyte to every page for nothing.
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES
		);

		if ( $config === false ) {
			return $buffer;
		}

		// data-cfasync stops Cloudflare Rocket Loader from deferring the guard,
		// which would put it behind the scripts it exists to intercept.
		$tag = '<script data-cfasync="false" data-surecookie-guard="1">'
			. 'window.surecookieGuard=' . $config . ';'
			. $source
			. '</script>';

		$offset = $match[0][1] + strlen( $match[0][0] );

		return substr( $buffer, 0, $offset ) . $tag . substr( $buffer, $offset );
	}

	/**
	 * Blocker::guard_maps() for the wire. `q` is one table of `[ pattern, category, service ]`
	 * rows, a narrowed rule's adding its path and page region; `s`, `i` and `k` are the script,
	 * iframe and link maps as `[ start, length, ... ]` runs into it, so the guard walks the
	 * entries the pass for that tag walks, in its order; `w` lists the rows each map allows;
	 * `z` is the hosts Pro holds, each with whether a script and an iframe on it may load.
	 *
	 * @since 1.10.0
	 * @param array<string, array<array-key, mixed>> $maps Blocker::guard_maps().
	 * @return array{q: array<int, array<int, string>>, s: array<int, int>, i: array<int, int>, k: array<int, int>, w: array<int, array<int, int>>, z: array<int, array<int, bool|string>>}
	 */
	private function wire( array $maps ): array {
		$wire  = [
			'q' => [],
			's' => [],
			'i' => [],
			'k' => [],
			'w' => [],
			'z' => [],
		];
		$index = [];
		$asked = [];

		$kinds = [
			's' => 'script',
			'i' => 'iframe',
			'k' => 'link',
		];
		foreach ( $kinds as $key => $kind ) {
			$allowed = [];
			$scope   = $kind === 'iframe' ? 'iframe' : 'script';

			foreach ( $maps[ $kind ] as $slot => $info ) {
				$row = [ (string) $info['pattern'], (string) $info['category'], (string) $info['name'] ];
				if ( $row[0] === '' ) {
					// A blank address from a callback is in every URL.
					continue;
				}
				if ( (string) $slot !== $row[0] ) {
					// Only the script pass has regions, so elsewhere a rule's own applies page-wide.
					array_push( $row, (string) $info['path'], $kind === 'script' && $info['location'] !== 'any' ? $info['location'] : '' );
				}

				$id = $index[ implode( "\0", $row ) . count( $row ) ] ??= array_push( $wire['q'], $row ) - 1;

				$last = count( $wire[ $key ] ) - 1;
				if ( $last > 0 && $wire[ $key ][ $last - 1 ] + $wire[ $key ][ $last ] === $id ) {
					++$wire[ $key ][ $last ];
				} else {
					array_push( $wire[ $key ], $id, 1 );
				}

				if ( $asked[ $scope ][ $id ] ??= $this->is_allowed( $row[0], $scope, $row[2] ) ) {
					$allowed[] = $id;
				}
			}

			$wire['w'][] = $allowed;
		}

		foreach ( $maps['held'] as $host => $name ) {
			$wire['z'][] = [ (string) $host, $this->is_allowed( (string) $host, 'script', (string) $name ), $this->is_allowed( (string) $host, 'iframe', (string) $name ) ];
		}

		return $wire;
	}

	/**
	 * Whether the guard lets an entry load whatever the visitor chose.
	 *
	 * @since 1.10.0
	 * @param string $pattern Blocking pattern.
	 * @param string $kind    Resource kind ('script'|'iframe').
	 * @param string $service Service key of the entry.
	 * @return bool
	 */
	private function is_allowed( string $pattern, string $kind, string $service ): bool {
		/**
		 * Filter: let the browser guard allow a pattern instead of blocking it.
		 *
		 * Mirrors the `surecookie_skip_*` filters, which the guard cannot ask: they answer for
		 * one address, and it holds only patterns. An allowance narrower than the pattern has to
		 * stay unanswered here, so that resource waits in the browser, the safe direction.
		 *
		 * @since 1.5.0
		 * @since 1.10.0 Passes `$service`. The admin's exclusions are applied in the browser, so
		 *              `$skip` no longer starts from them.
		 * @param bool   $skip    Whether to allow this pattern (default false).
		 * @param string $pattern Blocking pattern.
		 * @param string $kind    Resource kind ('script'|'iframe').
		 * @param string $service Service key of the entry.
		 */
		return (bool) apply_filters( 'surecookie_guard_skip_pattern', false, $pattern, $kind, $service );
	}

	/**
	 * The guard's built (minified) source.
	 *
	 * @since 1.4.0
	 * @return string
	 */
	private function source(): string {
		if ( $this->source !== null ) {
			return $this->source;
		}

		$path = SURECOOKIE_DIR . 'build/dom-guard.js';

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reading a bundled plugin asset, not a remote resource.
		$contents = is_readable( $path ) ? file_get_contents( $path ) : false;

		$this->source = is_string( $contents ) ? trim( $contents ) : '';

		return $this->source;
	}
}
