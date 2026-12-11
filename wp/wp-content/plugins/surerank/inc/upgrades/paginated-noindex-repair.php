<?php
/**
 * Paginated Noindex Repair
 *
 * Turns off the paginated noindex setting on sites where a Rank Math or
 * Yoast import switched it on by mistake.
 *
 * @package SureRank\Inc\Upgrades
 * @since 1.11.3
 */

namespace SureRank\Inc\Upgrades;

use SureRank\Inc\API\Migrations;
use SureRank\Inc\Functions\Cache_Purge;
use SureRank\Inc\Functions\Get;
use SureRank\Inc\Functions\Update;
use SureRank\Inc\Import_Export\Utils as Import_Export_Utils;
use SureRank\Inc\Importers\Rankmath\Constants as Rankmath_Constants;
use SureRank\Inc\Importers\Yoast\Constants as Yoast_Constants;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Paginated Noindex Repair
 *
 * The Rank Math importer saved the reverse of Rank Math's "Noindex Paginated
 * Single Pages" value, and the Yoast importer saved the reverse of Yoast's
 * "noindex author archives" value into the same setting. Fixing the importers
 * only helps new imports. Sites that already imported keep a saved "on" that
 * adds noindex to page 2 and later, and there is no toggle to turn it off.
 *
 * This runs once and turns the setting off only when the latest completed
 * import came from Rank Math or Yoast, no SureRank settings file was imported
 * after it, and the source plugin's own saved value shows the "on" came from
 * the bug. It never turns noindex on.
 *
 * @since 1.11.3
 */
class Paginated_Noindex_Repair {

	/**
	 * Repair version. Bump this to run the repair again on every site.
	 *
	 * @since 1.11.3
	 */
	public const VERSION = 1;

	/**
	 * Option recording the repair version already applied.
	 *
	 * @since 1.11.3
	 */
	private const VERSION_OPTION = 'surerank_paginated_noindex_repair_version';

	/**
	 * SureRank setting the importers wrote the wrong value into.
	 *
	 * @since 1.11.3
	 */
	private const SETTING = 'noindex_paginated_pages';

	/**
	 * Run the repair once per site.
	 *
	 * The version is recorded only after the repair finished or found nothing
	 * to do, so a refused write retries on the next request.
	 *
	 * @since 1.11.3
	 * @return void
	 */
	public static function maybe_run(): void {
		if ( (int) get_option( self::VERSION_OPTION, 0 ) >= self::VERSION ) {
			return;
		}

		// Read the raw option, so code level defaults are not saved as a side effect.
		$settings = Get::option( SURERANK_SETTINGS, [], 'array' );

		if ( is_array( $settings ) && ! empty( $settings[ self::SETTING ] ) && self::set_by_import_bug() ) {
			$settings[ self::SETTING ] = false;

			if ( ! Update::option( SURERANK_SETTINGS, $settings ) ) {
				return;
			}

			// Rendered heads in the REST cache and page caches still hold the
			// old robots tag, so retire them the way a settings save does.
			Update::option( SURERANK_SEO_LAST_UPDATED, time() );
			Cache_Purge::purge_all();
		}

		update_option( self::VERSION_OPTION, self::VERSION );
	}

	/**
	 * Whether the saved "on" value came from the Rank Math or Yoast import bug.
	 *
	 * Only the latest completed import is trusted, because a later import from
	 * another plugin may have written its own value. A settings file imported
	 * after it may have set the value on purpose, and nothing records what that
	 * file held, so the site is left alone.
	 *
	 * @since 1.11.3
	 * @return bool
	 */
	private static function set_by_import_bug(): bool {
		$latest = self::latest_completed_migration();

		if ( self::settings_file_imported_since( $latest['time'] ) ) {
			return false;
		}

		if ( Rankmath_Constants::PLUGIN_SLUG === $latest['slug'] ) {
			$source = get_option( 'rank-math-options-titles', [] );

			// The old importer only wrote a value when Rank Math had one, and
			// saved "on" for anything other than Rank Math's "on".
			return is_array( $source ) && ! empty( $source[ self::SETTING ] ) && 'on' !== $source[ self::SETTING ];
		}

		if ( Yoast_Constants::PLUGIN_SLUG === $latest['slug'] ) {
			$source = get_option( 'wpseo_titles', [] );

			// The old importer saved "on" when Yoast's author noindex was off.
			return is_array( $source ) && isset( $source['noindex-author-wpseo'] ) && empty( $source['noindex-author-wpseo'] );
		}

		return false;
	}

	/**
	 * The most recently completed migration.
	 *
	 * @since 1.11.3
	 * @return array{slug: string, time: int} Empty slug when no migration was completed.
	 */
	private static function latest_completed_migration(): array {
		$latest = [
			'slug' => '',
			'time' => -1,
		];

		foreach ( Migrations::get_completed_migrations() as $slug => $data ) {
			$time = (int) ( $data['timestamp'] ?? 0 );

			if ( $time > $latest['time'] ) {
				$latest = [
					'slug' => (string) $slug,
					'time' => $time,
				];
			}
		}

		return $latest;
	}

	/**
	 * Whether a SureRank settings file was imported at or after a time.
	 *
	 * By default every settings import first saves a backup whose option name
	 * ends with the import time, so those names tell when imports happened.
	 *
	 * @param int $since Unix time to compare with.
	 * @since 1.11.3
	 * @return bool
	 */
	private static function settings_file_imported_since( int $since ): bool {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time upgrade; option names have no API to list them by prefix.
		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s",
				$wpdb->esc_like( Import_Export_Utils::BACKUP_KEY_PREFIX ) . '%'
			)
		);

		foreach ( (array) $names as $name ) {
			if ( (int) substr( (string) $name, strlen( Import_Export_Utils::BACKUP_KEY_PREFIX ) ) >= $since ) {
				return true;
			}
		}

		return false;
	}
}
