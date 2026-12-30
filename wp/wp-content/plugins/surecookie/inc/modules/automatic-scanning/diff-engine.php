<?php
/**
 * Automatic Scanning diff engine.
 *
 * Pure functions that build a compact per-scan snapshot and compute the
 * change set between two scans. Cookies are sticky in storage, so changes are
 * always derived scan-to-scan from these snapshots - never from the
 * accumulated cookie option. No cookie values are ever stored.
 *
 * @package SureCookie\Inc\Modules\AutomaticScanning
 * @since 1.2.0
 */

namespace SureCookie\Inc\Modules\AutomaticScanning;

use SureCookie\Inc\Functions\ConsentState;
use SureCookie\Inc\Functions\Cookie_Identity;
use SureCookie\Inc\Functions\Sanitize;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * DiffEngine
 *
 * @since 1.2.0
 */
class DiffEngine {
	/**
	 * Most cookies, and most hosts, `remember()` keeps.
	 *
	 * @since 1.10.0
	 */
	public const KNOWN_LIMIT = 1000;

	/**
	 * Build a compact snapshot of a scan's reported cookies and domains.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $cookies_by_category Reported cookies grouped by category.
	 * @param array<int, string>                              $domains             Reported third-party domains.
	 * @param array<int, string>                              $basis               Page keys this scan actually collected.
	 * @since 1.2.0
	 * @return array{signatures: array<string, array{name:string, domain:string, set_via:string, category:string}>, domains: array<int, string>, basis: array<int, string>}
	 */
	public static function build_snapshot( array $cookies_by_category, array $domains, array $basis = [] ): array {
		$signatures = [];

		foreach ( $cookies_by_category as $cookies ) {
			if ( ! is_array( $cookies ) ) {
				continue;
			}

			foreach ( $cookies as $cookie ) {
				$signature = (string) ( $cookie['signature_id'] ?? '' );

				if ( $signature === '' ) {
					continue;
				}

				$signatures[ $signature ] = [
					'name'     => (string) ( $cookie['name'] ?? '' ),
					'domain'   => (string) ( $cookie['domain'] ?? '' ),
					// Carried for Pro's guard, which quarantines from this row:
					// the cookie's scope is not the host that set it. Absent from
					// snapshots written before this, and the identity key is
					// name+domain, so an older one still diffs unchanged.
					'set_via'  => (string) ( $cookie['set_via'] ?? '' ),
					'category' => (string) ( $cookie['category'] ?? '' ),
				];
			}
		}

		$unique_domains = [];
		foreach ( $domains as $domain ) {
			$domain = (string) $domain;
			if ( $domain !== '' ) {
				$unique_domains[ $domain ] = true;
			}
		}

		return [
			'signatures' => $signatures,
			'domains'    => array_keys( $unique_domains ),
			// What the scan actually looked at. Without it a later, narrower scan
			// reports everything it could not reach as removed.
			'basis'      => array_values( array_unique( array_map( 'strval', $basis ) ) ),
		];
	}

	/**
	 * Whether the current scan looked at everything the previous one did.
	 *
	 * Compared as SETS, not counts: the monthly auto scan takes the newest N
	 * pages, so this month's N and last month's N are routinely disjoint sets of
	 * equal size. A count test passes on those and reports every cookie from last
	 * month's pages as removed, every month, for ever.
	 *
	 * Public because History asks the same question to decide whether the record
	 * may be replaced; two copies of this rule would drift.
	 *
	 * @param array<string, mixed> $previous Previous snapshot.
	 * @param array<string, mixed> $current  Current snapshot.
	 * @since 1.10.0
	 * @return bool
	 */
	public static function covers( array $previous, array $current ): bool {
		$before = isset( $previous['basis'] ) && is_array( $previous['basis'] ) ? $previous['basis'] : [];

		if ( $before === [] ) {
			return false;
		}

		$now = isset( $current['basis'] ) && is_array( $current['basis'] ) ? $current['basis'] : [];

		// array_diff stringifies both sides; a 12-char hex key that looks numeric
		// would not survive a strict in_array comparison.
		return array_diff( $before, $now ) === [];
	}

