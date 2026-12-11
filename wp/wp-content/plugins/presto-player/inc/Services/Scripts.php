<?php
/**
 * Scripts Service for Presto Player.
 *
 * This file contains the Scripts class which handles registration and enqueuing of scripts and styles.
 *
 * @package PrestoPlayer
 * @subpackage Services
 */

namespace PrestoPlayer\Services;

use PrestoPlayer\Plugin;
use PrestoPlayer\Models\Block;
use PrestoPlayer\Models\Setting;
use PrestoPlayer\Pro\Services\API\RestBunnyTranscriptionController;
use PrestoPlayer\Services\License\License;

/**
 * Scripts class for handling script and style registration and enqueuing.
 */
class Scripts {

	/**
	 * Register scripts used throughout the plugin.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'enqueue_block_assets', array( $this, 'registerPrestoComponents' ) );
		add_action( 'init', array( $this, 'registerPrestoComponents' ) );
		add_filter( 'script_loader_tag', array( $this, 'prestoComponentsTag' ), 10, 3 );

		// block assets.
		add_action( 'enqueue_block_editor_assets', array( $this, 'blockEditorAssets' ) );
		add_action( 'enqueue_block_assets', array( $this, 'blockAssets' ) );
		add_filter( 'block_editor_settings_all', array( $this, 'iframeCdnFix' ) );

		// learndash.
		add_action( 'admin_enqueue_scripts', array( $this, 'learndashAdminScripts' ) );

		// elementor editor scripts.
		add_action( 'elementor/frontend/before_enqueue_scripts', array( $this, 'elementorPreviewScripts' ) );
		add_action( 'elementor/frontend/before_enqueue_scripts', array( $this, 'blockAssets' ) );

		add_action( 'after_setup_theme', array( $this, 'addAppearanceToolsSupport' ), 99999 );

		// custom template styles.
		add_action( 'wp_enqueue_scripts', array( $this, 'presto_player_custom_template_styles' ) );

		add_action( 'wp_enqueue_scripts', array( $this, 'registerPopupScript' ) );
	}

	/**
	 * Add support for Appearance Tools.
	 *
	 * @return void
	 */
	public function addAppearanceToolsSupport() {
		add_theme_support( 'appearance-tools' );
		add_theme_support( 'border' );
	}

	/**
	 * Enqueue LearnDash admin scripts.
	 *
	 * @param string $hook_suffix The current admin page.
	 * @return void
	 */
	public function learndashAdminScripts( $hook_suffix ) {
		global $post_type;

		// must be on learndash page.
		if ( ! in_array( $post_type, array( 'sfwd-lessons', 'sfwd-topic' ), true ) ) {
			return;
		}

		// must be on new post page.
		if ( ! in_array( $hook_suffix, array( 'post.php', 'post-new.php' ), true ) ) {
			return;
		}

		$assets = include trailingslashit( PRESTO_PLAYER_PLUGIN_DIR ) . 'dist/learndash.asset.php';
		wp_enqueue_script(
			'surecart/learndash/admin',
			trailingslashit( PRESTO_PLAYER_PLUGIN_URL ) . 'dist/learndash.js',
			array_merge( array( 'jquery' ), $assets['dependencies'] ),
			$assets['version'],
			true
		);
	}

	/**
	 * Add a type="module" to our components tag to lazy load them.
	 *
	 * Modifies the <script> element in place instead of rebuilding $tag from
	 * scratch, so any translation block or inline script core has already
	 * attached to this handle (via the script_loader_tag filter chain) is
	 * preserved rather than silently dropped.
	 *
	 * @param string $tag    The <script> tag for the enqueued script.
	 * @param string $handle The script's registered handle.
	 * @param string $source The script's source URL.
	 * @return string The modified script tag.
	 */
	public function prestoComponentsTag( $tag, $handle, $source ) {
		if ( 'presto-components' !== $handle ) {
			return $tag;
		}

		// $source arrives esc_url()'d, so "&" and "'" are entity-encoded, while the
		// tag processor hands back decoded attribute values — compare like for like.
		$decoded_source = html_entity_decode( $source, ENT_QUOTES, 'UTF-8' );

		$processor = new \WP_HTML_Tag_Processor( $tag );
		if ( ! $this->seekComponentsScript( $processor, $decoded_source ) ) {
			return $tag;
		}

		$processor->set_attribute( 'type', 'module' );
		$processor->set_attribute( 'defer', true );

		return $processor->get_updated_html();
	}

