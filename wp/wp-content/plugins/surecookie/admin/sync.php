<?php
/**
 * Admin Sync
 *
 * Handles processing and storage of cookie scan results from SaaS API.
 *
 * @since 0.0.1
 * @package SureCookie
 */

namespace SureCookie\Admin;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

use SureCookie\Inc\Functions\Cookie_Identity;
use SureCookie\Inc\Functions\Get;
use SureCookie\Inc\Functions\Sanitize;
use SureCookie\Inc\Functions\Scan_Coverage;
use SureCookie\Inc\Functions\Update;
use SureCookie\Inc\Modules\AssistedScan\Normalizer;
use SureCookie\Inc\Modules\AutomaticScanning\DiffEngine;
use SureCookie\Inc\Modules\Services\Declared_Cookies;
use SureCookie\Inc\Modules\SiteScanner\SaasClient;
use SureCookie\Inc\Modules\SiteScanner\ScanPlanState;
use SureCookie\Inc\Services\CookieCategoryMemory;
use SureCookie\Inc\Services\PublishedContentService;
use SureCookie\Inc\Traits\GetInstance;
use SureCookie\Inc\Utils\Logger;

/**
 * Admin Sync
 *
 * @since 0.0.1
 */
class Sync {
	use GetInstance;

	/**
	 * Category mapping from SaaS tracking categories to plugin categories.
	 *
	 * @since 0.0.0-alpha.2
	 */
	private const CATEGORY_MAP = [
		'analytics'    => 'analytics',
		'advertising'  => 'marketing',
		'social'       => 'marketing',
		'social_media' => 'marketing',
		'video'        => 'marketing',
		'functional'   => 'functional',
		'payment'      => 'functional',
		'consent'      => 'essential',
		// Security and necessary are strictly necessary (captchas, CSRF tokens, bot protection).
		// Without these the fallback made them `marketing`, so declining marketing broke logins and forms.
		'security'     => 'essential',
		'necessary'    => 'essential',
		// `preferences` stays marketing by explicit choice, not by falling through.
		'preferences'  => 'marketing',
		// Only categories the plugin defines.
		'essential'    => 'essential',
		'marketing'    => 'marketing',
	];

	/**
	 * Maximum number of scan-detected resources to store, half of it per kind.
	 *
	 * @since 0.0.0-alpha.2
	 * @since 1.10.0 Raised from 500: a Site-wide Scan merges every page's hosts into it.
	 */
	private const MAX_RESOURCES = 2000;

	/**
	 * Option holding the pages the scanned-resources inventory was built from: by page key, the post ID and URL of each.
	 *
	 * Beside the inventory, not in it: the blocker reads that option on every front-end request.
	 *
	 * @since 1.10.0
	 */
	public const RESOURCES_BASIS_OPTION = 'surecookie_scanned_resources_basis';

	/**
	 * Constructor - Hook into SaaS API results.
	 *
	 * @since 0.0.1
	 * @return void
	 */
	public function __construct() {
		add_action( 'surecookie_saas_scan_results_received', [ $this, 'process_saas_results' ], 10, 1 );
	}

	/**
	 * Process results from a scan, storing cookies grouped by category.
	 *
	 * Two optional keys let a non-cloud scanner reuse this pipeline:
	 *  - `source` names the scanner ('saas' default, 'assisted' for a browser walk).
	 *    Becomes the recorded `scan_type` and suppresses cloud outcome classification,
	 *    which keys off scanner reach - always zero for a browser walk, so it would
	 *    misreport a good assisted scan as `blocked_by_host`.
	 *  - `partial` marks one page of a multi-part walk. Cookies/resources are stored
	 *    immediately (nothing lost if abandoned), but once-per-scan work (declared-cookie
	 *    seeding, reconcile, first-scan flags, scan-completed diff, outcome classification)
	 *    defers to the final non-partial call - else a five-page walk fires five diffs and
	 *    five digest emails.
	 *  - `plan_id` marks one slice of a Site-wide Scan plan. It says the view is a subset
	 *    of the site even on the non-partial call that settles the plan, which `partial` cannot.
	 *
	 * Untyped by design: this is an action boundary, so a third-party caller can
	 * emit it with anything. Nothing to return, so an unusable payload is ignored.
	 *
	 * @param mixed $data Expected array<string, mixed> of scan results.
	 * @since 0.0.1
	 * @since 1.3.0 Added the `source` and `partial` keys.
	 * @since 1.10.0 Added the `plan_id` key.
	 * @return void
	 */
	public function process_saas_results( $data = [] ): void {
		if ( ! is_array( $data ) ) {
			return;
		}

		$source     = isset( $data['source'] ) ? sanitize_key( (string) $data['source'] ) : 'saas';
		$is_cloud   = $source === 'saas';
		$is_partial = ! empty( $data['partial'] );
		$plan_id    = isset( $data['plan_id'] ) ? (string) $data['plan_id'] : '';
		// Whether this result saw the whole site or a slice of it. A browser walk (an ad
		// blocker suppresses trackers outright), one page of a multi-part walk and every
		// plan slice are all strict subsets, so none of them may replace a stored snapshot.
		$is_subset_view = ! $is_cloud || $is_partial || $plan_id !== '';
		// The outcome belongs to the scan, not to a slice of it: per slice, every
		// cookie-free slice would report a host-blocked crawl, and that flag is sticky.
		$classify_outcome = $is_cloud && ! $is_partial;

		Logger::get_instance()->save_log( 'Processing scanned results...' );

		$pages = is_array( $data['pages'] ?? null ) ? $data['pages'] : [];

		if ( $pages === [] ) {
			Logger::get_instance()->save_log( 'No pages found in scan results.' );
		}

		// Seeding needs a whole view, so one page of a walk defers it - but a plan slice
		// contributes to the plan's view, or a service reached on slice 3 is never declared.
		$declared = ! $is_partial || $plan_id !== ''
			? Declared_Cookies::get_instance()->build_from_pages( $pages )
			: [];

		// A plan's slices are separate calls, but everything below is per SCAN and for a
		// plan the scan is the whole plan, so each slice folds into one accumulated view.
		$collected = $this->collected_pages( $pages, $source );
		$keys      = array_map( 'strval', array_keys( $collected ) );
		$observed  = $this->group_cookies_by_category( $pages );
		$report    = $this->accumulate_plan_report(
			$plan_id,
			[
				'cookies'  => $observed,
				'domains'  => $this->extract_third_party_domains( $pages ),
				'declared' => $declared,
				'pages'    => $keys,
			]
		);

		// The verdict, the coverage figure and the diff describe the whole scan.
		$reported      = $report['cookies'];
		$cookies_count = $this->get_cookies_count( $reported );

		// Record the honest outcome (ok / blocked_by_host / empty) for the UI. Each batch resets
		// the reach transient, so a plan's evidence is the pages that rendered across all of them.
		if ( $classify_outcome ) {
			SaasClient::get_instance()->store_scan_outcome( $cookies_count, $plan_id !== '' ? $report['pages'] : null );
		}
		Logger::get_instance()->save_log( '' ); // Blank line.
		Logger::get_instance()->save_log( sprintf( 'Found %d unique cookies in this scan.', $cookies_count ) );

		// Deferred on a partial page: running it per page would declare cookies a later
		// page contradicts.
		if ( ! $is_partial && $this->get_cookies_count( $report['declared'] ) > 0 ) {
			$reported = $this->merge_declared_cookies( $reported, $report['declared'] );
			// A plan stores its merged plan-wide set, or a cookie seen on an earlier slice never meets
			// its catalog row. Re-storing those rows is safe: CookieCategoryMemory replays every admin correction.
			$observed = $plan_id !== '' ? $reported : $this->merge_declared_cookies( $observed, $report['declared'] );
			Logger::get_instance()->save_log(
				sprintf( 'Declared %d cookie(s) for blocked third-party services.', $this->get_cookies_count( $report['declared'] ) )
			);
		}

		// Store cookies (merges with existing).
		$coverage = $this->scan_coverage( $plan_id, $report['pages'] );
		$this->store_all_cookies_from_agent_app( $observed, $source, ! $is_partial, $coverage );

		// Store scan-detected scripts and iframes. A subset view merges rather than
		// replaces: replacing would drop previously-detected domains this view could not
		// see and unblock trackers the site had covered. Empty is never a view of
		// anything, so it stops here rather than leaning on the store's own no-op.
		if ( $pages !== [] ) {
			$this->process_scanned_resources( $pages, $is_subset_view, $collected, $is_cloud );
		}

		// A plan is the scan, so one that rendered every page the inventory came from vouches for all of it.
		if ( $plan_id !== '' && ! $is_partial && $report['basis_known'] ) {
			$this->settle_scanned_resources( $report['domains'], $report['page_keys'] );
		}

		// Everything below happens once per scan, not once per collected page. A call
		// carrying no pages, with no plan behind it to speak for, knows nothing: the
		// diff would read as "every cookie removed".
		if ( $is_partial || ( $pages === [] && $report['pages'] === 0 ) ) {
			return;
		}

		// Prune previously-declared cookies whose service/definition left the catalog,
		// so catalog removals propagate on a scan. Observed and custom cookies are kept.
		Declared_Cookies::get_instance()->reconcile_declared_cookies();

		// Analytics: flag first scan completed for state detection on next admin load.
		if ( ! get_option( 'surecookie_first_scan_completed_flag', false ) ) {
			update_option( 'surecookie_first_scan_completed_flag', true, false );
			update_option( 'surecookie_first_scan_pages_scanned', $report['pages'], false );
		}

		// The site's first plan diffs against narrower scans, so its finds are mostly long-standing trackers on newly
		// covered pages: Pro reviews them instead of holding them. Only a finished plan spends it, so a retry still gets it.
		$details       = (array) get_option( SURECOOKIE_SCANNED_DETAILS_OPTION, [] );
		$finished      = ! in_array( $coverage['coverage_outcome'], Scan_Coverage::UNFINISHED, true );
		$read_new_page = ! DiffEngine::covers( [ 'basis' => $report['page_keys'] ], (array) ( $details['reported_snapshot'] ?? [] ) );
		$first_plan    = $plan_id !== '' && empty( $details['plan_recorded'] ) && ( $finished || $read_new_page );

		if ( $first_plan && $finished ) {
			Update::option( SURECOOKIE_SCANNED_DETAILS_OPTION, array_merge( $details, [ 'plan_recorded' => true ] ) );
		}

		/**
		 * Fires after a scan's results have been processed and persisted.
		 *
		 * Automatic Scanning subscribes to diff this scan's reported set against the
		 * previous scan. Cookies merge "sticky" into the option (one absent from this
		 * scan is never auto-removed), so the diff must use this reported set, not the
		 * accumulated option. Not fired on a scan that collected no pages (avoids
		 * mistaking empty for "everything removed"); fired exactly once per scan (a
		 * multi-page walk and a plan both defer to their final call), so subscribers
		 * see one diff and send one digest.
		 *
		 * @since 1.2.0
		 * @since 1.10.0 Added `plan_id` and `first_plan` to the context.
		 *
		 * @param array<string, array<int, array<string, mixed>>> $cookies_by_category This scan's reported cookies, grouped by category, one row per name and domain.
		 * @param array<string, mixed>                            $context             Scan context: cookies_count, scan_type, scanned_at, pages_scanned, domains, page_keys, plan_id ('' for an ordinary scan), first_plan.
		 */
		do_action(
			'surecookie_scan_completed',
			$reported,
			[
				'cookies_count' => $cookies_count,
				'scan_type'     => $source,
				'scanned_at'    => current_time( 'mysql' ),
				'pages_scanned' => $report['pages'],
				'domains'       => $report['domains'],
				// What this scan actually looked at, so the change diff can tell a
				// narrower scan from a site that genuinely lost cookies.
				'page_keys'     => $report['page_keys'],
				'plan_id'       => $plan_id,
				'first_plan'    => $first_plan,
			]
		);
	}

