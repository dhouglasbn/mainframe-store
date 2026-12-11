<?php
/**
 * AI Builder Compatibility for 'LatePoint'
 *
 * @see  https://wordpress.org/plugins/latepoint/
 *
 * @package AI Builder
 * @since 1.2.30
 */

if ( ! class_exists( 'Ai_Builder_Compatibility_LatePoint' ) ) {

	/**
	 * LatePoint Compatibility
	 *
	 * @since 1.2.30
	 */
	class Ai_Builder_Compatibility_LatePoint {
		/**
		 * Instance
		 *
		 * @access private
		 * @var object Class object.
		 * @since 1.2.30
		 */
		private static $instance;

		/**
		 * Constructor
		 *
		 * @since 1.2.30
		 */
		public function __construct() {
			add_action( 'astra_sites_after_plugin_activation', array( $this, 'disable_latepoint_redirection' ) );
			add_action( 'astra_sites_import_complete', array( $this, 'enable_pay_later' ) );
			add_action( 'astra_sites_import_complete', array( $this, 'enable_email_notifications' ) );
			add_filter( 'wxr_importer.pre_process.post', array( $this, 'skip_duplicate_customer_cabinet' ) );
		}

		/**
		 * Initiator
		 *
		 * @since 1.2.30
		 * @return object initialized object of class.
		 */
		public static function instance() {
			if ( null === self::$instance ) {
				self::$instance = new self();
			}
			return self::$instance;
		}

		/**
		 * Disables LatePoint redirection during plugin activation.
		 *
		 * @param string $plugin_init The path to the plugin file that was just activated.
		 *
		 * @since 1.2.30
		 * @return void
		 */
		public function disable_latepoint_redirection( $plugin_init ) {
			if ( 'latepoint/latepoint.php' === $plugin_init ) {
				update_option( 'latepoint_redirect_to_wizard', false );
				update_option( 'latepoint_show_version_5_modal', false );
			}
		}

		/**
		 * Turns on LatePoint's "Pay Later" option after import when no payment method is enabled.
		 *
		 * @since 1.2.98
		 * @return void
		 */
		public function enable_pay_later() {
			if ( ! class_exists( 'OsPaymentsHelper' ) || ! class_exists( 'OsSettingsHelper' ) ) {
				return;
			}

			if ( empty( OsPaymentsHelper::get_enabled_payment_times() ) ) {
				OsSettingsHelper::save_setting_by_name( 'enable_payments_local', 'on' );
			}
		}

		/**
		 * Turns on LatePoint email notifications after the template's LatePoint data is imported.
		 *
		 * The template's staff come with placeholder emails, so they get the site admin's email first.
		 *
		 * @param array<string, mixed> $demo_data Imported template data.
		 *
		 * @since 1.2.98
		 * @return void
		 */
		public function enable_email_notifications( $demo_data ) {
			if ( empty( $demo_data['astra-site-latepoint-path'] ) || ! class_exists( 'OsAgentModel' ) || ! class_exists( 'OsSettingsHelper' ) ) {
				return;
			}

			$admin_email = get_option( 'admin_email' );
			if ( ! is_string( $admin_email ) || ! is_email( $admin_email ) ) {
				return;
			}

			$agents = ( new OsAgentModel() )->get_results_as_models();
			foreach ( is_array( $agents ) ? $agents : array() as $agent ) {
				$agent->update_attributes( array( 'email' => $admin_email ) );
			}

			OsSettingsHelper::save_setting_by_name( 'notifications_email_processor', 'wp_mail' );
		}

		/**
		 * Skips the template's Customer Cabinet page when LatePoint already created one on activation.
		 *
		 * @param array<string, mixed> $data Post data from the WXR file.
		 *
		 * @since 1.2.98
		 * @return array<string, mixed> Post data, or an empty array to skip the post.
		 */
		public function skip_duplicate_customer_cabinet( $data ) {
			$content = $data['post_content'] ?? '';

			if ( 'page' !== ( $data['post_type'] ?? '' ) || ! is_string( $content ) || ! has_block( 'latepoint/customer-dashboard', $content ) ) {
				return $data;
			}

			$page_id = get_option( 'latepoint_page_customer-cabinet' );
			$page_id = is_numeric( $page_id ) ? absint( $page_id ) : 0;

			if ( ! $page_id || 'publish' !== get_post_status( $page_id ) ) {
				return $data;
			}

			// Skip only an exact duplicate, never a page with other content around the block.
			$blocks = array_filter(
				parse_blocks( $content ),
				static function ( $block ) {
					return ! empty( $block['blockName'] ) || '' !== trim( $block['innerHTML'] );
				}
			);

			if ( array( 'latepoint/customer-dashboard' ) === array_values( wp_list_pluck( $blocks, 'blockName' ) ) ) {
				return array();
			}

			return $data;
		}
	}

	/**
	 * Kicking this off by calling 'instance()' method
	 */
	Ai_Builder_Compatibility_LatePoint::instance();

}
