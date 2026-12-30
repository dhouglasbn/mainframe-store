<?php
/**
 * Resources the blocker actually matched on this site.
 *
 * The catalog is a blocking-only input: nothing on Scripts and Embeds reads it.
 * So a resource gated purely by a catalog pattern - a YouTube embed, a Presto
 * video - has no row anywhere, and an admin cannot recategorise it, exclude it,
 * or even see that SureCookie is acting on it. The scanner cannot fill the gap
 * either, because by the time it looks the blocker has already replaced the
 * resource with a placeholder that carries no URL.
 *
 * Record what the blocker matched while it runs, and surface those as rows. The
 * list is per-site and stays honest: it only ever contains resources this site
 * actually served.
 *
 * @package SureCookie\Inc\Modules\ScriptBlocking
 * @since 1.5.0
 */

namespace SureCookie\Inc\Modules\ScriptBlocking;

use SureCookie\Inc\Functions\Cookie_Identity;
use SureCookie\Inc\Functions\Get;
use SureCookie\Inc\Modules\Services\Declared_Cookies;
use SureCookie\Inc\Modules\Services\Service_Matcher;
use SureCookie\Inc\Traits\GetInstance;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Matched_Resources
 *
 * @since 1.5.0
 */
class Matched_Resources {
	use GetInstance;

	/**
	 * Option holding the per-site matched set.
	 */
	public const OPTION = 'surecookie_matched_resources';

	/**
	 * Upper bound on stored patterns per kind, so a site that generates unique
	 * hostnames cannot grow this without limit.
	 */
	private const MAX_PER_KIND = 200;

	/**
	 * Patterns matched during this request, as [ kind => [ pattern => entry ] ].
	 *
	 * @var array<string, array<string, array{service: string, category: string, via: string, also?: array<string, array{category: string, via: string}>}>>
	 */
	private array $seen = [];

	/**
	 * Whether this request saw something the stored set does not have.
	 *
	 * @var bool
	 */
	private bool $dirty = false;

	/**
	 * Constructor.
	 *
	 * @since 1.5.0
	 */
	private function __construct() {
		add_filter( 'surecookie_scanned_resources', [ $this, 'merge_into_payload' ] );
		add_filter( 'surecookie_scanned_cookies', [ $this, 'merge_declared_cookies' ] );
		add_action( 'shutdown', [ $this, 'flush' ] );
	}

	/**
	 * Note that the blocker matched a resource.
	 *
	 * Called on every match, not only on the ones that end up parked, so a
	 * resource an admin has already excluded still has a row to switch back.
	 *
	 * @since 1.5.0
	 * @param string $kind     Resource kind ('script'|'iframe').
	 * @param string $subject  Resource URL, or the pattern that matched.
	 * @param string $service  Matched service key.
	 * @param string $category Category the pattern resolved to.
	 * @param string $via      How the pattern matched: 'content' for an inline body, 'src' otherwise.
	 * @return void
	 */
	public function record( string $kind, string $subject, string $service, string $category, string $via = 'src' ): void {
		$kind = $kind === 'iframe' ? 'iframe' : 'script';

		// A custom rule already has a row of its own, so it is not news here.
		if ( strncmp( $service, 'custom-', 7 ) === 0 ) {
			return;
		}

		// Catalog patterns are not all hosts: `pintrk` and `firebase-settings`
		// ship as inline-code keywords, and giving those a scheme invents a
		// domain that then shows up as a resource row.
		if ( strpos( $subject, '.' ) === false ) {
			return;
		}

		$pattern = self::host_of( $subject );
		if ( $pattern === '' || self::is_first_party( $pattern ) ) {
			return;
		}

		$via   = $via === 'content' ? 'content' : 'src';
		$entry = $this->seen[ $kind ][ $pattern ] ?? null;
		$held  = $entry['via'] ?? null;

		// A second service on one host keeps its own evidence under `also`, or a shared
		// loader host such as googletagmanager.com publishes only the first it served (#1590).
		if ( $entry !== null && $entry['service'] !== $service && ( $held === 'src' || $via === 'content' ) ) {
			$also = self::with_also( $entry['also'] ?? [], $service, $category, $via );
			if ( $also !== ( $entry['also'] ?? [] ) ) {
				$this->seen[ $kind ][ $pattern ]['also'] = $also;
				$this->dirty                             = true;
			}
			return;
		}

		// Provenance only ever strengthens, so a page carrying both an inline
		// mention and the real <script src> does not depend on tag order.
		if ( $held === 'src' || $held === $via ) {
			return;
		}

		$also = $entry['also'] ?? [];
		if ( $entry !== null && $entry['service'] !== $service ) {
			$also = self::with_also( $also, $entry['service'], $entry['category'], $entry['via'] );
		}
		unset( $also[ $service ] );

		$this->seen[ $kind ][ $pattern ] = [
			'service'  => $service,
			'category' => $category,
			'via'      => $via,
		] + ( $also ? [ 'also' => $also ] : [] );

		$this->dirty = true;
	}