	/**
	 * Close a plan out through the ordinary non-partial path, using what its slices
	 * accumulated rather than whatever the last one happened to return.
	 *
	 * Every batch arrives partial, so this is the plan's only non-partial call: settling
	 * from the last batch's own pages would publish it as a scan that found nothing, and
	 * set the sticky host-blocked flag on a site that scanned fine.
	 *
	 * @param string $plan_id Plan to settle.
	 * @since 1.10.0
	 * @return void
	 */
	public function settle_plan( string $plan_id ): void {
		$this->process_saas_results(
			[
				'source'  => 'saas',
				'plan_id' => $plan_id,
				'pages'   => [],
			]
		);
	}

	/**
	 * The pages this payload actually collected, URL by dedupe key.
	 *
	 * @param array<int, mixed> $pages  Pages in the payload.
	 * @param string            $source Scanner that produced it.
	 * @since 1.10.0
	 * @return array<string, string>
	 */
	private function collected_pages( array $pages, string $source ): array {
		$collected = [];

		foreach ( array_values( $pages ) as $index => $page ) {
			$page = is_array( $page ) ? $page : [];

			// An assisted walk lists every page it was asked to visit, `failed` and
			// `pending` ones included; only what it collected is coverage.
			if ( $source !== 'saas' && (string) ( $page['status'] ?? 'done' ) !== 'done' ) {
				continue;
			}

			// The scanner completes a firewall's block page too, noted or with no script at all
			// (the SaaS's own test for a page WordPress rendered). Absent fields read as rendered.
			if ( ! empty( $page['error_message'] ) || ( isset( $page['scripts_count'] ) && (int) $page['scripts_count'] < 1 ) ) {
				continue;
			}

			$url = (string) ( $page['url'] ?? '' );

			$collected[ self::page_key( $url !== '' ? $url : 'page:' . $index ) ] = $url;
		}

		return $collected;
	}

	/**
	 * A page as the dedupe and the resources basis key it.
	 *
	 * @param string $url Page URL.
	 * @since 1.10.0
	 * @return string
	 */
	private static function page_key( string $url ): string {
		return substr( md5( $url ), 0, 12 );
	}

	/**
	 * Extract the unique third-party script/iframe domains reported in this scan.
	 *
	 * Used by the scan-completed diff to surface newly-introduced tracker domains.
	 *
	 * @param array<int, array<string, mixed>> $pages Scan result pages.
	 * @since 1.2.0
	 * @return array<int, string> Unique third-party domains.
	 */
	private function extract_third_party_domains( array $pages ): array {
		$domains = [];

		foreach ( $pages as $page ) {
			foreach ( $page['scripts'] ?? [] as $script ) {
				if ( ! empty( $script['is_third_party'] ) && ! empty( $script['domain'] ) ) {
					$domains[ self::host_key( sanitize_text_field( $script['domain'] ) ) ] = true;
				}
			}

			foreach ( $page['iframes'] ?? [] as $iframe ) {
				if ( ! empty( $iframe['is_third_party'] ) && ! empty( $iframe['domain'] ) ) {
					$domains[ self::host_key( sanitize_text_field( $iframe['domain'] ) ) ] = true;
				}
			}
		}

		return array_keys( $domains );
	}

	/**
	 * Fold a plan slice into the plan's report, and answer with the whole plan's view.
	 *
	 * A plan IS the scan, so everything the pipeline does once per scan is done on what
	 * this returns: judged on its last batch alone, a plan whose last pages add
	 * nothing reports a host-blocked crawl over a handful of pages and reports every
	 * earlier slice's findings as removed - which Compliance Guard then quarantines.
	 *
	 * Passes non-plan scans straight through, so an ordinary scan is unaffected.
	 *
	 * @param string               $plan_id Plan this slice belongs to, '' when not a plan slice.
	 * @param array<string, mixed> $slice   This slice's `cookies`, `domains`, `declared` and page `pages` keys.
	 * @since 1.10.0
	 * @return array{cookies: array<string, array<int, array<string, mixed>>>, domains: array<int, string>, declared: array<string, array<int, array<string, mixed>>>, pages: int, page_keys: array<int, string>, basis_known: bool}
	 */
	private function accumulate_plan_report( string $plan_id, array $slice ): array {
		$plan = ScanPlanState::get();

		if ( $plan_id === '' || (string) ( $plan['plan_id'] ?? '' ) !== $plan_id ) {
			return [
				'cookies'     => $slice['cookies'],
				'domains'     => $slice['domains'],
				'declared'    => $slice['declared'],
				'pages'       => count( $slice['pages'] ),
				'page_keys'   => $slice['pages'],
				'basis_known' => false,
			];
		}

		$report   = is_array( $plan['report'] ?? null ) ? $plan['report'] : [];
		$cookies  = $this->fold_cookies( $report['cookies'] ?? [], $slice['cookies'] );
		$declared = $this->fold_cookies( $report['declared'] ?? [], $slice['declared'] );
		$domains  = array_values(
			array_unique( array_merge( is_array( $report['domains'] ?? null ) ? $report['domains'] : [], $slice['domains'] ) )
		);
		// Keyed by page rather than summed, so a slice delivered twice cannot inflate
		// the coverage figure the cookie policy publishes as fact.
		$seen = ( is_array( $report['pages'] ?? null ) ? $report['pages'] : [] ) + array_fill_keys( $slice['pages'], true );

		// Read before this plan's first slice widens it: a basis the plan built itself vouches for nothing.
		$basis_known = (bool) ( $report['basis_known'] ?? get_option( self::RESOURCES_BASIS_OPTION, [] ) !== [] );

		ScanPlanState::merge(
			[
				'report' => [
					'cookies'     => $cookies,
					'domains'     => $domains,
					'declared'    => $declared,
					'pages'       => $seen,
					'basis_known' => $basis_known,
				],
			]
		);

		return [
			'cookies'     => self::by_category( $cookies ),
			'domains'     => $domains,
			'declared'    => self::by_category( $declared ),
			'pages'       => count( $seen ),
			// array_keys() would coerce a numeric-looking page key to int; the diff
			// compares these as strings.
			'page_keys'   => array_map( 'strval', array_keys( $seen ) ),
			'basis_known' => $basis_known,
		];
	}

