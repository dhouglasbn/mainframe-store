<?php
/**
 * Presto Player - Block Handler
 *
 * Wraps every server-rendered Presto Player block (YouTube, Vimeo, Bunny.net,
 * self-hosted video, audio) in a SureCookie placeholder. The original Presto
 * markup rides as JSON in a `<script type="application/json">` child, so its
 * `<presto-player>` is never upgraded (no third-party iframe loads, no cookies
 * set) until accept. See docs/decisions/0008-presto-restore-carrier.md.
 *
 * Gating is intentionally consent-agnostic on the server (cache-safe): the block
 * is always wrapped regardless of the request's consent cookie, so a full-page
 * cache can't serve an un-gated player warmed by a consented visitor.
 * consentManager.js restores the block for visitors who have already consented,
 * parsing the payload back into the DOM. Presto's runtime - already
 * loaded because its render_callback ran - then auto-upgrades the new
 * `<presto-player>` element. Same UX as raw YouTube/Vimeo embeds: in-place
 * restore, no reload. This mirrors the core script blocker's model.
 *
 * Presto's `[presto_player src=...]` shortcode and its Elementor, Beaver Builder
 * and Divi widgets call the block's html() directly, so render_block never sees
 * them; gate_page() gates those over the finished page. It also puts back a
 * carrier that a container re-sanitizing its inner blocks stripped (#1761).
 *
 * @package SureCookie\Inc\Integrations\PrestoPlayer
 * @since 1.2.4
 */

namespace SureCookie\Inc\Integrations\PrestoPlayer;

use SureCookie\Inc\Functions\Sanitize;
use SureCookie\Inc\Functions\Settings;
use SureCookie\Inc\Modules\ScriptBlocking\Blocker;
use SureCookie\Inc\Modules\ScriptBlocking\Matched_Resources;
use SureCookie\Inc\Modules\ScriptBlocking\Resource_Categories;
use SureCookie\Inc\Traits\GetInstance;
use SureCookie\Inc\Traits\PlaceholderContent;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Block_Handler class.
 *
 * @since 1.2.4
 */
class Block_Handler {
	use GetInstance;
	use PlaceholderContent;

	/**
	 * Container blocks that render through `render_block` but build the player
	 * indirectly (Media Hub / reusable video, playlist, popup media) - so the
	 * inner provider block never reaches this filter. Handled by resolving the
	 * referenced video's provider from its post.
	 */
	private const CONTAINER_BLOCKS = [
		'presto-player/reusable-display',
		'presto-player/media-hub',
		'presto-player/playlist',
		'presto-player/popup-trigger',
	];

	/**
	 * Map of Presto Player block names → service / category / label.
	 */
	private const PROVIDER_MAP = [
		'presto-player/youtube'     => [
			'service'  => 'youtube',
			'category' => 'marketing',
			'label'    => 'YouTube',
		],
		'presto-player/vimeo'       => [
			'service'  => 'vimeo',
			'category' => 'marketing',
			'label'    => 'Vimeo',
		],
		'presto-player/bunny'       => [
			'service'  => 'bunny',
			'category' => 'essential',
			'label'    => 'Bunny.net',
		],
		'presto-player/self-hosted' => [
			'service'  => 'self-hosted',
			'category' => 'functional',
			'label'    => 'Video',
		],
		'presto-player/audio'       => [
			'service'  => 'audio',
			'category' => 'functional',
			'label'    => 'Audio',
		],
	];

	/**
	 * Presto provider key => catalog service slug, where the two differ.
	 *
	 * Presto calls its Bunny provider `bunny`, but it never loads Bunny's own
	 * iframe player (`bunny-stream`): it plays with its own and pulls HLS from
	 * `vz-<zone>.b-cdn.net`, which is `bunny-cdn`, essential and cookieless.
	 * Naming the wrong one rated the same video functional here and essential
	 * on Scripts and Embeds (#1436). Anything absent here uses the provider key.
	 */
	private const CATALOG_SLUGS = [
		'bunny' => 'bunny-cdn',
	];

	/**
	 * Context key marking a block as rendering inside a Presto popup. Popups
	 * render their player through the WP Interactivity API in a `wp_footer`
	 * template, which the placeholder/restore mechanism can't safely wrap - so
	 * we leave popup videos to Presto (they stay inert there until opened).
	 */
	private const POPUP_CONTEXT = 'surecookie/inPrestoPopup';

	/**
	 * Stamped on a player wrap_block() left running, so the buffer pass does not
	 * decide it again from the bare provider and override that choice.
	 */
	private const LIVE_MARKER = 'data-surecookie-presto';

	/**
	 * The stamp of a player left running as this site's own file. The buffer pass reads its
	 * address again, since a CDN plugin may move it once the block has rendered (#1843).
	 */
	private const OWN_FILE = 'own';

	/**
	 * Keys a placeholder to its carrier so the page pass can put back one a container
	 * stripped. The browser never reads it.
	 */
	private const CARRIER_ID = 'data-surecookie-carrier';