	/**
	 * Merge a narrower scan into the record it could not cover.
	 *
	 * Keeps what the wider scan knew, so the next wide scan does not re-report
	 * long-standing cookies as new and hand them to Pro's quarantine. The current
	 * entry wins per cookie, or a recategorization would be reported for ever.
	 *
	 * @param array<string, mixed> $previous Stored snapshot.
	 * @param array<string, mixed> $current  Snapshot just taken.
	 * @since 1.10.0
	 * @return array<string, mixed>
	 */
	public static function widen( array $previous, array $current ): array {
		$list = static function ( array $snapshot, string $key ): array {
			return isset( $snapshot[ $key ] ) && is_array( $snapshot[ $key ] ) ? $snapshot[ $key ] : [];
		};

		// Per cookie, not per id: a rotated id left the stale row beside the new one, and by_identity() let it win.
		$now  = $list( $current, 'signatures' );
		$seen = array_flip( array_map( [ Cookie_Identity::class, 'key_for' ], array_filter( $now, 'is_array' ) ) );
		$kept = array_filter( $list( $previous, 'signatures' ), static fn( $row ): bool => is_array( $row ) && ! isset( $seen[ Cookie_Identity::key_for( $row ) ] ) );

		return [
			'signatures' => $now + $kept,
			'domains'    => array_values( array_unique( array_merge( $list( $previous, 'domains' ), $list( $current, 'domains' ) ) ) ),
			'basis'      => array_values( array_unique( array_merge( $list( $previous, 'basis' ), $list( $current, 'basis' ) ) ) ),
		];
	}

	/**
	 * A change set with nothing in it, in the shape {@see self::diff()} returns.
	 * Used for the first recorded scan, which has nothing to compare against.
	 *
	 * @since 1.5.0
	 * @return array{added: array<int, array<string, string>>, removed: array<int, array<string, string>>, recategorized: array<int, array<string, string>>, domains_added: array<int, string>}
	 */
	public static function empty_diff(): array {
		return [
			'added'         => [],
			'removed'       => [],
			'recategorized' => [],
			'domains_added' => [],
		];
	}

	/**
	 * Compute the change set between a previous and a current snapshot.
	 *
	 * @param array<string, mixed>      $previous      Previous scan snapshot.
	 * @param array<string, mixed>      $current       Current scan snapshot.
	 * @param array<string, mixed>|null $removal_basis Snapshot removals are judged against, `$previous` when null.
	 * @since 1.2.0
	 * @since 1.10.0 Added `$removal_basis`.
	 * @return array{added: array<int, array<string, string>>, removed: array<int, array<string, string>>, recategorized: array<int, array<string, string>>, domains_added: array<int, string>}
	 */
	public static function diff( array $previous, array $current, ?array $removal_basis = null ): array {
		$prev_sig     = isset( $previous['signatures'] ) && is_array( $previous['signatures'] ) ? $previous['signatures'] : [];
		$curr_sig     = isset( $current['signatures'] ) && is_array( $current['signatures'] ) ? $current['signatures'] : [];
		$prev_domains = isset( $previous['domains'] ) && is_array( $previous['domains'] ) ? $previous['domains'] : [];
		$curr_domains = isset( $current['domains'] ) && is_array( $current['domains'] ) ? $current['domains'] : [];

		// A signature rotates when the cookie's TTL bucket does, so keying on it reported an
		// unchanged cookie as removed and added again. Compare on the store's identity; the
		// stored snapshot shape is untouched, so a snapshot written before this still diffs.
		$prev = self::by_identity( $prev_sig );
		$curr = self::by_identity( $curr_sig );

		$added         = [];
		$recategorized = [];

		foreach ( $curr as $identity => $data ) {
			if ( ! isset( $prev[ $identity ] ) ) {
				$added[] = $data;
				continue;
			}

			$old_category = (string) ( $prev[ $identity ]['category'] ?? '' );
			$new_category = (string) ( $data['category'] ?? '' );

			if ( $old_category !== $new_category ) {
				$recategorized[] = [
					'signature_id' => $data['signature_id'],
					'name'         => (string) ( $data['name'] ?? '' ),
					'domain'       => (string) ( $data['domain'] ?? '' ),
					'from'         => $old_category,
					'to'           => $new_category,
				];
			}
		}

		// `added` is a claim of presence, which a scan proves wherever it looked.
		// `removed` is a claim of absence, provable only within what it visited, so a scan that did not cover the basis may not make it at all.
		$basis   = $removal_basis ?? $previous;
		$before  = $basis === $previous ? $prev : self::by_identity( is_array( $basis['signatures'] ?? null ) ? $basis['signatures'] : [] );
		$removed = self::covers( $basis, $current ) ? array_values( array_diff_key( $before, $curr ) ) : [];

		return [
			'added'         => $added,
			'removed'       => $removed,
			'recategorized' => $recategorized,
			'domains_added' => array_values( array_diff( $curr_domains, $prev_domains ) ),
		];
	}