	/**
	 * Fold one set of cookies-by-category into a running set holding one row per cookie.
	 *
	 * Keyed on identity across categories, as the store keys them: the signature rotates with
	 * path and lifetime bucket, and the scanner may classify one cookie differently per page.
	 *
	 * @param mixed                                           $stored   Running set, keyed by identity.
	 * @param array<string, array<int, array<string, mixed>>> $incoming Cookies to fold in.
	 * @since 1.10.0
	 * @return array<string, array<string, mixed>>
	 */
	private function fold_cookies( $stored, array $incoming ): array {
		$stored = is_array( $stored ) ? array_filter( $stored, 'is_array' ) : [];

		foreach ( $incoming as $rows ) {
			foreach ( $rows as $row ) {
				$key            = Cookie_Identity::key_for( $row );
				$stored[ $key ] = isset( $stored[ $key ] ) ? self::inherit_from_replaced( $row, $stored[ $key ], false ) : $row;
			}
		}

		return $stored;
	}

	/**
	 * Group cookie rows by their own category, every default category present.
	 *
	 * @param array<int|string, array<string, mixed>> $rows Cookie rows.
	 * @since 1.10.0
	 * @return array<string, array<int, array<string, mixed>>>
	 */
	private static function by_category( array $rows ): array {
		$grouped = array_fill_keys( Get::default_cookie_categories_keys(), [] );

		foreach ( $rows as $row ) {
			$grouped[ $row['category'] ][] = $row;
		}

		return $grouped;
	}

	/**
	 * Process and store scan-detected scripts and iframes.
	 *
	 * Extracts third-party scripts/iframes from scan results, maps categories,
	 * deduplicates by domain, and stores for the blocking engine.
	 *
	 * @param array<int, array<string, mixed>> $pages     Scan result pages.
	 * @param bool                             $merge     Union into the stored snapshot instead of replacing it.
	 * @param array<string, string>            $collected Page URLs this view collected, by page key.
	 * @param bool                             $cloud     The scan server's view, which corrects the stored row of a host it saw. A browser sees less, so it only adds.
	 * @since 0.0.0-alpha.2
	 * @since 1.3.0 Added the `$merge` mode for scanners whose view is a strict subset.
	 * @since 1.10.0 Added `$collected`: a view that misses a live page of the basis merges. Added `$cloud`.
	 * @return void
	 */
	private function process_scanned_resources( array $pages, bool $merge, array $collected, bool $cloud ): void {
		$keys  = array_map( 'strval', array_keys( $collected ) );
		$basis = $this->resources_basis();
		// Only a view that may replace needs the liveness pass, which reads every recorded post:
		// run on each plan slice, it cost a plan its slices times the record.
		[ $live, $record ] = $merge ? [ [], $basis ] : $this->live_pages( $basis );
		// A page-list scan is a subset too unless it saw every live page the inventory came from:
		// replacing would unblock the trackers only the pages it missed carry.
		$merge  = $merge || ! DiffEngine::covers( [ 'basis' => array_keys( $live ) ], [ 'basis' => $keys ] );
		$stored = $merge ? get_option( SURECOOKIE_SCANNED_RESOURCES_OPTION, [] ) : [];
		// Keyed by host. In merge mode stored rows seed them, so an existing entry is never duplicated
		// or thinned (it may carry a vendor this scanner missed); only a cloud scan's own answer corrects one.
		$scripts = self::by_host( $stored['scripts'] ?? [] );
		$iframes = self::by_host( $stored['iframes'] ?? [] );
		// Only a stored row filed as Essential or Uncategorized is corrected. No consent category is stricter than
		// another, so a row under one (or with none, held as Marketing) keeps it until a scan of every page replaces
		// the list. A row this call adds keeps its first answer.
		$open  = static fn( array $row ): bool => in_array( $row['category'] ?? '', [ 'uncategorized', 'essential' ], true );
		$known = $cloud ? [
			'scripts' => array_filter( $scripts, $open ),
			'iframes' => array_filter( $iframes, $open ),
		] : [];
		$said  = [
			'scripts' => [],
			'iframes' => [],
		];
		// Hosts this view saw, stored or new, so the cap sheds the hosts seen longest ago.
		$viewed_scripts = [];
		$viewed_iframes = [];
		// Domains this call actually added, so merge mode can tell "found nothing
		// new" apart from "found nothing at all".
		$discovered = 0;

		if ( $merge ) {
			foreach ( self::page_posts( $collected ) as $key => [ $post_id, $url ] ) {
				$was = (int) ( $basis[ $key ][0] ?? 0 );
				// A URL no post sits at keeps a post that may serve it again on record, as one renamed after the scan listed
				// it. A trashed or deleted post serves nothing, so what rendered there has no post either (an archive).
				$record[ $key ] = [ $post_id > 0 || $was === 0 || in_array( get_post_status( $was ), [ 'trash', false ], true ) ? $post_id : $was, $url ];
			}
		}

		foreach ( $pages as $page ) {
			// Process scripts (graceful: skip if not present in response).
			foreach ( $page['scripts'] ?? [] as $script ) {
				if ( empty( $script['is_third_party'] ) ) {
					continue;
				}

				$domain = self::host_key( sanitize_text_field( $script['domain'] ?? '' ) );
				if ( empty( $domain ) ) {
					continue;
				}

				$viewed_scripts[ $domain ] = true;

				if ( isset( $scripts[ $domain ] ) ) {
					if ( isset( $known['scripts'][ $domain ] ) && empty( $said['scripts'][ $domain ] ) ) {
						$said['scripts'][ $domain ] = $this->answer( $script['vendor_name'] ?? '', $script['tracking_category'] ?? '' );
					}

					continue;
				}

				$discovered++;

				$scripts[ $domain ] = [
					'domain'     => $domain,
					'url'        => esc_url_raw( $script['url'] ?? '' ),
					'vendor'     => sanitize_text_field( $script['vendor_name'] ?? '' ),
					'category'   => $this->map_saas_category( $script['tracking_category'] ?? '' ),
					'scanned_at' => gmdate( 'c' ),
				];
			}

			// Process iframes (graceful: skip if not present in response).
			foreach ( $page['iframes'] ?? [] as $iframe ) {
				if ( empty( $iframe['is_third_party'] ) ) {
					continue;
				}

				$domain = self::host_key( sanitize_text_field( $iframe['domain'] ?? '' ) );
				if ( empty( $domain ) ) {
					continue;
				}

				$viewed_iframes[ $domain ] = true;

				if ( isset( $iframes[ $domain ] ) ) {
					if ( isset( $known['iframes'][ $domain ] ) && empty( $said['iframes'][ $domain ] ) ) {
						$said['iframes'][ $domain ] = $this->answer( $iframe['vendor'] ?? '', $iframe['tracking_category'] ?? '' );
					}

					continue;
				}

				$discovered++;

				$iframes[ $domain ] = [
					'domain'     => $domain,
					'url'        => esc_url_raw( $iframe['src'] ?? '' ),
					'vendor'     => sanitize_text_field( $iframe['vendor'] ?? '' ),
					'category'   => $this->map_saas_category( $iframe['tracking_category'] ?? '' ),
					'scanned_at' => gmdate( 'c' ),
				];
			}
		}

		// The first sighting of the call that names a consent category decides, with the vendor it names, and then stands.
		$corrected = [ array_replace_recursive( $scripts, $said['scripts'] ), array_replace_recursive( $iframes, $said['iframes'] ) ];

		// Nothing new. For a cloud scan this means the SaaS reported no scripts/iframes
		// (older version); in merge mode only already-stored domains surfaced, none of them
		// corrected. Either way rewriting the option would bust the blocking caches for nothing.
		if ( $discovered === 0 && $corrected === [ $scripts, $iframes ] ) {
			// The inventory stands, but a view that only re-sees stored hosts still saw its pages, and a decision still
			// forgets the pages it found gone.
			self::store_basis( $record );
			return;
		}

		[ $scripts, $iframes ] = $corrected;

		// A scan covering the stored basis replaces the snapshot (the table always reflects
		// current third parties); merge mode never drops a domain, since with its subset view
		// that would unblock a covered tracker. Per-domain block choices
		// (excluded_scan_resources) and installed Known Services live in separate stores
		// and survive either way.

		// Cap each type independently so iframes aren't silently dropped when scripts are large.
		// Hosts this view saw lead, so the list stays newest first and the cap sheds the stalest.
		$half_cap = (int) floor( self::MAX_RESOURCES / 2 );
		$scripts  = array_values( array_intersect_key( $scripts, $viewed_scripts ) + $scripts );
		$iframes  = array_values( array_intersect_key( $iframes, $viewed_iframes ) + $iframes );
		$dropped  = max( 0, count( $scripts ) - $half_cap ) + max( 0, count( $iframes ) - $half_cap );
		$scripts  = array_slice( $scripts, 0, $half_cap );
		$iframes  = array_slice( $iframes, 0, $half_cap );

		$this->store_resources( $scripts, $iframes );
		self::store_basis( $merge ? $record : self::page_posts( $collected ) );

		if ( $dropped > 0 ) {
			Logger::get_instance()->save_log(
				sprintf( 'The detected resources list is full (%1$d script hosts and %1$d embed hosts), so %2$d host(s) seen least recently were left out.', $half_cap, $dropped )
			);
		}
	}