	/**
	 * Carriers this request emitted, by the unguessable id on their placeholder.
	 *
	 * @var array<string, string>
	 */
	private array $carriers = [];

	/**
	 * Catalog services this request looked up, [] for one the catalog lacks: every read rebuilds it.
	 *
	 * @var array<string, array<string, string>>
	 */
	private array $catalog_services = [];

	/**
	 * Constructor.
	 *
	 * @since 1.2.4
	 */
	private function __construct() {
		add_filter( 'render_block', [ $this, 'wrap_block' ], 10, 3 );
		add_filter( 'render_block_context', [ $this, 'flag_popup_descendant' ], 10, 3 );
		add_filter( 'surecookie_blocked_buffer', [ $this, 'gate_page' ] );
		add_filter( 'do_shortcode_tag', [ $this, 'wrap_playlist_shortcode' ], 10, 2 );
	}

	/**
	 * Mark a block as rendering inside a Presto popup.
	 *
	 * Carried in the block's own context rather than on the handler, so it
	 * belongs to one block instead of to whichever block filtered last. Core
	 * merges a changed context into `available_context`, which every descendant
	 * inherits, so re-reading the parent's flag walks the whole subtree and not
	 * just the direct children the old boolean covered.
	 *
	 * @since 1.2.4
	 * @since 1.5.0 Context key instead of shared instance state.
	 * @param array<string, mixed> $context      Block context.
	 * @param array<string, mixed> $parsed_block The block about to render.
	 * @param \WP_Block|null       $parent_block The parent block, if any.
	 * @return array<string, mixed>
	 */
	public function flag_popup_descendant( $context = [], $parsed_block = [], $parent_block = null ): array {
		unset( $parsed_block );
		$context = is_array( $context ) ? $context : [];

		if ( ! $parent_block instanceof \WP_Block ) {
			return $context;
		}

		// Only the footer player (popup-media's subtree) is skipped; the popup
		// trigger is gated normally, since blocking it stops the popup opening.
		$inherited = is_array( $parent_block->context ) && ! empty( $parent_block->context[ self::POPUP_CONTEXT ] );
		if ( $inherited || $parent_block->name === 'presto-player/popup-media' ) {
			$context[ self::POPUP_CONTEXT ] = true;
		}

		return $context;
	}

	/**
	 * Wrap rendered Presto blocks in a consent placeholder.
	 *
	 * Pass-through for non-Presto blocks, popup descendants, admin/AJAX/REST
	 * renders, and wherever the Blocker does not enforce consent. Wrapping is
	 * consent-agnostic on the server (cache-safe); consentManager.js restores the
	 * block client-side for visitors who have already consented.
	 *
	 * @since 1.2.4
	 * @param string               $block_content The rendered block markup.
	 * @param array<string, mixed> $block         The block array (`blockName`, `attrs`, ...).
	 * @param mixed                $instance      The rendering `WP_Block`, when core passes one.
	 * @return string
	 */
	public function wrap_block( $block_content = '', $block = [], $instance = null ): string {
		// Cast once - render_block can pass non-string $block_content for some
		// dynamic blocks; the method return type requires string.
		$block_content = (string) $block_content;
		$block_name    = is_array( $block ) ? (string) ( $block['blockName'] ?? '' ) : '';

		$is_container = in_array( $block_name, self::CONTAINER_BLOCKS, true );
		if ( $block_name === '' || ( ! isset( self::PROVIDER_MAP[ $block_name ] ) && ! $is_container ) ) {
			return $block_content;
		}

		// Inside a popup: leave it to Presto (its Interactivity footer template
		// keeps the player inert until the popup is opened anyway).
		if ( $instance instanceof \WP_Block && is_array( $instance->context )
			&& ! empty( $instance->context[ self::POPUP_CONTEXT ] ) ) {
			return self::leave_live( $block_content );
		}

		// Presto prints nothing for a playlist with no items or a video it will not
		// load, and consent could never clear a placeholder over nothing (#1798).
		if ( trim( $block_content ) === '' ) {
			return $block_content;
		}

		// Skip the editor preview (REST), admin pages, AJAX - admins need to
		// see the actual player while configuring blocks.
		if ( is_admin() || wp_doing_ajax() || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
			return $block_content;
		}

		// The Blocker's own gate: a scan must see the real player (the placeholder drops the
		// provider URL), and a builder canvas loads no runtime that could restore one.
		if ( ! Blocker::get_instance()->should_enforce_consent() ) {
			return $block_content;
		}

		$attributes = is_array( $block['attrs'] ?? null ) ? $block['attrs'] : [];

		$provider = $is_container
			? $this->resolve_container_provider( $block_name, $attributes, $block )
			: $this->resolve_provider( $block_name, $attributes );
		if ( $provider === null ) {
			return self::leave_live( $block_content );
		}

		return $this->gate( $block_name, $attributes, $provider, $block_content, Blocker::get_instance()->is_buffering() )
			?? self::leave_live( $block_content );
	}

