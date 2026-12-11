<?php
/**
 * Rules Engine.
 *
 * @package suremembers
 *
 * @since 1.0.0
 */

namespace SureMembersCore\Admin;

use SureMembersCore\Inc\Access;
use SureMembersCore\Inc\Access_Groups;
use SureMembersCore\Inc\Restricted;
use SureMembersCore\Inc\Settings;
use SureMembersCore\Inc\Template_Redirect;
use SureMembersCore\Inc\Traits\Get_Instance;
use SureMembersCore\Inc\Utils;

defined( 'ABSPATH' ) || exit;

/**
 * Rules Engine
 *
 * @since 0.0.1
 */
class Rules_Engine {
	use Get_Instance;

	/**
	 * Text that the Latest Posts block prints for a locked post.
	 *
	 * @var string
	 */
	const LATEST_POSTS_LOCKED_TEXT = 'This content is password protected.';

	/**
	 * Read access answers for this request, keyed by "user ID:post ID".
	 *
	 * @var array<string, bool>
	 */
	private $read_access = [];

	/**
	 * How many Latest Posts blocks are rendering right now (they can be nested).
	 *
	 * @var int
	 */
	private $latest_posts_depth = 0;

	/**
	 * Constructor
	 *
	 * @since  0.0.1
	 */
	public function __construct() {
		add_action( 'init', [ $this, 'register_suremembers_post_type' ] );
		add_action( 'wp_ajax_nopriv_suremembers_user_log', [ $this, 'suremembers_user_login' ] );
		add_action( 'wp_ajax_suremembers_user_logout', [ $this, 'suremembers_user_logout' ] );
		add_filter( 'posts_results', [ $this, 'search_result' ], 10, 2 );
		add_filter( 'the_posts', [ $this, 'search_result' ], 10, 2 );

		// Memberships and roles can change during a request (e.g. checkout), so forget the saved answers then.
		$access_change_hooks = [
			'suremembers_user_access_group_granted',
			'suremembers_user_access_group_revoked',
			'suremembers_user_access_group_removed',
			'set_user_role',
			'add_user_role',
			'remove_user_role',
		];

		foreach ( $access_change_hooks as $hook ) {
			add_action( $hook, [ $this, 'reset_read_access' ] );
		}

		// Every query and block that shows content or excerpts goes through these filters.
		add_filter( 'get_the_excerpt', [ $this, 'restricted_excerpt' ], 99, 2 );
		add_filter( 'the_content', [ $this, 'restricted_loop_content' ], 99 );

		// Latest Posts "Full post" reads the raw content and skips the_content, so lock it while that block renders.
		add_filter( 'pre_render_block', [ $this, 'lock_latest_posts' ], PHP_INT_MAX, 2 );
		add_filter( 'render_block_core/latest-posts', [ $this, 'unlock_latest_posts' ] );
		add_action( 'wp_logout', [ $this, 'update_logout_url' ], 1, 1 );
		add_action( 'register_new_user', [ $this, 'grant_access_group' ] );
		add_action( 'user_register', [ $this, 'grant_access_group' ] );

		add_filter( 'login_redirect', [ $this, 'update_login_url' ], 9999999, 3 );
	}