	/**
	 * Write the scanned-resources inventory and drop every cache built from it.
	 *
	 * @param array<int, array<string, mixed>> $scripts Script rows.
	 * @param array<int, array<string, mixed>> $iframes Embed rows.
	 * @since 1.10.0
	 * @return void
	 */
	private function store_resources( array $scripts, array $iframes ): void {
		$resource_data = [
			'scripts'  => $scripts,
			'iframes'  => $iframes,
			'metadata' => [
				'last_scan_at' => gmdate( 'c' ),
				'version'      => 1,
			],
		];

		update_option( SURECOOKIE_SCANNED_RESOURCES_OPTION, $resource_data, false );

		// Bust the known-scripts cache so the merged dataset rebuilds on next page load.
		delete_transient( 'surecookie_known_scripts' );

		// Clear the Scan_Scripts static cache.
		\SureCookie\Inc\Modules\ScriptBlocking\Scan_Scripts::clear_cache();

		// Fire action so GCM service detector clears its cache and re-detects Google services.
		do_action( 'surecookie_scanner_results_updated' );

		Logger::get_instance()->save_log(
			sprintf( 'Stored %d scripts and %d iframes from scan results.', count( $scripts ), count( $iframes ) )
		);
	}

	/**
	 * Settle a plan's view of the inventory: one that rendered every live page it came from drops the hosts
	 * none of them loads. A block page or an unreached page is never vouched for, whatever the plan's status.
	 *
	 * @param array<int, string> $domains Third-party hosts the plan saw, of either kind.
	 * @param array<int, string> $keys    Pages the plan rendered.
	 * @since 1.10.0
	 * @return void
	 */
	private function settle_scanned_resources( array $domains, array $keys ): void {
		// No third party at all proves nothing (an older scanner sends no scripts), as on the replace path.
		if ( $domains === [] ) {
			return;
		}

		[ $live, $record ] = $this->live_pages( $this->resources_basis() );
		$covered           = DiffEngine::covers( [ 'basis' => array_keys( $live ) ], [ 'basis' => $keys ] );

		// Slices skip the liveness pass, so the record follows rebuilt pages and forgets gone ones here.
		self::store_basis( $covered ? $live : $record );

		if ( ! $covered ) {
			return;
		}

		$stored  = get_option( SURECOOKIE_SCANNED_RESOURCES_OPTION, [] );
		$scripts = self::by_host( $stored['scripts'] ?? [] );
		$iframes = self::by_host( $stored['iframes'] ?? [] );
		$seen    = array_fill_keys( $domains, true );

		if ( array_diff_key( $scripts, $seen ) === [] && array_diff_key( $iframes, $seen ) === [] ) {
			return;
		}

		$this->store_resources( array_values( array_intersect_key( $scripts, $seen ) ), array_values( array_intersect_key( $iframes, $seen ) ) );
	}

	/**
	 * The inventory's page basis on record: by page key, the post at the page (0 when none is known) and its URL.
	 *
	 * @since 1.10.0
	 * @return array<string, array{0: int, 1: string}>
	 */
	private function resources_basis(): array {
		$stored = get_option( self::RESOURCES_BASIS_OPTION, [] );
		$home   = home_url( '/' );
		$basis  = [];

		foreach ( is_array( $stored ) ? $stored : [] as $key => $row ) {
			// Earlier builds stored a list of keys, then a post ID by key, neither with the URL.
			if ( is_string( $row ) ) {
				$basis[ $row ] = [ 0, '' ];
				continue;
			}

			$row = is_array( $row ) ? $row : [ $row ];
			$url = (string) ( $row[1] ?? '' );
			// A page of this site is stored from its home, so it moves with the site and is keyed where it lives now.
			$url = str_starts_with( $url, '/' ) ? $home . substr( $url, 1 ) : $url;

			$basis[ $url !== '' ? self::page_key( $url ) : (string) $key ] = [ (int) ( $row[0] ?? 0 ), $url ];
		}

		return $basis;
	}

	/**
	 * Record the inventory's page basis, each URL on this site as a path from its home: a row on any other host,
	 * as a language domain, stays where it was recorded.
	 *
	 * @param array<string, array{0: int, 1: string}> $rows Rows by page key.
	 * @since 1.10.0
	 * @return void
	 */
	private static function store_basis( array $rows ): void {
		foreach ( $rows as $key => [ $post_id, $url ] ) {
			$rows[ $key ] = [ $post_id, self::relative( $url ) ];
		}

		update_option( self::RESOURCES_BASIS_OPTION, $rows, false );
	}

	/**
	 * A URL on this site as a path from its home ('/about/'), any other URL as it is.
	 *
	 * @param string $url Page URL.
	 * @since 1.10.0
	 * @return string
	 */
	private static function relative( string $url ): string {
		$home = home_url( '/' );

		return str_starts_with( $url, $home ) ? '/' . substr( $url, strlen( $home ) ) : $url;
	}

	/**
	 * The basis pages a scan can still reach, keyed as a scan keys them now, and the record to keep. Dropping a live
	 * page unblocks its trackers, so a page leaves only once its post is deleted or moved with nothing at its address.
	 *
	 * @param array<string, array{0: int, 1: string}> $basis Basis on record.
	 * @since 1.10.0
	 * @return array{0: array<string, array{0: int, 1: string}>, 1: array<string, array{0: int, 1: string}>}
	 */
	private function live_pages( array $basis ): array {
		$current = [];
		$held    = [];
		$holds   = [];

		// Batched like ScanManifest::ids_to_urls(): one query per batch, never every post_content at once.
		foreach ( array_chunk( array_unique( array_filter( array_column( $basis, 0 ) ) ), 100 ) as $ids ) {
			_prime_post_caches( $ids, true, false );

			foreach ( $ids as $post_id ) {
				$current[ $post_id ] = self::address( $post_id );
				$held[ $post_id ]    = $current[ $post_id ] === '' ? self::held( $post_id ) : null;
				// Only a page is trusted to hold its link: page slugs may overlap post slugs, and page rules match first.
				$holds[ $post_id ] = get_post_type( $post_id ) === 'page' ? $held[ $post_id ] : null;
			}

			foreach ( $ids as $post_id ) {
				wp_cache_delete( $post_id, 'posts' );
			}
		}

		$home = self::page_key( home_url( '/' ) );
		$live = [];
		$kept = [];

		foreach ( $basis as $key => [ $post_id, $url ] ) {
			$permalink = $current[ $post_id ] ?? '';

			if ( $permalink !== '' ) {
				$live[ self::page_key( $permalink ) ] = [ $post_id, $permalink ];
			}

			// An address its post left is live while a published post serves it. No other post can stand where an
			// unpublished page still holds.
			$left   = $post_id > 0 && $permalink !== $url && ( $holds[ $post_id ] ?? '' ) !== $url;
			$served = $left ? self::post_at( $url ) : 0;

			if ( $served > 0 ) {
				$live[ $key ] = [ $served, $url ];
			} elseif ( $post_id === 0 || (string) $key === $home ) {
				// url_to_postid() gives every live archive 0 too, so no address proves a page with no post gone.
				$live[ $key ] ??= [ $post_id, $url ];
			} elseif ( $left && self::shadowed( $url ) ) {
				$live[ $key ] ??= [ 0, $url ];
			} elseif ( isset( $held[ $post_id ] ) ) {
				$kept[ $key ] = [ $post_id, $url ];
			}
		}

		return [ $live, $live + $kept ];
	}

	/**
	 * Where a post serves visitors now: its permalink while it is published and its type viewable, and the posts
	 * page's address whatever its status, since WordPress serves the index there. Else ''.
	 *
	 * @param int $post_id Post ID.
	 * @since 1.10.0
	 * @return string
	 */
	private static function address( int $post_id ): string {
		if ( $post_id > 0 && $post_id === self::posts_page() ) {
			return (string) self::held( $post_id );
		}

		return $post_id > 0 && get_post_status( $post_id ) === 'publish' && is_post_type_viewable( (string) get_post_type( $post_id ) ) ? (string) get_permalink( $post_id ) : '';
	}

	/**
	 * The address a post holds whatever its status, its link as if published: WordPress keeps every other post of its
	 * type off it until the trash renames its slug. Null for a deleted post.
	 *
	 * @param int $post_id Post ID.
	 * @since 1.10.0
	 * @return string|null
	 */
	private static function held( int $post_id ): ?string {
		$post = get_post( $post_id );

		if ( ! $post instanceof \WP_Post ) {
			return null;
		}

		$sample         = clone $post;
		$sample->filter = 'sample';

		return (string) get_permalink( $sample );
	}

	/**
	 * The page WordPress serves the posts index at, 0 when the front page lists the posts.
	 *
	 * @since 1.10.0
	 * @return int
	 */
	private static function posts_page(): int {
		return get_option( 'show_on_front' ) === 'page' ? (int) get_option( 'page_for_posts' ) : 0;
	}

	/**
	 * The post at exactly this URL, else 0. Only a post's own address names it: a URL that merely reaches it may
	 * load other hosts. url_to_postid() gives the posts page 0, so its setting names it.
	 *
	 * @param string $url Page URL.
	 * @since 1.10.0
	 * @return int
	 */
	private static function post_at( string $url ): int {
		$post_id = $url === '' ? 0 : (int) url_to_postid( $url );
		$post_id = $post_id > 0 ? $post_id : self::posts_page();

		return $post_id > 0 && self::address( $post_id ) === $url ? $post_id : 0;
	}