	/**
	 * Gate `[presto_playlist]` as the Playlist block: Presto prints it without render_block,
	 * and its players exist only once its script builds them in the browser (#1798).
	 *
	 * @since 1.10.0
	 * @param mixed $output Shortcode output.
	 * @param mixed $tag    Shortcode name.
	 * @return mixed
	 */
	public function wrap_playlist_shortcode( $output = '', $tag = '' ) {
		return $tag === 'presto_playlist' && is_string( $output ) ? $this->wrap_block( $output, [ 'blockName' => 'presto-player/playlist' ] ) : $output;
	}

	/**
	 * Over the finished page: gate players that never reached render_block, and put
	 * back a carrier a container stripped after wrap_block() emitted it (#1761).
	 *
	 * Runs inside the Blocker's output-buffer display handler, so nothing reachable
	 * from here may call ob_start(). Script text and `<template>` content are left
	 * alone: neither is a running player, and Presto's popup keeps its player in a
	 * template until opened.
	 *
	 * @since 1.10.0
	 * @param string $buffer Page HTML.
	 * @return string
	 */
	public function gate_page( $buffer = '' ): string {
		$buffer = (string) $buffer;

		// An issued carrier the page lacks was stripped by a container (Presto numbers its players, so
		// carriers differ). It goes back only into the wrapper bearing its id; with none, nothing is written.
		$stripped = array_filter(
			$this->carriers,
			static function ( string $carrier ) use ( $buffer ): bool {
				return strpos( $buffer, $carrier ) === false;
			}
		);

		if ( $stripped === [] && stripos( $buffer, '<presto-player' ) === false ) {
			return $buffer;
		}

		$result = preg_replace_callback(
			'#<(script|template)(?=[\s\/>])' . Blocker::TAG_ATTRIBUTES . '>(?:[^<]++|<(?!\/\1[\s\/>]))*+<\/\1' . Blocker::END_TAG_REST
				. '|<presto-player(?=[\s\/>])(' . Blocker::TAG_ATTRIBUTES . ')>(?:[^<]++|<(?!\/presto-player[\s\/>]))*+<\/presto-player' . Blocker::END_TAG_REST
				. ( $stripped === [] ? '' : '|<div(?=[\s\/>])(' . Blocker::TAG_ATTRIBUTES . ')>' ) . '#i',
			function ( array $matches ) use ( $stripped ): string {
				if ( isset( $matches[3] ) ) {
					// Wherever the id sits: WordPress 7.2's KSES rebuilds a tag it keeps with its attributes sorted.
					$id = stripos( $matches[3], self::CARRIER_ID ) === false ? '' : (string) Blocker::attribute( Blocker::attribute_tokens( $matches[3] ), self::CARRIER_ID );

					return $matches[0] . ( $stripped[ $id ] ?? '' );
				}

				return isset( $matches[2] ) ? $this->gate_player( $matches[0], $matches[2] ) : $matches[0];
			},
			$buffer
		);

		return Blocker::settled( $result, $buffer, 'Presto Player' );
	}

	/**
	 * Gate one live player the buffer pass found, or return it untouched.
	 *
	 * @since 1.10.0
	 * @param string $player     The whole `<presto-player>` element.
	 * @param string $attributes Its opening tag's attribute run.
	 * @return string
	 */
	private function gate_player( string $player, string $attributes ): string {
		$tokens = Blocker::attribute_tokens( $attributes );
		$stamp  = Blocker::attribute( $tokens, self::LIVE_MARKER );
		if ( $stamp !== null && ( $stamp !== self::OWN_FILE || $this->printed_offsite_src( $player ) === null ) ) {
			return $player;
		}

		$block_name = 'presto-player/' . strtolower( html_entity_decode( (string) Blocker::attribute( $tokens, 'provider' ), ENT_QUOTES ) );
		$attrs      = json_decode( html_entity_decode( (string) Blocker::attribute( $tokens, 'block-attributes' ), ENT_QUOTES ), true );
		$attrs      = is_array( $attrs ) ? $attrs : [];

		// The block path judges the URL the author entered; fall back to the player's own.
		foreach ( [ 'src', 'poster' ] as $key ) {
			if ( ! is_string( $attrs[ $key ] ?? null ) || $attrs[ $key ] === '' ) {
				$attrs[ $key ] = html_entity_decode( (string) Blocker::attribute( $tokens, $key ), ENT_QUOTES );
			}
		}

		$provider = $this->resolve_provider( $block_name, $attrs );

		return $provider === null ? $player : ( $this->gate( $block_name, $attrs, $provider, $player ) ?? $player );
	}