	/**
	 * Add one service's sighting to a host's `also`, provenance only ever strengthening.
	 *
	 * @since 1.10.0
	 * @param array<string, array{category: string, via: string}> $also     Other services seen on the host, by key.
	 * @param string                                              $service  Service key.
	 * @param string                                              $category Category it resolved to.
	 * @param string                                              $via      'content' or 'src'.
	 * @return array<string, array{category: string, via: string}>
	 */
	private static function with_also( array $also, string $service, string $category, string $via ): array {
		$held = $also[ $service ]['via'] ?? null;
		if ( $held !== 'src' && $held !== $via ) {
			$also[ $service ] = [
				'category' => $category,
				'via'      => $via,
			];
		}
		return $also;
	}

	/**
	 * The other services a stored entry saw on its host, by key (#1590).
	 *
	 * @since 1.10.0
	 * @param mixed $entry Ledger entry.
	 * @return array<string, array{category: string, via: string}>
	 */
	private static function also_in( $entry ): array {
		$also = [];
		foreach ( is_array( $entry ) && is_array( $entry['also'] ?? null ) ? $entry['also'] : [] as $service => $sighting ) {
			if ( is_array( $sighting ) ) {
				$also[ (string) $service ] = [
					'category' => is_string( $sighting['category'] ?? null ) ? $sighting['category'] : 'uncategorized',
					'via'      => ( $sighting['via'] ?? 'src' ) === 'content' ? 'content' : 'src',
				];
			}
		}
		return $also;
	}

	/**
	 * The other services a resources-payload row stands for, beside its own (#1590).
	 *
	 * @since 1.10.0
	 * @param mixed $row Resources-payload row.
	 * @return array<string, string> Category by service key.
	 */
	public static function also_of( $row ): array {
		$also = is_array( $row ) && is_array( $row['also'] ?? null ) ? $row['also'] : [];
		return array_map( 'strval', array_filter( $also, 'is_scalar' ) );
	}

	/**
	 * Add a row for every matched pattern the scan does not already cover.
	 *
	 * @since 1.5.0
	 * @param mixed $resources Scanned-resources payload.
	 * @return mixed
	 */
	public function merge_into_payload( $resources = null ) {
		if ( ! is_array( $resources ) ) {
			return $resources;
		}

		$stored = $this->stored();
		$owners = ! empty( $stored['script'] ) || ! empty( $stored['iframe'] ) ? $this->catalog_host_owners() : [];

		foreach ( [
			'script' => 'scripts',
			'iframe' => 'iframes',
		] as $kind => $bucket ) {
			$rows  = isset( $resources[ $bucket ] ) && is_array( $resources[ $bucket ] ) ? $resources[ $bucket ] : [];
			$known = [];

			foreach ( $rows as $index => $row ) {
				if ( is_array( $row ) && isset( $row['domain'] ) ) {
					$known[ strtolower( (string) $row['domain'] ) ] = $index;
				}
			}

			foreach ( (array) ( $stored[ $kind ] ?? [] ) as $pattern => $entry ) {
				$pattern  = (string) $pattern;
				$slug     = self::current_owner( $pattern, (string) ( $entry['service'] ?? '' ), $owners );
				$category = (string) ( $entry['category'] ?? 'uncategorized' );
				$index    = $known[ strtolower( $pattern ) ] ?? null;
				$also     = [];
				// A stored category kept the override in force when it was seen, and readers apply
				// the current one, so a catalog service reports its live category (#1590).
				foreach ( self::also_in( $entry ) as $service => $sighting ) {
					$also[ $service ] = Resource_Categories::service_category( $service ) ?? $sighting['category'];
				}

				// A scan row stays the host's one row, but a category the blocker parks there for
				// another service still counts, or hide_unused_categories never grants it (#1590).
				if ( $index !== null ) {
					$own   = Resource_Categories::catalog_category( (string) $rows[ $index ]['domain'], (string) ( $rows[ $index ]['category'] ?? '' ), $kind );
					$extra = strncmp( (string) ( $entry['service'] ?? '' ), 'scan_', 5 ) === 0 ? [] : [ $slug => Resource_Categories::service_category( $slug ) ?? $category ];
					// A scan row's own sighting restates it, under its key or the catalog owner
					// current_owner() renamed it to, and its frozen category outlives a rescan.
					$extra = array_filter( array_diff( $extra + $also, [ $own ] ), static fn( $service ): bool => $service !== '' && strncmp( (string) $service, 'scan_', 5 ) !== 0, ARRAY_FILTER_USE_KEY );
					if ( $extra ) {
						$rows[ $index ]['also'] = self::also_of( $rows[ $index ] ) + $extra;
					}
					continue;
				}

				$rows[] = [
					'domain'       => $pattern,
					'vendor'       => '',
					'url'          => '',
					'category'     => $category,
					'source'       => 'catalog',
					'service_slug' => $slug,
				] + ( $also ? [ 'also' => $also ] : [] );
			}

			$resources[ $bucket ] = $rows;
		}

		return $resources;
	}

