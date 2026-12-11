<div class="wrap">
	<?php
		\SureCart::render( 'layouts/partials/admin-index-styles' );
	?>

	<div id="app"></div>

	<?php
		\SureCart::render(
			'layouts/partials/admin-index-header',
			[ 'title' => __( 'Cancellation Attempts', 'surecart' ) ]
		);
		?>
	<form id="posts-filter" method="get">
		<?php $table->display(); ?>

		<div id="ajax-response"></div>
	</form>
</div>
