<?php
/**
 * Scoped resource exclusion and category-override resolution.
 *
 * Single source of truth for the two admin settings that decide which category a
 * scan-detected resource is actually gated under: `excluded_scan_resources`
 * ("Do not block") and `resource_category_overrides` (recategorize a domain).
 *
 * Extracted from Blocker and Scan_Scripts so the preferences-modal "is this
 * category in use?" predicate resolves categories the same way the blocker does.
 * A second copy of the scoped-key precedence would drift, and the UI would then
 * hide a category whose resources are still being gated.
 *
 * @package SureCookie\Inc\Modules\ScriptBlocking
 * @since 1.4.0
 */

namespace SureCookie\Inc\Modules\ScriptBlocking;

use SureCookie\Inc\Functions\Sanitize;
use SureCookie\Inc\Functions\Settings;
use SureCookie\Inc\Modules\Services\Pattern_Kinds;
use SureCookie\Inc\Modules\Services\Services_Source;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Resource_Categories
 *
 * @since 1.4.0
 */
final class Resource_Categories {
	/**
	 * Cached exclusion entries.
	 *
	 * @var array<int, string>|null
	 */
	private static ?array $excluded = null;

	/**
	 * Cached category overrides ({ scoped key => category }).
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $overrides = null;

	/**
	 * Cached admin-authored path rules ([ [ kind, pattern ] ]).
	 *
	 * @var array<int, array{0: string, 1: string}>|null
	 */
	private static ?array $custom_paths = null;

	/**
	 * Cached catalog pattern index ([ kind => [ pattern => category ] ]).
	 *
	 * @var array<string, array<string, string>>|null
	 */
	private static ?array $catalog_categories = null;

	/**
	 * Cached pattern => [ catalog bucket => true ] index.
	 *
	 * @var array<string, array<string, bool>>|null
	 */
	private static ?array $catalog_buckets = null;

	/**
	 * Cached catalog service => category index.
	 *
	 * @var array<string, string>|null
	 */
	private static ?array $service_categories = null;

	/**
	 * Split a scoped key into [ kind, domain ].
	 *
	 * Keys are stored as "script::host" or "iframe::host" so a script and an
	 * iframe on the same host stay independent; a bare "host" (no "::") is a
	 * legacy key that applies to any kind. Shared by both settings.
	 *
	 * @since 1.4.0
	 * @param string $key Stored key.
	 * @return array{0: string, 1: string} [ kind ('script'|'iframe'|'any'), domain ].
	 */
	public static function parse_scoped_key( string $key ): array {
		$key = trim( $key );
		$pos = strpos( $key, '::' );
		if ( $pos === false ) {
			return [ 'any', $key ];
		}
		return [ substr( $key, 0, $pos ), substr( $key, $pos + 2 ) ];
	}

	/**
	 * Exclusion entries from the `excluded_scan_resources` setting.
	 *
	 * @since 1.4.0
	 * @return array<int, string>
	 */
	public static function excluded_entries(): array {
		if ( self::$excluded !== null ) {
			return self::$excluded;
		}

		$stored         = Settings::get( 'excluded_scan_resources' );
		self::$excluded = is_array( $stored ) ? array_values( $stored ) : [];

		return self::$excluded;
	}