	/**
	 * The consent decision both entry points share: the placeholder, or null to
	 * leave the player running. An own file a page pass will see comes back stamped as one.
	 *
	 * @since 1.10.0
	 * @param string                                                  $block_name Presto block name.
	 * @param array<string, mixed>                                    $attributes Block attributes.
	 * @param array{service: string, category: string, label: string} $provider   Resolved provider info.
	 * @param string                                                  $markup     The player markup to carry.
	 * @param bool                                                    $issue_id   A page pass follows: key the carrier and stamp an own file for it.
	 * @return string|null
	 */
	private function gate( string $block_name, array $attributes, array $provider, string $markup, bool $issue_id = false ): ?string {
		$src = $this->resolve_embed_src( $block_name, $attributes );
		$own = in_array( $provider['service'], [ 'self-hosted', 'audio' ], true ) && Matched_Resources::is_first_party_url( $src );

		// Presto prints an uploaded file's real address, and a media offload plugin serves it
		// from another host. That one is then judged, categorized and recorded (#1843).
		if ( $own ) {
			$printed = $this->printed_offsite_src( $markup );
			$own     = $printed === null;
			$src     = $printed ?? $src;
		}

		// An owner's release of the provider itself stands wherever its file is served from.
		$released = $this->is_skippable_category( $this->resolve_provider_category( $provider, $block_name, [] ) );

		// PROVIDER_MAP is only a fallback. The catalog owns the category, so an
		// admin recategorising a service is honoured here too - otherwise the same
		// service can be functional in the catalog and marketing here, and no
		// setting on any screen can reconcile the two.
		$provider['category'] = $this->resolve_provider_category( $provider, $block_name, [ 'src' => $src ] + $attributes );

		// The placeholder keeps only the service name and category, so the host is
		// gone by the time anything else looks. Record it now or this video is
		// invisible on every admin screen.
		Matched_Resources::get_instance()->record(
			'iframe',
			$src,
			self::CATALOG_SLUGS[ $provider['service'] ] ?? (string) $provider['service'],
			(string) $provider['category']
		);

		/**
		 * Filter: Allow bypassing Presto-block consent gating for a specific block.
		 *
		 * Also fires for players found in the finished page, inside the Blocker's
		 * output-buffer display handler: a callback must not call ob_start().
		 *
		 * @since 1.2.4
		 * @param bool                                                     $skip       True to skip blocking (default false).
		 * @param string                                                   $block_name Presto block name.
		 * @param array<string, mixed>                                     $attributes Block attributes.
		 * @param array{service: string, category: string, label: string}  $provider   Resolved provider info.
		 */
		if ( apply_filters( 'surecookie_skip_presto_block', false, $block_name, $attributes, $provider ) ) {
			return null;
		}

		// Only a player its own host releases is stamped for the page pass to read again.
		if ( $own && $issue_id && ! $released ) {
			return self::leave_live( $markup, self::OWN_FILE );
		}

		// An `items` typed on the block replaces the list Presto builds, and its other keys can outrank `src`.
		if ( $this->owes_no_consent( $provider, $src )
			|| ( $block_name === 'presto-player/playlist' && ! isset( $attributes['items'] ) && $this->playlist_owes_no_consent( $markup ) ) ) {
			return null;
		}

		// Always wrap server-side (cache-safe): the rendered HTML must not vary on
		// the visitor's consent cookie, or a full-page cache warmed by a consented
		// visitor would serve un-gated players to everyone. consentManager.js
		// restores the block in place for visitors who have already consented - the
		// same model the core script blocker uses for iframes/scripts.
		return $this->build_placeholder( $provider, $attributes, $markup, $block_name, $issue_id );
	}

	/**
	 * Whether a player may run without consent.
	 *
	 * @since 1.10.0
	 * @param array{service: string, category: string, label: string} $provider Provider, with its effective category.
	 * @param string                                                  $src      Embed URL.
	 * @return bool
	 */
	private function owes_no_consent( array $provider, string $src ): bool {
		// A file served from this site contacts no third party, so there is no
		// consent to collect for it. An off-site src still is one, and an
		// unresolved src stays gated (#1466).
		if ( in_array( $provider['service'], [ 'self-hosted', 'audio' ], true ) && Matched_Resources::is_first_party_url( $src ) ) {
			return true;
		}

		// An essential-category embed is never gated, matching the tag passes and
		// the Elementor handler.
		return $this->is_skippable_category( $provider['category'] );
	}

	/**
	 * The first address a `<presto-player>` in $markup prints that is not this site's, or null.
	 *
	 * @since 1.10.0
	 * @param string $markup Rendered player markup.
	 * @return string|null '' for a player that prints no `src` or cannot be read: nothing says where its file is.
	 */
	private function printed_offsite_src( string $markup ): ?string {
		// Markup PCRE gives up on is unreadable, so it stays held.
		if ( preg_match_all( '#<presto-player(?=[\s\/>])(' . Blocker::TAG_ATTRIBUTES . ')>#i', $markup, $players ) === false ) {
			return '';
		}

		foreach ( $players[1] as $attributes ) {
			$src = Blocker::attribute( Blocker::attribute_tokens( $attributes ), 'src' );
			if ( $src === null ) {
				return '';
			}

			// An empty address loads nothing: Presto prints one for a file that is gone.
			$src = html_entity_decode( $src, ENT_QUOTES | ENT_HTML5 );
			if ( $src !== '' && ! Matched_Resources::is_first_party_url( $src ) ) {
				return $src;
			}
		}

		return null;
	}