	/**
	 * Add the declared cookies of every service we matched, for services no scan
	 * reported.
	 *
	 * A gated embed is replaced before any scan sees it, so its cookies were
	 * missing from All Cookies and from the public cookie policy even though the
	 * site demonstrably loads that service once a visitor consents.
	 *
	 * @since 1.5.0
	 * @param mixed $cookies Cookies grouped by category id.
	 * @return mixed
	 */
	public function merge_declared_cookies( $cookies = null ) {
		if ( ! is_array( $cookies ) ) {
			return $cookies;
		}

		$services = $this->matched_services();
		if ( empty( $services ) ) {
			return $cookies;
		}

		$seen = [];
		foreach ( $cookies as $rows ) {
			foreach ( (array) $rows as $row ) {
				if ( is_array( $row ) && isset( $row['name'] ) ) {
					$seen[ Cookie_Identity::key_for( $row ) ] = true;
				}
			}
		}

		foreach ( Declared_Cookies::get_instance()->build_for_services( $services ) as $category => $rows ) {
			foreach ( (array) $rows as $row ) {
				if ( ! is_array( $row ) || empty( $row['name'] ) ) {
					continue;
				}

				// Cookie_Identity strips the leading dot, so a declared
				// `.youtube.com` row dedupes against an observed `youtube.com`
				// one instead of both reaching the public cookie policy.
				$key = Cookie_Identity::key_for( $row );
				if ( isset( $seen[ $key ] ) ) {
					continue;
				}

				$seen[ $key ] = true;
				// Never written back, so the endpoints that edit the stored option
				// cannot find this row: the admin table reads it to explain why.
				$row['synthesized']     = true;
				$cookies[ $category ][] = $row;
			}
		}

		return $cookies;
	}

	/**
	 * Persist anything new this request saw.
	 *
	 * Writes only when a pattern is genuinely new, so a settled site stops
	 * touching the option entirely after the first few page views.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public function flush(): void {
		if ( ! $this->dirty ) {
			return;
		}

		$this->dirty = false;
		$stored      = $this->stored();
		$changed     = false;
		$owners      = null;

		foreach ( $this->seen as $kind => $patterns ) {
			foreach ( $patterns as $pattern => $entry ) {
				$was = $stored[ $kind ][ $pattern ] ?? null;
				if ( ! is_array( $was ) ) {
					if ( $was === null && count( $stored[ $kind ] ?? [] ) >= self::MAX_PER_KIND ) {
						break;
					}
					$stored[ $kind ][ $pattern ] = $entry;
					$changed                     = true;
					continue;
				}

				// Only a src sighting rewrites an entry, and then only to raise provenance
				// from content or to repair a service the catalog has since moved off this
				// host. Provenance never falls: withdrawing a cookie the site really sets is
				// the worse error, and a row stored before this option carried `via` is a real load.
				$service  = (string) ( $was['service'] ?? '' );
				$upgrade  = 'src' === $entry['via'] && 'content' === ( $was['via'] ?? '' );
				$obsolete = false;

				if ( ! $upgrade && 'src' === $entry['via'] && $service !== $entry['service'] ) {
					$owners   = $owners ?? $this->catalog_host_owners();
					$obsolete = self::current_owner( $pattern, $service, $owners ) !== $service;
				}

				// Every other service seen on the host joins `also` rather than losing to
				// the stored one (#1590). An obsolete owner is dropped, not kept.
				$next   = $upgrade || $obsolete ? $entry : $was;
				$beside = $upgrade ? $was : ( $obsolete ? null : $entry );
				$also   = self::also_in( $was );
				$own    = (string) ( $next['service'] ?? '' );
				$other  = (string) ( $beside['service'] ?? '' );
				unset( $next['also'] );

				if ( $other !== '' && $other !== $own ) {
					$also = self::with_also( $also, $other, (string) ( $beside['category'] ?? '' ), (string) ( $beside['via'] ?? 'src' ) );
				}
				foreach ( $entry['also'] ?? [] as $slug => $sighting ) {
					$also = self::with_also( $also, (string) $slug, $sighting['category'], $sighting['via'] );
				}
				unset( $also[ $own ] );
				if ( $also ) {
					$next['also'] = $also;
				}

				if ( $next !== $was ) {
					$stored[ $kind ][ $pattern ] = $next;
					$changed                     = true;
				}
			}
		}

		if ( $changed ) {
			update_option( self::OPTION, $stored, false );
		}
	}

	/**
	 * Current catalog services grouped by their host claims.
	 *
	 * @since 1.9.0
	 * @return array<string, array<string, true>>
	 */
	private function catalog_host_owners(): array {
		$owners = [];
		foreach ( Service_Matcher::get_instance()->get_service_patterns() as $service => $patterns ) {
			foreach ( $patterns as $pattern ) {
				$host = Entry_Match::without_www( Entry_Match::parts( $pattern )['host'] );
				if ( $host !== '' ) {
					$owners[ $host ][ $service ] = true;
				}
			}
		}
		return $owners;
	}

