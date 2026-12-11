<?php

namespace SureCartBlocks\Blocks\InvoiceDueDate;

use SureCartBlocks\Blocks\BaseBlock;

/**
 * Invoice due date line item.
 */
class Block extends BaseBlock {
	/**
	 * Render with a translated fallback; the saved markup holds an English literal.
	 *
	 * @param array  $attributes Block attributes.
	 * @param string $content Post content.
	 *
	 * @return string
	 */
	public function render( $attributes, $content = '' ) {
		$text = ! empty( $attributes['text'] ) ? $attributes['text'] : __( 'Due Date', 'surecart' );
		ob_start();
		?>
		<sc-line-item-invoice-due-date <?php echo get_block_wrapper_attributes(); ?>>
			<span slot="title"><?php echo esc_html( $text ); ?></span>
		</sc-line-item-invoice-due-date>
		<?php
		return ob_get_clean();
	}
}
