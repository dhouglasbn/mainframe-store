<?php
/**
 * Tells sites whose scheduled scan now covers the whole site (issue #1215).
 *
 * "All Published Content" has promised the whole site since 1.2.0 and delivered
 * one scan's page cap of it. It now starts a plan, which drains the manifest
 * across scheduled runs. The setting did not change and the label did not change,
 * so a site that already chose it would otherwise see its monthly scan quietly
 * start covering far more pages with nothing saying why.
 *
 * @package    SureCookie
 * @subpackage SureCookie\Admin
 * @since      1.10.0
 */

namespace SureCookie\Admin;

use SureCookie\Inc\Functions\Helper;
use SureCookie\Inc\Functions\Settings;
use SureCookie\Inc\Modules\AutomaticScanning\Runner;
use SureCookie\Inc\Traits\GetInstance;

defined( 'ABSPATH' ) || exit;

/**
 * Site_Wide_Scope_Notice
 *
 * @since 1.10.0
 */
class Site_Wide_Scope_Notice {
	use GetInstance;

	/**
	 * Unique notice ID used by BSF_Admin_Notices for dismissal tracking.
	 *
	 * @since 1.10.0
	 */
	private const NOTICE_ID = 'surecookie-sitewide-scope-notice';

	/**
	 * Constructor.
	 *
	 * @since 1.10.0
	 */
	private function __construct() {
		add_action( 'admin_notices', [ $this, 'display_notice' ] );
	}

	/**
	 * Register the notice for sites whose scheduled scope just widened.
	 *
	 * Deliberately not gated on an acknowledgement: a site whose admin rarely
	 * logs in must still get the wider scan, so this explains a change that has
	 * already happened rather than holding it up.
	 *
	 * @since 1.10.0
	 * @return void
	 */
	public function display_notice(): void {
		if ( ! current_user_can( Helper::capability() ) ) {
			return;
		}

		// The copy names "All Published Content"; a site-wide manual scope chose its plan itself.
		if ( ! (bool) Settings::get( 'auto_scan_enabled' ) || (string) Settings::get( 'auto_scan_scope' ) !== 'all_published' || ! Runner::scans_whole_site() ) {
			return;
		}

		// Once a recurring scan has actually finished, the change explains itself
		// and the notice is stale.
		if ( ! empty( get_option( 'surecookie_first_recurring_scan_flag', false ) ) ) {
			return;
		}

		/**
		 * Allow agencies and managed hosts to suppress this notice.
		 *
		 * @since 1.10.0
		 * @param bool $show Whether to register the notice. Default true.
		 */
		if ( ! apply_filters( 'surecookie_show_sitewide_scope_notice', true ) ) {
			return;
		}

		if ( ! class_exists( 'BSF_Admin_Notices' ) ) {
			require_once SURECOOKIE_DIR . 'inc/lib/astra-notices/class-bsf-admin-notices.php';
		}

		\BSF_Admin_Notices::add_notice(
			[
				'id'                         => self::NOTICE_ID,
				'type'                       => 'info',
				'message'                    => $this->build_message(),
				'repeat-notice-after'        => false,
				'display-with-other-notices' => false,
				'capability'                 => Helper::capability(),
				'is_dismissible'             => true,
			]
		);
	}

	/**
	 * Notice markup.
	 *
	 * @since 1.10.0
	 * @return string
	 */
	private function build_message(): string {
		return sprintf(
			'<p><strong>%1$s</strong></p><p>%2$s</p><p><a href="%3$s">%4$s</a></p>',
			esc_html__( 'Your scheduled scan now covers your whole site', 'surecookie' ),
			esc_html__( 'Automatic Scanning is set to "All Published Content". It now works through every published page in batches across scheduled runs, instead of the handful one scan could reach. Nothing to do - your next scheduled scan will simply see more of your site.', 'surecookie' ),
			esc_url( admin_url( 'admin.php?page=surecookie#auto-scan' ) ),
			esc_html__( 'Review Automatic Scanning', 'surecookie' )
		);
	}
}
