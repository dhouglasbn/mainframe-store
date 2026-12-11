<?php
/**
 * Feature announcement modal shown once after a plugin update.
 *
 * @package PrestoPlayer\Services
 */

namespace PrestoPlayer\Services;

use PrestoPlayer\Support\Utility;

/**
 * Shows a one-time modal introducing the headline features of a release, one
 * slide each. Currently announces Presto Capture.
 *
 * @phpstan-type PrestoSlide array{title: string, text: string, tag?: string, offer?: string, cta?: string, url?: string, external?: bool, feats: array<int, array{icon: string, label: string}>}
 */
class FeatureAnnounce {

	/**
	 * Bump this when announcing a different feature — a new id means everyone
	 * sees the modal again, even people who dismissed the previous one.
	 */
	const ANNOUNCEMENT_ID = 'capture_v1';

	/**
	 * The release that introduced the feature being announced. Sites already on
	 * this version or newer never installed without it, so they don't need telling.
	 */
	const ANNOUNCED_IN_VERSION = '4.5.5';

	/**
	 * Last plugin version this install has seen. Empty on a fresh install.
	 */
	const SEEN_VERSION_OPTION = 'presto_player_seen_version';

	/**
	 * Announcement id waiting to be shown, set when the version changes.
	 */
	const PENDING_OPTION = 'presto_player_pending_announcement';

	/**
	 * Announcement ids the current user has closed.
	 */
	const DISMISSED_META = 'presto_player_dismissed_announcements';

	/**
	 * Nonce action for the dismiss request.
	 */
	const NONCE_ACTION = 'presto_dismiss_announcement';

	/**
	 * Resolved plugin version, cached for the request.
	 *
	 * @var string|null
	 */
	protected $version = null;

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public function register() {
		add_action( 'admin_init', array( $this, 'trackVersion' ) );
		add_action( 'admin_footer', array( $this, 'render' ) );
		add_action( 'wp_ajax_presto_dismiss_announcement', array( $this, 'dismiss' ) );
	}

	/**
	 * Queue the announcement when the running version changes.
	 *
	 * @return void
	 */
	public function trackVersion() {
		$seen = get_option( self::SEEN_VERSION_OPTION, '' );
		if ( $this->version() === $seen ) {
			return;
		}

		// No recorded version means either a brand new install or the first load
		// after updating into the release that added this class.
		// onboarding_completed tells the two apart — it is backfilled for
		// pre-4.2.0 installs, so an established site always has it set.
		// Bail before stamping: a site whose backfill missed it would otherwise be
		// marked as caught up and could never be told about the feature.
		if ( '' === $seen && 'yes' !== get_option( 'presto_player_onboarding_completed', 'no' ) ) {
			return;
		}

		update_option( self::SEEN_VERSION_OPTION, $this->version() );

		// Only announce to sites that were here before the feature shipped. Without
		// this floor, a site that installs 4.5 in 2027 and updates to 4.5.1 gets a
		// full-screen "New in Presto Player" for something that predates it.
		if ( '' !== $seen && version_compare( $seen, self::ANNOUNCED_IN_VERSION, '>=' ) ) {
			return;
		}

		update_option( self::PENDING_OPTION, self::ANNOUNCEMENT_ID );
	}

	/**
	 * Whether the modal should be printed for this request.
	 *
	 * @return bool
	 */
	protected function shouldShow() {
		// manage_options, not the menu's publish_posts: the settings REST route
		// rejects anyone lower, so an author following the CTA just lands on a
		// "Couldn't load settings" page.
		if ( ! current_user_can( 'manage_options' ) ) {
			return false;
		}

		// Only after an update queued it — see trackVersion().
		if ( self::ANNOUNCEMENT_ID !== get_option( self::PENDING_OPTION, '' ) ) {
			return false;
		}

		if ( ! $this->onPrestoScreen() ) {
			return false;
		}

		return ! in_array( self::ANNOUNCEMENT_ID, $this->dismissed(), true );
	}

