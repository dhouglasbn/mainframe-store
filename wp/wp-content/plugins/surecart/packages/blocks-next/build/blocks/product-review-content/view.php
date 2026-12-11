<div <?php echo get_block_wrapper_attributes(); ?>>
	<?php echo nl2br( \SureCart::block()->escapeShortcodeBrackets( esc_html( $block->context['review']->body ?? '' ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
</div>
