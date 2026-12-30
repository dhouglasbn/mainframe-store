<?php
/**
 * Site-wide Scan manifest.
 *
 * Builds the ordered, deduped, truncated URL list a scan plan is created from.
 *
 * @package SureCookie\Inc\Modules\SiteScanner
 * @since   1.10.0
 */

namespace SureCookie\Inc\Modules\SiteScanner;

use SureCookie\Inc\Functions\Settings;
use SureCookie\Inc\Modules\ScriptBlocking\Entry_Match;
use SureCookie\Inc\Services\PublishedContentService;
use WP_Post;
use WP_Query;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * ScanManifest
 *
 * @since 1.10.0
 */
class ScanManifest {

	/**
	 * Posts primed per query before their permalinks are read.
	 *
	 * @since 1.10.0
	 */
	private const PERMALINK_BATCH = 100;

	/**
	 * The URLs a Site-wide Scan should cover, in the order the SaaS
	 * convergence stop expects: home, the manual selection, a newest and an
	 * oldest sample per post type, then everything else.
	 *
	 * @param int $ceiling Maximum URLs to return.
	 * @since 1.10.0
	 * @return array<int, string>
	 */
	public function build( int $ceiling ): array {
		return $this->build_plan( $ceiling )['urls'];
	}

	/**
	 * The manifest plus the length of its sample prefix - the leading URLs the
	 * SaaS must see scanned before a plan may converge. Counted on the list as
	 * returned, so dedupe and truncation are already applied.
	 *
	 * @param int $ceiling Maximum URLs to return.
	 * @since 1.10.0
	 * @return array{urls: array<int, string>, sample_prefix: int, truncated: bool, extra_urls: int}
	 */
	public function build_plan( int $ceiling ): array {
		$selected = $this->selected_urls();
		$samples  = $this->sample_urls();
		$head     = $this->on_site( array_merge( [ home_url( '/' ) ], array_keys( $selected ), $samples ) );
		$rest     = $this->remaining_urls( $ceiling );
		$all      = $this->on_site( array_merge( $head, $rest ) );
		$urls     = array_slice( $all, 0, max( 0, $ceiling ) );

		/**
		 * Filter the page URLs to scan.
		 *
		 * @since 0.0.1
		 * @param array<int, string> $urls Array of page URLs.
		 */
		$filtered = apply_filters( 'surecookie_scanner_page_urls_to_scan', $urls );
		$filtered = is_array( $filtered ) ? $this->on_site( $filtered ) : $urls;

		// A rewritten list no longer holds the prefix at its head, and a home page
		// with nothing behind it front-loaded nothing. Both report 0: too small
		// only weakens the guard, too large can stall a plan short of converging.
		$prefix = $filtered === $urls && count( $head ) > 1 ? min( count( $head ), count( $filtered ) ) : 0;

		// The published count holds only these entries. Any other URL scanned (a posts-index home, a filter's
		// addition, a selection of an uncounted type) is added to it, or it stands in for an unscanned entry.
		$counted = array_merge( array_keys( array_intersect( $selected, ( new PublishedContentService() )->get_post_types() ) ), $samples, $rest );

		return [
			'urls'          => $filtered,
			'sample_prefix' => $prefix,
			// The SaaS only ever sees the cut list, so only this side can know it was cut.
			'truncated'     => count( $all ) > $ceiling,
			'extra_urls'    => count( array_diff( $filtered, $counted ) ),
		];
	}

	/**
	 * The URLs the SaaS will take, deduped: one off-site permalink gets the whole manifest
	 * refused. Mirrors its SameOriginGuard, so the home host or a subdomain, never a parent.
	 *
	 * @param array<int|string, mixed> $urls URLs.
	 * @since 1.10.0
	 * @return array<int, string>
	 */
	private function on_site( array $urls ): array {
		$site = self::host( Utils::get_home_url() );

		return array_values(
			array_unique(
				array_filter(
					$urls,
					static function ( $url ) use ( $site ): bool {
						$host = is_string( $url ) ? self::host( $url ) : '';

						return $host !== '' && $site !== '' && ( $host === $site || str_ends_with( $host, '.' . $site ) );
					}
				)
			)
		);
	}

	/**
	 * A URL's host as the SaaS compares it: lower case, no root dot, no leading "www.".
	 *
	 * @param string $url URL.
	 * @since 1.10.0
	 * @return string
	 */
	private static function host( string $url ): string {
		return Entry_Match::without_www( rtrim( strtolower( trim( (string) wp_parse_url( trim( $url ), PHP_URL_HOST ) ) ), '.' ) );
	}

	/**
	 * Permalinks of the Settings `scan_pages` selection, in the saved order, each mapped to its post type.
	 *
	 * @since 1.10.0
	 * @return array<string, string>
	 */
	private function selected_urls(): array {
		$rows = Settings::get( 'scan_pages' );
		$urls = [];

		foreach ( is_array( $rows ) ? $rows : [] as $row ) {
			$post = get_post( is_array( $row ) ? absint( $row['value'] ?? 0 ) : absint( $row ) );

			// A draft or a password-protected page serves the scanner a login
			// form, not the page, so its zero-yield result would feed the
			// convergence counter.
			if ( ! $post || $post->post_status !== 'publish' || ! empty( $post->post_password ) ) {
				continue;
			}

			$permalink = get_permalink( $post->ID );

			if ( is_string( $permalink ) && $permalink !== '' ) {
				$urls[ $permalink ] = $post->post_type;
			}
		}

		return $urls;
	}

