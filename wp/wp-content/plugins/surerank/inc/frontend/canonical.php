<?php
/**
 * Canonical Meta Data
 *
 * This file will handle functionality to print meta_data in frontend for different requests.
 *
 * @package surerank
 * @since 0.0.1
 */

namespace SureRank\Inc\Frontend;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use SureRank\Inc\Traits\Get_Instance;
use WP_Term;

/**
 * Canonical URL
 * This class will handle functionality to print meta_data in frontend for different requests.
 *
 * @since 1.0.0
 */
class Canonical {

	use Get_Instance;

	/**
	 * Constructor
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		remove_action( 'wp_head', 'rel_canonical' );
		remove_action( 'wp_head', 'index_rel_link' );
		add_action( 'surerank_print_meta', [ $this, 'print_canonical_url' ], 1, 1 );
	}

	/**
	 * Add meta data
	 *
	 * @param array<string, mixed> $meta_data Meta Data.
	 * @since 1.0.0
	 * @return void
	 */
	public function print_canonical_url( $meta_data ) {
		// A 404 response has no canonical URL. Printing the tag with an empty
		// href resolves against the current URL, making the error page
		// canonical for itself, so the tag is skipped entirely.
		if ( is_404() ) {
			return;
		}

		$url = '';
		if ( is_singular() ) {
			$url = $meta_data['canonical_url'] ?? get_the_permalink();
		}

		if ( is_archive() ) {
			$taxonomy = get_queried_object();
			if ( $taxonomy instanceof \WP_Term ) {
				$url = get_term_link( $taxonomy );
			}
		}

		if ( is_home() || is_front_page() ) {
			$url = $meta_data['canonical_url'] ?? get_home_url();
		}

		global $wp;

		if ( is_search() ) {
			$url = get_search_link();
		} elseif ( is_paged() && is_singular() ) {
			$url = $meta_data['canonical_url'] ?? get_permalink();
		} elseif ( is_paged() ) {
			$url = $this->get_paged_archive_canonical( $meta_data );
		} elseif ( is_tax() || is_category() || is_tag() ) {
			$queried_object = get_queried_object();
			$url            = isset( $meta_data['canonical_url'] ) && ! empty( $meta_data['canonical_url'] )
				? $meta_data['canonical_url']
				: ( $queried_object instanceof WP_Term ? get_term_link( $queried_object ) : '' );
		} elseif ( ! is_home() && ! is_front_page() ) {
			$url = $meta_data['canonical_url'] ?? user_trailingslashit( home_url( add_query_arg( [], $wp->request ) ) );
		}

		if ( empty( $url ) ) {
			$url = user_trailingslashit( home_url( add_query_arg( [], $wp->request ) ) );
		}

		/**
		 * Filters the canonical URL before output.
		 *
		 * Allows domain-mapping integrations (WPML domain-per-language, WP Landing Kit)
		 * to supply the correctly mapped canonical URL.
		 *
		 * @since 1.7.2
		 * @param string               $url       Resolved canonical URL.
		 * @param array<string, mixed> $meta_data Post meta data for this request.
		 */
		$url = (string) apply_filters( 'surerank_canonical_url', $url, $meta_data );

		$this->print_canonical( $url );
	}

	/**
	 * Print the canonical url.
	 *
	 * @param string $url Canonical URL.
	 * @return void
	 * @since 1.0.0
	 */
	public function print_canonical( $url ) {
		echo '<link rel="canonical" href="' . esc_url( $url ) . '">' . PHP_EOL;
	}

	/**
	 * Canonical URL for page 2 and later of an archive.
	 *
	 * The meta data usually arrives with canonical_url set to the archive's page
	 * 1 URL, either as the default or because saving the settings stored it.
	 * Used as is, every page would point to page 1, so that value is replaced
	 * by the current page's own URL. Any other value is a canonical the user
	 * chose, so it is kept.
	 *
	 * @param array<string, mixed> $meta_data Meta Data.
	 * @since 1.11.4
	 * @return string
	 */
	private function get_paged_archive_canonical( $meta_data ) {
		$saved = $meta_data['canonical_url'] ?? '';

		if ( is_string( $saved ) && '' !== $saved && $this->comparable_url( $saved ) !== $this->comparable_url( $this->archive_page_url( 1 ) ) ) {
			return $saved;
		}

		return $this->archive_page_url( (int) get_query_var( 'paged' ) );
	}

	/**
	 * URL of a page of the current archive, without query args WordPress does not use.
	 *
	 * The result of get_pagenum_link() carries the whole request query string,
	 * so tracking args (utm and similar) would leak into the canonical. Only the
	 * query vars WordPress itself reads are kept, which keeps the archive's own
	 * args (cat, author, paged and similar) with plain permalinks.
	 *
	 * @param int $page Page number.
	 * @since 1.11.4
	 * @return string
	 */
	private function archive_page_url( $page ) {
		global $wp;

		$url   = get_pagenum_link( $page, false );
		$query = (string) wp_parse_url( $url, PHP_URL_QUERY );
		$base  = (string) strtok( $url, '?' );

		if ( '' === $query ) {
			return $base;
		}

		parse_str( $query, $args );
		$public_vars = $wp instanceof \WP && is_array( $wp->public_query_vars ) ? $wp->public_query_vars : [];
		$args        = array_intersect_key( $args, array_flip( $public_vars ) );

		return empty( $args ) ? $base : $base . '?' . build_query( urlencode_deep( $args ) );
	}

	/**
	 * A URL reduced for comparison: no scheme and no trailing slash.
	 *
	 * The stored page 1 URL and the one built for this request can differ in
	 * scheme when the site address and the request do not match. The query
	 * string is kept, since it can be part of a custom canonical.
	 *
	 * @param string $url URL.
	 * @since 1.11.4
	 * @return string
	 */
	private function comparable_url( $url ) {
		return untrailingslashit( (string) preg_replace( '#^https?:#i', '', $url ) );
	}
}
