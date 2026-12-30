<?php
/**
 * Utils Site Scanner.
 *
 * @package SureCookie\Inc\Modules\SiteScanner
 * @since 0.0.1
 */

namespace SureCookie\Inc\Modules\SiteScanner;

use SureCookie\Inc\Functions\Helper;
use SureCookie\Inc\Functions\Settings;
use SureCookie\Inc\Services\PublishedContentService;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Utils
 *
 * @since 0.0.1
 */
class Utils {
	/**
	 * Get Site URL for Verification
	 *
	 * Gets the site URL to use for verification
	 *
	 * @since 0.0.1
	 * @return string
	 */
	public static function get_site_url(): string {
		return str_replace( 'http://', 'https://', rtrim( get_site_url(), '/' ) ) . '/';
	}

	/**
	 * The address WordPress serves the site from, which is where `rest_url()`
	 * builds from and therefore where the SaaS must fetch the verification
	 * token. Equal to get_site_url() except on a "WordPress in its own
	 * directory" install, where core lives under a path the REST API does not.
	 *
	 * @since 1.5.1
	 * @return string
	 */
	public static function get_home_url(): string {
		return str_replace( 'http://', 'https://', rtrim( home_url(), '/' ) ) . '/';
	}

	/**
	 * Generate a unique site ID based on site URL.
	 *
	 * @since 0.0.1
	 * @return string
	 */
	public static function generate_site_id(): string {
		return substr( hash( 'sha256', self::get_site_url() ), 0, 32 );
	}

	/**
	 * Get the current plan type for further processing.
	 *
	 * @since 0.0.1
	 * @return string Plan type
	 */
	public static function get_plan(): string {
		$filtered = apply_filters( 'surecookie_plan_type', 'free' );
		return is_string( $filtered ) ? $filtered : 'free';
	}

	/**
	 * Page ceiling for one Site-wide Scan plan, from the SaaS quota snapshot's
	 * `plan_pages` block. The fallback only bounds how large a manifest we build
	 * before the SaaS has ever answered - it truncates to its own ceiling anyway.
	 *
	 * @since 1.10.0
	 * @return int
	 */
	public static function get_plan_pages_ceiling(): int {
		$cached  = SaasClient::get_instance()->get_cached_quota();
		$ceiling = is_array( $cached['plan_pages'] ?? null ) ? (int) ( $cached['plan_pages']['ceiling'] ?? 0 ) : 0;

		return $ceiling > 0 ? $ceiling : (int) apply_filters( 'surecookie_scan_plan_max_pages', 100 );
	}

	/**
	 * Scan scopes this site may actually run.
	 *
	 * Free is page-list only. The `site_wide` enum value stays registered either
	 * way so the radio is still clickable and can sell the upgrade: the allowlist,
	 * not the enum, is what decides whether a plan may start.
	 *
	 * @since 1.10.0
	 * @return array<int, string>
	 */
	public static function allowed_scan_scopes(): array {
		/**
		 * Filters the scan scopes available on this site.
		 *
		 * @since 1.10.0
		 * @param array<int, string> $scopes Allowed `scan_scope` values.
		 */
		$allowed = apply_filters( 'surecookie_scan_scopes', [ 'pages' ] );

		if ( ! is_array( $allowed ) || empty( $allowed ) || self::is_site_wide_coming_soon() ) {
			return [ 'pages' ];
		}

		return array_values( array_unique( array_map( 'strval', $allowed ) ) );
	}

	/**
	 * Whether Site-wide Scan is still marked "Soon": no site can choose, store or start one, Pro included.
	 *
	 * @since 1.10.0
	 * @return bool
	 */
	public static function is_site_wide_coming_soon(): bool {
		/**
		 * Filters whether Site-wide Scan can be used before its release, for testing.
		 *
		 * @since 1.10.0
		 * @param bool $enabled Default false.
		 */
		return ! apply_filters( 'surecookie_site_wide_scan_enabled', false );
	}

	/**
	 * Whether a Site-wide Scan may be started here.
	 *
	 * @since 1.10.0
	 * @return bool
	 */
	public static function is_site_wide_allowed(): bool {
		return in_array( 'site_wide', self::allowed_scan_scopes(), true );
	}

	/**
	 * Whether the active Pro predates Site-wide Scan: it never registers the scope
	 * filter, so it needs an update, not a purchase.
	 *
	 * @since 1.10.0
	 * @return bool
	 */
	public static function site_wide_needs_pro_update(): bool {
		return Helper::is_pro_active() && ! has_filter( 'surecookie_scan_scopes' );
	}

	/**
	 * Post types a Site-wide Scan walks: the saved selection, clamped to what the
	 * site actually serves. The clamp is the point - a stored slug whose post type
	 * was deregistered would otherwise query nothing and silently shrink the crawl.
	 *
	 * @since 1.10.0
	 * @return array<int, string>
	 */
	public static function scan_post_types(): array {
		$available = ( new PublishedContentService() )->get_post_types();
		$stored    = Settings::get( 'scan_post_types' );
		$selected  = is_array( $stored ) ? array_map( 'strval', $stored ) : [];
		$resolved  = array_values( array_intersect( $available, $selected ) );

		if ( ! empty( $resolved ) ) {
			return $resolved;
		}

		// Nothing usable stored: fall back to the default pair, then to whatever
		// the site has, so a scan never silently covers zero pages.
		$fallback = array_values( array_intersect( $available, [ 'post', 'page' ] ) );

		return ! empty( $fallback ) ? $fallback : $available;
	}

	/**
	 * Max pages per scan: SaaS quota cache (transient → option) → `surecookie_max_scan_pages` filter (default 5).
	 *
	 * @since 0.0.1-beta.2
	 * @return int
	 */
	public static function get_max_scan_pages(): int {
		$cached = SaasClient::get_instance()->get_cached_quota();
		if ( ! empty( $cached['pages_per_scan_limit'] ) ) {
			return (int) $cached['pages_per_scan_limit'];
		}

		return (int) apply_filters( 'surecookie_max_scan_pages', 5 );
	}
}