	/**
	 * Whether we are on one of Presto Player's own admin screens.
	 *
	 * The announcement belongs inside the plugin — it should not follow someone
	 * around the rest of WordPress.
	 *
	 * @return bool
	 */
	protected function onPrestoScreen() {
		if ( ! function_exists( 'get_current_screen' ) ) {
			return false;
		}

		$screen = get_current_screen();
		if ( ! $screen ) {
			return false;
		}

		// Media Hub list and editor.
		if ( 'pp_video_block' === $screen->post_type ) {
			return true;
		}

		// Exact screen ids only, so other presto-* plugins never match.
		return Utility::isPrestoPlayerPage();
	}

	/**
	 * The slides, in order. One per headline feature of the release.
	 *
	 * @return array<int, PrestoSlide>
	 */
	protected function slides() {
		$slides = array();

		// Same gate as the dashboard notice: only for people who can install it.
		if ( Menu::showCapturePromo() ) {
			$slides[] = array(
				'tag'      => __( 'Just launched', 'presto-player' ),
				'title'    => __( 'Presto Capture is here', 'presto-player' ),
				'text'     => __( 'Let visitors record video, audio or their screen right on your site. No app to install.', 'presto-player' ),
				'feats'    => array(
					array(
						'icon'  => 'camera',
						'label' => __( 'Camera, screen and voice in one recorder', 'presto-player' ),
					),
					array(
						'icon'  => 'link',
						'label' => __( 'Works with SureCart, WooCommerce, SureForms and SureDash', 'presto-player' ),
					),
					array(
						'icon'  => 'check',
						'label' => __( 'Approve recordings before they go live', 'presto-player' ),
					),
				),
				'offer'    => __( 'Exciting launch offers are live. Grab special launch pricing for a limited time.', 'presto-player' ),
				'cta'      => __( 'Get Presto Capture', 'presto-player' ),
				'url'      => 'https://prestoplayer.com/presto-capture/pricing/?utm_source=plugin&utm_medium=announcement&utm_campaign=capture-promo',
				'external' => true,
			);
		}

		return $slides;
	}

	/**
	 * Print the modal.
	 *
	 * @return void
	 */
	public function render() {
		if ( ! $this->shouldShow() ) {
			return;
		}

		$slides = $this->slides();
		$total  = count( $slides );

		// Nothing to announce. For someone who can install plugins that means
		// Capture is installed site-wide, so stop checking on every screen.
		if ( 0 === $total ) {
			if ( current_user_can( 'install_plugins' ) ) {
				delete_option( self::PENDING_OPTION );
			}
			return;
		}

		?>
		<div class="presto-announce" role="dialog" aria-modal="true" aria-label="<?php esc_attr_e( 'New in Presto Player', 'presto-player' ); ?>">
			<div class="presto-announce__box" tabindex="-1">
				<button type="button" class="presto-announce__x" aria-label="<?php esc_attr_e( 'Close', 'presto-player' ); ?>">
					<svg viewBox="0 0 20 20" width="15" height="15" aria-hidden="true" focusable="false"><path d="M5 5l10 10M15 5L5 15" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round"/></svg>
				</button>

				<?php // Swapping which child is hidden is a content change, so let it speak. ?>
				<div class="presto-announce__slides" aria-live="polite">
					<?php foreach ( $slides as $index => $slide ) : ?>
						<?php $this->slide( $slide, $index + 1, $total ); ?>
					<?php endforeach; ?>
				</div>

				<?php if ( $total > 1 ) : ?>
				<div class="presto-announce__nav">
					<button type="button" class="presto-announce__nav-btn" data-presto-go="-1" aria-label="<?php esc_attr_e( 'Previous', 'presto-player' ); ?>">
						<svg viewBox="0 0 20 20" width="14" height="14" aria-hidden="true" focusable="false"><path d="M12 4.5L6.5 10l5.5 5.5" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
					</button>
					<p class="presto-announce__nav-count" aria-hidden="true">
						<span>1</span> / <?php echo esc_html( (string) $total ); ?>
					</p>
					<button type="button" class="presto-announce__nav-btn" data-presto-go="1" aria-label="<?php esc_attr_e( 'Next', 'presto-player' ); ?>">
						<svg viewBox="0 0 20 20" width="14" height="14" aria-hidden="true" focusable="false"><path d="M8 4.5L13.5 10 8 15.5" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
					</button>
				</div>
				<?php endif; ?>
			</div>
		</div>
		<?php

		$this->styles();
		$this->script();
	}

