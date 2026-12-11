<div class="wrap">

<?php
	\SureCart::render( 'layouts/partials/admin-index-styles' );
?>

	<?php
		\SureCart::render(
			'layouts/partials/admin-index-header',
			[ 'title' => __( 'Abandoned Checkouts', 'surecart' ) ]
		);
		?>

	<div id="stats"></div>

	<form id="posts-filter" method="get">
		<?php $table->views(); ?>
		<?php $table->display(); ?>
		<div id="ajax-response"></div>
	</form>
</div>