	/**
	 * Whether every video in a rendered playlist would run without consent on its own (#1798).
	 *
	 * Judged on the list Presto prints for the browser to play. One it cannot read stays gated.
	 *
	 * @since 1.10.0
	 * @param string $markup Rendered playlist.
	 * @return bool
	 */
	private function playlist_owes_no_consent( string $markup ): bool {
		// Only one list may be named: shortcode text reaches this script too, so another could be a decoy.
		$items = substr_count( $markup, 'playlist.items' ) === 1 && preg_match( '/playlist\.items = (\[.+\]);\s*<\/script>/s', $markup, $list )
			? json_decode( $list[1], true )
			: null;

		$readable = false;
		foreach ( (array) $items as $item ) {
			// Presto prints no config for a deleted video, so its player loads nothing.
			if ( empty( $item['config'] ) ) {
				continue;
			}

			$readable = true;
			$config   = (array) $item['config'];
			// Nor does one with no address: '' when this visitor must log in to watch, false when its file is gone.
			if ( in_array( $config['src'] ?? null, [ '', false ], true ) ) {
				continue;
			}

			$src        = Sanitize::scalar( $config['src'] ?? '' );
			$block_name = 'presto-player/' . Sanitize::scalar( $config['provider'] ?? '' );
			$provider   = $this->resolve_provider( $block_name, (array) ( $config['blockAttributes'] ?? [] ) );
			if ( $src === '' || $provider === null ) {
				return false;
			}

			$provider['category'] = $this->resolve_provider_category( $provider, $block_name, [ 'src' => $src ] );
			if ( ! $this->owes_no_consent( $provider, $src ) ) {
				return false;
			}
		}

		return $readable;
	}

	/**
	 * Mark the players in $markup as decided, so the buffer pass leaves them running.
	 *
	 * @since 1.10.0
	 * @param string $markup Player markup.
	 * @param string $as     The stamp: OWN_FILE for a file the buffer pass reads again.
	 * @return string
	 */
	private static function leave_live( string $markup, string $as = 'live' ): string {
		// Only the page pass reads the stamp, so feed, REST and CLI output stays as rendered.
		if ( ! Blocker::get_instance()->is_buffering() ) {
			return $markup;
		}

		// The page pass reads script text too: `<iframe>` in a playlist title would hide the next embed from it.
		$markup = preg_replace_callback(
			'/playlist\.items = \[.+\](?=;\s*<\/script>)/',
			static function ( array $list ): string {
				return str_replace( '<', '\u003C', $list[0] );
			},
			$markup
		) ?? $markup;

		return preg_replace_callback(
			'/<presto-player(?=[\s\/>])/i',
			static function () use ( $as ): string {
				return '<presto-player ' . self::LIVE_MARKER . '="' . $as . '"';
			},
			$markup
		) ?? $markup;
	}

	/**
	 * Build the placeholder wrapper: the visible overlay, then the restore carrier.
	 *
	 * @since 1.2.4
	 * @param array{service: string, category: string, label: string} $provider      Resolved provider info.
	 * @param array<string, mixed>                                    $attributes    Block attributes.
	 * @param string                                                  $block_content Original rendered block.
	 * @param string                                                  $block_name    Presto block name (for poster resolution).
	 * @param bool                                                    $issue_id      Key the carrier for the page pass.
	 * @return string
	 */
	private function build_placeholder( array $provider, array $attributes, string $block_content, string $block_name, bool $issue_id = false ): string {
		$service  = $provider['service'];
		$category = $provider['category'];

		$is_audio      = $service === 'audio';
		$wrapper_style = $this->aspect_ratio_style( $is_audio, $attributes );

		// Resolve the placeholder image so Presto matches the custom placeholder:
		// the block's own Presto poster wins, then the shared filter / global
		// placeholder_image fallback. Audio blocks skip the image - the short bar
		// would hard-crop a poster.
		$poster = $is_audio ? '' : $this->resolve_poster( $block_name, $attributes );
		// Pass the block's embed src so a YouTube-sourced block WITHOUT a
		// poster can still derive that video's own thumbnail (opt-in via
		// placeholder_video_thumbnails, same as core-blocked iframes).
		$src   = $is_audio ? '' : $this->resolve_embed_src( $block_name, $attributes );
		$image = $is_audio
			? ''
			: ( $poster !== '' ? $poster : $this->resolve_placeholder_image( $service, $category, $src ) );

		// Banner root classes (surecookie-styles + surecookie-public-banner-wrapper)
		// so the placeholder inherits the banner's reset and is insulated from the
		// active theme, exactly like the consent banner.
		$wrapper_class = 'surecookie-styles surecookie-public-banner-wrapper surecookie-placeholder surecookie-placeholder-presto surecookie-placeholder-' . $service;
		if ( $image !== '' ) {
			$wrapper_class .= ' surecookie-placeholder-has-image';
		}

		$carrier = $this->restore_payload( $block_content );

		$out = '<div';
		// Random, never counted: a wrapper planted in post content must not name an id
		// this request issued, or it would receive a real player under its own category.
		if ( $issue_id && $carrier !== '' ) {
			try {
				$id                    = bin2hex( random_bytes( 8 ) );
				$this->carriers[ $id ] = $carrier;
				$out                  .= ' ' . self::CARRIER_ID . '="' . $id . '"';
			} catch ( \Throwable $e ) {
				unset( $e ); // No CSPRNG: ship the inline carrier alone, as before #1761.
			}
		}
		$out .= ' class="' . esc_attr( $wrapper_class ) . '"';
		$out .= ' data-surecookie-name="' . esc_attr( $service ) . '"';
		$out .= ' data-surecookie-category="' . esc_attr( $category ) . '"';
		if ( $wrapper_style !== '' ) {
			$out .= ' style="' . esc_attr( $wrapper_style ) . '"';
		}
		$out .= '>';

		// Presto keeps its own media-aware copy; everything else about the overlay
		// is the shared one, so the two builders can't drift apart.
		$out .= $this->render_placeholder_overlay( $category, $provider['label'], $image, $this->placeholder_text( $provider['label'] ) );

		// After the overlay so the payload cannot answer a `:first-child` rule.
		$out .= $carrier;

		$out .= '</div>';

		return $out;
	}