	/**
	 * Retain a valid owner, or use an unambiguous current replacement.
	 *
	 * @since 1.9.0
	 * @param string                             $host Recorded resource host.
	 * @param string                             $previous Previously recorded service.
	 * @param array<string, array<string, true>> $owners Current catalog host claims.
	 * @return string Service slug, or empty when a replacement is ambiguous.
	 */
	private static function current_owner( string $host, string $previous, array $owners ): string {
		$candidates = [];
		$host       = Entry_Match::without_www( strtolower( $host ) );
		do {
			$candidates += $owners[ $host ] ?? [];
			$dot         = strpos( $host, '.' );
			$host        = $dot === false ? '' : substr( $host, $dot + 1 );
		} while ( $host !== '' );

		if ( empty( $candidates ) || isset( $candidates[ $previous ] ) ) {
			return $previous;
		}
		return count( $candidates ) === 1 ? (string) array_key_first( $candidates ) : '';
	}

	/**
	 * Drop what this site recorded for one service.
	 *
	 * The ledger is evidence, and it is append-only, so an entry outlives the tag
	 * that produced it and keeps declaring its cookies (#1141). Discarding one
	 * service's evidence is self-correcting in the safe direction: if the resource
	 * is genuinely gone nothing re-records it, and if it still loads the next page
	 * view that serves it writes the entry back and the policy is accurate again.
	 * Scoped to one service because wiping the ledger also erases rows that are a
	 * gated embed's only admin row, and flips the blocking-state telemetry.
	 *
	 * @since 1.5.1
	 * @param string $service Catalog service key.
	 * @return int Entries dropped.
	 */
	public function forget_service( string $service ): int {
		if ( $service === '' ) {
			return 0;
		}

		$stored  = $this->stored();
		$dropped = 0;

		foreach ( $stored as $kind => $patterns ) {
			foreach ( $patterns as $pattern => $entry ) {
				$also = self::also_in( $entry );

				if ( isset( $also[ $service ] ) ) {
					unset( $also[ $service ], $stored[ $kind ][ $pattern ]['also'] );
					++$dropped;
				}

				if ( (string) ( $entry['service'] ?? '' ) === $service ) {
					unset( $stored[ $kind ][ $pattern ] );
					++$dropped;

					// The host's other services keep their evidence, so one takes the row.
					$next = array_key_first( $also );
					if ( $next === null ) {
						continue;
					}
					$stored[ $kind ][ $pattern ] = [ 'service' => (string) $next ] + $also[ $next ];
					unset( $also[ $next ] );
				}

				if ( $also ) {
					$stored[ $kind ][ $pattern ]['also'] = $also;
				}
			}
		}

		// Nor may this request's own sightings write the service back at shutdown.
		foreach ( $this->seen as $kind => $patterns ) {
			foreach ( $patterns as $pattern => $entry ) {
				if ( $entry['service'] === $service ) {
					unset( $this->seen[ $kind ][ $pattern ] );
				}
				unset( $this->seen[ $kind ][ $pattern ]['also'][ $service ] );
			}
		}

		if ( $dropped === 0 ) {
			return 0;
		}

		// An option holding two empty kinds is not the same as no option: analytics
		// reads a present-but-empty ledger as "blocking is inert on a site with
		// trackers". Having discarded the evidence, the honest answer is unknown.
		if ( empty( $stored['script'] ) && empty( $stored['iframe'] ) ) {
			delete_option( self::OPTION );
		} else {
			update_option( self::OPTION, $stored, false );
		}

		return $dropped;
	}

