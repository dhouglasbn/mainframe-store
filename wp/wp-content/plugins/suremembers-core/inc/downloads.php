<?php
/**
 * Handles downloads for access groups.
 *
 * @package Suremembers.
 *
 * @since 1.3.0
 */

namespace SureMembersCore\Inc;

use SureMembersCore\Inc\Traits\Get_Instance;
use WP_Filesystem_Base;

defined( 'ABSPATH' ) || exit;

/**
 * Downloads
 */
class Downloads {
	use Get_Instance;

	/**
	 * Allowed ip addresses to private folder
	 *
	 * @var array<string, mixed>
	 */
	protected $allowed_ips = [];

	/**
	 * Private folder name
	 *
	 * @var string
	 */
	protected $private_folder = 'suremembers-private';

	/**
	 * XML-RPC method being run, if any.
	 *
	 * @var string
	 */
	private $xmlrpc_method = '';

	/**
	 * Store allowed ips and let user filter private folder
	 */
	public function __construct() {
		$this->private_folder = apply_filters( 'suremembers_private_folder_name', $this->private_folder );
		$this->register();
		add_action( 'wp_ajax_suremembers_access_groups_file_uploads', [ $this, 'process_media_files_upload' ] );
	}

	/**
	 * Register actions and filters
	 *
	 * @return object Current class instance.
	 */
	public function register() {
		add_filter( 'upload_dir', [ $this, 'media_upload_folder' ] );
		add_filter( 'wp_prepare_attachment_for_js', [ $this, 'gallery_label' ] );
		add_filter( 'wp_generate_attachment_metadata', [ $this, 'private_meta' ], 10, 2 );
		add_filter( 'ajax_query_attachments_args', [ $this, 'hide_private_files' ] );
		add_filter( 'rest_attachment_query', [ $this, 'filter_media_query' ], 10, 2 );
		add_action( 'pre_get_posts', [ $this, 'hide_private_files_from_list_view' ] );

		add_filter( 'rest_request_before_callbacks', [ $this, 'hide_private_rest_item' ], 10, 3 );
		add_filter( 'oembed_request_post_id', [ $this, 'hide_private_oembed' ] );
		add_action( 'xmlrpc_call', [ $this, 'guard_xmlrpc_media' ] );
		add_filter( 'xmlrpc_prepare_media_item', [ $this, 'hide_private_xmlrpc_media_item' ], 10, 2 );

		add_filter( 'wp_get_attachment_url', [ $this, 'replace_url_link' ], 10, 2 );
		add_filter( 'get_the_guid', [ $this, 'replace_url_link' ], 10, 2 );
		add_filter( 'query_vars', [ $this, 'add_query_vars' ] );
		add_action( 'generate_rewrite_rules', [ $this, 'custom_rewrite_rules' ] );
		add_action( 'template_redirect', [ $this, 'load_virtual_download_page' ] );
		// Before redirect_canonical(), which can send the visitor to the attachment page.
		add_action( 'template_redirect', [ $this, 'redirect_private_attachment_page' ], 9 );

		return $this;
	}

	/**
	 * Get directory path of private folder.
	 *
	 * @return string Private Folder Path.
	 *
	 * @since 1.3.0
	 */
	public function get_directory_path() {
		$wp_upload_dir       = wp_upload_dir();
		$private_folder_name = apply_filters( 'suremembers_private_folder_name', $this->private_folder );
		return trailingslashit( $wp_upload_dir['basedir'] ) . $private_folder_name;
	}