	/**
	 * Whether a published page stands at exactly this URL though url_to_postid() cannot name it, as WooCommerce's
	 * shop page, whose address its product archive claims first and serves whatever the page's status.
	 *
	 * @param string $url Page URL.
	 * @since 1.10.0
	 * @return bool
	 */
	private static function shadowed( string $url ): bool {
		$path = self::relative( $url );
		$page = str_starts_with( $path, '/' ) ? get_page_by_path( $path ) : null;

		return $page instanceof \WP_Post && self::address( (int) $page->ID ) === $url;
	}

	/**
	 * Each collected page's row: its post, so the basis can tell when the page is gone, and its URL,
	 * so a page rebuilt at the same address is still found.
	 *
	 * @param array<string, string> $collected Page URLs by page key.
	 * @since 1.10.0
	 * @return array<string, array{0: int, 1: string}>
	 */
	private static function page_posts( array $collected ): array {
		return array_map(
			static function ( string $url ): array {
				return [ self::post_at( $url ), $url ];
			},
			$collected
		);
	}

	/**
	 * Stored resource rows of one kind, keyed by host.
	 *
	 * A legacy spelling of a host already kept is the same host, so the first row wins.
	 *
	 * @param mixed $rows Stored rows.
	 * @since 1.10.0
	 * @return array<string, array<string, mixed>>
	 */
	private static function by_host( $rows ): array {
		$hosts = [];

		foreach ( is_array( $rows ) ? array_filter( $rows, 'is_array' ) : [] as $row ) {
			$row['domain']             = self::host_key( (string) ( $row['domain'] ?? '' ) );
			$hosts[ $row['domain'] ] ??= $row;
		}

		return $hosts;
	}

	/**
	 * What one sighting by the scan server says about a stored row: a consent category, with its vendor if named.
	 *
	 * Blank and Uncategorized say nothing, and neither does Essential: a scan that missed pages cannot vouch for
	 * a host on all of them, so only one that replaces the list releases it.
	 * The sample address stays, as it changes with every cache parameter.
	 *
	 * @param mixed $vendor   Vendor as reported.
	 * @param mixed $category Category as reported.
	 * @since 1.10.0
	 * @return array<string, string>
	 */
	private function answer( $vendor, $category ): array {
		$category = $this->map_saas_category( $category );
		if ( in_array( $category, [ 'uncategorized', 'essential' ], true ) ) {
			return [];
		}

		$vendor = Sanitize::vendor( $vendor );

		return compact( 'category' ) + ( Sanitize::is_blank( $vendor ) ? [] : compact( 'vendor' ) );
	}

	/**
	 * A host as the inventory keys it: lower case, without the root's trailing dot.
	 *
	 * Not Normalizer::host_only(), whose pattern blanks IDN and underscore hosts.
	 *
	 * @param string $domain Host as reported.
	 * @since 1.10.0
	 * @return string
	 */
	private static function host_key( string $domain ): string {
		return strtolower( rtrim( trim( $domain ), '.' ) );
	}

	/**
	 * Map a SaaS category onto a plugin category.
	 *
	 * Unknown values fall to `uncategorized`, not `marketing`: both are withheld
	 * until consent, but guessing `marketing` silently mislabels whatever the SaaS
	 * adds next, which is exactly how `security` ended up there.
	 *
	 * @param mixed $saas_category SaaS tracking category or cookie purpose. The payload is untyped: anything but text names none.
	 * @since 0.0.0-alpha.2
	 * @return string Plugin category.
	 */
	private function map_saas_category( $saas_category ): string {
		return self::CATEGORY_MAP[ Sanitize::scalar( $saas_category ) ] ?? 'uncategorized';
	}

	/**
	 * Group cookies by category from scan results.
	 *
	 * @param array<int, array<string, mixed>> $pages Scan results pages.
	 * @since 0.0.1
	 * @return array<string, array<int, array<string, mixed>>> Cookies grouped by category.
	 */
	private function group_cookies_by_category( array $pages ): array {
		$cookies_by_category = array_fill_keys( Get::default_cookie_categories_keys(), [] );
		$seen_signatures     = [];
		$loaded              = [];

		foreach ( $pages as $page ) {
			foreach ( $page['scripts'] ?? [] as $script ) {
				$loaded[ Normalizer::host_only( Sanitize::scalar( $script['domain'] ?? '' ) ) ] = true;
			}
		}

		foreach ( $pages as $page ) {
			foreach ( $page['cookies'] ?? [] as $cookie ) {
				$signature_id = $cookie['signature_id'] ?? '';

				// Skip if no signature or already seen.
				if ( empty( $signature_id ) || isset( $seen_signatures[ $signature_id ] ) ) {
					continue;
				}

				$seen_signatures[ $signature_id ] = true;

				// Project through the same map the scripts/embeds path uses, so a SaaS-only
				// category resolves to its plugin equivalent instead of being flattened to
				// uncategorized (security cookies such as captcha tokens are essential).
				$category = $this->map_saas_category( $cookie['category'] ?? '' );

				if ( ! isset( $cookies_by_category[ $category ] ) ) {
					$category = 'uncategorized';
				}

				// Add transformed cookie.
				$cookies_by_category[ $category ][] = $this->transform_cookie_data( $cookie, $category, $loaded );
			}
		}

		// The signature also hashes path, TTL bucket and HttpOnly, so one cookie can arrive
		// under several, each classified on its own. Fold them in the store's category order
		// through its own merge, so the set counts each cookie once and says what the store keeps.
		return self::by_category( $this->fold_cookies( [], $cookies_by_category ) );
	}

	/**
	 * Merge declared (catalog-seeded) cookies into the observed set, curated
	 * classification winning on conflict.
	 *
	 * On a name+domain match the merged cookie keeps the observed runtime attributes
	 * (value, expires, httpOnly, secure, sameSite, signature_id, source) but takes the
	 * curated category / provider / purpose / description and is re-bucketed into the
	 * declared category. Cookies in only one set pass through unchanged; a purely-declared
	 * cookie (its service was blocked, never observed) is added as-is.
	 *
	 * A first-party declared cookie also matches on name alone: its domain is this host
	 * substituted for the catalog placeholder, but a tag may scope the cookie to a
	 * different label (Analytics writes `_ga` on the registrable domain, so
	 * `shop.example.com` observes `.example.com`). Without that fallback both rows store,
	 * duplicating `_ga` in the manager and on the public cookie policy.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $observed Observed cookies grouped by category.
	 * @param array<string, array<int, array<string, mixed>>> $declared Declared cookies grouped by category.
	 * @since 1.2.5
	 * @return array<string, array<int, array<string, mixed>>> Merged cookies grouped by category.
	 */
	private function merge_declared_cookies( array $observed, array $declared ): array {
		// Index declared cookies by name+domain, remembering their curated
		// category, so an observed match can adopt the curated classification.
		$declared_by_key = [];
		foreach ( $declared as $category => $cookies ) {
			foreach ( $cookies as $cookie ) {
				$entry = [
					'category' => $category,
					'cookie'   => $cookie,
				];

				$declared_by_key[ $this->cookie_dedupe_key( $cookie ) ] = $entry;

				if ( Cookie_Identity::is_first_party( $cookie ) ) {
					$declared_by_key[ Cookie_Identity::name_key( (string) ( $cookie['name'] ?? '' ) ) ] = $entry;
				}
			}
		}

		$merged       = array_fill_keys( Get::default_cookie_categories_keys(), [] );
		$applied_keys = [];

		// Pass 1: observed cookies. A curated match re-classifies and re-buckets;
		// everything else passes through in its observed category.
		foreach ( $observed as $category => $cookies ) {
			foreach ( $cookies as $cookie ) {
				$key = $this->cookie_dedupe_key( $cookie );

				if ( ! isset( $declared_by_key[ $key ] ) ) {
					$key = Cookie_Identity::name_key( (string) ( $cookie['name'] ?? '' ) );
				}

				if ( ! isset( $declared_by_key[ $key ] ) ) {
					// No literal catalog row, but a pattern row may still describe it.
					// Blanks only, so a scan-resolved value and an admin's correction win.
					$merged[ $category ][] = $this->fill_from_catalog_pattern( $cookie );
					continue;
				}

				$curated         = $declared_by_key[ $key ]['cookie'];
				$target_category = $declared_by_key[ $key ]['category'];

				// Keep runtime attributes; take the curated classification. The catalog always sets
				// these keys (possibly ''), so test emptiness not null - a blank entry must not overwrite a scan-resolved value.
				$cookie['category']    = $target_category;
				$cookie['provider']    = ! empty( $curated['provider'] ) ? $curated['provider'] : ( $cookie['provider'] ?? '' );
				$cookie['purpose']     = ! empty( $curated['purpose'] ) ? $curated['purpose'] : ( $cookie['purpose'] ?? '' );
				$cookie['description'] = ! empty( $curated['description'] ) ? $curated['description'] : ( $cookie['description'] ?? '' );
				// The catalog's day count is authored, so it beats deriving one from the observed expiry - which only yields the time REMAINING.
				$cookie['duration'] = ! empty( $curated['duration'] ) ? $curated['duration'] : ( $cookie['duration'] ?? '' );

				if ( ! isset( $merged[ $target_category ] ) ) {
					$merged[ $target_category ] = [];
				}

				$merged[ $target_category ][] = $cookie;
				$applied_keys[ $key ]         = true;
			}
		}

		// Pass 2: declared cookies with no observed counterpart.
		foreach ( $declared as $category => $cookies ) {
			foreach ( $cookies as $cookie ) {
				$key       = $this->cookie_dedupe_key( $cookie );
				$name_only = Cookie_Identity::name_key( (string) ( $cookie['name'] ?? '' ) );

				// Mirrors pass 1: a first-party row absorbed by an observed cookie
				// on another label of this host was applied under its name-only key.
				if ( isset( $applied_keys[ $key ] )
					|| ( Cookie_Identity::is_first_party( $cookie ) && isset( $applied_keys[ $name_only ] ) ) ) {
					continue;
				}

				if ( ! isset( $merged[ $category ] ) ) {
					$merged[ $category ] = [];
				}

				$merged[ $category ][] = $cookie;
				$applied_keys[ $key ]  = true;
			}
		}

		return $merged;
	}

