<?php
/**
 * Site Scanner API class
 *
 * Handles site scanning related REST API endpoints.
 *
 * @package SureCookie\Inc\Modules\SiteScanner
 * @since 0.0.1
 */

namespace SureCookie\Inc\Modules\SiteScanner;

use SureCookie\Inc\API\Base;
use SureCookie\Inc\Functions\Helper;
use SureCookie\Inc\Functions\SendJson;
use SureCookie\Inc\Functions\Settings;
use SureCookie\Inc\Modules\AssistedScan\Session as AssistedSession;
use SureCookie\Inc\Traits\GetInstance;
use SureCookie\Inc\Utils\Logger;
use WP_REST_Server;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class Api
 *
 * @package SureCookie\Inc\Modules\SiteScanner
 * @since 0.0.1
 */
class Api extends Base {
	use GetInstance;

	/**
	 * Route for initiating site-scanning (starts SaaS scan).
	 */
	protected const INITIATE_SCAN = '/site-scanner/initiate';

	/**
	 * Route for starting a Site-wide Scan plan.
	 *
	 * @since 1.10.0
	 */
	protected const START_PLAN = '/site-scanner/plan';

	/**
	 * Route for getting scan status.
	 */
	protected const SCAN_STATUS = '/site-scanner/status';

	/**
	 * Route for getting scan logs.
	 */
	protected const GET_LOGS = '/site-scanner/get-logs';

	/**
	 * Route for cancelling a scan.
	 */
	protected const CANCEL_SCAN = '/site-scanner/cancel';

	/**
	 * Route for fetching the daily scan quota.
	 *
	 * @since 0.0.1-beta.2
	 */
	protected const QUOTA = '/site-scanner/quota';

	/**
	 * Re-run domain verification after the user publishes the DNS record.
	 *
	 * @since 1.5.0
	 */
	protected const VERIFY_RETRY = '/site-scanner/verify-retry';