	/**
	 * Leave the processor sitting on the handle's own <script> element.
	 *
	 * Prefers an exact src match, then the tag carrying id="presto-components-js"
	 * (WordPress always stamps it, so the tag stays identifiable when a filter at a
	 * lower priority rewrote or stripped src — delay-JS style src -> data-src), then
	 * the first src-bearing tag.
	 *
	 * @param \WP_HTML_Tag_Processor $processor      Processor over the filtered tag.
	 * @param string                 $decoded_source The script's source URL, decoded.
	 * @return bool Whether a tag to modify was found.
	 */
	private function seekComponentsScript( $processor, $decoded_source ) {
		$fallback = '';

		while ( $processor->next_tag( array( 'tag_name' => 'script' ) ) ) {
			$src = $processor->get_attribute( 'src' );

			if ( $src === $decoded_source ) {
				return true;
			}

			if ( 'presto-components-js' === $processor->get_attribute( 'id' ) ) {
				$processor->set_bookmark( 'presto_components_tag' );
				$fallback = 'id';
				continue;
			}

			if ( '' === $fallback && null !== $src ) {
				$processor->set_bookmark( 'presto_components_tag' );
				$fallback = 'src';
			}
		}

		if ( '' === $fallback ) {
			return false;
		}

		$processor->seek( 'presto_components_tag' );
		return true;
	}

	/**
	 * Register our components.
	 *
	 * @return void
	 */
	public function registerPrestoComponents() {

		$file = is_admin() || ! Setting::get( 'performance', 'module_enabled' ) ? 'src/player/player-static.js' : 'dist/components/web-components/web-components.esm.js';

		wp_register_script(
			'hls.js',
			PRESTO_PLAYER_PLUGIN_URL . 'src/libraries/hls.min.js',
			array(),
			'1.4.8',
			true
		);

		$deps = array(
			'jquery',
			'wp-hooks',
			'wp-i18n',
		);

		if ( is_admin() ) {
			$deps[] = 'hls.js';
		}

		wp_register_script(
			'presto-components',
			PRESTO_PLAYER_PLUGIN_URL . $file,
			$deps,
			filemtime( PRESTO_PLAYER_PLUGIN_DIR . $file ),
			true
		);

		wp_localize_script(
			'presto-components',
			'prestoComponents',
			array(
				'url' => PRESTO_PLAYER_PLUGIN_URL . 'dist/components/web-components/web-components.esm.js?ver=' . filemtime( PRESTO_PLAYER_PLUGIN_DIR . 'dist/components/web-components/web-components.esm.js' ),
			)
		);

		// No wp_set_script_translations for presto-components: the player bundle
		// has no wp.i18n calls — its UI strings arrive already-translated via the
		// localized geti18n() payload below.
		wp_localize_script(
			'presto-components',
			'prestoPlayer',
			apply_filters(
				'presto-settings-block-js-options',
				array(
					'plugin_url'          => esc_url_raw( trailingslashit( PRESTO_PLAYER_PLUGIN_URL ) ),
					'logged_in'           => is_user_logged_in(),
					'root'                => esc_url_raw( get_rest_url() ),
					'nonce'               => wp_create_nonce( 'wp_rest' ),
					'ajaxurl'             => admin_url( 'admin-ajax.php' ),
					'isAdmin'             => is_admin(),
					'isSetup'             => array(
						'bunny' => false,
					),
					'proVersion'          => Plugin::proVersion(),
					'isPremium'           => Plugin::isPro(),
					'isProPluginActive'   => class_exists( '\PrestoPlayer\Pro\Plugin' ),
					'hasLicenseKey'       => License::hasKey(),
					'dashboardUrl'        => admin_url( 'admin.php?page=presto-dashboard' ),
					'wpVersionString'     => 'wp/v2/',
					'prestoVersionString' => 'presto-player/v1/',
					'debug'               => defined( 'SCRIPT_DEBUG' ) && SCRIPT_DEBUG,
					'debug_navigator'     => defined( 'PRESTO_DEBUG_NAVIGATOR' ) && PRESTO_DEBUG_NAVIGATOR,
					'i18n'                => Translation::geti18n(),
					'trackViews'          => apply_filters( 'presto_player_daily_views_enabled', true ),
				)
			)
		);
	}