	/**
	 * The gated block's markup, parked where only this plugin can have put it.
	 *
	 * Provenance is the whole point. `class` and `data-*` survive `wp_kses_post()`
	 * on a div, so while the payload rode in `data-surecookie-restore` any author
	 * without `unfiltered_html` could fabricate a carrier and have the frontend
	 * re-create it as running script (#1345). KSES strips `<script>` from authored
	 * content outright, so this element cannot be forged through post content.
	 *
	 * JSON, not markup: `JSON_HEX_TAG` escapes `<` and `>`, so a payload containing
	 * `</script>` cannot close the element early. And unlike the `<template>` this
	 * module used before, a script's content is text rather than child elements, so
	 * a pass that re-serialises the region cannot lift the real `<presto-player>`
	 * out and leave it live behind the overlay.
	 *
	 * @since 1.7.0
	 * @param string $block_content Original rendered block.
	 * @return string
	 */
	private function restore_payload( string $block_content ): string {
		// JSON_INVALID_UTF8_SUBSTITUTE is not optional, for the same reason
		// ENT_SUBSTITUTE was not: on a non-UTF-8 blog_charset one bad byte makes
		// the whole encode fail, and a placeholder with no payload unwraps to
		// nothing, losing the player.
		$json = wp_json_encode(
			$block_content,
			JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE
		);

		if ( ! is_string( $json ) ) {
			return '';
		}

		return '<script type="application/json" class="surecookie-presto-restore">' . $json . '</script>';
	}

	/**
	 * Effective consent category for a Presto block.
	 *
	 * Catalog first, the hardcoded provider map as a fallback for services the
	 * catalog does not carry (self-hosted video, audio, popups), then any admin
	 * override keyed on the host the embed would have loaded from.
	 *
	 * @param array{service: string, category: string, label: string} $provider   Resolved provider.
	 * @param string                                                  $block_name Presto block name.
	 * @param array<string, mixed>                                    $attributes Block attributes.
	 * @since 1.5.0
	 * @return string
	 */
	private function resolve_provider_category( array $provider, string $block_name, array $attributes ): string {
		$service  = (string) $provider['service'];
		$slug     = self::CATALOG_SLUGS[ $service ] ?? $service;
		$catalog  = $this->catalog_services[ $slug ] ??= $this->resolve_catalog_service( $slug ) ?? [];
		$category = $catalog['category'] ?? (string) $provider['category'];

		$src = $this->resolve_embed_src( $block_name, $attributes );

		return $src === '' ? $category : Resource_Categories::resolve( $src, $category, 'iframe' );
	}

	/**
	 * Resolve the Presto Player poster image for a block. Direct provider blocks
	 * carry it as `attrs['poster']`; reusable / media-hub containers reference a
	 * video post whose poster is read via Presto's own model. Returns '' when no
	 * poster is available (falls through to the global placeholder image).
	 *
	 * @since 1.4.0
	 * @param string               $block_name Presto block name.
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string Poster URL or ''.
	 */
	private function resolve_poster( string $block_name, array $attributes ): string {
		if ( isset( $attributes['poster'] ) && is_string( $attributes['poster'] ) && $attributes['poster'] !== '' ) {
			return esc_url_raw( $attributes['poster'] );
		}

		$containers = [ 'presto-player/reusable-display', 'presto-player/media-hub' ];
		if (
			in_array( $block_name, $containers, true )
			&& isset( $attributes['id'] )
			&& class_exists( '\PrestoPlayer\Models\ReusableVideo' )
		) {
			$poster = ( new \PrestoPlayer\Models\ReusableVideo( absint( $attributes['id'] ) ) )->getPosterFromBlock();
			return is_string( $poster ) ? esc_url_raw( $poster ) : '';
		}

		return '';
	}

