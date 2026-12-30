<?php
/**
 * Published Content Service
 *
 * The one definition of "published content this site serves to visitors":
 * public and viewable post types, minus attachments, mirroring core's sitemap
 * scope. Analytics bands the count and Site-wide Scan crawls the same set, and
 * the ClickHouse content-volume telemetry the feature was sized from comes from
 * this count, so the two must not drift apart.
 *
 * Password-protected posts stay counted here on purpose: this is telemetry about
 * the whole site. Excluding them belongs to the scan manifest builder.
 *
 * @package SureCookie\Inc\Services
 * @since   1.10.0
 */

namespace SureCookie\Inc\Services;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class PublishedContentService
 *
 * @since 1.10.0
 */
class PublishedContentService {

	/**
	 * Cached per-type counts. `wp_count_posts()` is one COUNT query per type per
	 * request without a persistent object cache, and every SureCookie admin screen
	 * localizes this, so it is cached rather than recomputed per load.
	 *
	 * @since 1.10.0
	 */
	public const COUNTS_TRANSIENT = 'surecookie_published_counts';

	/**
	 * How long those counts stand. Long enough to stay off the hot path, short
	 * enough that the scope notice is not quoting yesterday's site.
	 *
	 * @since 1.10.0
	 */
	public const COUNTS_TTL = 6 * HOUR_IN_SECONDS;

	/**
	 * Post types a visitor (or a crawler) can reach on the frontend.
	 *
	 * @return array<int, string> Post type slugs.
	 * @since 1.10.0
	 */
	public function get_post_types(): array {
		$post_types = get_post_types( [ 'public' => true ], 'names' );
		unset( $post_types['attachment'] );

		return array_values( array_filter( $post_types, 'is_post_type_viewable' ) );
	}

	/**
	 * Published entries per post type, with the label the admin screen shows.
	 *
	 * The scope notice adds these up as the user ticks post types, so this map and
	 * ScanManifest's crawl set have to come from the same `get_post_types()` list.
	 *
	 * @return array<string, array{label: string, count: int}> Keyed by post type slug.
	 * @since 1.10.0
	 */
	public function get_published_counts(): array {
		$cached = get_transient( self::COUNTS_TRANSIENT );

		if ( is_array( $cached ) ) {
			return $cached;
		}

		$counts = [];

		foreach ( $this->get_post_types() as $post_type ) {
			$object = get_post_type_object( $post_type );
			$totals = (array) wp_count_posts( $post_type );

			$counts[ $post_type ] = [
				'label' => isset( $object->labels->name ) ? (string) $object->labels->name : $post_type,
				'count' => (int) ( $totals['publish'] ?? 0 ),
			];
		}

		set_transient( self::COUNTS_TRANSIENT, $counts, self::COUNTS_TTL );

		return $counts;
	}

	/**
	 * Published entries across those post types.
	 *
	 * @return int Published public entries across posts, pages and public CPTs.
	 * @since 1.10.0
	 */
	public function get_published_count(): int {
		return (int) array_sum( array_column( $this->get_published_counts(), 'count' ) );
	}

	/**
	 * Drop the cached counts. Hooked to post transitions, so publishing or
	 * trashing anything re-reads on the next admin load.
	 *
	 * @since 1.10.0
	 * @return void
	 */
	public static function flush_counts_cache(): void {
		delete_transient( self::COUNTS_TRANSIENT );
	}
}
