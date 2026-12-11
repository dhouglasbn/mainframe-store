<?php
/**
 * Private/protected video attachment handling.
 *
 * @package PrestoPlayer
 */

namespace PrestoPlayer;

use PrestoPlayer\Services\AdminNotices;
use PrestoPlayer\Services\Streamer;

/**
 * Handles private/protected video attachment streaming and access.
 */
class Attachment {

	/**
	 * Whether the premium version is active.
	 *
	 * @var bool
	 */
	protected $is_premium;

	/**
	 * Routes of the REST requests being handled right now.
	 *
	 * @var string[]
	 */
	protected static $rest_routes = array();

	/**
	 * Constructor.
	 *
	 * @param bool $is_premium Whether the premium version is active.
	 */
	public function __construct( $is_premium = false ) {
		$this->is_premium = $is_premium;
	}

	/**
	 * Registers WordPress hooks.
	 *
	 * @return Attachment
	 */
	public function register() {
		if ( $this->is_premium ) {
			add_action( 'admin_notices', array( $this, 'checkServer' ) );
		}
		add_action( 'wp_get_attachment_url', array( $this, 'replaceLink' ), 10, 2 );
		add_filter( 'get_the_guid', array( $this, 'replaceGuid' ), 10, 2 );
		add_action( 'query_vars', array( $this, 'addQueryVars' ) );
		add_action( 'generate_rewrite_rules', array( $this, 'customRewriteRules' ) );
		add_action( 'template_redirect', array( $this, 'loadVirtualPage' ) );
		add_action( 'wp_ajax_presto_player_load_user_video', array( $this, 'refreshAjaxTempSecurityUser' ) );
		add_filter( 'rest_request_before_callbacks', array( $this, 'flagRestRequest' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( $this, 'unflagRestRequest' ) );

		return $this;
	}

	/**
	 * Refreshes the temporary security user transient via AJAX.
	 *
	 * @param string $action The AJAX action hook name.
	 * @return void
	 */
	public function refreshAjaxTempSecurityUser( $action ) {
		$type = isset( $_POST['type'] ) ? sanitize_text_field( wp_unslash( $_POST['type'] ) ) : '';

		if ( empty( $type ) ) {
			wp_send_json_error( 'type not set' );
		}

		if ( ! defined( 'DOING_AJAX' ) && ! is_user_logged_in() ) {
			wp_safe_redirect( home_url() );
			exit();
		}

		check_ajax_referer( 'presto_player' );

		if ( 'private-hosted' === $type ) {
			if ( isset( $_POST['id'] ) ) {
				$post_id = (int) $_POST['id'];
				if ( ! current_user_can( 'edit_post', $post_id ) ) {
					wp_send_json_error( 'forbidden', 403 );
				}
				wp_send_json_success( self::streamLink( $post_id ) );
			}
		}

		if ( ! $this->is_premium ) {
			wp_send_json_success();
			return;
		}

		wp_send_json_success();
	}

	/**
	 * Gets the transient key for the current user's video access list.
	 *
	 * @return string
	 */
	public function getTransientKey() {
		if ( ! function_exists( 'wp_get_current_user' ) ) {
			return '';
		}
		$current_user = \wp_get_current_user();
		return 'presto-player-user-' . $current_user->ID;
	}

	/**
	 * Adds query vars for rewrites
	 *
	 * @param array $query_vars Existing registered query vars.
	 * @return array
	 */
	public function addQueryVars( $query_vars ) {
		$query_vars[] = 'presto-player-video';
		$query_vars[] = 'presto-player-token';
		return $query_vars;
	}

	/**
	 * Add custom rewrite rules
	 *
	 * @param \WP_Rewrite $wp_rewrite The WP_Rewrite instance.
	 * @return void
	 */
	public function customRewriteRules( $wp_rewrite ) {
		$wp_rewrite->rules = array_merge(
			array( 'video-src/([^/]*)/(\d+)/?$' => 'index.php?presto-player-token=$matches[1]&presto-player-video=$matches[2]' ),
			$wp_rewrite->rules
		);
	}

	/**
	 * Load virtual template to stream video by id
	 */
	public function loadVirtualPage() {
		// get video attachment id.
		$video_id = intval( get_query_var( 'presto-player-video' ) );
		// get the token.
		$token = sanitize_text_field( get_query_var( 'presto-player-token' ) );

		if ( $video_id && $token ) {
			if ( ! is_user_logged_in() ) {
				wp_die( 'Access denied! :(', 'Access Denied', array( 'response' => 403 ) );
			}
			$this->checkAndLoadStream( wp_get_current_user(), $video_id, $token );
			die;
		}
	}

	/**
	 * Check the server
	 *
	 * @return void
	 */
	public function checkServer() {
		// check for nginx.
		$notice_name     = 'nginx_rules';
		$server_software = isset( $_SERVER['SERVER_SOFTWARE'] ) ? sanitize_text_field( wp_unslash( $_SERVER['SERVER_SOFTWARE'] ) ) : false;
		if ( ! stristr( $server_software, 'nginx' ) ) {
			return;
		}

		if ( current_user_can( 'install_plugins' ) && ! AdminNotices::isDismissed( $notice_name ) ) {
			$this->showNotice( $notice_name );
		}
	}

	/**
	 * Renders the NGINX protection admin notice.
	 *
	 * @param string $notice_name The notice identifier.
	 * @return void
	 */
	public function showNotice( $notice_name ) {
		ob_start(); ?>

		<div class="error">
			<h3>Presto Player</h3>
			<p><?php /* translators: %s: Name of the protected uploads folder. */ printf( esc_html__( 'The video files in the %s folder are not currently protected due to your site running on NGINX.', 'presto-player' ), '<strong>presto-player-private</strong>' ); ?></p>
			<p><?php echo wp_kses_post( __( 'If you plan on using private video, you will want to protect this directory. To protect them, you must add a firewall rule as explained in <a href="https://prestoplayer.com/protecting-videos-with-nginx" target="_blank">this guide</a>.', 'presto-player' ) ); ?></p>
			<p><?php esc_html_e( 'If you have already added the rule, you may safely dismiss this notice', 'presto-player' ); ?></p>
			<p><a href="
			<?php
			echo esc_url(
				add_query_arg(
					array(
						'presto_action' => 'dismiss_notices',
						'presto_notice' => $notice_name,
						'_wpnonce'      => wp_create_nonce( 'presto-dismiss-notice' ),
					)
				)
			);
			?>
						"><?php esc_html_e( 'Dismiss Notice', 'presto-player' ); ?></a></p>
		</div>

		<?php
		echo ob_get_clean(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Notice markup is composed of the internally escaped strings above.
	}

	/**
	 * Sets the transient for video access
	 * Sets this for 24 hours
	 *
	 * @param integer $post_id The attachment post ID.
	 * @return void
	 */
	public function setVideoTransient( $post_id ) {
		if ( ! get_current_user_id() ) {
			return;
		}
		$videos   = (array) get_transient( $this->getTransientKey() );
		$videos[] = sanitize_text_field( $post_id );

		// set temporary user transient for access for 1 hour.
		set_transient( $this->getTransientKey(), array_filter( array_unique( $videos ) ), 24 * HOUR_IN_SECONDS );
	}

	/**
	 * Gets the source URL for an attachment shown in a player. A private file
	 * gets a link the current user can open, wherever the player renders.
	 *
	 * @param int  $id      The attachment ID.
	 * @param bool $private Whether to return the private (protected) URL.
	 * @return string|false
	 */
	public static function getSrc( $id, $private = false ) {
		if ( ! $private ) {
			$url = self::getPublicSrc( $id );
			if ( ! self::isPrivateUrl( $url ) ) {
				return $url;
			}
		}
		return self::playerLink( $id );
	}

	/**
	 * Gets the public (unprotected) source URL for an attachment.
	 *
	 * @param int $id The attachment ID.
	 * @return string|false
	 */
	public static function getPublicSrc( $id ) {
		global $presto_override_private_url;
		$old                         = $presto_override_private_url;
		$presto_override_private_url = true;
		$url                         = wp_get_attachment_url( $id );
		$presto_override_private_url = $old;
		return $url;
	}

	/**
	 * Determines whether an attachment is private.
	 *
	 * @param int $id The attachment ID.
	 * @return bool
	 */
	public static function isPrivate( $id ) {
		return self::isPrivateUrl( self::getPublicSrc( $id ) );
	}

	/**
	 * Whether a URL points into the private folder.
	 *
	 * @param mixed $url The URL.
	 * @return bool
	 */
	protected static function isPrivateUrl( $url ) {
		return false !== stripos( (string) $url, 'presto-player-private' );
	}

	/**
	 * Nonce action for one attachment's stream link, so a token only opens
	 * the video it was minted for.
	 *
	 * @param int $id The attachment ID.
	 * @return string
	 */
	public static function tokenAction( $id ) {
		return 'presto-player-user-token-' . (int) $id;
	}

	/**
	 * Gets a stream link for a private file and lets the current user open
	 * it, for a player shown to them.
	 *
	 * @param int $id The attachment ID.
	 * @return string
	 */
	public static function getPrivateSrc( $id ) {
		( new self() )->setVideoTransient( $id );
		return self::streamLink( $id );
	}

	/**
	 * A stream link for a private file. It only opens for a user who can edit
	 * the file, or who was shown it in a player (getPrivateSrc()).
	 *
	 * @param int $id The attachment ID.
	 * @return string
	 */
	public static function streamLink( $id ) {
		if ( ! function_exists( 'wp_create_nonce' ) ) {
			return '';
		}
		$token = wp_create_nonce( self::tokenAction( $id ) );
		if ( ! get_option( 'permalink_structure' ) ) {
			return sprintf( site_url( '?presto-player-video=%d&presto-player-token=%s' ), $id, $token );
		}
		return sprintf( site_url( 'video-src/%s/%d' ), $token, $id );
	}

	/**
	 * Notes the REST request being answered (internal ones included), so
	 * replaceLink() does not let a user open a file they only asked for.
	 *
	 * @param mixed                $response Response, or null.
	 * @param array<string, mixed> $handler  Route handler.
	 * @param \WP_REST_Request     $request  Request.
	 * @return mixed
	 */
	public function flagRestRequest( $response, $handler, $request ) {
		self::$rest_routes[] = $request instanceof \WP_REST_Request ? $request->get_route() : '';
		return $response;
	}

	/**
	 * Clears the REST request flag.
	 *
	 * @param mixed $response Response.
	 * @return mixed
	 */
	public function unflagRestRequest( $response ) {
		array_pop( self::$rest_routes );
		return $response;
	}

	/**
	 * A player's link, granted to the viewer only when the content around it
	 * is published: anyone who can write a draft may put any video id in it.
	 * The block renderer never grants, as it renders whatever the user sends.
	 *
	 * @param int $id The attachment ID.
	 * @return string
	 */
	protected static function playerLink( $id ) {
		$post  = get_post();
		$grant = ! preg_grep( '#^/wp/v2/block-renderer/#', self::$rest_routes ) && ( ! $post || 'publish' === get_post_status( $post ) );
		return $grant ? self::getPrivateSrc( $id ) : self::streamLink( $id );
	}

	/**
	 * Whether this request may show a file for an id the user picked: admin
	 * screens, AJAX, REST, XML-RPC, feeds, and the file shown as content
	 * itself (its attachment page, or a search listing).
	 *
	 * @param int $post_id The attachment post ID.
	 * @return bool
	 */
	protected static function isLookup( $post_id ) {
		return is_admin()
			|| ! empty( self::$rest_routes )
			|| ( defined( 'XMLRPC_REQUEST' ) && XMLRPC_REQUEST )
			|| ( did_action( 'wp' ) && is_feed() )
			|| (int) get_the_ID() === (int) $post_id;
	}

	/**
	 * Replaces a private file's URL with a stream link, never the raw path,
	 * which nginx does not protect. On a lookup the link only opens for
	 * users who can edit the file.
	 *
	 * @param string $url     The attachment URL.
	 * @param int    $post_id The attachment post ID.
	 * @return string
	 */
	public function replaceLink( $url, $post_id ) {
		global $presto_override_private_url;

		if ( $presto_override_private_url || ! self::isPrivateUrl( $url ) ) {
			return $url;
		}

		return self::isLookup( $post_id ) ? self::streamLink( $post_id ) : self::playerLink( $post_id );
	}

	/**
	 * A private file's guid is its raw path (REST guid.rendered, feeds), so
	 * it becomes the file's stable attachment URL instead.
	 *
	 * @param string $guid    The post guid.
	 * @param int    $post_id The post ID.
	 * @return string
	 */
	public function replaceGuid( $guid, $post_id ) {
		return self::isPrivateUrl( $guid ) ? add_query_arg( 'attachment_id', (int) $post_id, home_url( '/' ) ) : $guid;
	}

	/**
	 * Whether the current user may stream a file with a token: the token was
	 * minted for that file, and they can edit it or were shown it in a player.
	 *
	 * @param int    $attachment_id The attachment post ID.
	 * @param string $token         The security token.
	 * @return bool
	 */
	public function canStream( $attachment_id, $token ) {
		if ( $attachment_id <= 0 || ! wp_verify_nonce( $token, self::tokenAction( $attachment_id ) ) ) {
			return false;
		}
		return current_user_can( 'edit_post', $attachment_id )
			|| in_array( (string) $attachment_id, (array) get_transient( $this->getTransientKey() ), true );
	}

	/**
	 * Check and load stream through PHP
	 *
	 * @param \WP_User $current_user  The current user object.
	 * @param integer  $attachment_id The attachment post ID.
	 * @param string   $token         The security token.
	 * @return void
	 */
	public function checkAndLoadStream( $current_user, $attachment_id, $token ) {
		/**
		 * Start video stream with the correct video SRC only in case of pass security rules
		 */
		if ( $this->canStream( $attachment_id, $token ) ) {
			$video_file = get_attached_file( $attachment_id );
			$file_type  = wp_check_filetype( $video_file );

			/**
			 * Start video stream to show the video
			 */
			$video_stream = new Streamer( $video_file, $file_type['type'] );
			$video_stream->start();
			exit();
		} else {

			/**
			 * Alert user about the misconduct by accessing directly
			 */
			$message = sprintf(
				/* translators: %1$s: Current user display name. */
				__( 'Sorry %1$s! Access to this video is not allowed. An administrator will be informed.', 'presto-player' ),
				ucfirst( $current_user->display_name )
			);
			wp_die( esc_html( $message ), esc_html__( 'Forbidden', 'presto-player' ), 403 );
		}
	}
}
