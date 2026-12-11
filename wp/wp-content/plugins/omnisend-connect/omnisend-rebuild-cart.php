<?php
/**
 * Omnisend Cart Rebuild Functions
 *
 * @package OmnisendPlugin
 */

defined( 'ABSPATH' ) || exit;

function omnisend_rebuild_cart_page() {
	if ( is_admin() ) {
		return;
	}

	if ( is_omnisend_cart_rebuild_url() ) {
		Omnisend_Logger::hook();
		omnisend_rebuild_cart();
	}
}

function is_omnisend_cart_rebuild_url() {
	// Nonce verification is not required here.
	// phpcs:ignore WordPress.Security.NonceVerification
	return isset( $_GET['action'] ) && $_GET['action'] === 'rebuildCart';
}

function omnisend_rebuild_cart() {
	global $woocommerce;

	// Nonce verification is not required here.
	// phpcs:ignore WordPress.Security.NonceVerification
	$encoded_omni_cart = isset( $_GET['omniCart'] ) ? sanitize_text_field( wp_unslash( $_GET['omniCart'] ) ) : '';
	if ( empty( $encoded_omni_cart ) ) {
		exit;
	}

	// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
	$omni_cart = json_decode( base64_decode( $encoded_omni_cart ), true );
	if ( ! is_array( $omni_cart ) || empty( $omni_cart['products'] ) || ! is_array( $omni_cart['products'] ) ) {
		exit;
	}

	// Validate against an empty cart, but keep the visitor's cart if no item is added.
	$previous_cart    = $woocommerce->cart->get_cart();
	$previous_coupons = $woocommerce->cart->get_applied_coupons();
	$woocommerce->cart->set_cart_contents( array() );
	$woocommerce->cart->set_applied_coupons( array() );
	$items_added = false;

	foreach ( $omni_cart['products'] as $product ) {
		if ( ! is_array( $product ) ) {
			continue;
		}

		$product_id   = absint( $product['product_id'] ?? 0 );
		$quantity     = wc_stock_amount( $product['quantity'] ?? 0 );
		$variation_id = absint( $product['variation_id'] ?? 0 );
		$variation    = array();

		if ( ! $product_id || $quantity <= 0 ) {
			continue;
		}

		$cart_product = wc_get_product( $variation_id ? $variation_id : $product_id );
		if ( $cart_product && $cart_product->is_type( 'variation' ) && isset( $product['variation'] ) && is_array( $product['variation'] ) ) {
			$parent_product       = wc_get_product( $cart_product->get_parent_id() );
			$variation_attributes = wc_get_product_variation_attributes( $cart_product->get_id() );
			foreach ( $parent_product ? $parent_product->get_attributes() : array() as $attribute ) {
				$attribute_key = 'attribute_' . sanitize_title( $attribute->get_name() );
				if ( ! $attribute->get_variation() || ! isset( $product['variation'][ $attribute_key ] ) || ! is_scalar( $product['variation'][ $attribute_key ] ) ) {
					continue;
				}

				$value       = (string) $product['variation'][ $attribute_key ];
				$value       = $attribute->is_taxonomy() ? sanitize_title( $value ) : html_entity_decode( wc_clean( $value ), ENT_QUOTES, get_bloginfo( 'charset' ) );
				$valid_value = $variation_attributes[ $attribute_key ] ?? '';

				// An empty valid value is an "Any" attribute, which accepts any of the parent's own options.
				if ( $valid_value === $value || ( '' === $valid_value && in_array( $value, $attribute->get_slugs(), true ) ) ) {
					$variation[ $attribute_key ] = $value;
				}
			}
		}

		// WPC Product Bundles/Composite read bundle contents from the request and validate them in woocommerce_add_to_cart_validation.
		// Pass raw values: sanitize_text_field strips %-encoded octets and would corrupt the id/key/qty/attrs format; the plugins clean the value themselves.
		unset( $_REQUEST['woosb_ids'], $_REQUEST['wooco_ids'] );
		foreach ( array( 'woosb_ids', 'wooco_ids' ) as $bundle_key ) {
			if ( isset( $product[ $bundle_key ] ) && is_string( $product[ $bundle_key ] ) ) {
				$_REQUEST[ $bundle_key ] = $product[ $bundle_key ];
			}
		}

		$cart_item_data = apply_filters( 'omnisend_recover_cart_item_data', array(), $product );
		if ( ! is_array( $cart_item_data ) ) {
			$cart_item_data = array();
		}

		if ( ! apply_filters( 'woocommerce_add_to_cart_validation', true, $product_id, $quantity, $variation_id, $variation, $cart_item_data ) ) {
			continue;
		}

		if ( $woocommerce->cart->add_to_cart( $product_id, $quantity, $variation_id, $variation, $cart_item_data ) ) {
			$items_added = true;
		}
	}

	unset( $_REQUEST['woosb_ids'], $_REQUEST['wooco_ids'] );

	if ( $items_added ) {
		$recovered_cart = $woocommerce->cart->get_cart();
		$woocommerce->cart->empty_cart( false );
		$woocommerce->cart->set_cart_contents( $recovered_cart );
		$woocommerce->cart->calculate_totals();
	} else {
		$woocommerce->cart->set_cart_contents( $previous_cart );
		$woocommerce->cart->set_applied_coupons( $previous_coupons );
	}

	$redirect_url = wc_get_cart_url();

	if ( ! empty( $_SERVER['QUERY_STRING'] ) ) {
		$redirect_url = add_query_arg( sanitize_text_field( wp_unslash( $_SERVER['QUERY_STRING'] ) ), '', $redirect_url );
	}

	$redirect_url = remove_query_arg( array( 'action', 'omniCart' ), $redirect_url );
	wp_safe_redirect( esc_url( $redirect_url ) );
	exit;
}

add_action( 'wp_loaded', 'omnisend_rebuild_cart_page' );
