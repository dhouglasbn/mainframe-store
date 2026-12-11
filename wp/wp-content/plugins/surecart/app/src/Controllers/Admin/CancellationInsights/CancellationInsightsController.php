<?php

namespace SureCart\Controllers\Admin\CancellationInsights;

use SureCart\Controllers\Admin\CancellationInsights\CancellationInsightsListTable;
use SureCart\Controllers\Admin\AdminController;
use SureCart\Controllers\Admin\RendersEnhancedAdminView;

/**
 * Handles cancellation insights (cancellation acts) admin requests.
 */
class CancellationInsightsController extends AdminController {
	use RendersEnhancedAdminView;

	/**
	 * Render the legacy WP_List_Table view for cancellation insights.
	 */
	protected function renderWpListView() {
		$this->withHeader(
			array(
				'breadcrumbs'         => [
					'subscriptions' => [
						'title' => $this->pageTitle(),
					],
				],
				'report_url'          => $this->reportUrl(),
				'enhanced_view_promo' => $this->currentAdminPageUrl(),
			)
		);

		$table = new CancellationInsightsListTable();
		$table->prepare_items();
		return \SureCart::view( 'admin/cancellation-insights/index' )->with(
			[
				'table' => $table,
			]
		);
	}

	/**
	 * Render the DataViews SPA view for cancellation insights.
	 */
	protected function renderSpaView() {
		$this->enqueueSpaScripts( CancellationInsightsScriptsController::class );
		return $this->renderSpaShell( 'admin/cancellation-insights/spa', 'subscriptions' );
	}
}
