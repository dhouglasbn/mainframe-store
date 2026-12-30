<?php
/**
 * Scan coverage.
 *
 * @package SureCookie\Inc\Functions
 * @since   1.10.0
 */

namespace SureCookie\Inc\Functions;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Scan_Coverage
 *
 * @since 1.10.0
 */
class Scan_Coverage {

	/**
	 * Plan endings that are not a finished scan, whatever they stored on the way.
	 *
	 * @since 1.10.0
	 */
	public const UNFINISHED = [ 'failed', 'cancelled' ];

	/**
	 * How much of the site the published cookie list is based on, as one sentence.
	 *
	 * Shared by both policy surfaces: the cookie list is the same legal claim on
	 * each, so it may not be qualified differently depending on which page a
	 * visitor opens.
	 *
	 * @since 1.10.0
	 * @return string Empty when the stored scan has no coverage figures.
	 */
	public static function sentence(): string {
		$details = Get::option( SURECOOKIE_SCANNED_DETAILS_OPTION, [], 'array' );
		$details = is_array( $details ) ? $details : [];
		$scanned = (int) ( $details['pages_scanned'] ?? 0 );

		// A scan recorded before coverage was tracked, or one that came back with
		// nothing, knows nothing to state - and "0 of 0 pages" states it wrongly.
		// A plan that failed or was cancelled vouches for no basis either.
		if ( $scanned < 1 || in_array( (string) ( $details['coverage_outcome'] ?? '' ), self::UNFINISHED, true ) ) {
			return '';
		}

		$total = (int) ( $details['pages_total'] ?? 0 );

		// No denominator, no claim. A page-list scan knows how many pages it saw
		// and nothing about how many it did not, so "a scan of 5 pages" publishes
		// the incriminating half of the truth on a site of any size and withholds
		// the mitigating half. Only a scan that enumerated the site can qualify it.
		if ( $total < 1 ) {
			return '';
		}

		$reason = self::stopped_early_sentence( (string) ( $details['coverage_outcome'] ?? '' ) );

		if ( $total > $scanned ) {
			$sentence = sprintf(
				/* translators: 1: number of pages scanned, 2: number of pages on the site. */
				_n(
					'This list is based on an automated scan of %1$s of the %2$s page on this site.',
					'This list is based on an automated scan of %1$s of the %2$s pages on this site.',
					$total,
					'surecookie'
				),
				number_format_i18n( $scanned ),
				number_format_i18n( $total )
			);
		} else {
			// A scan that stopped early left pages unseen even where we could not
			// establish how many, so it states the count and lets the reason supply
			// what the count alone would hide. Only an unqualified scan is complete.
			$sentence = $reason === ''
				? self::whole_site_sentence( $scanned )
				: self::partial_count_sentence( $scanned );
		}

		return $reason === '' ? $sentence : $sentence . ' ' . $reason;
	}

	/**
	 * The bare-count sentence, for a scan that stopped early against a site total
	 * we could not establish. Never stands alone: the stop reason follows it.
	 *
	 * @param int $scanned Pages scanned.
	 * @since 1.10.0
	 * @return string
	 */
	private static function partial_count_sentence( int $scanned ): string {
		return sprintf(
			/* translators: %s: number of pages. */
			_n(
				'This list is based on an automated scan of %s page.',
				'This list is based on an automated scan of %s pages.',
				$scanned,
				'surecookie'
			),
			number_format_i18n( $scanned )
		);
	}

	/**
	 * The sentence for a scan that covered everything it set out to.
	 *
	 * Reached only when the site total is known and fully scanned, so it states
	 * completeness rather than a bare count - the count alone reads as a sample.
	 *
	 * @param int $scanned Pages scanned.
	 * @since 1.10.0
	 * @return string
	 */
	private static function whole_site_sentence( int $scanned ): string {
		return sprintf(
			/* translators: %s: number of pages. */
			_n(
				'This list is based on an automated scan of the %s published page on this site.',
				'This list is based on an automated scan of all %s published pages on this site.',
				$scanned,
				'surecookie'
			),
			number_format_i18n( $scanned )
		);
	}

	/**
	 * Why a Site-wide Scan stopped short of the whole site, when it did.
	 *
	 * @param string $outcome Plan status as the SaaS last reported it.
	 * @since 1.10.0
	 * @return string Empty for a plan that is simply still running.
	 */
	private static function stopped_early_sentence( string $outcome ): string {
		if ( $outcome === 'capped' ) {
			return __( 'Scanning stopped at the page limit for this site.', 'surecookie' );
		}

		if ( $outcome === 'converged' ) {
			return __( 'Scanning stopped early once further pages were finding no new cookies.', 'surecookie' );
		}

		return '';
	}
}
