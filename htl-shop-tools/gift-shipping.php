<?php

namespace HTL\Shop;

defined( 'ABSPATH' ) || exit;

function filter_gift_shipping( array $rates, array $package ): array {
	$settings = \HTL_Shop_Tools_Settings::get();
	foreach ( $package['contents'] ?? [] as $item ) {
		$product = $item['data'] ?? null;
		if ( ! $product instanceof \WC_Product || $settings['shipping_class'] !== $product->get_shipping_class()
			|| ! gift_product( (int) ( $item['product_id'] ?? $product->get_id() ) ) ) {
			continue;
		}
		$allowed = array_intersect_key( $rates, array_fill_keys( $settings['shipping_rates'], true ) );
		if ( \HTL_Shop_Tools_Gift_Coupon::applies_to( $package['applied_coupons'] ?? [] ) ) {
			$allowed += array_filter( $rates, static fn( \WC_Shipping_Rate $rate ): bool => 'free_shipping' === $rate->get_method_id() );
		}
		return $allowed;
	}
	return $rates;
}
