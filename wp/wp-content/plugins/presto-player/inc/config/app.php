<?php
/**
 * Application configuration file.
 *
 * @package PrestoPlayer
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

return array(

	/*
	|--------------------------------------------------------------------------
	| Autoloaded Components
	|--------------------------------------------------------------------------
	|
	| The component classes listed here will be automatically loaded on the
	| request to your application.
	|
	*/
	'components'     => array(
		// Seeder.
		\PrestoPlayer\Seeds\Seeder::class,

		// Files.
		\PrestoPlayer\Files::class,
		\PrestoPlayer\Attachment::class,

		// Blocks.
		\PrestoPlayer\Blocks\SelfHostedBlock::class,
		\PrestoPlayer\Blocks\YouTubeBlock::class,
		\PrestoPlayer\Blocks\VimeoBlock::class,
		\PrestoPlayer\Blocks\ReusableVideoBlock::class,
		\PrestoPlayer\Blocks\ReusableEditBlock::class,
		\PrestoPlayer\Blocks\AudioBlock::class,
		\PrestoPlayer\Blocks\MediaHubBlock::class,
		\PrestoPlayer\Blocks\PopupBlock::class,
		\PrestoPlayer\Blocks\PopupTriggerBlock::class,
		\PrestoPlayer\Blocks\PopupMediaBlock::class,

		// Block services.
		\PrestoPlayer\Services\Blocks\YoutubeBlockService::class,
		\PrestoPlayer\Services\Blocks\VimeoBlockService::class,
		\PrestoPlayer\Services\Blocks\PopupTriggerService::class,

		// Integrations.
		\PrestoPlayer\Integrations\Kadence::class,
		\PrestoPlayer\Integrations\Divi\Divi::class,
		\PrestoPlayer\Integrations\Elementor\Elementor::class,
		\PrestoPlayer\Integrations\BeaverBuilder\BeaverBuilder::class,
		\PrestoPlayer\Integrations\LearnDash\LearnDash::class,
		\PrestoPlayer\Integrations\Tutor\Tutor::class,
		\PrestoPlayer\Integrations\Lifter\Lifter::class,

		// Services.
		\PrestoPlayer\Services\NpsSurvey::class,
		\PrestoPlayer\Services\Migrations::class,
		\PrestoPlayer\Services\Translation::class,
		\PrestoPlayer\Services\Player::class,
		\PrestoPlayer\Services\Shortcodes::class,
		\PrestoPlayer\Services\Menu::class,
		\PrestoPlayer\Services\Promotion::class,
		\PrestoPlayer\Services\Scripts::class,
		\PrestoPlayer\Services\Blocks::class,
		\PrestoPlayer\Services\Settings::class,
		\PrestoPlayer\Services\Abilities\Module::class,

		// OAuth + MCP auth. Module always registers (installs the schema on the
		// enable transition); Bootstrap registers the gated endpoints only when
		// AI access is on.
		\PrestoPlayer\Services\OAuth\Module::class,
		\PrestoPlayer\Services\OAuth\Bootstrap::class,

		\PrestoPlayer\Services\VideoPostType::class,
		\PrestoPlayer\Services\ReusableVideos::class,
		\PrestoPlayer\Services\AdminNotices::class,
		\PrestoPlayer\Services\FeatureAnnounce::class,
		\PrestoPlayer\Services\Usage::class,
		\PrestoPlayer\Services\ProCompatibility::class,
		\PrestoPlayer\Services\Compatibility::class,
		\PrestoPlayer\Services\AjaxActions::class,
		\PrestoPlayer\Services\PluginInstaller::class,
		\PrestoPlayer\Services\Onboarding::class,
		\PrestoPlayer\Services\Learn::class,

		// License.
		\PrestoPlayer\Services\License\License::class,

		// API.
		\PrestoPlayer\Services\API\RestPresetsController::class,
		\PrestoPlayer\Services\API\RestAudioPresetsController::class,
		\PrestoPlayer\Services\API\RestSettingsController::class,
		\PrestoPlayer\Services\API\RestVideosController::class,
		\PrestoPlayer\Services\API\RestMediaPostController::class,
		\PrestoPlayer\Services\API\RestMediaListController::class,
		\PrestoPlayer\Services\API\RestEmailSubmissionsController::class,
		\PrestoPlayer\Services\API\RestLicenseController::class,
	),

	/*
	|--------------------------------------------------------------------------
	| Autoloaded Pro Components
	|--------------------------------------------------------------------------
	|
	| The component classes listed here will be automatically loaded
	| if another plugin adds to this filter
	|
	*/
	'pro_components' => apply_filters( 'presto_player_pro_components', array() ),
);