	/**
	 * Gets a public or private type
	 */
	public function get_attachment_type() {
		// Check if upload_type is set in POST data (for AJAX uploads).
		if ( isset( $_POST['upload_type'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Missing
			return sanitize_text_field( wp_unslash( $_POST['upload_type'] ) ); // phpcs:ignore WordPress.Security.NonceVerification.Missing
		}

		// Check referer URL for upload type.
		$query = [];
		$url   = wp_get_raw_referer();
		if ( ! is_string( $url ) || empty( $url ) ) {
			return 'public';
		}
		$parts = wp_parse_url( $url );
		isset( $parts['query'] ) ? parse_str( $parts['query'], $query ) : '';
		return $query['suremembers_upload_type'] ?? 'public';
	}

	/**
	 * Filter REST media query.
	 *
	 * @param array<string, mixed> $query The media query.
	 * @param \WP_REST_Request     $request Request.
	 *
	 * @return array<string, mixed> Modified Query.
	 */
	public function filter_media_query( $query, $request ) {
		$request_params = $request->get_query_params();
		$request_type   = $this->get_listing_type( $request_params['suremembers_upload_type'] ?? 'public' );

		switch ( $request_type ) {
			case 'public': // public only, don't show private.
				$query['meta_query'] = $this->public_only_meta_query(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				break;
			case 'private': // private only.
				$query['meta_query'] = [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => 'suremembers-private-media',
						'value' => true,
					],
				];
				break;
		}

		return $query;
	}

	/**
	 * Hides private/public items based on video type query
	 *
	 * @param array<string, mixed> $query Attachment query.
	 */
	public function hide_private_files( $query ) {
		$type = $this->get_listing_type( $this->get_attachment_type() );

		switch ( $type ) {
			case 'public': // public only, don't show private.
				$query['meta_query'] = $this->public_only_meta_query(); // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				break;
			case 'private': // private only.
				$query['meta_query'] = [ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					[
						'key'   => 'suremembers-private-media',
						'value' => true,
					],
				];
				break;
		}

		return $query;
	}

	/**
	 * Hide private files from Media Library list view (upload.php).
	 *
	 * The `ajax_query_attachments_args` filter only covers grid view and media popup.
	 * This handles the list table view which uses a standard WP_Query via pre_get_posts.
	 *
	 * @param \WP_Query $query The WP_Query instance.
	 *
	 * @return void
	 *
	 * @since 1.0.0
	 */
	public function hide_private_files_from_list_view( $query ): void {
		if ( ! is_admin() || ! $query->is_main_query() ) {
			return;
		}

		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;

		if ( ! $screen || $screen->id !== 'upload' ) {
			return;
		}

		$query->set( 'meta_query', $this->public_only_meta_query() );
	}

	/**
	 * Hide private downloads from users who aren't admins in XML-RPC requests.
	 * XML-RPC media methods only need `upload_files`, and they read posts
	 * directly, so none of the REST or media modal filters run for them.
	 *
	 * Runs on `xmlrpc_call`, which fires after XML-RPC has logged the user in.
	 *
	 * @param string $method XML-RPC method name.
	 *
	 * @return void
	 *
	 * @since 1.4.6
	 */
	public function guard_xmlrpc_media( $method ): void {
		$this->xmlrpc_method = (string) $method;

		if ( current_user_can( 'manage_options' ) ) {
			return;
		}

		if ( ! has_action( 'pre_get_posts', [ $this, 'hide_private_files_from_xmlrpc' ] ) ) {
			add_action( 'pre_get_posts', [ $this, 'hide_private_files_from_xmlrpc' ] );
		}
	}

	/**
	 * Leave private downloads out of attachment queries made by an XML-RPC
	 * method, such as `wp.getMediaLibrary`. Added by guard_xmlrpc_media().
	 *
	 * @param \WP_Query $query The WP_Query instance.
	 *
	 * @return void
	 *
	 * @since 1.4.6
	 */
	public function hide_private_files_from_xmlrpc( $query ): void {
		$post_types = (array) $query->get( 'post_type' );

		if ( ! in_array( 'attachment', $post_types, true ) && ! in_array( 'any', $post_types, true ) ) {
			return;
		}

		$meta_query = $query->get( 'meta_query' );
		$hide       = $this->public_only_meta_query();

		// phpcs:ignore WordPressVIPMinimum.Hooks.PreGetPosts.PreGetPosts -- Only hooked during XML-RPC calls, which have no main query.
		$query->set(
			'meta_query',
			empty( $meta_query ) ? $hide : [
				'relation' => 'AND',
				$meta_query,
				$hide,
			]
		);
	}

	/**
	 * Answer `wp.getMediaItem` for a private download with the same error as a
	 * missing item, unless the user can edit it.
	 *
	 * @param array<string, mixed>|\IXR_Error $media_item Prepared media item.
	 * @param \WP_Post                        $attachment Attachment.
	 *
	 * @return array<string, mixed>|\IXR_Error Unchanged item, or an error.
	 *
	 * @since 1.4.6
	 */
	public function hide_private_xmlrpc_media_item( $media_item, $attachment ) {
		if (
			$this->xmlrpc_method !== 'wp.getMediaItem'
			|| ! $attachment instanceof \WP_Post
			|| ! $this->is_private_download( $attachment->ID )
			|| current_user_can( 'edit_post', $attachment->ID )
		) {
			return $media_item;
		}

		// Core's own string, so a private ID can't be told apart from a missing one.
		return new \IXR_Error( 404, __( 'Invalid attachment ID.' ) ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
	}

	/**
	 * Check if media file is in `suremembers-private`
	 *
	 * @param int $id Attachment ID.
	 */
	public function is_private_media( $id ) {
		$attachment_url = wp_get_attachment_url( $id );
		if ( empty( $attachment_url ) ) {
			return false;
		}
		// Match the gated link's path segment, so a normal upload whose file name
		// contains "suremembers-download" isn't made private.
		return strpos( $attachment_url, '/suremembers-download/' );
	}

	/**
	 * Answer a REST request for a single private download with the same 404 as a
	 * missing item, unless the user can edit it. Members read the file through the
	 * gated download link, not through the media endpoint.
	 *
	 * Checks the matched handler instead of the route text, because WordPress
	 * matches REST routes case-insensitively.
	 *
	 * @param mixed                $response Current response, or an error.
	 * @param array<string, mixed> $handler  Matched route handler.
	 * @param \WP_REST_Request     $request  Request.
	 *
	 * @return mixed Unchanged response, or a 404 error.
	 *
	 * @since 1.4.6
	 */
	public function hide_private_rest_item( $response, $handler, $request ) {
		$callback = $handler['callback'] ?? null;

		if (
			is_wp_error( $response )
			|| ! is_array( $callback )
			|| ! ( $callback[0] ?? null ) instanceof \WP_REST_Attachments_Controller
			|| ( $callback[1] ?? '' ) !== 'get_item'
		) {
			return $response;
		}

		$id = absint( $request['id'] );

		if ( ! $this->is_private_download( $id ) || current_user_can( 'edit_post', $id ) ) {
			return $response;
		}

		// Core's own string, so a private ID can't be told apart from a missing one.
		return new \WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.' ), [ 'status' => 404 ] ); // phpcs:ignore WordPress.WP.I18n.MissingArgDomain
	}

	/**
	 * Give no oEmbed data for private downloads.
	 *
	 * @param int $post_id Post ID found for the requested URL.
	 *
	 * @return int Post ID, or 0 for a private download.
	 *
	 * @since 1.4.6
	 */
	public function hide_private_oembed( $post_id ) {
		return $this->is_private_download( absint( $post_id ) ) ? 0 : $post_id;
	}

	/**
	 * Send a private download's attachment page, embed and feed to the gated
	 * download link, which checks access.
	 *
	 * @return void
	 *
	 * @since 1.4.6
	 */
	public function redirect_private_attachment_page(): void {
		$id = get_queried_object_id();

		if ( ! is_attachment() || ! $this->is_private_download( $id ) ) {
			return;
		}

		nocache_headers();
		// Using wp_redirect as the site URL can be on a different host than the home URL.
		wp_redirect( $this->get_private_src( $id ) ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
		exit;
	}

	/**
	 * Add meta data to attachment so WP knows it's private
	 *
	 * @param array<string, mixed> $data metadata array.
	 * @param int                  $id Current Attachment ID.
	 *
	 * @return array<string, mixed> Modified Metadata array.
	 */
	public function private_meta( $data, $id ) {
		if ( $this->is_private_media( $id ) ) {
			update_post_meta( $id, 'suremembers-private-media', true );
			update_post_meta( $id, 'suremembers-attachment-type', 'private' );
		}

		return $data;
	}

	/**
	 * Change media uploader folder only in case of private files
	 *
	 * @param array<string, mixed> $data upload path data.
	 */
	public function media_upload_folder( $data ) {
		// Only admins manage private downloads, so only they can upload into the folder.
		// upload_dir can run before pluggable functions load, when no user is known yet.
		if (
			$this->get_attachment_type() === 'private'
			&& function_exists( 'wp_get_current_user' )
			&& $this->get_listing_type( 'private' ) === 'private'
		) {
			$data['path']   = $data['basedir'] . '/' . $this->private_folder;
			$data['url']    = $data['baseurl'] . '/' . $this->private_folder;
			$data['subdir'] = $this->private_folder;
		}

		return $data;
	}

	/**
	 * If the media is into private folder change response to show
	 *
	 * @param array<string, mixed> $response Gallery label response.
	 *
	 * @return array<string, mixed> Modified array.
	 */
	public function gallery_label( $response ) {
		if ( strpos( $response['url'], $this->private_folder ) !== false ) {
			$response['filename'] = __( 'Private: ', 'suremembers-core' ) . $response['filename'];
		}

		return $response;
	}

	/**
	 * Get Private src URl for the given attachment.
	 *
	 * @param int $id Attachment ID.
	 *
	 * @return string Updated private src URL string.
	 */
	public function get_private_src( $id ) {
		if ( ! function_exists( 'wp_create_nonce' ) ) {
			return '';
		}

		return sprintf( site_url( 'suremembers-download/%s/%d' ), wp_create_nonce( 'suremembers-downloads-user-token' ), $id );
	}

	/**
	 * Adds query vars for rewrites
	 *
	 * @param array<string, mixed> $query_vars Default query variables.
	 *
	 * @return array<string, mixed> Modified query variables.
	 */
	public function add_query_vars( $query_vars ) {
		$query_vars[] = 'suremembers-download-id';
		$query_vars[] = 'suremembers-download-token';
		return $query_vars;
	}

	/**
	 * Add custom rewrite rules
	 *
	 * @param \WP_Rewrite $wp_rewrite WP Rewrite.
	 */
	public function custom_rewrite_rules( $wp_rewrite ) {
		$wp_rewrite->rules = array_merge(
			[ 'suremembers-download/([^/]*)/(\d+)/?$' => 'index.php?suremembers-download-token=$matches[1]&suremembers-download-id=$matches[2]' ],
			$wp_rewrite->rules
		);
	}

	/**
	 * Check whether a user may download a file protected by the given access groups.
	 *
	 * Fails closed: the file must be protected by at least one published access
	 * group. When none exist (the attachment is not referenced by any group, or
	 * every referencing group is trashed/draft/pending), access is denied instead
	 * of falling through the empty-set "unrestricted" default in
	 * check_if_user_has_access(), which would otherwise stream the file to anyone.
	 *
	 * Groups whose expiry date has passed for this user are dropped before the
	 * access check, the same as check_user_has_post_access(). The stored status
	 * stays 'active' until Expiration_Sweep runs, so without this an expired
	 * member could keep downloading until then. This check is read-only: it does
	 * not revoke the access.
	 *
	 * @param array<string, mixed> $access_group_ids Access groups that protect the file.
	 * @param int                  $user_id          User to check. Defaults to the current user.
	 *
	 * @return bool
	 *
	 * @since 1.4.6
	 */
	public static function user_can_download( $access_group_ids, $user_id = 0 ) {
		$user_id = $user_id ? intval( $user_id ) : get_current_user_id();
		if ( ! $user_id ) {
			return false;
		}

		$active_access_groups = Access_Groups::filter_active_access_groups( $access_group_ids );
		$current_groups       = Access_Groups::filter_not_expired_groups( $active_access_groups, $user_id );

		return ! empty( $current_groups ) && Access_Groups::check_if_user_has_access( $current_groups, $user_id );
	}

	/**
	 * Load virtual template to stream video by id
	 */
	public function load_virtual_download_page() {
		$download_id    = intval( get_query_var( 'suremembers-download-id' ) );
		$download_token = strval( get_query_var( 'suremembers-download-token' ) );
		$token          = sanitize_text_field( $download_token );

		if ( $download_id && $token ) {
			$associated_access_groups = Access_Groups::by_download_id( $download_id );

			if ( current_user_can( 'administrator' ) || self::user_can_download( $associated_access_groups ) ) {
				// Load File.
				$attachment = get_attached_file( $download_id );
				if ( is_string( $attachment ) ) {
					$attachment_type = wp_check_filetype( $attachment );

					if ( is_string( $attachment_type['type'] ) ) {
						/**
						 * Start stream to show file.
						 */
						$file_streamer = new Streamer( $attachment, $attachment_type['type'] );
						$file_streamer->start();
					}
				}
			} else {
				$get_priority_id  = Access_Groups::get_priority_id( $associated_access_groups );
				$restriction_meta = get_post_meta( $get_priority_id, SUREMEMBERS_PLAN_RULES, true );
				$restriction_data = is_array( $restriction_meta ) && isset( $restriction_meta['restrict'] ) ? $restriction_meta['restrict'] : [];

				// May be empty when access was denied because no published group protects
				// the download (fail-closed path above); guard against an undefined key.
				$unauthorized_action = is_array( $restriction_data ) && isset( $restriction_data['unauthorized_action'] ) ? $restriction_data['unauthorized_action'] : '';

				switch ( $unauthorized_action ) {
					case 'redirect':
						$redirect_url = Utils::maybe_append_url_params( esc_url( trim( $restriction_data['redirect_url'] ) ) );
						if ( ! empty( $redirect_url ) ) {
							Utils::stop_infinite_redirect( $redirect_url );
							// Using wp_redirect as redirect URL can be external (admin-configured).
							wp_redirect( $redirect_url ); // phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
							exit;
						}
						break;

					case 'preview':
						$url = SUREMEMBERS_CORE_DIR . 'inc/restricted-template.php';
						if ( file_exists( $url ) ) {
							load_template( $url, true, $restriction_data );
							die;
						}
						break;

					default:
						// No explicit unauthorized action to perform — reached on the
						// fail-closed path when no published group protects this download.
						// Return an explicit 403 rather than a blank response so the
						// visitor gets a clear (non-enumerating) message.
						wp_die(
							esc_html__( 'You do not have permission to access this resource.', 'suremembers-core' ),
							esc_html__( 'Access Denied', 'suremembers-core' ),
							[ 'response' => 403 ]
						);
				}
			}
		}
	}

	/**
	 * Replaces attachment link
	 *
	 * @param string $url Current media URL.
	 * @param int    $post_id Attachment ID.
	 *
	 * @return string Modified URL.
	 */
	public function replace_url_link( $url, $post_id ) {
		// Only replace for our folder. Match it as a path segment, so a normal
		// upload whose file name contains the folder name isn't made private.
		if ( ! stristr( $url, '/' . $this->private_folder . '/' ) ) {
			return $url;
		}
		return $this->get_private_src( $post_id );
	}

	/**
	 * Adds the private folder
	 */
	public function add_private_folder() {
		\WP_Filesystem();
		global $wp_filesystem;

		$private_folder_name = apply_filters( 'suremembers_private_folder_name', $this->private_folder );
		$private_folder_path = $this->get_directory_path();

		if ( ! $wp_filesystem->is_dir( $private_folder_path ) ) {
			$private_folder = $this->make_folder( $wp_filesystem, $private_folder_name );
			$this->set_htaccess( $wp_filesystem, $private_folder );
		}

		if ( ! empty( $wp_filesystem->errors->errors ) ) {
			add_action( 'admin_notices', [ $this, 'error_notice' ] );
		}
	}

	/**
	 * Show an error notice if we can't create the private folder.
	 */
	public function error_notice() {
		$class   = 'notice notice-error';
		$message = __( 'Irks! Error when creating a new private folder for private media', 'suremembers-core' );

		printf( '<div class="%1$s"><p>%2$s</p></div>', esc_attr( $class ), esc_html( $message ) );
	}

	/**
	 * Make IP whitelist.
	 *
	 * @return string $url The out URL.
	 */
	public function make_ip_whitelist() {
		$out = '';
		foreach ( $this->allowed_ips as $ip ) {
			$out .= "allow from {$ip} \n";
		}
		return $out;
	}

	/**
	 * Process media files uploads in access groups.
	 */
	public function process_media_files_upload() {
		// Verify nonce.
		if ( ! isset( $_POST['nonce'] ) || ! wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['nonce'] ) ), 'suremembers_uploads_nonce' ) ) {
			wp_send_json_error( [ 'message' => __( 'Security check failed.', 'suremembers-core' ) ] );
		}

		if ( ! current_user_can( 'edit_posts' ) ) {
			wp_send_json_error( [ 'message' => __( 'Current user does not have required permission.', 'suremembers-core' ) ] );
		}

		$upload_files = ! empty( $_FILES ) ? $_FILES : [];

		if ( empty( $upload_files ) ) {
			wp_send_json_error( [ 'message' => __( 'No files found for upload.', 'suremembers-core' ) ] );
		}

		$uploaded_ids = [];

		foreach ( $upload_files as $file ) {
			$new_upload = [
				'name'     => $file['name'],
				'type'     => $file['type'],
				'tmp_name' => $file['tmp_name'],
				'error'    => $file['error'],
				'size'     => $file['size'],
			];

			$_FILES = [ 'upload' => $new_upload ];

			foreach ( $_FILES as $file => $array ) {
				$new_upload = media_handle_upload( $file, 0 );
				if ( \is_wp_error( $new_upload ) ) {
					wp_send_json_error( [ 'message' => $new_upload->get_error_message() ] );
				} else {
					$uploaded_ids[] = $new_upload;
				}
			}
		}
		wp_send_json_success(
			[
				'message'      => __( 'Files uploaded successfully', 'suremembers-core' ),
				'uploaded_ids' => $uploaded_ids,
			]
		);
	}

	/**
	 * Get which files a media listing may show. Only admins can list private
	 * downloads. Any other value means public files only.
	 *
	 * @param mixed $requested Requested type.
	 *
	 * @return string Either 'private' or 'public'.
	 *
	 * @since 1.4.6
	 */
	private function get_listing_type( $requested ): string {
		return $requested === 'private' && current_user_can( 'manage_options' ) ? 'private' : 'public';
	}

	/**
	 * Meta query that leaves out private downloads. A file counts as private if
	 * it has the private flag or sits in the private folder, so a file that lost
	 * its flag (import, migration, failed metadata) is still left out.
	 *
	 * @return array<int|string, mixed> Meta query.
	 *
	 * @since 1.4.6
	 */
	private function public_only_meta_query(): array {
		return [
			'relation' => 'AND',
			[
				'relation' => 'OR',
				[
					'key'     => 'suremembers-private-media',
					'compare' => 'NOT EXISTS',
					'value'   => '', // Ignored by NOT EXISTS.
				],
				[
					'key'   => 'suremembers-private-media',
					'value' => false,
				],
			],
			[
				'relation' => 'OR',
				[
					'key'     => '_wp_attached_file',
					'compare' => 'NOT EXISTS',
				],
				[
					'key'     => '_wp_attached_file',
					'compare' => 'NOT LIKE',
					'value'   => $this->private_folder . '/',
				],
			],
		];
	}

	/**
	 * Check if an attachment is a private download.
	 *
	 * @param int $id Attachment ID.
	 *
	 * @since 1.4.6
	 */
	private function is_private_download( int $id ): bool {
		if ( get_post_type( $id ) !== 'attachment' ) {
			return false;
		}

		return (bool) get_post_meta( $id, 'suremembers-private-media', true ) || $this->is_private_media( $id ) !== false;
	}

	/**
	 * Makes our custom folder in the .htaccess directory
	 *
	 * @param WP_Filesystem_Base $wp_filesystem WordPress Filesystem.
	 * @param string             $folder_name Folder Name.
	 *
	 * @return string Folder Name.
	 */
	private function make_folder( $wp_filesystem, $folder_name ) {
		$wp_upload_dir  = wp_upload_dir();
		$private_folder = trailingslashit( $wp_upload_dir['basedir'] ) . $folder_name;
		$wp_filesystem->mkdir( $private_folder );

		return $private_folder;
	}

	/**
	 * Sets htaccess rules in the new private folder
	 *
	 * @param WP_Filesystem_Base $wp_filesystem WP Filesystem.
	 * @param string             $private_folder folder name.
	 */
	private function set_htaccess( $wp_filesystem, $private_folder ) {
		$file = trailingslashit( $private_folder ) . '.htaccess';
		$wp_filesystem->put_contents( $file, $this->return_htaccess_file_content(), FS_CHMOD_FILE );
	}

	/**
	 * Htaccess configuration
	 *
	 * @return string (heredoc)
	 */
	private function return_htaccess_file_content() {
		$list = $this->make_ip_whitelist();
		return <<<END
# Deny access to everything by default
Order Deny,Allow
deny from all
{$list}
# Deny access to sub directory
<Files subdirectory/*>
	deny from all
	{$list}
</Files>
END;
	}
}