	/**
	 * Registers custom post 'suremembers_access_groups'
	 *
	 * @since 1.0.0
	 */
	public function register_suremembers_post_type() {
		$labels = [
			'name'               => esc_html_x( 'Memberships', 'plan general name', 'suremembers-core' ),
			'menu_name'          => esc_html_x( 'SureMembers', 'plan general name', 'suremembers-core' ),
			'singular_name'      => esc_html_x( 'Membership', 'plan singular name', 'suremembers-core' ),
			'search_items'       => esc_html__( 'Search Memberships', 'suremembers-core' ),
			'all_items'          => esc_html__( 'Memberships', 'suremembers-core' ),
			'edit_item'          => esc_html__( 'Edit Membership', 'suremembers-core' ),
			'view_item'          => esc_html__( 'View Membership', 'suremembers-core' ),
			'add_new'            => esc_html__( 'Add New', 'suremembers-core' ),
			'update_item'        => esc_html__( 'Update Membership', 'suremembers-core' ),
			'add_new_item'       => esc_html__( 'Add New', 'suremembers-core' ),
			'new_item_name'      => esc_html__( 'New Membership Name', 'suremembers-core' ),
			'not_found'          => esc_html__( 'No Membership found', 'suremembers-core' ),
			'not_found_in_trash' => esc_html__( 'No Membership found', 'suremembers-core' ),
		];
		// Ignored in favor of functionality.
		$logo = file_get_contents( SUREMEMBERS_CORE_DIR . 'admin/assets/images/admin-icon.svg' ); //phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents

		$args = [
			'labels'              => $labels,
			'show_in_menu'        => true,
			'public'              => false,
			'publicly_queryable'  => false,
			'show_ui'             => true,
			'query_var'           => true,
			'can_export'          => true,
			'show_in_admin_bar'   => true,
			'exclude_from_search' => true,
			'has_archive'         => false,
			'rewrite'             => false,
			'supports'            => [ 'title', 'thumbnail', 'slug' ],
			'capability_type'     => 'post',
			'menu_position'       => 31,
		];

		if ( $logo ) {
			// Ignored in the favor of functionality.
			$args['menu_icon'] = 'data:image/svg+xml;base64,' . base64_encode( $logo ); //phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		}

		register_post_type( SUREMEMBERS_POST_TYPE, $args );

		$this->register_suremembers_post_status();
	}
	/**
	 * User login action.
	 *
	 * @since 1.1.0
	 */
	public function suremembers_user_login() {
		if ( ! isset( $_POST['login-nonce'] ) || ! wp_verify_nonce( sanitize_text_field( $_POST['login-nonce'] ), 'suremembers_user_login' ) ) {
			$message = [
				'message' => __( 'Something wrong is happening..', 'suremembers-core' ),
			];
			wp_send_json_error( [ 'result' => $message ] );
		}

		// Check if Simple Turnstile plugin is active.
		if ( ! function_exists( 'is_plugin_active' ) ) {
			include_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		$simple_turnstile_active = is_plugin_active( 'simple-cloudflare-turnstile/simple-cloudflare-turnstile.php' );

		// Only verify our Turnstile if Simple Turnstile is NOT active.
		$login_page_settings = Settings::get_setting( SUREMEMBERS_LOGIN_FORM_SETTINGS );
		if ( isset( $login_page_settings['enable_turnstile'] ) && $login_page_settings['enable_turnstile'] && ! $simple_turnstile_active ) {
			$secret_key = $login_page_settings['turnstile_secret_key'] ?? '';

			if ( ! empty( $secret_key ) ) {
				$turnstile_response = isset( $_POST['cf-turnstile-response'] ) ? sanitize_text_field( $_POST['cf-turnstile-response'] ) : '';

				if ( empty( $turnstile_response ) ) {
					$message['message'] = __( 'Please complete the Turnstile verification.', 'suremembers-core' );
					wp_send_json_error( [ 'result' => $message ] );
				}

				// Verify with Cloudflare.
				$remote_ip = '';
                // phpcs:disable WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__
				if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
					$remote_ip = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
					// Validate IP address format.
					if ( ! filter_var( $remote_ip, FILTER_VALIDATE_IP ) ) {
						$remote_ip = '';
					}
				}
                // phpcs:enable WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__

				$response = wp_remote_post(
					'https://challenges.cloudflare.com/turnstile/v0/siteverify',
					[
						'body' => [
							'secret'   => $secret_key,
							'response' => $turnstile_response,
							'remoteip' => $remote_ip,
						],
					]
				);

				if ( is_wp_error( $response ) ) {
					$message['message'] = __( 'Unable to verify Turnstile. Please try again.', 'suremembers-core' );
					wp_send_json_error( [ 'result' => $message ] );
				}

				$result = json_decode( wp_remote_retrieve_body( $response ), true );

				if ( ! isset( $result['success'] ) || ! $result['success'] ) {
					$message['message'] = __( 'Turnstile verification failed. Please try again.', 'suremembers-core' );
					wp_send_json_error( [ 'result' => $message ] );
				}
			}
		}

		// When empty username or pwd.
		if ( empty( $_POST['pwd'] ) || empty( $_POST['user_name'] ) ) {
			$message['message'] = __( 'Something wrong is happening..', 'suremembers-core' );
			if ( empty( $_POST['pwd'] ) ) {
				$message['pwd'] = __( 'The password field is empty.', 'suremembers-core' );
			}
			if ( empty( $_POST['user_name'] ) ) {
				$message['user_name'] = __( 'The username field is empty.', 'suremembers-core' );
			}
			wp_send_json_error( [ 'result' => $message ] );
		}

		$username = sanitize_text_field( $_POST['user_name'] );
		// Passwords must not be passed through sanitize_text_field(); doing so strips valid characters (whitespace, control chars). wp_unslash() is sufficient before handing to wp_signon().
		$password   = isset( $_POST['pwd'] ) ? wp_unslash( $_POST['pwd'] ) : ''; //phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized
		$rememberme = ! empty( $_POST['rememberme'] ) ? sanitize_text_field( $_POST['rememberme'] ) : '';

		// Reject early when this IP has exceeded the failed-login threshold. This gives
		// the unauthenticated AJAX login vector the same brute-force resistance expected
		// on wp-login.php, since WAF/hide-login/rate-limit rules scoped to wp-login.php
		// do not cover admin-ajax.php.
		if ( $this->is_login_locked_out() ) {
			wp_send_json_error( [ 'result' => [ 'message' => __( 'Too many failed login attempts. Please try again later.', 'suremembers-core' ) ] ] );
		}

		$user_data = wp_signon(
			[
				'user_login'    => $username,
				'user_password' => $password,
				'remember'      => $rememberme === 'forever' ? true : false,
			],
			is_ssl()
		);

		if ( is_wp_error( $user_data ) ) {
			// Return a single generic message for all credential errors so the response
			// cannot be used to tell whether a given username/email exists on the site
			// (user enumeration). Non-credential errors keep their specific message.
			$credential_error_codes = [ 'invalid_email', 'invalid_username', 'incorrect_password', 'incorrect_password_email', 'invalidcombo', 'authentication_failed' ];
			if ( array_intersect( $user_data->get_error_codes(), $credential_error_codes ) ) {
				$message = __( 'The username or password you entered is incorrect. Please try again.', 'suremembers-core' );
			} else {
				$message = $user_data->get_error_message();
			}

			// Fire the standard failed-login hook so brute-force/lockout plugins that
			// harden wp-login.php also observe attempts against this AJAX endpoint.
			do_action( 'wp_login_failed', $username, $user_data );

			$this->register_failed_login_attempt();
			wp_send_json_error( [ 'result' => [ 'message' => $message ] ] );
		} else {
			$this->clear_failed_login_attempts();
			wp_set_current_user( $user_data->ID, $username );
			do_action( 'wp_login', $user_data->user_login, $user_data );
			wp_send_json_success();
		}
	}

	/**
	 * Build the transient key used to throttle failed logins for the caller's IP.
	 *
	 * Uses REMOTE_ADDR only (never client-supplied forwarding headers, which are
	 * spoofable). Requests without a valid IP share a single fallback bucket.
	 *
	 * @since 1.4.1
	 *
	 * @return string Transient key.
	 */
	private function get_login_lock_key() {
		$remote_ip = '';
		// phpcs:disable WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__
		if ( ! empty( $_SERVER['REMOTE_ADDR'] ) ) {
			$candidate = sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) );
			if ( filter_var( $candidate, FILTER_VALIDATE_IP ) ) {
				$remote_ip = $candidate;
			}
		}
		// phpcs:enable WordPressVIPMinimum.Variables.ServerVariables.UserControlledHeaders, WordPressVIPMinimum.Variables.RestrictedVariables.cache_constraints___SERVER__REMOTE_ADDR__