	/**
	 * Register API routes.
	 *
	 * @since 0.0.1
	 * @return void
	 */
	public function register_routes(): void {
		// Start scan endpoint (triggers SaaS API).
		register_rest_route(
			$this->get_api_namespace(),
			self::INITIATE_SCAN,
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'start_scan' ],
				'permission_callback' => [ $this, 'validate_permission' ],
				'args'                => [
					'pages' => [
						'type'              => 'array',
						// Not rest_validate_request_arg(): its rest_is_array() runs a scalar
						// through wp_parse_list() first, so "foo" would pass as [ "foo" ]. No
						// `default` either, or an omitted `pages` would wipe the stored selection.
						'validate_callback' => static function ( $value ) {
							return is_array( $value );
						},
					],
				],
			]
		);

		// Site-wide Scan: one plan the SaaS hands back a slice at a time. Takes no
		// page selection - the manifest is derived from published content.
		register_rest_route(
			$this->get_api_namespace(),
			self::START_PLAN,
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'start_plan' ],
				'permission_callback' => [ $this, 'validate_permission' ],
			]
		);

		// Retry verification only, without re-registering: step 1 would mint a new
		// token and invalidate the DNS record the user has just published.
		register_rest_route(
			$this->get_api_namespace(),
			self::VERIFY_RETRY,
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'retry_verification' ],
				'permission_callback' => [ $this, 'validate_permission' ],
			]
		);

		// Scan progress logs getting endpoint.
		register_rest_route(
			$this->get_api_namespace(),
			self::GET_LOGS,
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_scan_progress_logs' ],
				'permission_callback' => [ $this, 'validate_permission' ],
			]
		);

		// Scan status endpoint.
		register_rest_route(
			$this->get_api_namespace(),
			self::SCAN_STATUS,
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_scan_status' ],
				'permission_callback' => [ $this, 'validate_permission' ],
			]
		);

		// Cancel scan endpoint.
		register_rest_route(
			$this->get_api_namespace(),
			self::CANCEL_SCAN,
			[
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => [ $this, 'cancel_scan' ],
				'permission_callback' => [ $this, 'validate_permission' ],
			]
		);

		// Quota endpoint - returns the cached daily scan quota; ?refresh=1 forces a SaaS round-trip.
		register_rest_route(
			$this->get_api_namespace(),
			self::QUOTA,
			[
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => [ $this, 'get_quota' ],
				'permission_callback' => [ $this, 'validate_permission' ],
				'args'                => [
					'refresh' => [
						'type'              => 'boolean',
						'default'           => false,
						'sanitize_callback' => 'rest_sanitize_boolean',
					],
				],
			]
		);
	}

	/**
	 * Get current scan status.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST API request object.
	 * @since 0.0.1
	 * @return void
	 */
	public function get_scan_status( $request ): void {
		$cron   = Cron::get_instance();
		$status = $cron->get_scan_status();

		SendJson::success( [ 'data' => $status ] );
	}

	/**
	 * Get scan progress logs.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST API request object.
	 * @since 0.0.1
	 * @return void
	 */
	public function get_scan_progress_logs( $request ): void {
		$logs = Logger::get_instance()->get_log();
		SendJson::success( [ 'data' => $logs ] );
	}

	/**
	 * Get the daily scan quota - cache-first, with `?refresh=1` busting the cache.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST API request object.
	 * @since 0.0.1-beta.2
	 * @return void
	 */
	public function get_quota( $request ): void {
		$saas_client = SaasClient::get_instance();
		$refresh     = (bool) $request->get_param( 'refresh' );

		if ( ! $refresh ) {
			$cached = $saas_client->get_current_cached_quota();
			if ( ! empty( $cached ) ) {
				SendJson::success( [ 'data' => $this->quota_payload( $cached, '' ) + [ 'fresh' => false ] ] );
				return;
			}
		}

		// Refresh requested, cold start or a lapsed snapshot: hit SaaS and surface error_code/message
		// so the frontend can distinguish auth failure from a transient outage.
		$result = $saas_client->get_quota();
		SendJson::success(
			[
				'data' => $this->quota_payload( $result['quota'] ?? [], $result['plan'] ?? '' ) + [
					'fresh'      => ! empty( $result['success'] ),
					'error_code' => $result['error_code'] ?? null,
					'message'    => empty( $result['success'] ) ? ( $result['message'] ?? null ) : null,
				],
			]
		);
	}

	/**
	 * The quota as of the server's day, with the plan as a sibling: a failed read hands back
	 * the cached snapshot, so it carries the cached plan and loses the `_plan` sentinel too.
	 *
	 * @param array<string, mixed> $quota Quota snapshot.
	 * @param string               $plan  Plan the SaaS just reported, or ''.
	 * @since 1.10.0
	 * @return array{quota: array<string, mixed>, plan: string}
	 */
	private function quota_payload( array $quota, string $plan ): array {
		$saas_client = SaasClient::get_instance();
		$plan        = $plan !== '' ? $plan : $saas_client->get_cached_plan();
		$quota       = $saas_client->roll_over( $quota );
		unset( $quota['_plan'] );

		return [
			'quota' => $quota,
			'plan'  => $plan !== '' ? $plan : Utils::get_plan(),
		];
	}

	/**
	 * Cancel the current scan.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST API request object.
	 * @since 0.0.1
	 * @return void
	 */
	public function cancel_scan( $request ): void {
		$cron      = Cron::get_instance();
		$cancelled = $cron->cancel_scan();

		if ( $cancelled ) {
			SendJson::success(
				[
					'message' => __( 'Scan cancelled successfully.', 'surecookie' ),
				]
			);
		} else {
			SendJson::error(
				[
					'message' => __( 'No active scan to cancel.', 'surecookie' ),
				]
			);
		}
	}

	/**
	 * Generate sitemap cache (cron-based).
	 *
	 * Uses SaaS API for cookie scanning.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST API request object.
	 * @since 0.0.1
	 * @return void
	 */
	public function start_scan( $request ): void {
		try {
			$pages = $request->get_param( 'pages' );

			// Persist only when a selection was supplied; absent reuses the stored one.
			if ( is_array( $pages ) ) {
				Settings::update( 'scan_pages', $pages );
			}

			if ( $this->refuse_while_busy() ) {
				return;
			}

			// Cleanup old logs to save new ones.
			Logger::get_instance()->cleanup_logs();

			// Get pages to scan and validate before starting.
			$pages_to_scan = Cron::get_instance()->get_pages_urls_to_scan();

			if ( empty( $pages_to_scan ) ) {
				SendJson::error(
					[
						'code'    => 'no_pages',
						'message' => __( 'No pages selected for scanning.', 'surecookie' ),
					]
				);
				return;
			}

			// Start scan via SaaS API directly to catch errors.
			$saas_client = SaasClient::get_instance();
			$result      = $saas_client->start_scan( $pages_to_scan );

			if ( ! $result['success'] ) {
				// Return error with code and rate limit details from SaaS response.
				SendJson::error(
					[
						'code'             => $result['code'] ?? 'scan_failed',
						'message'          => $result['message'] ?? __( 'Failed to start scan.', 'surecookie' ),
						'limit'            => $result['limit'] ?? null,
						'used'             => $result['used'] ?? null,
						'remaining'        => $result['remaining'] ?? 0,
						// Registration can fail with a DNS fallback the user can act on.
						'dns_verification' => $result['dns_verification'] ?? null,
					]
				);
				return;
			}

			// The screen stages the scope with no save bar, so a run that started records it. A
			// refused one may not: "Content from Manual Scan" would silently leave Site-wide.
			Settings::update( 'scan_scope', 'pages' );

			SendJson::success(
				[
					'message'       => __( 'Cookie scan has been initiated.', 'surecookie' ),
					'description'   => __( 'The scan is running. You will be notified when it completes.', 'surecookie' ),
					// Surfaced so the UI can tell the user some pages were skipped
					// because the shared daily page budget ran out (auto-trim).
					'pages_scanned' => $result['pages_scanned'] ?? null,
					'pages_dropped' => $result['pages_dropped'] ?? 0,
				]
			);
		} catch ( \Exception $e ) {
			SendJson::error(
				[
					'message' => sprintf(
							/* translators: %s: Error message */
						__( 'Failed to start site scanner: %s', 'surecookie' ),
						$e->getMessage(),
					),
				]
			);
		}
	}

	/**
	 * Start a Site-wide Scan.
	 *
	 * Creates the plan from the published-content manifest and claims the first
	 * slice immediately, so the run starts without waiting for a cron tick.
	 *
	 * @param \WP_REST_Request<array<string, mixed>> $request REST API request object.
	 * @since 1.10.0
	 * @return void
	 */
	public function start_plan( $request ): void {
		$saas_client = SaasClient::get_instance();

		if ( $this->refuse_while_busy() ) {
			return;
		}

		Logger::get_instance()->cleanup_logs();

		$manifest = ( new ScanManifest() )->build_plan( Utils::get_plan_pages_ceiling() );
		$urls     = $manifest['urls'];

		if ( empty( $urls ) ) {
			SendJson::error(
				[
					'code'    => 'no_pages',
					'message' => __( 'No published pages were found to scan.', 'surecookie' ),
				]
			);
			return;
		}

		$result = $saas_client->create_scan_plan( $urls, $manifest['sample_prefix'], $manifest['truncated'], $manifest['extra_urls'] );

		if ( empty( $result['success'] ) ) {
			SendJson::error(
				[
					'code'    => $result['code'] ?? 'plan_failed',
					'message' => $result['message'] ?? __( 'Could not start the Site-wide Scan.', 'surecookie' ),
				]
			);
			return;
		}

		// Only now did a site-wide scan actually start; a refused plan must leave the
		// site reporting the page list it still runs.
		Settings::update( 'scan_scope', 'site_wide' );

		$saas_client->advance_plan();

		SendJson::success(
			[
				'message'         => __( 'Site-wide Scan has been started.', 'surecookie' ),
				'description'     => __( 'Pages are scanned in batches as your daily allowance allows. You can leave this screen.', 'surecookie' ),
				'plan_id'         => $result['plan_id'] ?? '',
				'total_urls'      => $result['total_urls'] ?? 0,
				// True when the manifest was longer than this plan's page ceiling.
				'ceiling_applied' => ! empty( $result['ceiling_applied'] ),
				// True when an earlier plan the SaaS still holds was resumed instead.
				'resumed'         => ! empty( $result['resumed'] ),
			]
		);
	}

	/**
	 * Refuse a start while a plan, a scan or a browser walk is live. Both start routes
	 * clear the log next, and that log belongs to the run still going.
	 *
	 * @since 1.10.0
	 * @return bool Whether the request was refused.
	 */
	private function refuse_while_busy(): bool {
		// The plan first: a scan in flight mid-plan is its own batch.
		if ( ScanPlanState::get() !== [] ) {
			$error = ScanPlanState::refusal();
		} elseif ( SaasClient::get_instance()->is_scan_in_progress() || AssistedSession::get_instance()->is_active() ) {
			$error = [
				'code'    => 'scan_in_progress',
				'message' => __( 'A scan is already in progress. Please wait for it to complete.', 'surecookie' ),
			];
		} else {
			return false;
		}

		SendJson::error( $error );
		return true;
	}

	/**
	 * Re-run step 2 of registration against the token already issued.
	 *
	 * @since 1.5.0
	 * @return void
	 */
	public function retry_verification(): void {
		$result = SaasClient::get_instance()->retry_registration();

		if ( empty( $result['success'] ) ) {
			SendJson::error(
				[
					'code'             => $result['code'] ?? 'verification_failed',
					'message'          => $result['message'] ?? __( 'Verification failed.', 'surecookie' ),
					'dns_verification' => $result['dns_verification'] ?? null,
				]
			);
			return;
		}

		SendJson::success(
			[
				'message'     => __( 'Domain verified.', 'surecookie' ),
				'description' => __( 'Your site is registered and can now be scanned.', 'surecookie' ),
			]
		);
	}
}
