<?php
/**
 * Promotion class.
 *
 * A time-boxed sale message shown as a scrolling bar above the SureRank admin
 * header. The window is checked on every request, so the bar appears and goes
 * away on its own, without a plugin update.
 *
 * @package SureRank\Inc\Modules\Nudges
 * @since 1.11.2
 */

namespace SureRank\Inc\Modules\Nudges;

use SureRank\Inc\Traits\Get_Instance;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Promotion class.
 *
 * @since 1.11.2
 */
class Promotion {

	use Get_Instance;

	/**
	 * Id of the running promotion. Also the dismissal key, so a later sale
	 * with a new id shows again for users who dismissed this one.
	 *
	 * @since 1.11.2
	 */
	public const ID = 'surerank-bfcm-2026';

	/**
	 * Start of the sale, UTC.
	 *
	 * @since 1.11.2
	 */
	public const STARTS_AT = '2026-11-15 08:00:00';

	/**
	 * End of the sale, UTC: Dec 7, 00:00 PT, right after Dec 6, 11:59:59 PM PT.
	 *
	 * @since 1.11.2
	 */
	public const ENDS_AT = '2026-12-07 08:00:00';

	/**
	 * User meta holding the promotion ids a user has dismissed.
	 *
	 * @since 1.11.2
	 */
	public const DISMISSED_META = 'surerank_dismissed_promotions';

	/**
	 * The promotion for the current user, or null when it is not live, Pro is
	 * already active, the user cannot manage the site, or the user dismissed it.
	 *
	 * @since 1.11.2
	 * @param int|null $now Unix timestamp to check the window against. Defaults to now.
	 * @return array<string, mixed>|null
	 */
	public function get_for_current_user( $now = null ) {
		$user_id = get_current_user_id();

		if ( ! $user_id || ! current_user_can( 'manage_options' ) || Utils::get_instance()->is_pro_active() || ! $this->is_live( $now ) ) {
			return null;
		}

		if ( in_array( self::ID, $this->get_dismissed( $user_id ), true ) ) {
			return null;
		}

		return [
			'id'      => self::ID,
			// Keys the browser's copy of a dismissal, so admins sharing a browser keep their own.
			'user'    => $user_id,
			'ends_at' => (int) strtotime( self::ENDS_AT . ' UTC' ),
			'badge'   => __( 'Live now', 'surerank' ),
			'items'   => $this->get_items(),
			'cta'     => [
				'label' => __( 'Grab the Deal', 'surerank' ),
				'url'   => add_query_arg(
					[
						'utm_source'   => 'surerank-dashboard',
						'utm_medium'   => 'top-bar',
						'utm_campaign' => 'bfcm-2026',
					],
					'https://surerank.com/pricing/'
				),
			],
		];
	}

	/**
	 * Whether the sale window is open.
	 *
	 * @since 1.11.2
	 * @param int|null $now Unix timestamp. Defaults to now.
	 * @return bool
	 */
	public function is_live( $now = null ) {
		$now = null === $now ? time() : (int) $now;

		return $now >= strtotime( self::STARTS_AT . ' UTC' ) && $now < strtotime( self::ENDS_AT . ' UTC' );
	}

	/**
	 * Record that a user dismissed the promotion.
	 *
	 * @since 1.11.2
	 * @param int $user_id User ID.
	 * @return bool
	 */
	public function dismiss( $user_id ) {
		$dismissed = $this->get_dismissed( $user_id );

		if ( in_array( self::ID, $dismissed, true ) ) {
			return true;
		}

		$dismissed[] = self::ID;

		return (bool) update_user_meta( $user_id, self::DISMISSED_META, $dismissed );
	}

	/**
	 * Promotion ids the user has dismissed.
	 *
	 * @since 1.11.2
	 * @param int $user_id User ID.
	 * @return array<int, string>
	 */
	private function get_dismissed( $user_id ) {
		$dismissed = get_user_meta( $user_id, self::DISMISSED_META, true );

		return is_array( $dismissed ) ? array_values( array_filter( $dismissed, 'is_string' ) ) : [];
	}

	/**
	 * Scrolling segments, each a list of text parts with a style: plain,
	 * bold, accent or strike. Prices match surerank.com/pricing.
	 *
	 * @since 1.11.2
	 * @return array<int, array<int, array{text: string, style: string}>>
	 */
	private function get_items() {
		return [
			[
				[
					'text'  => __( 'Black Friday Sale', 'surerank' ),
					'style' => 'bold',
				],
			],
			[
				[
					'text'  => __( 'Up to 47% OFF', 'surerank' ),
					'style' => 'accent',
				],
				[
					'text'  => __( 'SureRank Pro', 'surerank' ),
					'style' => 'plain',
				],
			],
			[
				[
					'text'  => __( 'Pro', 'surerank' ),
					'style' => 'bold',
				],
				[
					'text'  => '$79',
					'style' => 'accent',
				],
				[
					'text'  => '$149',
					'style' => 'strike',
				],
				[
					'text'  => __( 'first year', 'surerank' ),
					'style' => 'plain',
				],
			],
			[
				[
					'text'  => __( 'Business', 'surerank' ),
					'style' => 'bold',
				],
				[
					'text'  => '$149',
					'style' => 'accent',
				],
				[
					'text'  => '$249',
					'style' => 'strike',
				],
				[
					'text'  => __( 'first year', 'surerank' ),
					'style' => 'plain',
				],
			],
			[
				[
					'text'  => __( 'Lifetime', 'surerank' ),
					'style' => 'bold',
				],
				[
					'text'  => __( 'Pro', 'surerank' ),
					'style' => 'plain',
				],
				[
					'text'  => '$339',
					'style' => 'accent',
				],
				[
					'text'  => __( 'Business', 'surerank' ),
					'style' => 'plain',
				],
				[
					'text'  => '$719',
					'style' => 'accent',
				],
			],
			[
				[
					'text'  => __( 'Business Lifetime includes', 'surerank' ),
					'style' => 'plain',
				],
				[
					'text'  => __( '1 year of Sigmize Starter free', 'surerank' ),
					'style' => 'bold',
				],
			],
		];
	}
}
