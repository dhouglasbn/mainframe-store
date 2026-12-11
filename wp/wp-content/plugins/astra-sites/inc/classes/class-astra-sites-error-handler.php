<?php
/**
 * Astra Sites
 *
 * @since  3.0.23
 * @package Astra Sites
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Astra_Sites_Error_Handler
 */
class Astra_Sites_Error_Handler {

	/**
	 * Instance of Astra_Sites_Error_Handler
	 *
	 * @since  3.0.23
	 * @var (Object) Astra_Sites_Error_Handler
	 */
	private static $instance = null;


	/**
	 * Instance of Astra_Sites_Error_Handler.
	 *
	 * @since  3.0.23
	 *
	 * @return object Class object.
	 */
	public static function get_instance() {
		if ( ! isset( self::$instance ) ) {
			self::$instance = new self();
		}

		return self::$instance;
	}

	/**
	 * Constructor
	 */
	public function __construct() {

		require_once ASTRA_SITES_DIR . 'inc/classes/class-astra-sites-importer-log.php';
		if ( true === astra_sites_has_import_started() ) {
			$this->start_error_handler();
		}

		add_action( 'shutdown', array( $this, 'stop_handler' ) );
	}

	/**
	 * Stop the shutdown handlers.
	 *
	 * @return void
	 */
	public function stop_handler() {
		if ( true === astra_sites_has_import_started() ) {
			$this->stop_error_handler();
		}
	}

	/**
	 * Start the error handling.
	 */
	public function start_error_handler() {
		if ( ! interface_exists( 'Throwable' ) ) {
			// Fatal error handler for PHP < 7.
			register_shutdown_function( array( $this, 'shutdown_handler' ) );
		}

		// Fatal error handler for PHP >= 7, and uncaught exception handler for all PHP versions.
		set_exception_handler( array( $this, 'exception_handler' ) );
	}

	/**
	 * Stop and restore the error handlers.
	 */
	public function stop_error_handler() {
		// Restore the error handlers.
		restore_error_handler();
		restore_exception_handler();
	}

	/**
	 * Uncaught exception handler.
	 *
	 * In PHP >= 7 this will receive a Throwable object.
	 * In PHP < 7 it will receive an Exception object.
	 *
	 * @throws Exception Exception that is catched.
	 * @param Throwable|Exception $e The error or exception.
	 */
	public function exception_handler( $e ) {
		if ( is_a( $e, 'Exception' ) ) {
			$error = 'Uncaught Exception';
		} else {
			$error = 'Uncaught Error';
		}

		Astra_Sites_Importer_Log::add( 'There was an error on website: ' . $error );
		Astra_Sites_Importer_Log::add( $e );

		if ( wp_doing_ajax() ) {
			$error_data = array(
				'message' => __( 'There was an error on your website.', 'astra-sites' ),
			);

			$details = $this->get_safe_details( get_class( $e ), $e->getMessage(), $e->getFile(), $e->getLine() );
			if ( ! empty( $details ) ) {
				$error_data['details'] = $details;
			}

			// The stack trace needs WP_DEBUG and, like the details, manage_options.
			if ( ! empty( $details ) && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				$error_data['stack'] = array(
					'error-message' => sprintf(
						'%s: %s',
						$error,
						$e->getMessage()
					),
					'file' => $e->getFile(),
					'line' => $e->getLine(),
					'trace' => $e->getTrace(),
				);
			}

			wp_send_json_error( $error_data );
		}

		throw $e;
	}

	/**
	 * Summary of an error for an administrator, as separate fields.
	 *
	 * The class, file and line are safe to include in a failure report. The message is free text
	 * and may hold paths or credentials, so it is only for the administrator's own screen.
	 * No trace or arguments.
	 *
	 * @since 4.7.14
	 *
	 * @param string $type    Error class or label.
	 * @param string $message Error message.
	 * @param string $file    File where the error happened.
	 * @param int    $line    Line where the error happened.
	 * @return array<string, string|int> Keys type, message, file and line; empty when the current user cannot manage options.
	 */
	public function get_safe_details( $type, $message, $file, $line ) {
		// current_user_can() needs wp_get_current_user(), which loads after the active plugins.
		if ( ! function_exists( 'wp_get_current_user' ) ) {
			return array();
		}

		try {
			if ( ! current_user_can( 'manage_options' ) ) {
				return array();
			}
		} catch ( Throwable $e ) {
			return array();
		}

		return array(
			// The name of an anonymous class holds a NUL byte followed by an absolute path.
			'type'    => (string) strtok( (string) $type, "\0" ),
			'message' => mb_substr( wp_strip_all_tags( (string) $message, true ), 0, 200, 'UTF-8' ),
			'file'    => self::get_relative_path( (string) $file ),
			'line'    => (int) $line,
		);
	}

	/**
	 * Path of a file relative to the site, content or plugin folder.
	 *
	 * Only a root at the start of the path is removed. A file outside every root is
	 * reduced to its name, so an absolute path is never returned.
	 *
	 * @since 4.7.14
	 *
	 * @param string $file Absolute file path.
	 * @return string
	 */
	private static function get_relative_path( $file ) {
		$file = wp_normalize_path( $file );

		// The site root first, then content and plugin folders that may sit outside it or behind a symlink.
		$roots = array( ABSPATH, realpath( ABSPATH ), WP_CONTENT_DIR, realpath( WP_CONTENT_DIR ), WP_PLUGIN_DIR, realpath( WP_PLUGIN_DIR ) );
		foreach ( $roots as $root ) {
			if ( ! is_string( $root ) || '' === $root ) {
				continue;
			}

			// Letter case is ignored for Windows hosts.
			$root = trailingslashit( wp_normalize_path( $root ) );
			if ( 0 === stripos( $file, $root ) ) {
				return substr( $file, strlen( $root ) );
			}
		}

		return wp_basename( $file );
	}

	/**
	 * Displays fatal error output for sites running PHP < 7.
	 */
	public function shutdown_handler() {
		$e = error_get_last();

		if ( empty( $e ) || ! ( $e['type'] & ST_ERROR_FATALS ) ) {
			return;
		}

		if ( $e['type'] & E_RECOVERABLE_ERROR ) {
			$error = 'Catchable fatal error';
		} else {
			$error = 'Fatal error';
		}

		Astra_Sites_Importer_Log::add( 'There was an error on website: ' . $error );
		Astra_Sites_Importer_Log::add( $e );

		if ( wp_doing_ajax() ) {
			$error_data = array(
				'message' => __( 'There was an error on your website.', 'astra-sites' ),
			);

			// Only expose error details when WP_DEBUG is enabled.
			if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
				$error_data['stack'] = array(
					'error-message' => $error,
					'error' => $e,
				);
			}

			wp_send_json_error( $error_data );
		}
	}
}

/**
* Kicking this off by calling 'get_instance()' method
*/
Astra_Sites_Error_Handler::get_instance();