		return 'suremembers_login_attempts_' . md5( 'no-ip' === $remote_ip || '' === $remote_ip ? 'no-ip' : $remote_ip );
	}

	/**
	 * Whether the caller's IP has exceeded the failed-login threshold.
	 *
	 * @since 1.4.1
	 *
	 * @return bool True when the caller is currently locked out.
	 */
	private function is_login_locked_out() {
		$max_attempts = (int) apply_filters( 'suremembers_login_max_attempts', 10 );
		$attempts     = (int) get_transient( $this->get_login_lock_key() );
		return $attempts >= $max_attempts;
	}

	/**
	 * Increment the failed-login counter for the caller's IP within a rolling window.
	 *
	 * @since 1.4.1
	 *
	 * @return void
	 */
	private function register_failed_login_attempt() {
		$window   = (int) apply_filters( 'suremembers_login_lockout_window', 15 * MINUTE_IN_SECONDS );
		$key      = $this->get_login_lock_key();
		$attempts = (int) get_transient( $key );
		set_transient( $key, $attempts + 1, $window );
	}

	/**
	 * Clear the failed-login counter after a successful authentication.
	 *
	 * @since 1.4.1
	 *
	 * @return void
	 */
	private function clear_failed_login_attempts() {
		delete_transient( $this->get_login_lock_key() );
	}

	/**
	 * User Logout action.
	 *
	 * @since 1.9.4
	 */
	public function suremembers_user_logout() {
		// Verify the nonce for security purpose.
		if ( ! isset( $_POST['logout_nonce'] ) || ! wp_verify_nonce( sanitize_text_field( $_POST['logout_nonce'] ), 'suremembers_user_logout' ) ) {
			$message = [
				'message' => __( 'Something wrong is happening..', 'suremembers-core' ),
			];
			wp_send_json_error( [ 'result' => $message ] );
		}

		$is_logout_success = wp_logout();

		if ( is_wp_error( $is_logout_success ) ) {
			wp_send_json_error( [ 'result' => [ 'message' => __( 'Something went wrong. Reload the page and try again.', 'suremembers-core' ) ] ] );
		} else {
			wp_send_json_success();
		}
	}

	/**
	 * Returns filtered posts for search results
	 *
	 * @param array<string, mixed> $posts list of posts.
	 * @param \WP_Query|null       $query the query that returned the posts.
	 *
	 * @return array<string, mixed>
	 *
	 * @since 1.2.0
	 */
	public function search_result( $posts, $query = null ) {
		if ( function_exists( 'is_user_logged_in' ) ) {
			// un-restricting everything for site admins.
			if ( is_user_logged_in() && current_user_can( 'administrator' ) ) {
				return $posts;
			}
		}

		if ( apply_filters( 'suremembers_restrict_post_in_loop', $this->should_restrict_post_in_loop( $query ), $query ) ) {
			return $this->unrestricted_posts( $posts );
		}

		return $posts;
	}

	/**
	 * Should restrict the post content in loop
	 *
	 * @param \WP_Query|null $query the query that returned the posts.
	 *
	 * @since 1.5.0
	 */
	public function should_restrict_post_in_loop( $query = null ) {
		// Feeds, archives and the blog page list full posts, so restricted content must always be hidden there.
		// Checked on the_posts, because WordPress adds sticky posts to the blog page after posts_results.
		if ( 'the_posts' === current_filter() ) {
			return $query instanceof \WP_Query && ! is_admin() && $query->is_main_query() && ( $query->is_feed() || $query->is_archive() || $query->is_home() );
		}

		$admin_settings = Settings::get_setting( SUREMEMBERS_ADMIN_SETTINGS );
		if ( ! empty( $admin_settings['enable_search_restriction'] ) && is_search() ) {
			return true;
		}
		return false;
	}

	/**
	 * Returns unrestricted posts for current user.
	 *
	 * @param array<string, mixed> $posts list of posts.
	 *
	 * @return array<string, mixed>
	 *
	 * @since 1.2.0
	 */
	public function unrestricted_posts( $posts ) {
		if ( empty( $posts ) || ! is_array( $posts ) ) {
			return $posts;
		}

		$response = [];

		foreach ( $posts as $post ) {
			if ( $this->has_read_access( $post ) ) {
				$response[] = $post;
				continue;
			}

			if ( apply_filters( 'suremembers_show_restricted_post_in_loop', true ) ) {
				$post->post_content = $this->loop_message();
				$post->post_excerpt = '';

				$response[] = $post;
			}
		}

		return $response;
	}

	/**
	 * Whether the current user may read a post's content under its memberships.
	 *
	 * @param \WP_Post $post the post to check.
	 *
	 * @return bool
	 *
	 * @since 1.4.4
	 */
	private function has_read_access( $post ) {
		$user_id   = get_current_user_id();
		$cache_key = $user_id . ':' . $post->ID;

		if ( isset( $this->read_access[ $cache_key ] ) ) {
			return $this->read_access[ $cache_key ];
		}

		// Without published memberships nothing is restricted, so skip the membership queries.
		if ( empty( wp_count_posts( SUREMEMBERS_POST_TYPE )->publish ) ) {
			return true;
		}

		$option = [
			'include'           => SUREMEMBERS_PLAN_INCLUDE,
			'exclusion'         => SUREMEMBERS_PLAN_EXCLUDE,
			'priority'          => SUREMEMBERS_PLAN_PRIORITY,
			'current_post_id'   => absint( $post->ID ),
			'current_post_type' => $post->post_type,
			'current_page_type' => 'is_singular',
			'match_post_url'    => true,
		];

		$access_groups = Restricted::by_access_groups( SUREMEMBERS_POST_TYPE, $option );
		$can_read      = true;

		if ( ! empty( $access_groups[ SUREMEMBERS_POST_TYPE ] ) ) {
			// Same order as the single post check: role-based access first, then access group meta.
			$template_redirect = Template_Redirect::get_instance();
			$has_role_access   = empty( get_user_meta( $user_id, SUREMEMBERS_USER_META, true ) ) && $template_redirect instanceof Template_Redirect && $template_redirect->provide_access_by_user_role( $user_id, $access_groups );

			// Memberships that ran out give no access, even before the expiry job revokes them (read-only, no revoke here).
			// Role-based access has no drip. Membership access waits for the drip date, the same as on the single post.
			$has_member_access = Access_Groups::check_user_has_post_access( $post->ID, $access_groups ) && ! $this->is_dripping( $post, $access_groups[ SUREMEMBERS_POST_TYPE ], $user_id );

			$can_read = $has_role_access || $has_member_access;
		}

		$this->read_access[ $cache_key ] = $can_read;

		return $can_read;
	}

	/**
	 * Whether the current member still waits for a post's drip date (premium plugin feature).
	 *
	 * The first active membership decides, the same as on the single post.
	 *
	 * @param \WP_Post                 $post    the post to check.
	 * @param array<int|string, mixed> $groups  the memberships that restrict the post, by ID.
	 * @param int                      $user_id the current user.
	 *
	 * @return bool
	 *
	 * @since 1.4.4
	 */
	private function is_dripping( $post, $groups, $user_id ) {
		// The premium plugin replaces this class with its own, which knows the drip rules. SureMembers Core alone has no drip.
		$drip_check = [ '\SureMembers\Inc\Access_Groups', 'check_is_post_is_dripping' ];

		if ( ! is_callable( $drip_check ) ) {
			return false;
		}

		$user_groups = get_user_meta( $user_id, SUREMEMBERS_USER_META, true );

		foreach ( array_intersect( array_keys( $groups ), is_array( $user_groups ) ? $user_groups : [] ) as $group_id ) {
			$group_id = (int) $group_id;

			// Expired memberships are skipped here, so the premium check below never revokes one (lists stay read-only).
			if ( ! Access_Groups::check_plan_active( $user_id, $group_id ) || Access_Groups::is_expired( $group_id, $user_id ) ) {
				continue;
			}

			$drip        = call_user_func( $drip_check, $post->ID, [ SUREMEMBERS_POST_TYPE => [ $group_id => $groups[ $group_id ] ] ], $user_id );
			$is_dripping = is_array( $drip ) && ! empty( $drip['status'] );

			/**
			 * Filters whether a member still waits for a post's drip date, for content shown in lists.
			 *
			 * @param bool     $is_dripping whether the drip date has not come yet.
			 * @param \WP_Post $post        the post being checked.
			 * @param int      $group_id    the membership that gives the member access.
			 * @param int      $user_id     the member.
			 *
			 * @since 1.4.4
			 */
			return (bool) apply_filters( 'suremembers_is_post_dripping', $is_dripping, $post, $group_id, $user_id );
		}

		return false;
	}

	/**
	 * Forgets the saved read access answers, after the user or their memberships change.
	 *
	 * @return void
	 *
	 * @since 1.4.4
	 */
	public function reset_read_access() {
		$this->read_access = [];
	}

	/**
	 * Whether a post's content must be hidden from the current visitor.
	 *
	 * @param \WP_Post|int|null $post the post to check, the global post when empty.
	 *
	 * @return bool
	 *
	 * @since 1.4.4
	 */
	public function is_post_locked( $post = null ) {
		$post = get_post( $post );

		if ( ! $post instanceof \WP_Post ) {
			return false;
		}

		// Admins see everything. wp-admin screens, cron jobs and WP-CLI are not a visitor viewing the site,
		// e.g. scheduled emails that already check each recipient's access.
		if ( current_user_can( 'administrator' ) || ( is_admin() && ! wp_doing_ajax() ) || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}

		return ! $this->has_read_access( $post );
	}

	/**
	 * Locks restricted posts through the core password gate while a Latest Posts block renders.
	 *
	 * The gate is scoped to this block, so other code that asks post_password_required() is not changed.
	 *
	 * @param string|null          $pre_render   the pre-rendered content, null to render normally.
	 * @param array<string, mixed> $parsed_block the block being rendered.
	 *
	 * @return string|null
	 *
	 * @since 1.4.4
	 */
	public function lock_latest_posts( $pre_render, $parsed_block ) {
		if ( null !== $pre_render || ( $parsed_block['blockName'] ?? '' ) !== 'core/latest-posts' ) {
			return $pre_render;
		}

		if ( 0 === $this->latest_posts_depth++ ) {
			add_filter( 'post_password_required', [ $this, 'lock_restricted_post' ], 10, 2 );
			add_filter( 'gettext_default', [ $this, 'latest_posts_locked_text' ], 10, 2 );
		}

		return $pre_render;
	}

	/**
	 * Removes the Latest Posts lock once the block has rendered.
	 *
	 * @param string $block_content the rendered block.
	 *
	 * @return string
	 *
	 * @since 1.4.4
	 */
	public function unlock_latest_posts( $block_content ) {
		if ( $this->latest_posts_depth > 0 && 0 === --$this->latest_posts_depth ) {
			remove_filter( 'post_password_required', [ $this, 'lock_restricted_post' ], 10 );
			remove_filter( 'gettext_default', [ $this, 'latest_posts_locked_text' ], 10 );
		}

		return $block_content;
	}

	/**
	 * Marks a restricted post as locked for the core password gate.
	 *
	 * @param bool              $required whether the post already needs a password.
	 * @param \WP_Post|int|null $post     the post being checked.
	 *
	 * @return bool
	 *
	 * @since 1.4.4
	 */
	public function lock_restricted_post( $required, $post = null ) {
		return $required || $this->is_post_locked( $post );
	}

	/**
	 * Shows the loop message instead of the Latest Posts "password protected" text for restricted posts.
	 *
	 * @param string $translation the translated text.
	 * @param string $text        the original text.
	 *
	 * @return string
	 *
	 * @since 1.4.4
	 */
	public function latest_posts_locked_text( $translation, $text ) {
		if ( self::LATEST_POSTS_LOCKED_TEXT !== $text ) {
			return $translation;
		}

		// Real password-protected posts keep the core text.
		$post = get_post();
		return $post instanceof \WP_Post && '' === $post->post_password && $this->is_post_locked( $post ) ? $this->loop_message() : $translation;
	}

	/**
	 * Message shown in place of restricted content in lists.
	 *
	 * @return string
	 *
	 * @since 1.4.3
	 */
	private function loop_message() {
		$loop_content = Settings::get_custom_content_data( 'loop_content' );
		return ! empty( $loop_content['value'] ) ? sanitize_text_field( $loop_content['value'] ) : $loop_content['default'];
	}

	/**
	 * Hides the excerpt of a restricted post, wherever it is loaded.
	 *
	 * @param string            $excerpt the post excerpt.
	 * @param \WP_Post|int|null $post    the post the excerpt belongs to.
	 *
	 * @return string
	 *
	 * @since 1.4.3
	 */
	public function restricted_excerpt( $excerpt, $post = null ) {
		return $this->is_post_locked( $post ) ? $this->loop_message() : $excerpt;
	}

	/**
	 * Hides the content of a restricted post, also when a builder or theme filters the raw content directly.
	 *
	 * @param string $content the post content.
	 *
	 * @return string
	 *
	 * @since 1.4.3
	 */
	public function restricted_loop_content( $content ) {
		$post = get_post();

		// The single post view already swapped this post's content for the membership message.
		// Only the flag set on this post object counts: WP_Post would also read it from post meta (a custom field).
		if ( $post instanceof \WP_Post && property_exists( $post, 'suremembers_content_restricted' ) && ! empty( $post->suremembers_content_restricted ) ) {
			return $content;
		}

		return $this->is_post_locked( $post ) ? wpautop( $this->loop_message() ) : $content;
	}

	/**
	 * Redirect to login url
	 *
	 * @param string $login_url current login url.
	 * @param string $requested_to requested to url.
	 * @param object $user logged in user.
	 *
	 * @since 1.3.0
	 */
	public function update_login_url( $login_url, $requested_to, $user ) {
		if ( ! is_wp_error( $user ) ) {
			if ( ! empty( $user->roles ) && is_array( $user->roles ) && in_array( 'administrator', $user->roles, true ) ) {
				return admin_url();
			}
		}

		$rules = Settings::get_setting( SUREMEMBERS_REDIRECT_RULES );
		if ( ! empty( $rules['login_redirect'] ) && apply_filters( 'suremembers_restrict_login_redirect', true, $requested_to ) ) {
			$login_url = esc_url( $rules['login_redirect'] );
		}

		return esc_url( apply_filters( 'suremembers_restrict_login_redirect_url', $login_url, $requested_to ) );
	}

	/**
	 * Updates logout url
	 *
	 * @param int $user_id logged out user id.
	 *
	 * @since 1.3.0
	 */
	public function update_logout_url( $user_id ) {
		$user = get_user_by( 'ID', $user_id );
		if ( ! empty( $user->roles ) && is_array( $user->roles ) && in_array( 'administrator', $user->roles, true ) ) {
			return;
		}
		$rules = Settings::get_setting( SUREMEMBERS_REDIRECT_RULES );
		if ( ! empty( $rules['logout_redirect'] ) ) {
			$logout_url = esc_url( $rules['logout_redirect'] );
			// Ignored in the favor of functionality as we might get data from user that mighnt not pass through wp_safe_redirect.
			wp_redirect( $logout_url ); //phpcs:ignore WordPress.Security.SafeRedirect.wp_redirect_wp_redirect
			exit;
		}
	}

	/**
	 * Adds assigned roles to new registered member
	 *
	 * @param int $user_id new registered user id.
	 *
	 * @since 1.4.0
	 */
	public function grant_access_group( $user_id ) {
		if ( empty( $user_id ) ) {
			return;
		}

		$settings = Settings::get_setting( SUREMEMBERS_ADMIN_SETTINGS );
		if ( empty( $settings['registration_access_group'] ) ) {
			return;
		}

		$access_group_ids = Utils::sanitize_recursively( 'absint', $settings['registration_access_group'] );
		if ( empty( $access_group_ids ) ) {
			return;
		}

		Access::grant( $user_id, $access_group_ids );
	}

	/**
	 * Registers a custom post status for archived suremembers posts
	 *
	 * @since 1.0.0
	 */
	private function register_suremembers_post_status() {
		$args = [
			'label'                     => esc_html_x( 'Archive', 'suremembers archive post label', 'suremembers-core' ),
			/* Translators: post count*/
			'label_count'               => _n_noop( 'Archive <span class="count">(%s)</span>', 'Archive <span class="count">(%s)</span>', 'suremembers-core' ),
			'public'                    => true,
			'show_in_admin_status_list' => true,

		];

		register_post_status( SUREMEMBERS_ARCHIVE, $args );
	}
}