	/**
	 * Print one slide. Everything but the illustration is shared markup.
	 *
	 * @param PrestoSlide $slide Slide content.
	 * @param int         $index 1-based position.
	 * @param int         $total Slide count.
	 * @return void
	 */
	protected function slide( $slide, $index, $total ) {
		$position = sprintf(
			/* translators: 1: current slide number, 2: total number of slides. */
			__( '%1$d of %2$d', 'presto-player' ),
			$index,
			$total
		);

		?>
		<section class="presto-announce__slide" role="group" aria-roledescription="<?php esc_attr_e( 'slide', 'presto-player' ); ?>" aria-label="<?php echo esc_attr( $position ); ?>" <?php echo 1 === $index ? '' : 'hidden'; ?>>
			<?php $this->art(); ?>

			<div class="presto-announce__body">
				<p class="presto-announce__tag">
					<?php if ( ! empty( $slide['tag'] ) ) : ?>
						<span class="presto-announce__tag-new"><?php echo esc_html( $slide['tag'] ); ?></span>
					<?php else : ?>
						<span class="presto-announce__tag-new">
							<?php esc_html_e( 'New in Presto Player', 'presto-player' ); ?>
						</span>
						<span class="presto-announce__tag-ver"><?php echo esc_html( $this->shortVersion() ); ?></span>
					<?php endif; ?>
				</p>

				<h2 class="presto-announce__title"><?php echo esc_html( $slide['title'] ); ?></h2>

				<p class="presto-announce__text"><?php echo esc_html( $slide['text'] ); ?></p>

				<ul class="presto-announce__feats">
					<?php foreach ( $slide['feats'] as $feat ) : ?>
						<li>
							<?php $this->icon( $feat['icon'] ); ?>
							<span><?php echo esc_html( $feat['label'] ); ?></span>
						</li>
					<?php endforeach; ?>
				</ul>

				<?php if ( ! empty( $slide['offer'] ) ) : ?>
					<p class="presto-announce__offer">
						<?php $this->icon( 'tag' ); ?>
						<span><?php echo esc_html( $slide['offer'] ); ?></span>
					</p>
				<?php endif; ?>

				<div class="presto-announce__actions">
					<?php if ( ! empty( $slide['cta'] ) && ! empty( $slide['url'] ) ) : ?>
						<a class="presto-announce__cta" href="<?php echo esc_url( $slide['url'] ); ?>"<?php echo empty( $slide['external'] ) ? '' : ' target="_blank" rel="noopener noreferrer"'; ?>>
							<?php echo esc_html( $slide['cta'] ); ?>
							<?php if ( ! empty( $slide['external'] ) ) : ?>
								<span class="screen-reader-text"><?php esc_html_e( '(opens in a new tab)', 'presto-player' ); ?></span>
							<?php endif; ?>
							<svg viewBox="0 0 20 20" width="15" height="15" aria-hidden="true" focusable="false"><path d="M4 10h11m-4.5-4.5L15 10l-4.5 4.5" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round"/></svg>
						</a>
					<?php endif; ?>
					<button type="button" class="presto-announce__close">
						<?php esc_html_e( 'Not now', 'presto-player' ); ?>
					</button>
				</div>
			</div>
		</section>
		<?php
	}

	/**
	 * Small line icon for a feature row.
	 *
	 * @param string $name Icon key.
	 * @return void
	 */
	protected function icon( $name ) {
		$paths = array(
			'camera' => '<rect x="2.5" y="6" width="11" height="8" rx="1.5"/><path d="M13.5 9l4-2.2v6.4l-4-2.2"/>',
			'link'   => '<path d="M8.5 11.5l3-3M7 9.5l-1.5 1.5a2.5 2.5 0 003.5 3.5l1.5-1.5M13 10.5l1.5-1.5A2.5 2.5 0 0011 5.5L9.5 7"/>',
			'tag'    => '<path d="M3.5 10.2V4.5a1 1 0 011-1h5.7l6.3 6.3-6.7 6.7z"/><circle cx="7" cy="7" r="1"/>',
			'check'  => '<circle cx="10" cy="10" r="6.5"/><path d="M7.4 10.2l1.8 1.8 3.4-3.6"/>',
		);

		if ( empty( $paths[ $name ] ) ) {
			return;
		}

		printf(
			'<svg viewBox="0 0 20 20" width="16" height="16" fill="none" stroke="currentColor" stroke-width="1.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true" focusable="false">%s</svg>',
			$paths[ $name ] // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- static markup from the map above.
		);
	}

