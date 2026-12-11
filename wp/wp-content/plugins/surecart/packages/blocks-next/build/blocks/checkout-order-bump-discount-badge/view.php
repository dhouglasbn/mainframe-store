<?php
$wrapper_attrs = get_block_wrapper_attributes( array( 'class' => 'sc-order-bump__tag sc-tag sc-tag--primary' ) );
?>
<span
	<?php echo $wrapper_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by get_block_wrapper_attributes(). ?>
	data-wp-bind--hidden="!state.bumpHasDiscount"
	data-wp-text="state.bumpSaveText"
	hidden
></span>
