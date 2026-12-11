<div <?php echo get_block_wrapper_attributes(); ?>>
	<?php echo \SureCart::block()->escapeShortcodeBrackets( esc_html( $block->context['review']->title ?? '' ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
</div>