	/**
	 * Build a case-insensitive name+domain key for cookie de-duplication.
	 *
	 * @param array<string, mixed> $cookie Cookie data.
	 * @since 1.2.5
	 * @return string
	 */
	private function cookie_dedupe_key( array $cookie ): string {
		return Cookie_Identity::key_for( $cookie );
	}

	/**
	 * The cookie's lifetime in days, taken from the scan's own clock.
	 *
	 * Derived here rather than at render time: `expires_at` is the instant observed
	 * during the scan, so re-deriving it later counts down and a stale row eventually
	 * reads 0. A session cookie has no expiry at all, hence the empty string and the
	 * separately carried bucket.
	 *
	 * @param array<string, mixed> $cookie Raw cookie data from API.
	 * @since 1.5.0
	 * @return string Day count, or an empty string.
	 */
	private function scan_duration( array $cookie ): string {
		$expires_at = strtotime( (string) ( $cookie['expires_at'] ?? '' ) );

		if ( $expires_at === false ) {
			return '';
		}

		$days = (int) ceil( ( $expires_at - time() ) / DAY_IN_SECONDS );

		return $days > 0 ? (string) $days : '';
	}

	/**
	 * Transform cookie data to minimal required format.
	 *
	 * @param array<string, mixed> $cookie   Raw cookie data from API.
	 * @param string               $category Cookie category.
	 * @param array<string, bool>  $loaded   Script hosts this scan's pages loaded.
	 * @since 0.0.1
	 * @since 1.8.0 Takes the script hosts the scan loaded, to vouch for `set_via`.
	 * @return array<string, mixed> Minimal cookie data.
	 */
	private function transform_cookie_data( array $cookie, string $category, array $loaded = [] ): array {
		// Use signature_id as the unique identifier.
		$signature_id = $cookie['signature_id'] ?? '';
		$setter       = self::vouched_setter( $cookie, $loaded );

		$transformed = [
			// Cookie properties.
			'name'          => $cookie['name'] ?? '',
			'value'         => $cookie['value'] ?? '',
			'domain'        => $cookie['domain'] ?? '',
			'path'          => $cookie['path'] ?? '/',
			'expires'       => $cookie['expires_at'] ?? null,
			'duration'      => $this->scan_duration( $cookie ),
			'expiry_bucket' => sanitize_key( (string) ( $cookie['expiry_bucket'] ?? '' ) ),
			// The host that SET the cookie. `domain` is only its scope, so a
			// `.google.com` scope stood in for the setter and Pro's guard held
			// every Google subdomain on it, booking pages included
			// (surecookie-pro#522). Internal: PUBLIC_COOKIE_FIELDS is a whitelist.
			'set_via'       => $setter,
			'httpOnly'      => ! empty( $cookie['http_only'] ),
			'secure'        => ! empty( $cookie['secure'] ),
			'sameSite'      => $cookie['same_site'] ?? 'lax',
			'category'      => $category,

			// Cookie policy display fields.
			// Scan API exposes the vendor as 'owner' ('vendor' kept for back-compat), never
			// 'provider'; read those first, fall back to the setter this scan vouched for.
			// Purpose and description both read through Sanitize::purpose(): the API sends
			// the canonical's AI sentence, and a non-answer was published verbatim (#1462).
			'provider'      => $this->resolve_cookie_provider( $cookie, $setter ),
			'description'   => Sanitize::purpose( $cookie['description'] ?? '' ),
			'purpose'       => Sanitize::purpose( $cookie['purpose'] ?? '' ),

			// Unique identifier for deduplication.
			'signature_id'  => $signature_id,
		];

		// Which scanner observed this cookie. Carried only when the scan declares it, so a
		// cloud row keeps its exact stored shape. Mirrors Declared_Cookies::transform().
		if ( ! empty( $cookie['source'] ) ) {
			$transformed['source'] = sanitize_key( (string) $cookie['source'] );
		}

		// Carry the resolved-first-party marker so the declared-cookie merge and the
		// assisted-scan index can still match by name alone when the domain is on a different label.
		if ( Cookie_Identity::is_first_party( $cookie ) ) {
			$transformed[ Cookie_Identity::FIRST_PARTY_FLAG ] = true;
		}

		return $transformed;
	}

	/**
	 * The scan's setter host, kept only where this scan can vouch for it.
	 *
	 * The API pooled one site's setter into every site's results, so Pro held strangers like cookiebot.com.
	 * Kept: a host inside the cookie's own domain, or a script this scan loaded writing a cookie this
	 * site's own pages can set (`_fbp` by connect.facebook.net), which Pro reads as evidence, not a hold.
	 *
	 * @param array<string, mixed> $cookie Raw cookie data from the scan.
	 * @param array<string, bool>  $loaded Script hosts this scan's pages loaded.
	 * @since 1.8.0
	 * @return string The setter host, or an empty string.
	 */
	private static function vouched_setter( array $cookie, array $loaded ): string {
		$setter = Normalizer::host_only( Sanitize::scalar( $cookie['set_via'] ?? '' ) );
		$scope  = Sanitize::scalar( $cookie['domain'] ?? '' );

		return Normalizer::host_within( $setter, $scope )
			|| ( isset( $loaded[ $setter ] ) && Normalizer::host_within( Normalizer::request_host(), $scope ) )
			? $setter : '';
	}

	/**
	 * Fill a scanned cookie's blank curated fields from a catalog pattern.
	 *
	 * The exact name+domain key a literal match needs is one a pattern row can
	 * never satisfy, so a dynamic name kept the blank Purpose (#1202).
	 *
	 * @param array<string, mixed> $cookie Scanned cookie.
	 * @since 1.5.1
	 * @return array<string, mixed>
	 */
	private function fill_from_catalog_pattern( array $cookie ): array {
		$details = Declared_Cookies::get_instance()->catalog_details_for( $cookie );

		if ( $details === [] ) {
			return $cookie;
		}

		foreach ( [ 'provider', 'purpose', 'description', 'duration' ] as $field ) {
			if ( empty( $cookie[ $field ] ) && ! empty( $details[ $field ] ) ) {
				$cookie[ $field ] = $details[ $field ];
			}
		}

		return $cookie;
	}

	/**
	 * Resolve the display provider for a scanned cookie.
	 *
	 * The scan API reports the vendor under 'owner' (mirrored in 'vendor'); both are null
	 * when no approved canonical exists yet. The setter host is a usable last resort so
	 * the column is not left blank, but only the VOUCHED one: the API pooled other sites'
	 * setters, and the raw value named strangers on a legal disclosure page (#1527).
	 *
	 * @param array<string, mixed> $cookie Raw cookie data from API.
	 * @param string               $setter Setter host this scan vouched for, or ''.
	 * @since 1.3.0
	 * @since 1.7.0 Site-owned cookies take the site's own identity over the canonical.
	 * @since 1.8.1 Falls back to the vouched setter, never the API's raw one.
	 * @return string Provider name, or an empty string when nothing is known.
	 */
	private function resolve_cookie_provider( array $cookie, string $setter = '' ): string {
		// Classified vendor wins, then the bundled catalog (a real name like "Google
		// Analytics" where the setter only has a hostname; consulting it keeps a re-scan
		// from downgrading a row the catalog backfill resolved). The setter is the last resort.
		// A cookie only this site can own takes none of the API's three attributions: every
		// one is keyed on the cookie NAME and shared across sites, so a single bad approval
		// named a stranger as the provider of PHPSESSID (#1274).
		$candidates = Normalizer::is_site_owned_cookie( $cookie )
			? [
				Declared_Cookies::get_instance()->catalog_provider_for( $cookie ),
				Cookie_Identity::first_party_domain(),
			]
			: [
				$cookie['owner'] ?? null,
				$cookie['vendor'] ?? null,
				Declared_Cookies::get_instance()->catalog_provider_for( $cookie ),
				$setter,
			];

		foreach ( $candidates as $candidate ) {
			$provider = Sanitize::vendor( $candidate );
			if ( $provider !== '' ) {
				return $provider;
			}
		}

		return '';
	}

