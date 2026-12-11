<?php $label = $attributes['label'] ?? __( 'Sort by', 'surecart' ); ?>
<span
	<?php
	echo get_block_wrapper_attributes(
		[
			'id' => 'sort-radio-group-label-' . $sc_query_id,
		]
	);
	?>
>
	<?php echo wp_kses_post( $label ); ?>
</span>

