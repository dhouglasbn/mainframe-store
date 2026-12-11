<?php
$wrapper_attrs = get_block_wrapper_attributes( array( 'class' => 'sc-order-bump__description' ) );
?>
<div
	<?php echo $wrapper_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by get_block_wrapper_attributes(). ?>
	data-wp-bind--hidden="!context.bump.metadata.description"
	hidden
>
	<span data-wp-bind--innerHTML="context.bump.rendered_description"></span>
</div>