	/**
	 * Fold a scan into everything earlier scans saw, in snapshot shape, so `diff()` can judge `added` against it (#1705).
	 *
	 * Keyed by identity with this scan winning, so a rotated signature leaves no stale category.
	 * This scan goes last and the cap keeps the tail: what went unseen longest is dropped, never this scan.
	 *
	 * @since 1.10.0
	 * @param array<string, mixed> $known    What earlier scans saw.
	 * @param array<string, mixed> $snapshot This scan.
	 * @return array{signatures: array<string, array{name: string, domain: string, category: string}>, domains: array<int, string>}
	 */
	public static function remember( array $known, array $snapshot ): array {
		$cookies = static fn( array $side ): array => self::by_identity( isset( $side['signatures'] ) && is_array( $side['signatures'] ) ? $side['signatures'] : [] );
		$hosts   = static fn( array $side ): array => isset( $side['domains'] ) && is_array( $side['domains'] ) ? array_map( 'strval', $side['domains'] ) : [];

		$now  = $cookies( $snapshot );
		$here = $hosts( $snapshot );

		return [
			'signatures' => array_map(
				static fn( array $data ): array => [
					'name'     => (string) ( $data['name'] ?? '' ),
					'domain'   => (string) ( $data['domain'] ?? '' ),
					'category' => (string) ( $data['category'] ?? '' ),
				],
				array_slice( array_diff_key( $cookies( $known ), $now ) + $now, -max( self::KNOWN_LIMIT, count( $now ) ), null, true )
			),
			'domains'    => array_slice( array_values( array_unique( array_merge( array_diff( $hosts( $known ), $here ), $here ) ) ), -max( self::KNOWN_LIMIT, count( $here ) ) ),
		];
	}

	/**
	 * Whether a computed diff contains any change.
	 *
	 * @param array<string, mixed> $diff Diff produced by self::diff().
	 * @since 1.2.0
	 * @return bool
	 */
	public static function has_changes( array $diff ): bool {
		return ! empty( $diff['added'] ) || ! empty( $diff['removed'] ) || ! empty( $diff['recategorized'] ) || ! empty( $diff['domains_added'] );
	}

	/**
	 * Index a snapshot's signature map by cookie identity, keeping each entry's id.
	 *
	 * @param array<string, mixed> $signatures Snapshot `signatures` map.
	 * @since 1.8.0
	 * @return array<string, array<string, string>>
	 */
	private static function by_identity( array $signatures ): array {
		$out = [];

		foreach ( $signatures as $signature => $data ) {
			// Our own cookies are listed from code, so they are never a change on any side, the removal basis included (#1725).
			if ( ! is_array( $data ) || ConsentState::is_own_cookie_name( Sanitize::scalar( $data['name'] ?? '' ) ) ) {
				continue;
			}

			$key   = Cookie_Identity::key_for( $data );
			$entry = array_merge( [ 'signature_id' => (string) $signature ], $data );

			// A snapshot from before the scan folded siblings can still hold several. Fold
			// them the way the store does: `uncategorized` is no verdict over a sibling's.
			if ( ( $entry['category'] ?? '' ) === 'uncategorized' && isset( $out[ $key ] ) ) {
				$entry['category'] = $out[ $key ]['category'];
			}

			$out[ $key ] = $entry;
		}

		return $out;
	}
}
