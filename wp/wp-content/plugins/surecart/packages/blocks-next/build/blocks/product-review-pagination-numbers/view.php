<div <?php echo get_block_wrapper_attributes(); ?>>
	<?php foreach ( $pagination_links as $pagination_link ) : ?>
		<a
		<?php
		echo sc_html_attributes(
			[
				'class'                  => 'sc-page-link' . ( $pagination_link['current'] ? ' sc-page-link--disabled' : '' ),
				'role'                   => 'link',
				'href'                   => esc_url( $pagination_link['href'] ),
				'disabled'               => $pagination_link['current'] ? 'disabled' : null,
				'aria-disabled'          => $pagination_link['current'] ? 'true' : null,
				// translators: %s: page number.
				'aria-label'             => sprintf( __( 'Page %s', 'surecart' ), $pagination_link['name'] ) ,
				'data-wp-on--click'      => 'surecart/product-review::actions.navigate',
				'data-wp-on--mouseenter' => 'surecart/product-review::actions.prefetch',
			]
		);
		?>
		>
			<?php echo esc_html( $pagination_link['name'] ); ?>
		</a>
	<?php endforeach; ?>
</div>
