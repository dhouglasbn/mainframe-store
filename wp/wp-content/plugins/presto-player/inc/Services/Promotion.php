<?php
/**
 * Time-boxed promotions shown inside the Presto Player dashboard.
 *
 * @package PrestoPlayer
 * @subpackage Services
 */

namespace PrestoPlayer\Services;

/**
 * Code-defined campaigns (sales, offers) gated by a date window, so a campaign
 * appears and disappears on its own without a plugin update. Admins only.
 *
 * Each campaign has placements, one per UI slot:
 * - `top_bar`: a slim moving text bar above the dashboard navbar.
 * - `upgrade_card`: an offer inside the dashboard's Upgrade to Pro card.
 *
 * A placement's `audience` is `all`, `free` (Presto Player Pro plugin not
 * active) or `pro`. Dismissal is permanent and per user: one click hides every
 * placement of that campaign for that admin. A new campaign (new id) shows
 * again.
 */
class Promotion {

	/**
	 * User meta holding the ids of dismissed campaigns.
	 *
	 * @var string
	 */
	public const DISMISSED = 'presto_player_dismissed_promotions';

	/**
	 * UI slots a placement can target.
	 *
	 * @var array<int, string>
	 */
	public const SLOTS = array( 'top_bar', 'upgrade_card' );

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
	}

	/**
	 * Every campaign, live or not. Past entries can be removed in any later
	 * release; an expired entry is never shown.
	 *
	 * Dates are `Y-m-d H:i:s` in the campaign's `timezone`, both inclusive.
	 * Top bar `items` are segments; each segment is a list of text parts whose
	 * `style` is plain (default), bold, accent or strike.
	 *
	 * @return array<int, array<string, mixed>>
	 */
	public static function campaigns() {
		return array(
			array(
				'id'         => 'presto-player-bfcm-2026',
				// Matches prestoplayer.com/pricing: "Valid: 16 Nov - 06 Dec 2026", Pacific Time.
				'timezone'   => 'America/Los_Angeles',
				'starts_at'  => '2026-11-16 00:00:00',
				'ends_at'    => '2026-12-06 23:59:59',
				'placements' => array(
					array(
						'slot'     => 'top_bar',
						'audience' => 'all',
						'badge'    => __( 'Live now', 'presto-player' ),
						'items'    => array(
							array(
								array(
									'text'  => __( 'Black Friday Super Sale', 'presto-player' ),
									'style' => 'bold',
								),
							),
							array(
								array(
									'text'  => __( 'Up to 40% OFF', 'presto-player' ),
									'style' => 'accent',
								),
								array( 'text' => __( 'Presto Player Pro', 'presto-player' ) ),
							),
							self::price( __( 'Starter', 'presto-player' ), '$69', '$99' ),
							self::price( __( 'Pro', 'presto-player' ), '$99', '$149', '$299', '$499' ),
							self::price( __( "Creator's Suite", 'presto-player' ), '$189', '$299', '$599', '$899' ),
							self::price( __( 'Agency Suite', 'presto-player' ), '$279', '$449', '$799', '$1,299' ),
						),
						'cta'      => array(
							'label' => __( 'Grab the Deal', 'presto-player' ),
							'url'   => self::link( 'top-bar' ),
						),
					),
					array(
						'slot'           => 'upgrade_card',
						'audience'       => 'free',
						'ribbon'         => __( 'Black Friday', 'presto-player' ),
						'discount_badge' => __( '33% OFF', 'presto-player' ),
						'price'          => '$599',
						'regular_price'  => '$899',
						'price_note'     => __( 'lifetime', 'presto-player' ),
						'savings'        => __( 'Save $300', 'presto-player' ),
						'plan'           => __( "Creator's Suite", 'presto-player' ),
						'plan_details'   => __( 'Presto Player Pro, Presto Capture Pro, SureMembers & SureDash · Up to 10 sites', 'presto-player' ),
						'cta'            => array(
							'label' => __( 'Upgrade Now', 'presto-player' ),
							'url'   => self::link( 'upgrade-card' ),
						),
						'countdown'      => __( 'Black Friday price ends in', 'presto-player' ),
					),
				),
			),
		);
	}

	/**
	 * The first campaign that is live and not dismissed, with only the
	 * placements meant for this site, for the dashboard's localized data. Null
	 * when there is nothing to show.
	 *
	 * @param int|null $now Unix time to check the window against. Defaults to now.
	 * @return array{id: string, endsAt: int, slots: array<string, array<string, mixed>>}|null
	 */
	public static function getForDashboard( $now = null ) {
		$user_id = get_current_user_id();

		if ( ! $user_id || ! current_user_can( 'manage_options' ) ) {
			return null;
		}

		$now       = null === $now ? time() : (int) $now;
		$dismissed = self::getDismissed( $user_id );

		foreach ( self::campaigns() as $campaign ) {
			$promotion = self::forCampaign( $campaign, $now, $dismissed );
			if ( null !== $promotion ) {
				return $promotion;
			}
		}

		return null;
	}

	/**
	 * The dashboard payload for one campaign, or null when it is dismissed,
	 * outside its window or has no placement for this site.
	 *
	 * @param array<string, mixed> $campaign  Campaign.
	 * @param int                  $now       Unix time.
	 * @param array<int, string>   $dismissed Dismissed campaign ids.
	 * @return array{id: string, endsAt: int, slots: array<string, array<string, mixed>>}|null
	 */
	private static function forCampaign( $campaign, $now, $dismissed ) {
		$id = self::text( $campaign, 'id', '' );
		if ( '' === $id || in_array( $id, $dismissed, true ) ) {
			return null;
		}

		$ends = self::liveUntil( $campaign, $now );
		if ( ! $ends ) {
			return null;
		}

		$slots = self::slots( self::listOf( $campaign, 'placements' ) );
		if ( array() === $slots ) {
			return null;
		}

		return array(
			'id'     => $id,
			'endsAt' => $ends,
			'slots'  => $slots,
		);
	}

	/**
	 * The campaign's end time when `$now` is inside its window, else 0.
	 *
	 * @param array<string, mixed> $campaign Campaign.
	 * @param int                  $now      Unix time.
	 * @return int
	 */
	private static function liveUntil( $campaign, $now ) {
		$timezone = self::text( $campaign, 'timezone', 'UTC' );
		$starts   = self::parseTime( self::text( $campaign, 'starts_at', '' ), $timezone );
		$ends     = self::parseTime( self::text( $campaign, 'ends_at', '' ), $timezone );

		return $starts > 0 && $starts <= $now && $now <= $ends ? $ends : 0;
	}

	/**
	 * Placements for this site keyed by slot; the first placement per slot wins.
	 *
	 * @param array<int|string, mixed> $placements Placements.
	 * @return array<string, array<string, mixed>>
	 */
	private static function slots( $placements ) {
		$audience = class_exists( '\PrestoPlayer\Pro\Plugin' ) ? 'pro' : 'free';
		$slots    = array();

		foreach ( $placements as $placement ) {
			$slot = self::slotFor( $placement, $audience );
			if ( '' === $slot || isset( $slots[ $slot ] ) ) {
				continue;
			}

			unset( $placement['slot'], $placement['audience'] );
			$slots[ $slot ] = $placement;
		}

		return $slots;
	}

	/**
	 * The placement's slot when it is valid and meant for this audience, else ''.
	 *
	 * @param mixed  $placement Placement.
	 * @param string $audience  `free` or `pro`.
	 * @return string
	 */
	private static function slotFor( $placement, $audience ) {
		if ( ! is_array( $placement ) ) {
			return '';
		}

		$slot   = self::text( $placement, 'slot', '' );
		$target = self::text( $placement, 'audience', 'all' );

		return in_array( $slot, self::SLOTS, true ) && in_array( $target, array( 'all', $audience ), true ) ? $slot : '';
	}

	/**
	 * A string value from an array, or the default.
	 *
	 * @param array<string, mixed> $data     Data.
	 * @param string               $key      Key.
	 * @param string               $fallback Default.
	 * @return string
	 */
	private static function text( $data, $key, $fallback ) {
		return isset( $data[ $key ] ) && is_string( $data[ $key ] ) ? $data[ $key ] : $fallback;
	}

	/**
	 * An array value from an array, or an empty array.
	 *
	 * @param array<string, mixed> $data Data.
	 * @param string               $key  Key.
	 * @return array<int|string, mixed>
	 */
	private static function listOf( $data, $key ) {
		return isset( $data[ $key ] ) && is_array( $data[ $key ] ) ? $data[ $key ] : array();
	}

	/**
	 * Register REST API routes.
	 *
	 * @return void
	 */
	public function register_rest_routes() {
		register_rest_route(
			'presto-player/v1',
			'/promotion/dismiss',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'dismiss' ),
				'permission_callback' => static function () {
					return current_user_can( 'manage_options' );
				},
				'args'                => array(
					'id' => array(
						'required' => true,
						'type'     => 'string',
					),
				),
			)
		);
	}

	/**
	 * Dismiss a campaign for the current user, for good. Only known campaign
	 * ids are stored, so the list cannot be filled from the browser.
	 *
	 * @param \WP_REST_Request $request Request.
	 * @return \WP_REST_Response
	 */
	public function dismiss( $request ) {
		$id    = $request->get_param( 'id' );
		$known = array_column( self::campaigns(), 'id' );

		if ( ! is_string( $id ) || ! in_array( $id, $known, true ) ) {
			return new \WP_REST_Response( array( 'dismissed' => false ), 400 );
		}

		$user_id   = get_current_user_id();
		$dismissed = self::getDismissed( $user_id );

		if ( ! in_array( $id, $dismissed, true ) ) {
			$dismissed[] = $id;
			update_user_meta( $user_id, self::DISMISSED, $dismissed );
		}

		return new \WP_REST_Response( array( 'dismissed' => true ), 200 );
	}

	/**
	 * Campaign ids the user has dismissed.
	 *
	 * @param int $user_id User ID.
	 * @return array<int, string>
	 */
	private static function getDismissed( $user_id ) {
		$ids = get_user_meta( $user_id, self::DISMISSED, true );

		return is_array( $ids ) ? array_values( array_filter( $ids, 'is_string' ) ) : array();
	}

	/**
	 * Parse a `Y-m-d H:i:s` date in a timezone into Unix time, or 0 when the
	 * value or timezone is invalid. Values PHP would roll over (2026-12-32)
	 * count as invalid.
	 *
	 * @param string $value    Date string.
	 * @param string $timezone PHP timezone identifier.
	 * @return int
	 */
	private static function parseTime( $value, $timezone ) {
		try {
			$zone = new \DateTimeZone( $timezone );
		} catch ( \Exception $e ) {
			return 0;
		}

		$date = \DateTimeImmutable::createFromFormat( '!Y-m-d H:i:s', $value, $zone );

		return false === $date || self::hadParseIssues() ? 0 : $date->getTimestamp();
	}

	/**
	 * Whether the last date parse raised warnings or errors (e.g. a roll-over).
	 *
	 * @return bool
	 */
	private static function hadParseIssues() {
		$errors = \DateTimeImmutable::getLastErrors();

		return is_array( $errors ) && $errors['warning_count'] + $errors['error_count'] > 0;
	}

	/**
	 * Pricing page link tagged for the dashboard campaign.
	 *
	 * @param string $medium UTM medium.
	 * @return string
	 */
	private static function link( $medium ) {
		return add_query_arg(
			array(
				'utm_source'   => 'presto-player-dashboard',
				'utm_medium'   => $medium,
				'utm_campaign' => 'bfcm-2026',
			),
			'https://prestoplayer.com/pricing/'
		);
	}

	/**
	 * Top bar segment for one plan: first-year price, plus lifetime when given.
	 *
	 * @param string $name     Plan name.
	 * @param string $year     First-year price.
	 * @param string $year_was Regular yearly price.
	 * @param string $life     Lifetime price.
	 * @param string $life_was Regular lifetime price.
	 * @return array<int, array<string, string>>
	 */
	private static function price( $name, $year, $year_was, $life = '', $life_was = '' ) {
		$parts = array(
			array(
				'text'  => $name,
				'style' => 'bold',
			),
			array(
				'text'  => $year,
				'style' => 'accent',
			),
			array(
				'text'  => $year_was,
				'style' => 'strike',
			),
			array( 'text' => __( 'first year', 'presto-player' ) ),
		);

		return '' === $life ? $parts : array_merge( $parts, self::lifetime( $life, $life_was ) );
	}

	/**
	 * The "or $X lifetime" parts of a plan segment.
	 *
	 * @param string $life     Lifetime price.
	 * @param string $life_was Regular lifetime price.
	 * @return array<int, array<string, string>>
	 */
	private static function lifetime( $life, $life_was ) {
		return array(
			array( 'text' => __( 'or', 'presto-player' ) ),
			array(
				'text'  => $life,
				'style' => 'accent',
			),
			array(
				'text'  => $life_was,
				'style' => 'strike',
			),
			array( 'text' => __( 'lifetime', 'presto-player' ) ),
		);
	}
}