	/**
	 * Resolve the embed source URL for a block, mirroring resolve_poster:
	 * direct provider blocks carry it as `attrs['src']`; reusable / media-hub
	 * containers reference a video post whose inner block carries it. Used to
	 * derive the video's own thumbnail when no poster is set.
	 *
	 * @since 1.4.0
	 * @param string               $block_name Presto block name.
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string Embed URL or ''.
	 */
	private function resolve_embed_src( string $block_name, array $attributes ): string {
		// Presto plays a playlist's list, never a `src` typed on the block.
		if ( $block_name === 'presto-player/playlist' ) {
			return '';
		}

		if ( isset( $attributes['src'] ) && is_string( $attributes['src'] ) && $attributes['src'] !== '' ) {
			return $attributes['src'];
		}

		$containers = [ 'presto-player/reusable-display', 'presto-player/media-hub' ];
		if (
			in_array( $block_name, $containers, true )
			&& isset( $attributes['id'] )
			&& class_exists( '\PrestoPlayer\Models\ReusableVideo' )
		) {
			$block = ( new \PrestoPlayer\Models\ReusableVideo( absint( $attributes['id'] ) ) )->getBlock();
			$src   = is_array( $block ) ? ( $block['attrs']['src'] ?? '' ) : '';
			return is_string( $src ) ? $src : '';
		}

		return '';
	}

	/**
	 * Placeholder overlay text. A custom admin placeholder_description wins (with
	 * `{service}` expansion via the shared trait); otherwise Presto's media-aware
	 * default wording is used so generic "Video"/"Audio" labels read naturally.
	 *
	 * @since 1.4.0
	 * @param string $label Provider label.
	 * @return string
	 */
	private function placeholder_text( string $label ): string {
		$custom   = (string) Settings::get( 'placeholder_description' );
		$defaults = Settings::get_settings_defaults();
		$default  = is_array( $defaults ) ? (string) ( $defaults['placeholder_description'] ?? '' ) : '';

		// Honor the admin's description only when they've actually customized it
		// (the setting ships with a non-empty default, so compare against it);
		// otherwise keep Presto's media-aware wording, which reads better for the
		// generic "Video"/"Audio" labels than "would connect to Video".
		if ( $custom !== '' && $custom !== $default ) {
			return self::placeholder_description( $label );
		}

		return $this->placeholder_message( $label );
	}

	/**
	 * Inline `aspect-ratio` style derived from block attributes, so the
	 * placeholder covers the same visual footprint Presto would have.
	 *
	 * @since 1.2.4
	 * @param bool                 $is_audio   True for audio blocks (no aspect ratio).
	 * @param array<string, mixed> $attributes Block attributes.
	 * @return string CSS declaration (with trailing semicolon) or empty string.
	 */
	private function aspect_ratio_style( bool $is_audio, array $attributes ): string {
		if ( $is_audio ) {
			return '';
		}

		$ratio = isset( $attributes['aspect_ratio'] ) && is_string( $attributes['aspect_ratio'] )
			? trim( $attributes['aspect_ratio'] )
			: '';

		// Presto stores ratios like "16:9", "4:3", "auto", "". Default to 16:9 for video.
		if ( $ratio === '' || $ratio === 'auto' || ! preg_match( '/^\d+\s*:\s*\d+$/', $ratio ) ) {
			$ratio = '16:9';
		}

		return 'aspect-ratio:' . str_replace( ':', '/', $ratio ) . ';';
	}

	/**
	 * Build the translated placeholder message for a provider label.
	 *
	 * Generic media labels ("Video", "Audio") get a self-contained sentence so
	 * they never read as "would connect to Video". Brand-name labels (YouTube,
	 * Vimeo, Bunny.net) are proper nouns dropped into the branded message.
	 *
	 * @since 1.2.4
	 * @param string $label Raw label from PROVIDER_MAP / container resolution.
	 * @return string
	 */
	private function placeholder_message( string $label ): string {
		if ( $label === 'Audio' ) {
			return __( 'This audio is blocked until you accept cookies to load it.', 'surecookie' );
		}

		if ( $label === 'Video' ) {
			return __( 'This video is blocked until you accept cookies to load it.', 'surecookie' );
		}

		// Matches the shared default in `placeholder-content.php`. "requires %s
		// cookies" asserted cookies we have not measured and the vendor may not set.
		return sprintf(
			/* translators: %s: Service name (e.g., YouTube, Vimeo). */
			__( 'This content is blocked because it would connect to %s.', 'surecookie' ),
			$label
		);
	}

	/**
	 * Resolve provider info from the block name, after filter overrides.
	 *
	 * @since 1.2.4
	 * @param string               $block_name Presto block name.
	 * @param array<string, mixed> $attributes Block attributes (for filter context).
	 * @return array{service: string, category: string, label: string}|null
	 */
	private function resolve_provider( string $block_name, array $attributes ): ?array {
		/**
		 * Filter: Override the default Presto block → service/category map.
		 *
		 * Also fires inside the Blocker's output-buffer display handler: a callback
		 * must not call ob_start().
		 *
		 * @since 1.2.4
		 * @param array<string, array{service: string, category: string, label: string}> $map        Provider map.
		 * @param string                                                                  $block_name Presto block name.
		 * @param array<string, mixed>                                                    $attributes Block attributes.
		 */
		$map = apply_filters( 'surecookie_presto_provider_map', self::PROVIDER_MAP, $block_name, $attributes );

		if ( ! is_array( $map ) || ! isset( $map[ $block_name ] ) || ! is_array( $map[ $block_name ] ) ) {
			return null;
		}

		$entry = $map[ $block_name ];
		if ( empty( $entry['service'] ) || empty( $entry['category'] ) || empty( $entry['label'] ) ) {
			return null;
		}

		return [
			'service'  => (string) $entry['service'],
			'category' => (string) $entry['category'],
			'label'    => (string) $entry['label'],
		];
	}

