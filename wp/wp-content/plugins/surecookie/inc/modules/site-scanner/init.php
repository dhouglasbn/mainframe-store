<?php
/**
 * Initialize Site Scanner.
 *
 * @package SureCookie\Inc\Modules\SiteScanner
 * @since 0.0.1
 */

namespace SureCookie\Inc\Modules\SiteScanner;

use SureCookie\Inc\Services\PublishedContentService;
use SureCookie\Inc\Traits\GetInstance;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Init
 *
 * @since 0.0.1
 */
class Init {
	use GetInstance;

	/**
	 * Constructor -- Register API routes.
	 *
	 * @since 0.0.1
	 */
	private function __construct() {
		// Initialize cron (which also initializes SaasClient).
		Cron::get_instance();

		// Issue #473: register the public site-verify REST route that the SaaS hits during registration to prove the plugin controls the domain.
		VerificationHandler::get_instance();

		// Register API controller.
		add_filter( 'surecookie_api_controllers', [ $this, 'register_api_controller' ], 20 );

		// Enforce the scope allowlist server-side: without Pro a site-wide write
		// reverts to the page list, so the UI can keep the radio clickable to sell
		// the upgrade without that click ever changing what a scan covers.
		add_filter( 'pre_update_option_' . SURECOOKIE_SETTINGS_OPTION, [ $this, 'gate_scan_scope' ] );

		// Published counts are localized on every SureCookie screen, so they are
		// cached; any post transition is the cheap, correct moment to drop them.
		add_action( 'transition_post_status', [ PublishedContentService::class, 'flush_counts_cache' ] );
	}

	/**
	 * Clamp a disallowed scan scope before save.
	 *
	 * @param mixed $value Incoming settings option value.
	 * @since 1.10.0
	 * @return mixed
	 */
	public function gate_scan_scope( $value = null ) {
		if ( is_array( $value ) && isset( $value['scan_scope'] ) ) {
			$allowed = Utils::allowed_scan_scopes();

			if ( ! in_array( (string) $value['scan_scope'], $allowed, true ) ) {
				$value['scan_scope'] = $allowed[0] ?? 'pages';
			}
		}

		return $value;
	}

	/**
	 * Register API controller for this module.
	 *
	 * @param array<string> $controllers Existing controllers.
	 * @return array<string> Updated controllers.
	 * @since 0.0.1
	 */
	public function register_api_controller( $controllers = [] ) {
		$controllers[] = '\SureCookie\Inc\Modules\SiteScanner\Api';
		return $controllers;
	}
}
