<?php

namespace HTL\Shop;

defined( 'ABSPATH' ) || exit;

function order_status_labels(): array {
	return [
		'wc-send'              => 'הועבר למשלוח',
		'wc-supply'            => 'סופק',
		'wc-returned'          => 'חזר לשולח',
		'wc-shipping-home'     => 'משלוח עד הבית',
		'wc-pickup-point'      => 'משלוח לנקודת איסוף',
		'wc-shipping'          => 'משלוח',
		'wc-self-pickup'       => 'איסוף עצמי',
		'wc-self-pickup-lod'   => 'איסוף עצמי מלוד',
		'wc-self-pickup-betel' => 'איסוף עצמי מבית אל',
		'wc-self-pickup-sdero' => 'איסוף עצמי משדרות',
	];
}

add_action( 'init', static function (): void {
	if ( ! function_exists( 'wc_get_order_statuses' ) ) {
		return;
	}
	foreach ( order_status_labels() as $status => $label ) {
		if ( get_post_status_object( $status ) ) {
			continue;
		}
		$count_label = $label . ' <span class="count">(%s)</span>';
		register_post_status( $status, [
			'label'                     => $label,
			'public'                    => false,
			'exclude_from_search'       => false,
			'show_in_admin_all_list'    => true,
			'show_in_admin_status_list' => true,
			'label_count'               => _n_noop( $count_label, $count_label ),
		] );
	}
}, 20 );

add_filter( 'wc_order_statuses', static fn( array $statuses ): array => $statuses + order_status_labels(), 99 );
add_filter( 'woocommerce_order_is_paid_statuses', static fn( array $statuses ): array => array_values( array_unique( [ ...$statuses, 'send', 'supply' ] ) ) );

add_filter( 'woocommerce_payment_complete_order_status', static function ( string $status, int $order_id, \WC_Order $order ): string {
	if ( $order->get_payment_method() !== 'cardcom' || ! in_array( $status, [ 'processing', 'completed' ], true ) ) {
		return $status;
	}
	if ( $order->get_meta( 'cardcom_charge_captured' ) === 'no' || $order->get_meta( '_set_Capture_Charge' ) === '1' ) {
		return 'on-hold';
	}
	return $status === 'completed' && $order->needs_processing() ? 'processing' : $status;
}, 30, 3 );

function shop_status_bulk_actions( array $actions ): array {
	$labels = order_status_labels();
	foreach ( [ 'send', 'self-pickup', 'self-pickup-lod', 'self-pickup-betel', 'self-pickup-sdero' ] as $status ) {
		$actions[ 'mark_' . $status ] ??= 'שינוי סטטוס ל' . $labels[ 'wc-' . $status ];
	}
	return $actions;
}

add_filter( 'bulk_actions-woocommerce_page_wc-orders', __NAMESPACE__ . '\\shop_status_bulk_actions', 20 );
add_filter( 'bulk_actions-edit-shop_order', __NAMESPACE__ . '\\shop_status_bulk_actions', 20 );