	/**
	 * Store cookies from scan, merging with existing ones (same signature_id replaces,
	 * otherwise add).
	 *
	 * A cookie is re-bucketed into the category this scan reports, which would discard a
	 * category the admin assigned by hand (even for a cookie gone for a few scans and now
	 * back). So remembered assignments are re-applied to the reported set before merging.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $new_cookies    New cookies by category.
	 * @param string                                          $scan_type      Scanner that produced this set.
	 * @param bool                                            $record_history Whether to stamp the scan-history record.
	 *                                                                        False for one page of a multi-part walk, whose
	 *                                                                        history belongs to the walk, not to the page -
	 *                                                                        otherwise `total_scans` would count every page
	 *                                                                        as a separate scan.
	 * @param array<string, mixed>                            $coverage       How much of the site this scan saw, from {@see self::scan_coverage()}.
	 * @since 0.0.1
	 * @since 1.3.0 Added `$scan_type` and `$record_history`.
	 * @since 1.10.0 Added `$coverage`.
	 * @return void
	 */
	private function store_all_cookies_from_agent_app( array $new_cookies, string $scan_type = 'saas', bool $record_history = true, array $coverage = [] ): void {
		$new_cookies = CookieCategoryMemory::apply( $new_cookies );

		// Get existing cookies.
		$existing_cookies = get_option( SURECOOKIE_SCANNED_COOKIES_OPTION, [] );
		if ( ! is_array( $existing_cookies ) ) {
			$existing_cookies = [];
		}

		// Initialize all categories.
		$default_categories = Get::default_cookie_categories_keys();
		foreach ( $default_categories as $category ) {
			if ( ! isset( $existing_cookies[ $category ] ) ) {
				$existing_cookies[ $category ] = [];
			}
		}

		// Track changes.
		$new_count     = 0;
		$updated_count = 0;

		// Process each new cookie.
		foreach ( $new_cookies as $category => $cookies ) {
			foreach ( $cookies as $new_cookie ) {
				// Cast: the stored side is read as a string, so an int id never matched itself.
				$signature_id = (string) ( $new_cookie['signature_id'] ?? '' );

				if ( empty( $signature_id ) ) {
					continue; // Skip cookies without signature.
				}

				// A catalog stand-in for a cookie already observed for real adds
				// nothing and would sit beside it as a duplicate.
				if ( $this->is_covered_by_observation( $existing_cookies, $new_cookie ) ) {
					continue;
				}

				// A richer cloud scan absorbs the browser-collected row it supersedes. An
				// assisted scan mints its own id for a cookie it saw first, and the cloud
				// scanner derives ids server-side from data a browser can't see, so the ids
				// never agree - without this the cookie stores under both and prints twice.
				$incoming_identity = Cookie_Identity::key_for( $new_cookie );
				$incoming_assisted = Normalizer::is_assisted_signature( (string) $signature_id );
				$incoming_observed = self::is_observation_row( $new_cookie );
				$incoming_declared = self::is_declared_row( $new_cookie );
				$absorb_assisted   = $scan_type === 'saas' && ! $incoming_assisted;

				// Remove the rows this cookie replaces, from ALL categories: the same
				// signature_id (same cookie seen again); a catalog-declared row for the same
				// cookie (stored under the catalog's `declared:<service>:<name>` id, so a
				// signature match never finds it and it used to survive alongside the observed
				// row, listing the cookie twice - merge_declared_cookies() absorbs it when both
				// land in one scan); and a browser-collected `assisted:` row a cloud scan
				// supersedes. Collected first, removed after: re-indexing mid-iteration would
				// invalidate the indexes still to be visited.
				$found_existing = false;
				$to_remove      = [];
				$replaced       = null;

				foreach ( $existing_cookies as $existing_category => $existing_category_cookies ) {
					foreach ( $existing_category_cookies as $index => $existing_cookie ) {
						$existing_signature = (string) ( $existing_cookie['signature_id'] ?? '' );
						$same_signature     = $existing_signature === $signature_id;
						$superseded         = $absorb_assisted
							&& Normalizer::is_assisted_signature( $existing_signature )
							&& Cookie_Identity::key_for( $existing_cookie ) === $incoming_identity;

						// Same cookie, new signature id: the scan API hashes a TTL bucket
						// into that id, so an unchanged cookie can return a different one
						// and evicting by id alone appended a second row every scan.
						// Same-provenance only, so assisted never overwrites cloud.
						$resurveyed = $incoming_observed
							&& self::is_observation_row( $existing_cookie )
							&& $incoming_assisted === Normalizer::is_assisted_signature( $existing_signature )
							&& Cookie_Identity::key_for( $existing_cookie ) === $incoming_identity;

						// Two catalog services can declare one cookie (`_ga` by google-analytics
						// and universal-analytics), each under its own `declared:` id.
						$redeclared = $incoming_declared
							&& self::is_declared_row( $existing_cookie )
							&& Cookie_Identity::key_for( $existing_cookie ) === $incoming_identity;

						if ( $same_signature || $superseded || $resurveyed || $redeclared || $this->supersedes_declared( $existing_cookie, $new_cookie ) ) {
							$to_remove[ $existing_category ][] = $index;
							$found_existing                    = true;
							$replaced                          = $replaced ?? $existing_cookie;
						}
					}
				}

				foreach ( $to_remove as $existing_category => $indexes ) {
					foreach ( $indexes as $index ) {
						unset( $existing_cookies[ $existing_category ][ $index ] );
					}
					$existing_cookies[ $existing_category ] = array_values( $existing_cookies[ $existing_category ] );
				}

				if ( is_array( $replaced ) ) {
					$new_cookie = self::inherit_from_replaced( $new_cookie, $replaced );
				}

				// Bucket by the possibly-inherited category, not the scan's.
				$target_category = (string) ( $new_cookie['category'] ?? $category );

				if ( ! isset( $existing_cookies[ $target_category ] ) ) {
					$existing_cookies[ $target_category ] = [];
				}

				$existing_cookies[ $target_category ][] = $new_cookie;

				// Track if new or updated.
				if ( $found_existing ) {
					$updated_count++;
				} else {
					$new_count++;
				}
			}
		}

		// Save to database.
		Update::option( SURECOOKIE_SCANNED_COOKIES_OPTION, $existing_cookies );

		// Update scan history.
		$total_cookies = $this->get_cookies_count( $existing_cookies );
		if ( $record_history ) {
			$this->update_scan_history( $total_cookies, $scan_type, $coverage );
		}

		// Log results.
		if ( $new_count > 0 && $updated_count > 0 ) {
			Logger::get_instance()->save_log( sprintf( '%d new, %d updated (total: %d).', $new_count, $updated_count, $total_cookies ) );
		} elseif ( $new_count > 0 ) {
			Logger::get_instance()->save_log( sprintf( '%d new (total: %d).', $new_count, $total_cookies ) );
		} elseif ( $updated_count > 0 ) {
			Logger::get_instance()->save_log( sprintf( '%d updated (total: %d).', $updated_count, $total_cookies ) );
		} else {
			Logger::get_instance()->save_log( sprintf( 'No changes (total: %d).', $total_cookies ) );
		}
	}

	/**
	 * Whether one of two rows for the same cookie supersedes the other, so only one is kept.
	 *
	 * Exactly one of the pair may be catalog-declared, and the observed row always wins:
	 * it carries the runtime attributes, and merge_declared_cookies() already folded the
	 * curated classification onto it when both landed in one scan. Checked BOTH directions
	 * since either can be the stored one - declared first then observed (embed blocked, then
	 * loaded), or observed first then declared (script seen but cookie unset: consent-gated
	 * tags, delay-until-interaction optimisers, challenge pages).
	 *
	 * Identity is the exact name+domain key only. An earlier revision also matched name
	 * alone for a first-party declared row (to catch shop.example.com scoping `_ga` to
	 * .example.com), but absorbing it deletes a row the admin may have categorised while
	 * CookieCategoryMemory still keys the pin to the old domain, orphaning the pin so the
	 * category silently reverts next scan. Losing a compliance decision beats a duplicate
	 * row, so that case waits on a change that moves the memory key too - see issue #876.
	 *
	 * @param array<string, mixed> $existing Stored cookie row.
	 * @param array<string, mixed> $incoming Cookie about to be stored.
	 * @since 1.3.0
	 * @return bool
	 */
	private function supersedes_declared( array $existing, array $incoming ): bool {
		// Stored row is the catalog stand-in and incoming is a real observation, so the
		// observation replaces it. Two declared rows pair up on identity via `$redeclared`,
		// two observed rows via `$resurveyed`, both in the caller.
		if ( ! self::is_declared_row( $existing ) || self::is_declared_row( $incoming ) ) {
			return false;
		}

		return Cookie_Identity::key_for( $existing ) === Cookie_Identity::key_for( $incoming );
	}