	/**
	 * Store the dismissal against the current user.
	 *
	 * @return void
	 */
	public function dismiss() {
		$nonce = isset( $_REQUEST['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_REQUEST['_wpnonce'] ) ) : '';
		if ( ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			wp_send_json_error();
		}

		if ( ! current_user_can( 'manage_options' ) ) {
			wp_send_json_error();
		}

		$dismissed = $this->dismissed();
		if ( ! in_array( self::ANNOUNCEMENT_ID, $dismissed, true ) ) {
			$dismissed[] = self::ANNOUNCEMENT_ID;
			update_user_meta( get_current_user_id(), self::DISMISSED_META, $dismissed );
		}

		wp_send_json_success();
	}

	/**
	 * Announcement ids this user has already closed.
	 *
	 * @return string[]
	 */
	protected function dismissed() {
		$dismissed = get_user_meta( get_current_user_id(), self::DISMISSED_META, true );
		return is_array( $dismissed ) ? $dismissed : array();
	}

	/**
	 * Full plugin version. There is no version constant in the free plugin, so
	 * fall back to the plugin header the same way the OAuth endpoints do.
	 *
	 * @return string
	 */
	protected function version() {
		if ( null !== $this->version ) {
			return $this->version;
		}

		if ( defined( 'PRESTO_PLAYER_VERSION' ) ) {
			$this->version = (string) constant( 'PRESTO_PLAYER_VERSION' );
			return $this->version;
		}

		if ( ! function_exists( 'get_plugin_data' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}

		$data          = get_plugin_data( PRESTO_PLAYER_PLUGIN_FILE, false, false );
		$this->version = empty( $data['Version'] ) ? '' : (string) $data['Version'];

		return $this->version;
	}

	/**
	 * Version without the patch part, for display — 4.3.2 becomes 4.3.
	 *
	 * @return string
	 */
	protected function shortVersion() {
		$parts = explode( '.', $this->version() );
		return implode( '.', array_slice( $parts, 0, 2 ) );
	}

	/**
	 * Illustration: the Presto Capture launch cover from prestoplayer.com,
	 * bundled so the admin never loads a remote image. Decorative: the
	 * heading below says the same thing.
	 *
	 * @return void
	 */
	protected function art() {
		?>
		<div class="presto-announce__art">
			<img src="<?php echo esc_url( trailingslashit( PRESTO_PLAYER_PLUGIN_URL ) . 'img/presto-capture-cover.jpg' ); ?>" width="960" height="540" alt="">
		</div>
		<?php
	}

	/**
	 * Modal styles. Printed inline because this only renders once per user.
	 *
	 * @return void
	 */
	protected function styles() {
		?>
		<style>
			.presto-announce {
				--presto-ink: #101223;
				--presto-muted: #656D88;
				--presto-line: rgba( 16, 18, 35, .07 );
				--presto-blue: #3058E5;
				--presto-violet: #9A20F8;
				--presto-mono: ui-monospace, SFMono-Regular, "SF Mono", Menlo, Consolas, monospace;

				position: fixed;
				font-family: -apple-system, BlinkMacSystemFont, "SF Pro Text", "Segoe UI", Roboto, sans-serif;
				inset: 0;
				z-index: 160000;
				display: flex;
				align-items: center;
				justify-content: center;
				padding: 24px;
				/* Scroll the overlay, never the card — a scrollbar inside the panel
				looks like a mistake. */
				overflow-y: auto;
				background: rgba( 16, 18, 35, .46 );
				animation: presto-announce-veil .22s ease both;
			}

			.presto-announce__box {
				position: relative;
				overflow: hidden;
				width: 100%;
				max-width: 480px;
				/* Centres while allowing the overlay to scroll instead of clipping. */
				margin: auto;
				border-radius: 20px;
				background: #fff;
				/* Layered rather than one big blur — reads lifted, not stamped on. */
				box-shadow:
					0 1px 2px rgba( 16, 18, 35, .05 ),
					0 12px 24px -10px rgba( 16, 18, 35, .14 ),
					0 44px 72px -32px rgba( 16, 18, 35, .34 );
				animation: presto-announce-rise .34s cubic-bezier( .2, .8, .2, 1 ) both;
			}

			/* Holds focus for aria-modal without drawing a ring — it's a container,
			not something you interact with. */
			.presto-announce__box:focus {
				outline: none;
			}

			/* The only brand wash: a 2px edge, flush to the top. */
			.presto-announce__box::before {
				content: "";
				position: absolute;
				top: 0;
				left: 0;
				right: 0;
				height: 2px;
				background: linear-gradient( 90deg, var( --presto-violet ), #5B37F0 52%, var( --presto-blue ) );
			}

			/* Spelled out because some admin resets give section a display value,
			and a "hidden" slide that still renders would break the whole modal. */
			.presto-announce__slide[hidden] {
				display: none;
			}

			.presto-announce__slide {
				animation: presto-announce-done .24s ease both;
			}

			/* The launch cover, edge to edge, so it reads as the hero of the card. */
			.presto-announce__art {
				line-height: 0;
				background: #0D0F1E;
			}

			.presto-announce__art img {
				display: block;
				width: 100%;
				height: auto;
			}

			.presto-announce__body {
				padding: 24px 28px 20px;
			}

			.presto-announce__tag {
				display: flex;
				align-items: center;
				gap: 8px;
				margin: 0 0 10px;
				font-size: 12px;
				color: var( --presto-muted );
			}

			.presto-announce__tag-new {
				padding: 3px 10px;
				border-radius: 999px;
				background: rgba( 48, 88, 229, .09 );
				color: var( --presto-blue );
				font-weight: 600;
			}

			.presto-announce__title {
				margin: 0 0 8px;
				font-size: 26px;
				font-weight: 700;
				line-height: 1.15;
				letter-spacing: -.022em;
				color: var( --presto-ink );
			}

			.presto-announce__text {
				margin: 0 0 20px;
				font-size: 14px;
				line-height: 1.5;
				color: var( --presto-muted );
			}

			.presto-announce__feats {
				display: flex;
				flex-direction: column;
				gap: 12px;
				margin: 0 0 20px;
				padding: 0;
				list-style: none;
			}

			.presto-announce__feats li {
				display: flex;
				align-items: center;
				gap: 12px;
				margin: 0;
				font-size: 13.5px;
				line-height: 1.4;
				color: var( --presto-ink );
			}

			/* Icon tiles: a tinted square, so the list scans at a glance. */
			.presto-announce__feats svg {
				flex: none;
				box-sizing: content-box;
				padding: 6px;
				border-radius: 8px;
				background: rgba( 48, 88, 229, .08 );
				color: var( --presto-blue );
			}

			/* The launch offer, set apart so it reads as the reason to act now. */
			.presto-announce__offer {
				display: flex;
				align-items: center;
				gap: 10px;
				margin: 0 0 20px;
				padding: 12px 14px;
				border-radius: 12px;
				background: linear-gradient( 90deg, rgba( 154, 32, 248, .08 ), rgba( 48, 88, 229, .08 ) );
				font-size: 13px;
				font-weight: 600;
				line-height: 1.4;
				color: #4A2BD6;
			}

			.presto-announce__offer svg {
				flex: none;
			}

			/* One primary action, full width; the way out sits quietly below it. */
			.presto-announce__actions {
				display: flex;
				flex-direction: column;
				align-items: stretch;
				gap: 4px;
			}

			.presto-announce__close {
				min-height: 44px;
				padding: 0 12px;
				border: 0;
				border-radius: 999px;
				background: none;
				color: var( --presto-muted );
				font-size: 13.5px;
				line-height: 1;
				cursor: pointer;
				transition: color .2s ease;
			}

			.presto-announce__close:hover {
				color: var( --presto-ink );
			}

			.presto-announce__cta {
				display: inline-flex;
				align-items: center;
				justify-content: center;
				gap: 8px;
				min-height: 44px;
				padding: 0 24px;
				border: 0;
				border-radius: 999px;
				background: var( --presto-blue );
				color: #fff;
				font-size: 14px;
				font-weight: 600;
				line-height: 1;
				text-decoration: none;
				box-shadow: 0 8px 20px -10px rgba( 48, 88, 229, .8 );
				transition: background-color .2s ease, box-shadow .2s ease, transform .2s ease;
			}

			.presto-announce__cta:hover,
			.presto-announce__cta:focus {
				background: #2246C9;
				color: #fff;
				box-shadow: 0 0 0 4px rgba( 48, 88, 229, .16 );
			}

			/* The arrow leans forward on hover, the only movement in the card. */
			.presto-announce__cta:hover svg {
				transform: translateX( 2px );
				transition: transform .2s ease;
			}

			/* Slide paging, under a hairline so it reads as chrome, not content. */
			.presto-announce__nav {
				display: flex;
				align-items: center;
				justify-content: center;
				gap: 14px;
				padding: 11px 26px 15px;
				border-top: 1px solid var( --presto-line );
			}

			.presto-announce__nav-btn {
				display: flex;
				align-items: center;
				justify-content: center;
				width: 28px;
				height: 28px;
				padding: 0;
				border: 1px solid var( --presto-line );
				border-radius: 50%;
				background: #fff;
				color: var( --presto-muted );
				cursor: pointer;
				transition: color .16s ease, border-color .16s ease;
			}

			.presto-announce__nav-btn:hover {
				border-color: rgba( 16, 18, 35, .18 );
				color: var( --presto-ink );
			}

			.presto-announce__nav-count {
				margin: 0;
				font-family: var( --presto-mono );
				font-size: 11px;
				color: var( --presto-muted );
			}

			.presto-announce__nav-count span {
				color: var( --presto-ink );
			}

			/* Corner close, over the artwork. */
			.presto-announce__x {
				position: absolute;
				top: 12px;
				right: 12px;
				z-index: 2;
				display: flex;
				align-items: center;
				justify-content: center;
				width: 32px;
				height: 32px;
				padding: 0;
				border: 0;
				border-radius: 50%;
				background: rgba( 16, 18, 35, .6 );
				backdrop-filter: blur( 8px );
				color: #fff;
				cursor: pointer;
				transition: background-color .16s ease, color .16s ease;
			}

			.presto-announce__x:hover {
				background: #E4E6EB;
				color: var( --presto-ink );
			}

			.presto-announce__x:focus-visible,
			.presto-announce__cta:focus-visible,
			.presto-announce__close:focus-visible,
			.presto-announce__nav-btn:focus-visible {
				outline: 2px solid var( --presto-blue );
				outline-offset: 3px;
			}

			@keyframes presto-announce-veil {
				from { opacity: 0; }
			}

			@keyframes presto-announce-rise {
				from { opacity: 0; transform: translateY( 14px ) scale( .98 ); }
			}

			@keyframes presto-announce-done {
				from { opacity: 0; }
			}

			@media ( max-width: 600px ) {
				.presto-announce__body { padding: 20px 20px 16px; }
				.presto-announce__title { font-size: 21px; }
				.presto-announce__nav { padding: 10px 18px 14px; }
			}

			@media ( prefers-reduced-motion: reduce ) {
				.presto-announce,
				.presto-announce__box,
				.presto-announce__slide {
					animation: none;
				}
			}
		</style>
		<?php
	}

	/**
	 * Paging, focus containment and close behaviour.
	 *
	 * @return void
	 */
	protected function script() {
		$args = array(
			'action'   => 'presto_dismiss_announcement',
			'_wpnonce' => wp_create_nonce( self::NONCE_ACTION ),
		);

		$js = sprintf(
			'( function() {
				var modal = document.querySelector( ".presto-announce" );
				if ( ! modal ) {
					return;
				}

				var box = modal.querySelector( ".presto-announce__box" );
				var slides = modal.querySelectorAll( ".presto-announce__slide" );
				var count = modal.querySelector( ".presto-announce__nav-count span" );
				var at = 0;

				function each( selector, callback ) {
					Array.prototype.forEach.call( modal.querySelectorAll( selector ), callback );
				}

				function dismiss() {
					return window.fetch( %1$s, {
						method: "POST",
						credentials: "same-origin",
						body: new URLSearchParams( %2$s )
					} );
				}

				function teardown() {
					// The modal renders on the block-editor screen, where Escape is
					// constant — a listener left bound after dismissal would fire an
					// admin-ajax POST on every later press.
					document.removeEventListener( "keydown", onKeydown );
					modal.remove();
				}

				function close() {
					teardown();
					// A failed request only means the modal shows again.
					dismiss();
				}

				// Wraps, so both slides are reachable from either arrow.
				function go( next ) {
					at = ( next + slides.length ) %% slides.length;
					for ( var i = 0; i < slides.length; i++ ) {
						slides[ i ].hidden = i !== at;
					}
					count.textContent = at + 1;

					// Paging can hide whatever had focus, which drops activeElement
					// to <body> and puts it outside the trap. Only re-home when that
					// actually happened, so clicking an arrow keeps focus on it.
					var here = document.activeElement;
					if ( ! modal.contains( here ) || ( here.closest && here.closest( "[hidden]" ) ) ) {
						box.focus();
					}
				}

				// Recomputed per keypress: the hidden slide keeps its buttons in the
				// DOM and they must stay out of the tab order.
				function tabbable() {
					return Array.prototype.filter.call(
						modal.querySelectorAll( "a[href], button" ),
						function( el ) {
							return ! el.closest( "[hidden]" );
						}
					);
				}

				function onKeydown( event ) {
					if ( "Escape" === event.key ) {
						close();
						return;
					}

					if ( "Tab" !== event.key ) {
						return;
					}

					var items = tabbable();
					if ( ! items.length ) {
						return;
					}

					var first = items[ 0 ];
					var last = items[ items.length - 1 ];
					var here = document.activeElement;

					// Safari and Firefox do not focus a button on mouse click, so
					// activeElement is often <body> by now. Treat anything outside
					// the dialog as the wrap case, rather than letting the browser
					// tab away to the admin bar behind an aria-modal dialog.
					var inside = modal.contains( here ) && ! ( here.closest && here.closest( "[hidden]" ) );

					if ( ! inside ) {
						event.preventDefault();
						( event.shiftKey ? last : first ).focus();
					} else if ( event.shiftKey && ( here === first || here === box ) ) {
						event.preventDefault();
						last.focus();
					} else if ( ! event.shiftKey && here === last ) {
						event.preventDefault();
						first.focus();
					}
				}

				// aria-modal is a promise that focus is in here, so move it — onto
				// the card itself, not the CTA, so nothing renders with a ring
				// around it before the user has touched anything.
				box.focus();

				// Wait for the dismiss to land before leaving, otherwise the next
				// page renders the modal again before the request commits.
				each( ".presto-announce__cta", function( cta ) {
					cta.addEventListener( "click", function( event ) {
						event.preventDefault();
						var href = this.href;
						// External offer: open it in its own tab and stay here.
						if ( "_blank" === this.target ) {
							window.open( href, "_blank", "noopener" );
							close();
							return;
						}
						teardown();
						dismiss().catch( function() {} ).then( function() {
							window.location.assign( href );
						} );
					} );
				} );

				// Closing on either slide dismisses the whole announcement.
				each( ".presto-announce__close, .presto-announce__x", function( button ) {
					button.addEventListener( "click", close );
				} );

				each( "[data-presto-go]", function( button ) {
					button.addEventListener( "click", function() {
						go( at + Number( this.getAttribute( "data-presto-go" ) ) );
					} );
				} );

				modal.addEventListener( "click", function( event ) {
					if ( event.target === modal ) {
						close();
					}
				} );
				document.addEventListener( "keydown", onKeydown );
			} )();',
			wp_json_encode( admin_url( 'admin-ajax.php' ) ),
			wp_json_encode( $args )
		);

		wp_print_inline_script_tag( $js );
	}
}
