<?php
/**
 * WP Consent API - Actions
 *
 * Handles settings registration, frontend option injection,
 * and cookie registration with the WP Consent API.
 *
 * @package SureCookie\Inc\Integrations\WpConsentApi
 * @since 0.0.1-beta.1
 */

namespace SureCookie\Inc\Integrations\WpConsentApi;

use SureCookie\Core\Frontend;
use SureCookie\Inc\Functions\ConsentState;
use SureCookie\Inc\Modules\GoogleConsentMode\Consent_Handler as Gcm_Consent_Handler;
use SureCookie\Inc\Modules\ScriptBlocking\Utils as Blocking_Utils;
use SureCookie\Inc\Traits\GetInstance;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Actions class.
 *
 * @since 0.0.1-beta.1
 */
class Actions {
	use GetInstance;

	/**
	 * Whether cookies have already been registered.
	 *
	 * @var bool
	 */
	private bool $cookies_registered = false;

	/**
	 * Constructor.
	 *
	 * @since 0.0.1-beta.1
	 */
	private function __construct() {
		$this->init_hooks();
	}

	/**
	 * Register SureCookie's own cookies with WP Consent API.
	 *
	 * This tells the WP Consent API what cookies SureCookie sets,
	 * their purpose, and expiry - visible in consent API dashboards.
	 *
	 * @return void
	 * @since 0.0.1-beta.1
	 */
	public function register_cookies(): void {
		if ( $this->cookies_registered || ! function_exists( 'wp_add_cookie_info' ) ) {
			return;
		}

		$this->cookies_registered = true;

		$consent_expiry = ConsentState::consent_cookie_days() . ' ' . __( 'days', 'surecookie' );

		wp_add_cookie_info(
			ConsentState::cookie_name(),
			__( 'SureCookie', 'surecookie' ),
			'functional',
			$consent_expiry,
			__( 'Stores the user\'s cookie consent preferences.', 'surecookie' )
		);

		wp_add_cookie_info(
			ConsentState::session_cookie_name(),
			__( 'SureCookie', 'surecookie' ),
			'functional',
			__( '1 year', 'surecookie' ),
			ConsentState::session_cookie_purpose()
		);
	}

	/**
	 * Add the WP Consent API category map to frontend localized data.
	 *
	 * Makes PHP the single source of truth for the SureCookie → WP Consent API
	 * category mapping. JS reads `window.surecookiePublicSettings.wpConsentCategoryMap`.
	 *
	 * @param mixed $data Expected array<string, mixed> of frontend localized data.
	 * @return mixed Data with the category map added, or $data untouched.
	 * @since 0.0.1-beta.1
	 */
	public function add_category_map_to_frontend( $data = [] ) {
		if ( ! is_array( $data ) ) {
			return $data;
		}

		$data['wpConsentCategoryMap'] = Consent_Handler::get_full_category_map();
		return $data;
	}

	/**
	 * Extend Site Kit's denied Consent Mode default from its 32 regions to every visitor.
	 *
	 * Site Kit sends `denied` only when a WP Consent API value changes, so outside those
	 * regions a refusal read as granted after the page that stored it (#1651).
	 * Printed into cached HTML, so configuration only (ADR 0021, ADR 0025).
	 *
	 * @param mixed $defaults Expected array<string, mixed>: Site Kit's consent default.
	 * @return mixed The default without `region`, or $defaults untouched.
	 * @since 1.10.0
	 */
	public function widen_site_kit_consent_defaults( $defaults = [] ) {
		// Only where the bundle loads: elsewhere nobody can answer, so an opt-in visitor would stay denied.
		// A scan keeps Site Kit's default; #1236 keeps it uncached.
		if ( is_array( $defaults ) && Frontend::get_instance()->should_enqueue_public_assets() && ! Blocking_Utils::is_scan_probe() ) {
			unset( $defaults['region'] );
		}

		return $defaults;
	}

	/**
	 * Initialize hooks.
	 *
	 * @return void
	 * @since 0.0.1-beta.1
	 */
	private function init_hooks(): void {
		// Register SureCookie's cookies with WP Consent API. Hooked to wp_loaded, NOT init.
		add_action( 'wp_loaded', [ $this, 'register_cookies' ] );

		// Pass the category map to the frontend so JS uses PHP as single source of truth.
		add_filter( 'surecookie_frontend_localize_data', [ $this, 'add_category_map_to_frontend' ] );

		// Last, so other callbacks still see Site Kit's own shape.
		if ( Gcm_Consent_Handler::has_consent_mode_conflict() ) {
			add_filter( 'googlesitekit_consent_defaults', [ $this, 'widen_site_kit_consent_defaults' ], PHP_INT_MAX );
		}
	}
}