	/**
	 * Elementor scripts (needed speifically on preview pages).
	 *
	 * @return void
	 */
	public function elementorPreviewScripts() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only preview-context detection; no state change.
		if ( ! isset( $_GET['elementor-preview'] ) ) {
			return;
		}

		$assets = include trailingslashit( PRESTO_PLAYER_PLUGIN_DIR ) . 'dist/elementor.asset.php';
		wp_enqueue_script(
			'surecart/elementor',
			trailingslashit( PRESTO_PLAYER_PLUGIN_URL ) . 'dist/elementor.js',
			array_merge( array( 'jquery', 'hls.js' ), $assets['dependencies'] ),
			$assets['version'],
			true
		);

		wp_localize_script(
			'surecart/elementor',
			'prestoEditorData',
			array(
				'proVersion'      => Plugin::proVersion(),
				'isPremium'       => Plugin::isPro(),
				'root'            => esc_url_raw( get_rest_url() ),
				'nonce'           => wp_create_nonce( 'wp_rest' ),
				'wpVersionString' => 'wp/v2/',
				'siteURL'         => esc_url_raw( untrailingslashit( get_site_url( get_current_blog_id() ) ) ),
			)
		);
	}

	/**
	 * Block Editor Assets.
	 *
	 * @return void
	 */
	public function blockEditorAssets() {
		if ( ! is_admin() ) {
			return;
		}

		$assets = include trailingslashit( PRESTO_PLAYER_PLUGIN_DIR ) . 'dist/blocks.asset.php';
		wp_enqueue_script(
			'surecart/blocks/admin',
			trailingslashit( PRESTO_PLAYER_PLUGIN_URL ) . 'dist/blocks.js',
			array_merge( array( 'presto-components', 'hls.js', 'regenerator-runtime' ), $assets['dependencies'] ),
			$assets['version'],
			true
		);
		wp_localize_script(
			'surecart/blocks/admin',
			'prestoPlayer',
			apply_filters(
				'presto_player_admin_script_options',
				array(
					'plugin_url'            => esc_url_raw( trailingslashit( PRESTO_PLAYER_PLUGIN_URL ) ),
					'root'                  => esc_url_raw( get_rest_url() ),
					'nonce'                 => wp_create_nonce( 'wp_rest' ),
					'ajaxurl'               => admin_url( 'admin-ajax.php' ),
					'isAdmin'               => is_admin(),
					'proVersion'            => Plugin::proVersion(),
					'isPremium'             => Plugin::isPro(),
					'isProPluginActive'     => class_exists( '\PrestoPlayer\Pro\Plugin' ),
					'hasLicenseKey'         => License::hasKey(),
					'dashboardUrl'          => admin_url( 'admin.php?page=presto-dashboard' ),
					'hasRequiredProVersion' => array(
						'popups' => Plugin::hasRequiredProVersion( 'popups' ),
					),
					'isSetup'               => array(
						'bunny' => false,
					),
					'wpVersionString'       => 'wp/v2/',
					'prestoVersionString'   => 'presto-player/v1/',
					'defaults'              => array(
						'color' => Setting::getDefaultColor(),
					),
					'i18n'                  => Translation::geti18n(),
				)
			)
		);

		wp_set_script_translations( 'surecart/blocks/admin', 'presto-player', PRESTO_PLAYER_PLUGIN_DIR . 'languages' );

		wp_localize_script( 'surecart/blocks/admin', 'scIcons', array( 'path' => esc_url_raw( plugin_dir_url( PRESTO_PLAYER_PLUGIN_FILE ) . 'dist/icon-assets' ) ) );

		// Get transcription endpoints if available (Pro feature).
		$transcription_endpoints = array();
		if ( class_exists( RestBunnyTranscriptionController::class ) ) {
			$transcription_endpoints = array(
				'captions'      => RestBunnyTranscriptionController::get_captions_path(),
				'transcribe'    => RestBunnyTranscriptionController::get_transcribe_path(),
				'deleteCaption' => RestBunnyTranscriptionController::get_delete_caption_path(),
				'clearCache'    => RestBunnyTranscriptionController::get_clear_cache_path(),
			);
		}

		wp_localize_script(
			'surecart/blocks/admin',
			'prestoPlayerAdmin',
			apply_filters(
				'presto_player_admin_block_script_options',
				array(
					'root'                   => esc_url_raw( get_rest_url() ),
					'nonce'                  => wp_create_nonce( 'wp_rest' ),
					'logged_in'              => is_user_logged_in(),
					'ajaxurl'                => admin_url( 'admin-ajax.php' ),
					'wp_max_upload_size'     => wp_max_upload_size(),
					'isAdmin'                => is_admin(),
					'proVersion'             => Plugin::proVersion(),
					'isPremium'              => Plugin::isPro(),
					'isSetup'                => array(
						'bunny' => false,
					),
					'wpVersionString'        => 'wp/v2/',
					'prestoVersionString'    => 'presto-player/v1/',
					'defaults'               => array(
						'color' => Setting::getDefaultColor(),
					),
					'transcriptionEndpoints' => $transcription_endpoints,
				)
			)
		);
	}

	/**
	 * Checks if the current page contains a Presto Player.
	 *
	 * Examines various conditions including global variables, block presence,
	 * shortcodes, and page builder environments to determine if a player exists.
	 *
	 * @return bool True if a player is detected, false otherwise.
	 */
	public function hasPlayer() {
		// global is the most reliable between page builders.
		global $load_presto_js;
		if ( $load_presto_js ) {
			return true;
		}

		// must be a singular page.
		if ( ! is_singular() ) {
			return false;
		}

		$id            = get_the_ID();
		$widget_blocks = get_option( 'widget_block' );

		// change to see if we have one of our blocks.
		$types = Block::getBlockTypes();
		foreach ( $types as $type ) {
			if ( has_block( $type, $id ) ) {
				return true;
			}

			if ( ! empty( $widget_blocks ) ) {
				foreach ( $widget_blocks as $block ) {
					$content = isset( $block['content'] ) ? $block['content'] : '';
					if ( ! empty( $content ) && has_block( $type, $content ) ) {
						return true;
					}
				}
			}
		}

		// check for data-presto-config (player rendered).
		$wp_post      = get_post( $id );
		$post_content = '';
		if ( $wp_post instanceof \WP_Post ) {
			$post_content = $wp_post->post_content;
		}
		$has_player = false !== strpos( $post_content, 'data-presto-config' );
		if ( $has_player ) {
			return true;
		}

		// check that we have a shortcode.
		if ( has_shortcode( $post_content, 'presto_player' ) ) {
			return true;
		}

		// enable on an active page builder preview the viewer can edit.
		if ( $this->isEditableBuilderPreview( $id ) ) {
			return true;
		}

		// tutor LMS.
		global $post;
		if ( ! empty( $post->post_type ) && $post->post_type ) {
			if ( defined( 'TUTOR_VERSION' ) && 'lesson' === $post->post_type ) {
				return true;
			}
		}

		// do we have the player.
		return $has_player;
	}

	/**
	 * Whether the request is an active page-builder preview the current user may edit.
	 *
	 * Builder preview flags are honoured only when that builder is active and the
	 * viewer can edit the post, so an unauthenticated visitor cannot force the
	 * player onto any singular page by appending the flag.
	 *
	 * @param int|false $id Post ID, or false when no post is queried.
	 * @return bool
	 */
	protected function isEditableBuilderPreview( $id ) {
		// Read-only request-context detection; no state change, so nonce verification does not apply.
		// phpcs:disable WordPress.Security.NonceVerification.Recommended
		$is_builder_preview = ( defined( 'ELEMENTOR_VERSION' ) && ( ( ! empty( $_GET['action'] ) && 'elementor' === $_GET['action'] ) || isset( $_GET['elementor-preview'] ) ) )
			|| ( class_exists( 'FLBuilder' ) && isset( $_GET['fl_builder'] ) )
			|| ( defined( 'ET_BUILDER_VERSION' ) && isset( $_GET['et_fb'] ) );
		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		// Check the capability last: it is the expensive part and only matters once
		// a builder preview flag is actually present. Guard $id because get_the_ID()
		// can return false, and current_user_can( 'edit_post', false ) is unreliable.
		return $is_builder_preview && $id && current_user_can( 'edit_post', $id );
	}

	/**
	 * Add global player styles inline.
	 *
	 * @return void
	 */
	public function globalStyles() {
		?>
		<style>
			<?php readfile( PRESTO_PLAYER_PLUGIN_DIR . 'src/player/global.css' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile -- Inlining a static plugin-bundled CSS file from a trusted constant path. ?>
		</style>
		<?php
	}

	/**
	 * Load JavaScript for the plugin.
	 *
	 * @return void
	 */
	public function loadJavascript() {
		// global styles.
		if ( ! wp_doing_ajax() && ! defined( 'REST_REQUEST' ) && ! defined( 'PRESTO_TESTSUITE' ) ) {
			$this->globalStyles();
		}
		wp_enqueue_script( 'presto-components' );
	}

	/**
	 * Block frontend assets.
	 *
	 * @return void
	 */
	public function blockAssets() {
		if ( is_admin() ) {
			$assets = include trailingslashit( PRESTO_PLAYER_PLUGIN_DIR ) . 'dist/blocks.asset.php';
			// Depend on dashicons so it loads inside the WP 7.0 block editor iframe;
			// block UIs (e.g. popup trigger picker) use dashicons that the iframe
			// would otherwise not have.
			wp_enqueue_style( 'surecart/blocks/admin', trailingslashit( PRESTO_PLAYER_PLUGIN_URL ) . 'dist/blocks.css', array( 'dashicons' ), $assets['version'] );
		}

		// don't output if it doesn't have our block.
		if ( ! apply_filters( 'presto_player_load_js', $this->hasPlayer() ) ) {
			return;
		}

		$this->loadJavascript();

		// fallback styles and script to load iframes.
		add_action(
			'wp_footer',
			function () {
				if ( is_admin() ) {
					return;
				}
				if ( ! apply_filters( 'presto_player/scripts/load_iframe_fallback', false ) ) {
					return;
				}
				$this->printFallbackScriptsAndStyles();
			}
		);
	}

	/**
	 * Fix CDN 403 errors inside the block editor iframe.
	 *
	 * WP 7.0+ blob: iframes send no Referer header for cross-origin
	 * requests — blob: is a "local scheme" per Fetch spec, so browsers
	 * strip it entirely. CDNs like Bunny.net reject these with 403.
	 *
	 * Since the blob: iframe is same-origin with the parent admin page,
	 * window.top is accessible. Replacing the iframe's XMLHttpRequest
	 * with window.top.XMLHttpRequest makes HLS.js send requests through
	 * the parent context, which has a proper HTTP Referer.
	 *
	 * Runs in any iframed editor canvas (post editor on WP 6.3+ when all
	 * blocks are apiVersion 3, site editor, widgets editor) — the injected
	 * script is only ever executed inside the iframe document, where
	 * window !== window.top is always true. Only the WP 7.0+ blob: iframe
	 * actually needs the fix; elsewhere the swap is a same-origin no-op.
	 * No-op on frontend due to is_admin() check.
	 *
	 * @param array<string, mixed> $settings The block editor settings.
	 * @return array<string, mixed> The filtered block editor settings.
	 */
	public function iframeCdnFix( $settings ) {
		if ( ! is_admin() ) {
			return $settings;
		}
		// WARNING: private WP API (__unstableResolvedAssets) — re-verify on each WP major.
		if ( isset( $settings['__unstableResolvedAssets']['scripts'] ) ) {
			$settings['__unstableResolvedAssets']['scripts'] =
				'<script>try{if(window!==window.top){window.XMLHttpRequest=window.top.XMLHttpRequest;}}catch(e){}</script>'
				. $settings['__unstableResolvedAssets']['scripts'];
		} elseif ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			// if WP renames the private key this fails silently and Bunny editor previews 403 again — log it.
			error_log( 'Presto Player: __unstableResolvedAssets missing from editor settings, iframe CDN fix skipped.' ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- WP_DEBUG-gated diagnostic for a private WP API dependency.
		}
		return $settings;
	}

	/**
	 * Print fallback scripts and styles.
	 *
	 * @return void
	 */
	public function printFallbackScriptsAndStyles() {
		/*
		* This CSS is duplicated in 'packages/components/src/components/core/player/presto-player/presto-player.scss'.
		*/
		echo '<style>.presto-iframe-fallback-container{position:relative;padding-bottom:56.25%;padding-top:30px;height:0;overflow:hidden}.presto-iframe-fallback-container embed,.presto-iframe-fallback-container iframe,.presto-iframe-fallback-container object{position:absolute;top:0;left:0;width:100%;height:100%}</style>';
		echo '<script defer>
                window.addEventListener("load", function(event) {
                    setTimeout(function() {
                        var deferVideo = document.getElementsByClassName("presto-fallback-iframe");
                        if (!deferVideo.length) return;
                        Array.from(deferVideo).forEach(function(video) {
                            video && video.setAttribute("src", video.getAttribute("data-src"));
                        });
                    }, 2000);
                }, false);
            </script>';
	}

	/**
	 * Enqueue custom template styles for single video pages.
	 *
	 * @return void
	 */
	public function presto_player_custom_template_styles() {
		if ( is_singular( 'pp_video_block' ) ) {
			$assets = include trailingslashit( PRESTO_PLAYER_PLUGIN_DIR ) . 'dist/media-page.asset.php';
			wp_enqueue_style(
				'presto-player/media-page',
				trailingslashit( PRESTO_PLAYER_PLUGIN_URL ) . 'dist/media-page.css',
				array(),
				$assets['version']
			);
		}
	}

	/**
	 * Enqueue the popup block script.
	 *
	 * @return void
	 */
	public function registerPopupScript() {
		$assets = include trailingslashit( PRESTO_PLAYER_PLUGIN_DIR ) . 'dist/presto-player-popup.asset.php';
		wp_register_script_module(
			'presto-player-popup',
			trailingslashit( PRESTO_PLAYER_PLUGIN_URL ) . 'dist/presto-player-popup.js',
			$assets['dependencies'],
			$assets['version'],
			array( 'in_footer' => true )
		);
	}
}