	/**
	 * Whether a scan-detected domain of a given kind is excluded from blocking.
	 *
	 * Exact domain comparison: the caller already holds the stored domain, not a
	 * full URL. Used when merging scan results and when deciding category usage.
	 *
	 * @since 1.4.0
	 * @param string $domain Scan-detected resource domain.
	 * @param string $kind   Resource kind ('script'|'iframe').
	 * @return bool
	 */
	public static function is_excluded_domain( string $domain, string $kind ): bool {
		if ( $domain === '' ) {
			return false;
		}

		foreach ( self::excluded_entries() as $entry ) {
			[ $entry_kind, $entry_domain ] = self::parse_scoped_key( Sanitize::scalar( $entry ) );
			if ( $entry_domain === '' || ( $entry_kind !== 'any' && $entry_kind !== $kind ) ) {
				continue;
			}
			if ( strcasecmp( $entry_domain, $domain ) === 0 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a resource matches an exclusion entry of the same kind.
	 *
	 * Case-insensitive to agree with Blocker::match_pattern(), which is where the
	 * resource was matched in the first place, and host-boundary aware so
	 * excluding `google.com` cannot also release `evilgoogle.com`.
	 *
	 * @since 1.4.0
	 * @param string $src  Resource URL, or a bare blocking pattern.
	 * @param string $kind Resource kind ('script'|'iframe').
	 * @return bool
	 */
	public static function matches_excluded_src( string $src, string $kind ): bool {
		if ( $src === '' ) {
			return false;
		}

		foreach ( self::excluded_entries() as $entry ) {
			[ $entry_kind, $domain ] = self::parse_scoped_key( Sanitize::scalar( $entry ) );
			if ( $domain === '' || ( $entry_kind !== 'any' && $entry_kind !== $kind ) ) {
				continue;
			}
			if ( self::entry_matches( $domain, $src ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether any candidate key matches an exclusion entry of the same kind.
	 *
	 * @since 1.5.0
	 * @param array<int, string> $keys Candidate keys, most specific first.
	 * @param string             $kind Resource kind ('script'|'iframe').
	 * @return bool
	 */
	public static function matches_excluded_any( array $keys, string $kind ): bool {
		foreach ( $keys as $key ) {
			if ( self::matches_excluded_src( (string) $key, $kind ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether one stored entry matches a resource.
	 *
	 * The rules live in {@see Entry_Match}, which Pro's whitelist calls too, so
	 * the two settings answer identically by construction rather than by a
	 * docblock asking two copies to stay in step.
	 *
	 * @since 1.5.0
	 * @param string $entry   Stored exclusion value.
	 * @param string $subject Resource URL, or a bare blocking pattern.
	 * @return bool
	 */
	public static function entry_matches( string $entry, string $subject ): bool {
		return Entry_Match::matches( $entry, $subject );
	}

	/**
	 * Admin per-domain category overrides, read once per request. Invalid rows
	 * are skipped.
	 *
	 * @since 1.4.0
	 * @return array<string, string>
	 */
	public static function overrides(): array {
		if ( self::$overrides !== null ) {
			return self::$overrides;
		}

		self::$overrides = [];
		$stored          = Settings::get( 'resource_category_overrides' );
		if ( is_array( $stored ) ) {
			foreach ( $stored as $domain => $category ) {
				// Integer keys mean a list-shaped store; a dotless key still matches as
				// a substring, so '0' would recategorize every URL containing a zero.
				if ( ! is_string( $domain ) ) {
					continue;
				}

				$domain   = trim( $domain );
				$category = trim( Sanitize::scalar( $category ) );
				if ( $domain !== '' && $category !== '' ) {
					self::$overrides[ $domain ] = $category;
				}
			}
		}

		return self::$overrides;
	}

	/**
	 * Apply an admin category override when the resource src contains an
	 * overridden domain, so consent gating follows the admin choice.
	 *
	 * An exact-kind override wins; a legacy bare-domain override applies to any
	 * kind. `$kind` is 'script' for scripts and 'iframe' for iframe/embed/object
	 * resources.
	 *
	 * @since 1.4.0
	 * @param string $src      Resource URL, or a bare domain.
	 * @param string $category Category resolved from the pattern match.
	 * @param string $kind     Resource kind ('script'|'iframe').
	 * @return string Overridden category, or the original when no override matches.
	 */
	public static function resolve( string $src, string $category, string $kind = 'any' ): string {
		return self::find_override( $src, $kind ) ?? $category;
	}

	/**
	 * The override target for one key, or null when no entry matches.
	 *
	 * Separate from resolve() so a caller can tell "no entry matched" from "an
	 * entry matched and named the category we already had".
	 *
	 * Both sides are parsed by {@see Entry_Match}, never compared as raw strings: the
	 * server pass asks about a resource URL and the guard builder about the bare
	 * pattern it matched on, and a substring only matched the longer of the two (#1591).
	 *
	 * @since 1.5.0
	 * @param string $key  Resource URL, or a bare domain.
	 * @param string $kind Resource kind ('script'|'iframe').
	 * @return string|null
	 */
	public static function find_override( string $key, string $kind = 'any' ): ?string {
		if ( $key === '' ) {
			return null;
		}

		// An exact kind beats a legacy bare-domain key; within each the longest matching
		// domain wins. A host-level entry yields to an admin-authored rule naming a path,
		// the narrowest claim made about the resource and the one the table shows (#1583).
		$ruled = null;
		$best  = [];
		// A query often carries another address, so an entry that names none releases no tag from one.
		// The cut address only ever takes a match away.
		$path = substr( $key, 0, strcspn( $key, '?#' ) );
		foreach ( self::overrides() as $entry_key => $target ) {
			[ $entry_kind, $domain ] = self::parse_scoped_key( (string) $entry_key );
			$tier                    = $entry_kind === $kind ? 0 : ( $entry_kind === 'any' ? 1 : null );
			if ( $tier === null || $domain === '' || ! Entry_Match::matches( $domain, $key ) || ( $path !== $key && strpbrk( $domain, '?#=&' ) === false && Blocking_Surface::is_skippable_category( $target ) && ! Entry_Match::matches( $domain, $path ) ) ) {
				continue;
			}
			if ( strpos( $domain, '/' ) === false ) {
				$ruled ??= self::claimed_by_custom_rule( $key, $kind );
				if ( $ruled ) {
					continue;
				}
			}
			if ( strlen( $domain ) > ( $best[ $tier ][0] ?? -1 ) ) {
				$best[ $tier ] = [ strlen( $domain ), $target ];
			}
		}

		return $best[0][1] ?? $best[1][1] ?? null;
	}

	/**
	 * The overrides, exclusions and path rules above, parsed for the browser guard, which
	 * applies them per address with the same Entry_Match rules (#1787).
	 *
	 * @since 1.10.0
	 * @return array{o: array<int, array{0: string, 1: string, 2: string}>, x: array<int, array{0: string, 1: string}>, u: array<int, array{0: string, 1: string}>}
	 */
	public static function for_guard(): array {
		$overrides = [];
		foreach ( self::overrides() as $key => $category ) {
			[ $kind, $domain ] = self::parse_scoped_key( (string) $key );
			if ( $domain !== '' ) {
				$overrides[] = [ $kind, $domain, $category ];
			}
		}
		// find_override() takes the longest match, so the guard can take the first.
		usort( $overrides, static fn( array $a, array $b ): int => strlen( $b[1] ) <=> strlen( $a[1] ) );

		$excluded = [];
		foreach ( self::excluded_entries() as $entry ) {
			[ $kind, $domain ] = self::parse_scoped_key( Sanitize::scalar( $entry ) );
			if ( $domain !== '' ) {
				$excluded[] = [ $kind, $domain ];
			}
		}

		return [
			'o' => $overrides,
			'x' => $excluded,
			'u' => self::custom_path_rules(),
		];
	}

	/**
	 * Whether an admin-authored rule naming a path claims this resource.
	 *
	 * @since 1.9.0
	 * @param string $key  Resource URL, or a bare blocking pattern.
	 * @param string $kind Resource kind ('script'|'iframe').
	 * @return bool
	 */
	private static function claimed_by_custom_rule( string $key, string $kind ): bool {
		foreach ( self::custom_path_rules() as [ $rule_kind, $pattern ] ) {
			if ( ( $rule_kind === 'any' || $kind === 'any' || $rule_kind === $kind )
				&& Entry_Match::matches( $pattern, $key ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Admin-authored blocking rules that name a path, as [ kind, pattern ].
	 *
	 * Read from the setting rather than through `surecookie_known_scripts`, because
	 * the question is who authored the claim and the flattened catalog does not say.
	 * A dotless keyword rule is left out: it is matched as a bare substring and
	 * would shield far more than the admin named.
	 *
	 * @since 1.9.0
	 * @return array<int, array{0: string, 1: string}>
	 */
	private static function custom_path_rules(): array {
		if ( self::$custom_paths !== null ) {
			return self::$custom_paths;
		}

		self::$custom_paths = [];
		$stored             = Settings::get( 'custom_blocked_scripts' );
		foreach ( is_array( $stored ) ? $stored : [] as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$value = strtolower( trim( Sanitize::scalar( $entry['value'] ?? '' ) ) );
			if ( strpos( $value, '/' ) === false || Entry_Match::parts( $value )['path'] === '' ) {
				continue;
			}

			$type                 = Sanitize::scalar( $entry['type'] ?? '' );
			self::$custom_paths[] = [ in_array( $type, [ 'script', 'iframe' ], true ) ? $type : 'any', $value ];
		}

		return self::$custom_paths;
	}

	/**
	 * First override matching any candidate key.
	 *
	 * Ordered so a src-keyed override still beats the broader pattern that matched
	 * it: `google.com/recaptcha` must win over a bare `google.com` rule.
	 *
	 * @since 1.5.0
	 * @param array<int, string> $keys     Candidate keys, most specific first.
	 * @param string             $category Category resolved from the pattern match.
	 * @param string             $kind     Resource kind ('script'|'iframe').
	 * @return string
	 */
	public static function resolve_first( array $keys, string $category, string $kind = 'any' ): string {
		foreach ( $keys as $key ) {
			$override = self::find_override( (string) $key, $kind );
			if ( $override !== null ) {
				return $override;
			}
		}

		return $category;
	}

	/**
	 * The category the catalog gates a domain under, WITHOUT the admin override.
	 *
	 * `Scan_Scripts::merge_resource()` drops a scan row whose domain is already a
	 * catalog pattern, so for those domains the blocker uses the catalog's category
	 * and the scanner's own guess is never applied.
	 *
	 * The admin screen layers overrides on top itself, from the settings context,
	 * so the table reflects an edit before it is saved. Handing it a value that
	 * already had the saved override folded in would make an unsaved change
	 * invisible, so the two halves stay separate.
	 *
	 * @since 1.5.0
	 * @param string $domain Scan-detected resource domain.
	 * @param string $stored Category recorded on the scan row.
	 * @param string $kind   Resource kind ('script'|'iframe').
	 * @return string
	 */
	public static function catalog_category( string $domain, string $stored, string $kind ): string {
		$catalog = self::catalog_categories();

		return $catalog[ $kind ][ $domain ] ?? $catalog['any'][ $domain ] ?? $stored;
	}

	/**
	 * The category a resources-payload row is gated under, before readers apply the admin override.
	 *
	 * A row the catalog governs (installed, a scan row a catalog HOST covers, #1313, or a
	 * blocker-recorded row on a host the catalog files bare) takes its service's category,
	 * not its bare host's (#1783). Any other blocker-recorded row keeps the category it was
	 * recorded under, which holds any override the blocker applied, even a path the host never matches.
	 *
	 * @since 1.10.0
	 * @param array<string, mixed> $resource Resources-payload row.
	 * @param string               $kind     Resource kind ('script'|'iframe').
	 * @return string
	 */
	public static function row_category( array $resource, string $kind ): string {
		$domain  = trim( Sanitize::scalar( $resource['domain'] ?? '' ) );
		$own     = self::catalog_category( $domain, Sanitize::scalar( $resource['category'] ?? 'uncategorized' ), $kind );
		$service = self::service_category( Sanitize::scalar( $resource['service_slug'] ?? '' ) );
		$source  = $resource['source'] ?? '';

		// The coverage test is the costly half, and moot when both answers agree.
		if ( $service === null || $service === $own ) {
			return $own;
		}

		return $source === 'service'
			|| ( $source === 'catalog' && isset( self::catalog_patterns()[ $domain ] ) )
			|| Scan_Scripts::catalog_covers_observed_url( $resource, array_fill_keys( array_keys( self::catalog_patterns() ), true ) )
			? $service
			: $own;
	}

	/**
	 * Every catalog pattern with its category, whatever its kind.
	 *
	 * @since 1.8.0
	 * @return array<string, string>
	 */
	public static function catalog_patterns(): array {
		return self::catalog_categories()['any'];
	}

	/**
	 * The live catalog category of a service, or null when the catalog has no
	 * such service.
	 *
	 * @since 1.8.0
	 * @param string $slug Catalog service slug.
	 * @return string|null
	 */
	public static function service_category( string $slug ): ?string {
		self::catalog_categories();

		return self::$service_categories[ $slug ] ?? null;
	}

	/**
	 * Drop the per-request caches. Called after scan results are stored.
	 *
	 * @since 1.4.0
	 * @return void
	 */
	public static function clear_cache(): void {
		self::$excluded           = null;
		self::$overrides          = null;
		self::$custom_paths       = null;
		self::$catalog_categories = null;
		self::$catalog_buckets    = null;
		self::$service_categories = null;
	}

	/**
	 * The catalog buckets a pattern is declared in, as [ bucket => true ].
	 *
	 * Empty when the catalog does not know the pattern. Lets a caller tell a
	 * pattern the blocker can act on from one it only ever sees on a `<link>`
	 * or an `<img>`, which no pass rewrites.
	 *
	 * @since 1.5.0
	 * @param string $pattern Catalog pattern, normally a scan row's domain.
	 * @return array<string, bool>
	 */
	public static function catalog_buckets( string $pattern ): array {
		self::catalog_categories();

		return self::$catalog_buckets[ trim( $pattern ) ] ?? [];
	}

	/**
	 * Catalog blocking patterns indexed as [ kind => [ pattern => category ] ],
	 * plus an 'any' bucket mirroring the kind-blind duplicate check in
	 * `Scan_Scripts::build_existing_pattern_index()`. Builds the pattern =>
	 * bucket and service => category indexes in the same walk, so all share one
	 * cache.
	 *
	 * @since 1.4.0
	 * @return array<string, array<string, string>>
	 */
	private static function catalog_categories(): array {
		if ( self::$catalog_categories !== null ) {
			return self::$catalog_categories;
		}

		$index    = [
			'script' => [],
			'iframe' => [],
			'any'    => [],
		];
		$buckets  = [];
		$services = [];

		foreach ( Services_Source::get_instance()->get_blocking_view() as $category => $entries ) {
			if ( ! is_array( $entries ) ) {
				continue;
			}
			foreach ( $entries as $slug => $service ) {
				$services[ (string) $slug ] = (string) $category;
				foreach ( Pattern_Kinds::buckets() as $bucket ) {
					$kind = Pattern_Kinds::resource_kind( $bucket );
					foreach ( (array) ( $service[ $bucket ] ?? [] ) as $pattern ) {
						$pattern = trim( (string) $pattern );
						if ( $pattern !== '' ) {
							$index[ $kind ][ $pattern ]     = (string) $category;
							$index['any'][ $pattern ]       = (string) $category;
							$buckets[ $pattern ][ $bucket ] = true;
						}
					}
				}
			}
		}

		self::$catalog_categories = $index;
		self::$catalog_buckets    = $buckets;
		self::$service_categories = $services;

		return $index;
	}
}
