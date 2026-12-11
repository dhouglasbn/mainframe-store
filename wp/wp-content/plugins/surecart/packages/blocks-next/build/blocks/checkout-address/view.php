<?php
$wrapper_attrs = get_block_wrapper_attributes(
	array( 'class' => 'sc-checkout-address' )
);
?>

<div <?php echo $wrapper_attrs; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped by get_block_wrapper_attributes(). ?>>
	<?php echo $content; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- inner-block HTML, escaped per-block. ?>
</div>