	/**
	 * The `scan_pages` selection a plan scans, counted by post type: the Site-wide Scan
	 * notice adds those of a type nobody ticked. The home page leads the plan already.
	 *
	 * @since 1.10.0
	 * @return array<string, int>
	 */
	public function selected_type_counts(): array {
		$selected = $this->selected_urls();
		$scanned  = array_diff( $this->on_site( array_keys( $selected ) ), [ home_url( '/' ) ] );

		return array_count_values( array_intersect_key( $selected, array_flip( $scanned ) ) );
	}

	/**
	 * Newest and oldest entry of each in-scope post type, so every template a
	 * site actually renders is represented before the bulk sample.
	 *
	 * @since 1.10.0
	 * @return array<int, string>
	 */
	private function sample_urls(): array {
		$ids = [];

		foreach ( $this->scan_post_types() as $post_type ) {
			foreach ( [ 'DESC', 'ASC' ] as $order ) {
				$ids = array_merge( $ids, $this->query_ids( [ $post_type ], 1, $order ) );
			}
		}

		return $this->ids_to_urls( $ids );
	}

	/**
	 * Everything else, in a deterministic shuffle keyed on the URL itself.
	 *
	 * The shuffle is load-bearing: the SaaS stops on a trailing streak of pages
	 * that add nothing new, which is only a valid estimate over an exchangeable
	 * sample, and newest-first is the least exchangeable order there is because
	 * it groups a site's most recent content - exactly where a newly added embed
	 * lives. Hashing the URL keeps a re-run of the same site in the same order.
	 *
	 * It reorders the window, it does not widen it: a site above the ceiling stays
	 * recency-sampled by design, because sampling it truly means ORDER BY RAND() over
	 * every published row.
	 *
	 * @param int $ceiling Maximum URLs the manifest can hold.
	 * @since 1.10.0
	 * @return array<int, string>
	 */
	private function remaining_urls( int $ceiling ): array {
		$urls = $this->ids_to_urls( $this->query_ids( $this->scan_post_types(), max( 1, $ceiling ), 'DESC' ) );

		usort(
			$urls,
			static fn( string $a, string $b ): int => strcmp( hash( 'crc32b', $a ), hash( 'crc32b', $b ) )
		);

		return $urls;
	}

	/**
	 * Published post IDs for the given types.
	 *
	 * @param array<int, string> $post_types Post type slugs.
	 * @param int                $limit      Maximum IDs.
	 * @param string             $order      ASC or DESC by date.
	 * @since 1.10.0
	 * @return array<int, int>
	 */
	private function query_ids( array $post_types, int $limit, string $order ): array {
		$query = new WP_Query(
			[
				'post_type'              => $post_types,
				'post_status'            => 'publish',
				'has_password'           => false,
				'posts_per_page'         => $limit,
				'fields'                 => 'ids',
				'orderby'                => 'date',
				'order'                  => $order,
				'no_found_rows'          => true,
				'ignore_sticky_posts'    => true,
				'update_post_term_cache' => false,
				'update_post_meta_cache' => false,
			]
		);

		$ids = array_map(
			static function ( $post ): int {
				return $post instanceof WP_Post ? (int) $post->ID : (int) $post;
			},
			is_array( $query->posts ) ? $query->posts : []
		);

		return array_slice( $ids, 0, $limit );
	}

	/**
	 * Permalinks for post IDs. Live post objects stay bounded to one batch: each
	 * chunk is primed in a single query (post by post is a fatal on a page-builder
	 * site) and released again once its permalinks are read, so a 2,500-entry
	 * manifest never holds more than PERMALINK_BATCH rows of `post_content`.
	 *
	 * @param array<int, int> $ids Post IDs.
	 * @since 1.10.0
	 * @return array<int, string>
	 */
	private function ids_to_urls( array $ids ): array {
		$urls = [];

		foreach ( array_chunk( $ids, self::PERMALINK_BATCH ) as $chunk ) {
			_prime_post_caches( $chunk, false, false );

			foreach ( $chunk as $id ) {
				$permalink = get_permalink( $id );

				if ( is_string( $permalink ) && $permalink !== '' ) {
					$urls[] = $permalink;
				}
			}

			// Drop only the `posts` entries this batch primed, and only after the whole
			// batch is resolved so page ancestors stay warm: a later miss costs a
			// refetch, where clean_post_cache() would fire invalidation hooks site-wide.
			foreach ( $chunk as $id ) {
				wp_cache_delete( $id, 'posts' );
			}
		}

		return $urls;
	}

	/**
	 * Post types a scan covers.
	 *
	 * @since 1.10.0
	 * @return array<int, string>
	 */
	private function scan_post_types(): array {
		return Utils::scan_post_types();
	}
}
