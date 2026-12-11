<?php
/**
 * Onboarding wizard tracking service.
 *
 * @package PrestoPlayer
 * @subpackage Services
 */

namespace PrestoPlayer\Services;

/**
 * Stores onboarding completion state and exposes REST endpoints for the wizard UI.
 */
class Onboarding {

	/**
	 * Option key for onboarding completion status.
	 *
	 * @var string
	 */
	private $status_option = 'presto_player_onboarding_completed';

	/**
	 * Option key recording how the wizard ended ('completed' or 'skipped').
	 *
	 * Only the wizard endpoints write this — unlike the completion flag,
	 * which legacy installs and the 4.2.0 backfill also set — so the
	 * analytics sweep can tell a real wizard outcome from old state.
	 *
	 * @var string
	 */
	private $result_option = 'presto_player_onboarding_result';

	/**
	 * Option key storing the step the user bailed on.
	 *
	 * @var string
	 */
	private $skipped_step_option = 'presto_player_onboarding_skipped_step';

	/**
	 * Register hooks and REST routes.
	 */
	public function register() {
		add_action( 'rest_api_init', array( $this, 'register_rest_routes' ) );
		add_action( 'admin_init', array( $this, 'maybe_redirect_to_onboarding' ) );
		add_action( 'admin_init', array( $this, 'suppress_partner_redirects' ), 1 );
	}

	/**
	 * Suppress activation redirects from partner plugins while PP onboarding is in progress.
	 * Runs at priority 1 so it fires before partner plugins' own admin_init hooks.
	 */
	public function suppress_partner_redirects() {
		if ( $this->is_completed() ) {
			return;
		}
		// Each branch is gated so we only touch the DB when something is
		// actually pending — without this, every admin pageload during
		// onboarding does 3 reads + 2 timeout-table SELECTs from delete_option.
		if ( false !== get_option( '__suredash_do_redirect', false ) ) {
			update_option( '__suredash_do_redirect', false );
		}
		if ( false !== get_option( 'suremails_do_redirect', false ) ) {
			update_option( 'suremails_do_redirect', false );
		}
		// OttoKit — transient-based redirect (no filter available).
		if ( false !== get_transient( 'st-redirect-after-activation' ) ) {
			delete_transient( 'st-redirect-after-activation' );
		}
	}