	/**
	 * Distinct catalog service keys recorded on this site.
	 *
	 * @since 1.5.0
	 * @return array<int, string>
	 */
	private function matched_services(): array {
		$services = [];

		foreach ( $this->stored() as $patterns ) {
			foreach ( $patterns as $entry ) {
				$sightings = [ (string) ( $entry['service'] ?? '' ) => $entry['via'] ?? 'src' ] + array_map( static fn( array $sighting ): string => $sighting['via'], self::also_in( $entry ) );

				foreach ( $sightings as $service => $via ) {
					// Scan rows carry their own cookies already, and a body that merely
					// names a host is evidence for blocking, not that the site loads it.
					if ( $service === '' || strncmp( (string) $service, 'scan_', 5 ) === 0 || $via === 'content' ) {
						continue;
					}

					$services[ $service ] = true;
				}
			}
		}

		return array_keys( $services );
	}

	/**
	 * Whether a resource URL stays on this site.
	 *
	 * The public form of the host test, for callers holding a URL rather than a
	 * host: a relative or root-relative src names no host, so it is this site by
	 * definition. An empty subject is not - an unresolved src must stay gated.
	 *
	 * @since 1.8.0
	 * @param string $url Resource URL.
	 * @return bool
	 */
	public static function is_first_party_url( string $url ): bool {
		// Judge the address a browser will ask for: it reads a backslash as a slash and any run of
		// slashes before the host as two. It also skips a tab or line break, which can name a host
		// wp_parse_url() does not see.
		$url = (string) preg_replace_callback( '#^([a-z][a-z0-9+.-]*:)?/{2,}#i', static fn( array $run ): string => ( $run[1] ?? '' ) . '//', str_replace( '\\', '/', trim( $url ) ) );
		if ( $url === '' || preg_match( '/[\x00-\x1F\x7F]/', $url ) === 1 ) {
			return false;
		}

		$host = self::host_of( $url );

		return $host === '' || self::is_first_party( $host );
	}

	/**
	 * Whether a host belongs to this site.
	 *
	 * Presto's self-hosted and audio providers resolve to a local file, and a
	 * first-party host recorded as a resource can be always-loaded by an admin,
	 * which would exempt every same-host resource on the site.
	 *
	 * @since 1.5.0
	 * @param string $host Lowercased host.
	 * @return bool
	 */
	private static function is_first_party( string $host ): bool {
		$site = Blocker::without_www( strtolower( (string) wp_parse_url( home_url(), PHP_URL_HOST ) ) );
		$host = Blocker::without_www( $host );

		if ( $site === '' ) {
			return false;
		}

		return $host === $site || substr( $host, - ( strlen( $site ) + 1 ) ) === '.' . $site;
	}

	/**
	 * Host of a resource URL, or of a bare pattern.
	 *
	 * Recording the host rather than the catalog pattern keeps the row honest:
	 * it names what this site actually contacted, which is also the value the
	 * admin UI writes an exclusion or override against.
	 *
	 * @since 1.5.0
	 * @param string $subject Resource URL, or a bare blocking pattern.
	 * @return string Lowercased host, or '' when there is none to record.
	 */
	private static function host_of( string $subject ): string {
		$subject = trim( $subject );

		// A data: URI names no host, and a root-relative path is first-party.
		if ( $subject === '' || stripos( $subject, 'data:' ) === 0 || strpos( $subject, '/' ) === 0 ) {
			return strpos( $subject, '//' ) === 0 ? self::host_of( 'https:' . $subject ) : '';
		}

		if ( strpos( $subject, '://' ) === false ) {
			$subject = 'https://' . $subject;
		}

		$host = wp_parse_url( $subject, PHP_URL_HOST );

		return is_string( $host ) ? strtolower( $host ) : '';
	}

	/**
	 * The stored set, normalised to both kinds.
	 *
	 * @since 1.5.0
	 * @return array<string, array<string, array<string, mixed>>>
	 */
	private function stored(): array {
		$stored = Get::option( self::OPTION, [], 'array' );

		return [
			'script' => is_array( $stored['script'] ?? null ) ? $stored['script'] : [],
			'iframe' => is_array( $stored['iframe'] ?? null ) ? $stored['iframe'] : [],
		];
	}
}
