<div <?php echo get_block_wrapper_attributes(); ?> aria-label="<?php echo \SureCart::block()->escapeShortcodeBrackets( esc_attr( sprintf( __( 'Reviewed by %s', 'surecart' ), $formatted_name ) ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>">
	<span aria-hidden="true"><?php echo \SureCart::block()->escapeShortcodeBrackets( esc_html( $formatted_name ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?></span>
</div>
