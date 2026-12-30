<?php
/**
 * Site-wide Scan plan state.
 *
 * @package SureCookie\Inc\Modules\SiteScanner
 * @since   1.10.0
 */

namespace SureCookie\Inc\Modules\SiteScanner;

use SureCookie\Inc\Functions\Update;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * ScanPlanState
 *
 * @since 1.10.0
 */
class ScanPlanState {

	/**
	 * Option holding the plan this site is currently draining.
	 *
	 * Deliberately not part of SaasClient::SCAN_OPTION_KEY: that record lives for one
	 * scan, and a plan runs for days across many of them.
	 *
	 * @since 1.10.0
	 */
	public const OPTION_KEY = 'surecookie_scan_plan';

	/**
	 * The active plan, or an empty array when none is.
	 *
	 * @since 1.10.0
	 * @return array<string, mixed>
	 */
	public static function get(): array {
		$state = get_option( self::OPTION_KEY, [] );

		return is_array( $state ) && ! empty( $state['plan_id'] ) ? $state : [];
	}

	/**
	 * Replace the stored plan.
	 *
	 * @param array<string, mixed> $state Plan state.
	 * @since 1.10.0
	 * @return void
	 */
	public static function save( array $state ): void {
		// Non-autoloaded: read only by the advance loop and the scan screen.
		Update::option( self::OPTION_KEY, $state );
	}

	/**
	 * Merge changes into the stored plan. A no-op when no plan is active, or when
	 * another plan than the one named holds the slot.
	 *
	 * @param array<string, mixed> $changes Keys to write.
	 * @param string               $plan_id The plan they describe, '' for whichever is live.
	 * @since 1.10.0
	 * @return void
	 */
	public static function merge( array $changes, string $plan_id = '' ): void {
		// From the table: another request may have written since this one cached the option,
		// and merging into that stale copy erased its batch.
		wp_cache_delete( self::OPTION_KEY, 'options' );
		$state = self::get();

		// A Cancel and a new plan can land during a slow call, and its result is not the new plan's.
		if ( $state === [] || ( $plan_id !== '' && (string) ( $state['plan_id'] ?? '' ) !== $plan_id ) ) {
			return;
		}

		self::save( array_merge( $state, $changes ) );
	}

	/**
	 * Whether this plan is still the live one, read from the table.
	 *
	 * @param string $plan_id Plan ID.
	 * @since 1.10.0
	 * @return bool
	 */
	public static function is_live( string $plan_id ): bool {
		wp_cache_delete( self::OPTION_KEY, 'options' );

		return $plan_id !== '' && (string) ( self::get()['plan_id'] ?? '' ) === $plan_id;
	}

	/**
	 * Pages the live plan's ingested batches covered. Each batch is stored as it lands, so a
	 * plan that is cancelled or fails keeps them.
	 *
	 * @since 1.10.0
	 * @return int
	 */
	public static function pages_stored(): int {
		$report = self::get()['report'] ?? null;

		return is_array( $report ) && is_array( $report['pages'] ?? null ) ? count( $report['pages'] ) : 0;
	}

	/**
	 * What every start route answers while a plan is live.
	 *
	 * @since 1.10.0
	 * @return array{code: string, message: string}
	 */
	public static function refusal(): array {
		return [
			'code'    => 'plan_in_progress',
			'message' => __( 'A Site-wide Scan is already running. Cancel it first to start a new one.', 'surecookie' ),
		];
	}

	/**
	 * Forget the plan.
	 *
	 * @since 1.10.0
	 * @return bool True when a plan was actually cleared.
	 */
	public static function clear(): bool {
		$was_active = self::get() !== [];

		delete_option( self::OPTION_KEY );

		return $was_active;
	}
}