	/**
	 * Whether an incoming catalog-declared cookie is already covered by a stored
	 * observation, and so should not be stored at all.
	 *
	 * Mirror image of {@see self::supersedes_declared()}. A scan can detect a service's
	 * script without the cookie being set (consent-gated tag, delay-until-interaction
	 * optimiser, challenge page), then the catalog declares a cookie a previous scan
	 * already observed - the same duplicate seen from the other side.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $existing_cookies Stored cookies by category.
	 * @param array<string, mixed>                            $incoming         Cookie about to be stored.
	 * @since 1.3.0
	 * @return bool
	 */
	private function is_covered_by_observation( array $existing_cookies, array $incoming ): bool {
		if ( ! self::is_declared_row( $incoming ) ) {
			return false;
		}

		$identity = Cookie_Identity::key_for( $incoming );

		foreach ( $existing_cookies as $rows ) {
			foreach ( $rows as $existing ) {
				if ( self::is_declared_row( $existing ) ) {
					continue;
				}

				if ( Cookie_Identity::key_for( $existing ) === $identity ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Whether a stored row came from the Known Services catalog rather than from an
	 * observation or the administrator.
	 *
	 * Checks the signature prefix as well as `source`, so rows written before the
	 * `source` marker existed are still recognised.
	 *
	 * @param array<string, mixed> $row Stored cookie row.
	 * @since 1.3.0
	 * @return bool
	 */
	private static function is_declared_row( array $row ): bool {
		if ( ( $row['source'] ?? '' ) === 'declared' ) {
			return true;
		}

		return strncmp( (string) ( $row['signature_id'] ?? '' ), 'declared:', 9 ) === 0;
	}

	/**
	 * Fill blanks in a row from the row it replaces, so a re-scan enriches rather
	 * than strips it.
	 *
	 * The scan API sends classification only when the SaaS resolved a canonical, so
	 * a re-scan can arrive with no provider/purpose/description and an
	 * `uncategorized` category. Cloud-path counterpart of
	 * {@see Normalizer::merge_without_downgrade()}, on the stored row shape.
	 *
	 * @param array<string, mixed> $incoming    Row about to be stored.
	 * @param array<string, mixed> $existing    Row it replaces.
	 * @param bool                 $honour_pins Leave a pinned cookie's category alone. Off when folding a
	 *                                          scan's own siblings, which must stay the scanner's view.
	 * @since 1.3.1
	 * @since 1.8.0 Added $honour_pins.
	 * @return array<string, mixed>
	 */
	private static function inherit_from_replaced( array $incoming, array $existing, bool $honour_pins = true ): array {
		// 'duration' carries the catalog's authored day count, which no scan reports.
		// Omitting it dropped that value whenever a scan replaced the row, while
		// First_Party_Repair::CURATED_FIELDS had always carried it. A session-scoped
		// observation is a retraction, so it must not inherit a day count back.
		$fields = [ 'provider', 'purpose', 'description', 'expires', 'duration', 'expiry_bucket' ];

		// A stored provider naming an unrelated website must not outlive the scan that
		// wrote it: inheriting it kept a stranger on the policy forever (#1527). Blank is
		// deliberate - the catalog or the next scan can still fill the cell.
		if ( Normalizer::is_stranger_provider( $existing ) ) {
			$fields = array_diff( $fields, [ 'provider' ] );
		}

		if ( ( $incoming['expiry_bucket'] ?? '' ) === 'session' ) {
			$fields = array_diff( $fields, [ 'duration' ] );
		}

		foreach ( $fields as $field ) {
			if ( self::is_blank_field( $incoming[ $field ] ?? null ) && ! self::is_blank_field( $existing[ $field ] ?? null ) ) {
				$incoming[ $field ] = $existing[ $field ];
			}
		}

		// An omitted flag and an explicit false are indistinguishable after
		// transform, so never turn a stored true into a false.
		foreach ( [ 'httpOnly', 'secure' ] as $flag ) {
			if ( ! empty( $existing[ $flag ] ) ) {
				$incoming[ $flag ] = true;
			}
		}

		// `uncategorized` means the scan had no classification, not a decision. An
		// admin pin already sits on $incoming via CookieCategoryMemory and wins.
		$existing_category = (string) ( $existing['category'] ?? '' );

		if ( ( $incoming['category'] ?? '' ) === 'uncategorized'
			&& $existing_category !== ''
			&& $existing_category !== 'uncategorized'
			&& ( ! $honour_pins || CookieCategoryMemory::remembered_category( $incoming ) === '' )
		) {
			$incoming['category'] = $existing_category;
		}

		return $incoming;
	}

	/**
	 * Whether a stored field carries no usable value.
	 *
	 * @param mixed $value Field value.
	 * @since 1.3.1
	 * @return bool
	 */
	private static function is_blank_field( $value ): bool {
		return $value === null || ( is_string( $value ) && trim( $value ) === '' );
	}

	/**
	 * Whether a row is a scan observation, and so may be replaced when a later scan
	 * re-observes the same cookie.
	 *
	 * Excludes catalog-declared rows (paired by {@see self::supersedes_declared()})
	 * and hand-added `custom_` rows, which a scan must never drop.
	 *
	 * @param array<string, mixed> $row Cookie row.
	 * @since 1.3.1
	 * @return bool
	 */
	private static function is_observation_row( array $row ): bool {
		if ( self::is_declared_row( $row ) ) {
			return false;
		}

		return strncmp( (string) ( $row['signature_id'] ?? '' ), 'custom_', 7 ) !== 0;
	}

	/**
	 * Get cookies count.
	 *
	 * @param array<string, array<int, array<string, mixed>>> $all_cookies All cookies array.
	 * @since 0.0.1
	 * @return int
	 */
	private function get_cookies_count( array $all_cookies ): int {
		if ( empty( $all_cookies ) ) {
			return 0;
		}

		$count = 0;
		foreach ( $all_cookies as $cookies ) {
			$count += count( $cookies );
		}

		return $count;
	}

	/**
	 * How much of the site this scan saw, for the published policy to state.
	 *
	 * @param string $plan_id Plan this scan belongs to, '' for an ordinary scan.
	 * @param int    $scanned Pages this scan ingested - for a plan, across all its slices.
	 * @since 1.10.0
	 * @return array{pages_scanned: int, pages_total: int, coverage_outcome: string}
	 */
	private function scan_coverage( string $plan_id, int $scanned ): array {
		$plan = ScanPlanState::get();

		// State from another plan describes another manifest, so the scan states
		// only what it can vouch for itself.
		if ( $plan_id === '' || (string) ( $plan['plan_id'] ?? '' ) !== $plan_id ) {
			return [
				'pages_scanned'    => $scanned,
				'pages_total'      => 0,
				'coverage_outcome' => '',
			];
		}

		$total   = (int) ( $plan['total_urls'] ?? 0 );
		$outcome = (string) ( $plan['status'] ?? '' );

		// The denominator is the site, never the manifest. A plan covers less than the
		// site whenever a ceiling truncated it - the plugin's own truncation included,
		// which the SaaS never reports - or the owner picked a subset of post types,
		// and such a plan still ends as `completed`. Without this a 100-page sample of
		// a 5,400-page site publishes as a scan of all of it. The manifest's non-entry
		// URLs count on both sides, so a posts-index home never stands in for an entry.
		$total = max( $total, ( new PublishedContentService() )->get_published_count() + (int) ( $plan['extra_urls'] ?? 0 ) );

		// Only a real ceiling may claim the page-limit reason, and only for a plan that ran its
		// truncated manifest out: one that converged stopped early, one that failed never got there.
		if ( ! empty( $plan['ceiling_applied'] ) && $outcome === 'completed' ) {
			$outcome = 'capped';
		}

		return [
			// Only what this install actually ingested. The plan's own counter counts
			// pages the SaaS finished, which may include results we never fetched, and
			// a policy must never claim a broader basis than the list it publishes.
			'pages_scanned'    => $scanned,
			'pages_total'      => $total,
			'coverage_outcome' => $outcome,
		];
	}

	/**
	 * Update scan history option.
	 *
	 * Stores only the latest scan record.
	 *
	 * @param int                  $cookies_count Number of cookies found.
	 * @param string               $scan_type     Scanner that produced this set.
	 * @param array<string, mixed> $coverage      Coverage figures from {@see self::scan_coverage()}.
	 * @since 0.0.1
	 * @since 1.3.0 Added `$scan_type`.
	 * @since 1.10.0 Added `$coverage`.
	 * @return void
	 */
	private function update_scan_history( int $cookies_count, string $scan_type = 'saas', array $coverage = [] ): void {
		$option = get_option( SURECOOKIE_SCANNED_DETAILS_OPTION, [] );

		if ( ! is_array( $option ) ) {
			$option = [];
		}

		$total_scans = isset( $option['total_scans'] ) ? (int) $option['total_scans'] : 0;

		// Merge (don't replace) so the change-detection keys (reported_snapshot/changes)
		// written by the Automatic Scanning recorder survive this basic-field update and
		// stay available as the next scan's diff baseline.
		$history = array_merge(
			$option,
			[
				'date'          => current_time( 'mysql' ),
				'cookies_count' => $cookies_count,
				'scan_type'     => $scan_type,
				'total_scans'   => $total_scans + 1, // Required for future analytics.
				'success'       => ! in_array( (string) ( $coverage['coverage_outcome'] ?? '' ), Scan_Coverage::UNFINISHED, true ),
			],
			// Always overwritten, never merged into: the previous scan's coverage
			// describes a different set of pages, and the published policy states it
			// as fact.
			$coverage
		);

		Update::option( SURECOOKIE_SCANNED_DETAILS_OPTION, $history );
	}
}