	/**
	 * Register REST API routes for onboarding.
	 */
	public function register_rest_routes() {
		register_rest_route(
			'presto-player/v1',
			'/onboarding/set-status',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'set_status' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'args'                => array(
					'status'          => array(
						'type'              => 'string',
						'required'          => true,
						'enum'              => array( 'completed', 'skipped' ),
						// Custom sanitize_callback suppresses the auto-attached
						// enum check, so wire validation back in explicitly.
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'skipped_on_step' => array(
						'type'              => 'string',
						'required'          => false,
						'enum'              => array( 'welcome', 'user_info', 'premium_features', 'integrations' ),
						'validate_callback' => 'rest_validate_request_arg',
						'sanitize_callback' => 'sanitize_key',
					),
				),
			)
		);

		register_rest_route(
			'presto-player/v1',
			'/onboarding/get-status',
			array(
				'methods'             => 'GET',
				'callback'            => array( $this, 'get_status' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
			)
		);

		register_rest_route(
			'presto-player/v1',
			'/onboarding/save-user-info',
			array(
				'methods'             => 'POST',
				'callback'            => array( $this, 'save_user_info' ),
				'permission_callback' => function () {
					return current_user_can( 'manage_options' );
				},
				'args'                => array(
					'firstName'  => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'lastName'   => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'email'      => array(
						'type'              => 'string',
						'required'          => false,
						'default'           => '',
						'sanitize_callback' => 'sanitize_email',
						'validate_callback' => 'rest_validate_request_arg',
					),
					// Explicit booleans. REST coerces '0', '', 'false' to false correctly;
					// PHP's (bool) cast on the string 'false' would coerce it to true.
					'subscribe'  => array(
						'type'     => 'boolean',
						'required' => false,
						'default'  => false,
					),
					'usageOptIn' => array(
						'type'     => 'boolean',
						'required' => false,
						'default'  => false,
					),
				),
			)
		);
	}

	/**
	 * Set onboarding completion status.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response
	 */
	public function set_status( $request ) {
		$status = (string) $request->get_param( 'status' );

		// Mark onboarding finished either way so activation redirects stop.
		update_option( $this->status_option, 'yes' );

		if ( 'skipped' === $status ) {
			// A completion is sticky — a later re-run that gets bailed on
			// shouldn't downgrade the recorded outcome.
			if ( 'completed' !== get_option( $this->result_option ) ) {
				update_option( $this->result_option, 'skipped', false );
				$step = (string) $request->get_param( 'skipped_on_step' );
				if ( '' !== $step ) {
					update_option( $this->skipped_step_option, $step, false );
				} else {
					// Re-skip without a step: clear any stale step from a prior
					// skip so the recorded value always reflects the latest skip.
					delete_option( $this->skipped_step_option );
				}
			}
		} else {
			if ( 'skipped' === get_option( $this->result_option ) ) {
				// The skip may already be queued or sent as
				// `onboarding_completed = no`; force-track the corrected value
				// so the funnel ends up right (overwrites pending, bypasses
				// the pushed dedup).
				$events = Usage::events();
				if ( $events ) {
					$events->track( 'onboarding_completed', 'yes', array(), true );
				}
			}
			update_option( $this->result_option, 'completed', false );
			delete_option( $this->skipped_step_option );
		}

		return new \WP_REST_Response( array( 'success' => true ), 200 );
	}

	/**
	 * Get onboarding completion status.
	 *
	 * @return \WP_REST_Response
	 */
	public function get_status() {
		$status = get_option( $this->status_option, 'no' );

		return new \WP_REST_Response(
			array(
				'success' => true,
				'status'  => $status,
			),
			200
		);
	}

	/**
	 * Check if onboarding is completed.
	 *
	 * @return bool
	 */
	public function is_completed() {
		return 'yes' === get_option( $this->status_option, 'no' );
	}

	/**
	 * Redirect to onboarding on first activation.
	 */
	public function maybe_redirect_to_onboarding() {
		$redirect = get_transient( 'presto_player_activation_redirect' );

		if ( ! $redirect ) {
			return;
		}

		delete_transient( 'presto_player_activation_redirect' );

		// Don't redirect if onboarding is already completed.
		if ( $this->is_completed() ) {
			return;
		}

		// Don't redirect on multisite network activation.
		if ( is_network_admin() ) {
			return;
		}

		// Don't redirect during AJAX or REST requests.
		if ( wp_doing_ajax() || defined( 'REST_REQUEST' ) ) {
			return;
		}

		// Don't redirect if activating multiple plugins.
		if ( isset( $_GET['activate-multi'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
			return;
		}

		wp_safe_redirect(
			admin_url( 'admin.php?page=presto-dashboard&post_type=pp_video_block&tab=Onboarding' )
		);
		exit;
	}

	/**
	 * Save the usage tracking choice, and the user info plus lead only when
	 * the user subscribed to email updates.
	 *
	 * @param \WP_REST_Request $request Request object.
	 * @return \WP_REST_Response|\WP_Error
	 */
	public function save_user_info( $request ) {
		if ( $request->get_param( 'subscribe' ) && ! is_email( $request->get_param( 'email' ) ) ) {
			return new \WP_Error(
				'rest_invalid_param',
				__( 'A valid email is required to subscribe to email updates.', 'presto-player' ),
				array( 'status' => 400 )
			);
		}

		update_site_option( 'presto-player_usage_optin', $request->get_param( 'usageOptIn' ) ? 'yes' : 'no' );

		$option_key = 'presto_player_onboarding_user_info';

		if ( ! $request->get_param( 'subscribe' ) ) {
			delete_option( $option_key );
			return new \WP_REST_Response( array( 'success' => true ), 200 );
		}

		$first_name = $request->get_param( 'firstName' );
		$last_name  = $request->get_param( 'lastName' );
		$email      = $request->get_param( 'email' );

		$user_info = array(
			'first_name' => $first_name,
			'last_name'  => $last_name,
			'email'      => $email,
		);

		// Save locally with autoload=no — this option holds PII (email, name)
		// and should not be loaded into every pageload's autoload cache.
		if ( false === get_option( $option_key, false ) ) {
			add_option( $option_key, $user_info, '', false );
		} else {
			update_option( $option_key, $user_info );
		}

		$this->generate_lead( $first_name, $last_name, $email );

		return new \WP_REST_Response( array( 'success' => true ), 200 );
	}

	/**
	 * Send lead data to BSF Metrics Server.
	 *
	 * Uses the shared subscribe route that SureForms, SureDash and Presto
	 * Capture use; `source` tells the server which product the lead is for.
	 *
	 * @param string $first_name First name.
	 * @param string $last_name  Last name.
	 * @param string $email      Email address.
	 */
	private function generate_lead( $first_name, $last_name, $email ) {
		if ( empty( $email ) ) {
			return;
		}

		// The server drops leads without a first name, and WordPress leaves
		// first_name blank by default. Fall back to the display name.
		if ( '' === (string) $first_name ) {
			$first_name = wp_get_current_user()->display_name;
		}

		$metrics_domain = trailingslashit(
			defined( 'BSF_METRICS_REMOTE_URL' )
				? BSF_METRICS_REMOTE_URL
				: apply_filters( 'nps_survey_api_domain', 'https://metrics.brainstormforce.com/' )
		);
		$lead_endpoint  = $metrics_domain . 'wp-json/bsf-metrics-server/v1/subscribe';

		$domain = wp_parse_url( home_url(), PHP_URL_HOST );

		$lead_data = array(
			'email'      => $email,
			'first_name' => $first_name,
			'last_name'  => $last_name,
			'domain'     => is_string( $domain ) ? $domain : '',
			'source'     => 'presto-player',
			// Only called after the user subscribes. The server reads this
			// uppercase key to record the lead in BSF product logs.
			'OPT_IN'     => true,
		);

		wp_safe_remote_post(
			$lead_endpoint,
			array(
				'method'   => 'POST',
				'body'     => wp_json_encode( $lead_data ),
				'headers'  => array(
					'Content-Type' => 'application/json',
				),
				'timeout'  => 5,
				'blocking' => false,
			)
		);
	}
}