	/**
	 * Resolve provider info for a container block (reusable / media-hub / playlist).
	 *
	 * @since 1.2.4
	 * @param string               $block_name Container block name.
	 * @param array<string, mixed> $attributes Block attributes.
	 * @param array<string, mixed> $block      Full block array (for playlist inner items).
	 * @return array{service: string, category: string, label: string} Always fail-closed (never null).
	 */
	private function resolve_container_provider( string $block_name, array $attributes, array $block ): array {
		if ( $block_name === 'presto-player/playlist' ) {
			return $this->resolve_playlist_provider( $block );
		}

		// Popup trigger: gating the trigger button/thumbnail blocks the whole
		// popup (it can't open). The video lives in a sibling block, so the
		// provider isn't knowable here - gate under marketing (popups are
		// typically third-party video) with a generic label.
		if ( $block_name === 'presto-player/popup-trigger' ) {
			return [
				'service'  => 'presto-popup',
				'category' => 'marketing',
				'label'    => 'Video',
			];
		}

		// reusable-display / media-hub: gate by the referenced video's provider.
		// Fail closed when the provider can't be resolved (deleted video, unmapped
		// provider, or a renamed Presto model class - init.php intentionally gates
		// only on PRESTO_PLAYER_PLUGIN_FILE, not on \ReusableVideo existing). Mirror
		// the playlist / popup-trigger defaults so a container is never left ungated.
		$inner_name = $this->reusable_inner_block_name( isset( $attributes['id'] ) ? absint( $attributes['id'] ) : 0 );
		$provider   = $inner_name === '' ? null : $this->resolve_provider( $inner_name, $attributes );

		return $provider ?? [
			'service'  => 'presto-reusable',
			'category' => 'marketing',
			'label'    => 'Video',
		];
	}

	/**
	 * Look up the inner provider block name of a reusable video post, using
	 * Presto's own model so URL-based provider detection is respected.
	 *
	 * @since 1.2.4
	 * @param int $video_id Reusable video post ID.
	 * @return string Inner block name (e.g. `presto-player/youtube`), or '' when unresolved.
	 */
	private function reusable_inner_block_name( int $video_id ): string {
		if ( $video_id <= 0 || ! class_exists( '\PrestoPlayer\Models\ReusableVideo' ) ) {
			return '';
		}

		$inner = ( new \PrestoPlayer\Models\ReusableVideo( $video_id ) )->getBlock();
		return is_array( $inner ) ? (string) ( $inner['blockName'] ?? '' ) : '';
	}

	/**
	 * Resolve provider info for a playlist. Playlists render their items as JSON
	 * for a JS component (no per-item render_block), so the whole playlist is
	 * gated, unless playlist_owes_no_consent() lets it run. Category is the
	 * strictest across items (marketing wins). Any item that resolves to
	 * marketing - or any item that cannot be resolved at all - forces the whole
	 * playlist to marketing, so it is never silently downgraded to functional.
	 *
	 * @since 1.2.4
	 * @param array<string, mixed> $block Full playlist block array.
	 * @return array{service: string, category: string, label: string}
	 */
	private function resolve_playlist_provider( array $block ): array {
		$inner_blocks = is_array( $block['innerBlocks'] ?? null ) ? $block['innerBlocks'] : [];
		$category     = 'functional';
		// Raw label - placeholder_message() keys on it, then translates the full
		// sentence, so keep it untranslated here.
		$label = 'Video';
		$found = false;

		foreach ( $inner_blocks as $item ) {
			$attrs = is_array( $item['attrs'] ?? null ) ? $item['attrs'] : [];
			$entry = $this->resolve_provider(
				$this->reusable_inner_block_name( isset( $attrs['id'] ) ? absint( $attrs['id'] ) : 0 ),
				[]
			);
			// An unresolvable item may itself be a marketing provider (orphaned or
			// deleted reference, renamed Presto model). Fail closed: gate the whole
			// playlist as marketing rather than risk downgrading it to functional.
			if ( $entry === null ) {
				return [
					'service'  => 'playlist',
					'category' => 'marketing',
					'label'    => $label,
				];
			}
			if ( ! $found ) {
				$label = $entry['label'];
				$found = true;
			}
			if ( $entry['category'] === 'marketing' ) {
				return [
					'service'  => 'playlist',
					'category' => 'marketing',
					'label'    => $entry['label'],
				];
			}
		}

		return [
			'service'  => 'playlist',
			'category' => $found ? $category : 'marketing',
			'label'    => $label,
		];
	}
}
