<?php

defined( 'ABSPATH' ) || exit;

final class HTL_Shop_Tools_Series {
	public function __construct( private array $settings ) {}

	public function initialize(): void {
		if ( $this->settings['bundle_links'] ) {
			add_action( 'wp', array( $this, 'add_bundle' ) );
		}
	}

	public function add_bundle(): void {
		if ( empty( $_GET['add_bundle'] ) || ! is_string( $_GET['add_bundle'] ) || ! WC()->cart ) {
			return;
		}

		$key = sanitize_key( wp_unslash( $_GET['add_bundle'] ) );
		$groups = $this->settings['groups'];
		$bundles = array(
			'orach'   => $groups['orach']['ids'],
			'choshen' => $groups['choshen']['ids'],
			'emet'    => $groups['emet']['ids'],
			'all'     => array_unique( array_merge( $groups['orach']['ids'], $groups['choshen']['ids'] ) ),
			'gift'    => array_unique( array_merge( $groups['orach']['ids'], $groups['choshen']['ids'], $groups['emet']['ids'] ) ),
		);
		if ( empty( $bundles[ $key ] ) ) {
			return;
		}

		$coupon = isset( $_GET['coupon'] ) && is_string( $_GET['coupon'] )
			? wc_format_coupon_code( wp_unslash( $_GET['coupon'] ) )
			: '';
		// Preserve the existing same-site buttons. External and older browser requests get a confirmation.
		$origin = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
		$method = $_SERVER['REQUEST_METHOD'] ?? '';
		if ( 'POST' === $method ) {
			$source = $_SERVER['HTTP_ORIGIN'] ?? $_SERVER['HTTP_REFERER'] ?? '';
			if ( 'same-origin' !== $origin
				&& wp_parse_url( $source, PHP_URL_HOST ) !== wp_parse_url( home_url(), PHP_URL_HOST ) ) {
				wp_die( 'יש לפתוח את הקישור מתוך החנות.', 'הוספת ספרים לעגלה', array( 'response' => 403 ) );
			}
			check_admin_referer( 'htl_add_bundle_' . $key, 'htl_bundle_nonce' );
		} elseif ( 'GET' !== $method ) {
			return;
		} elseif ( ! in_array( $origin, array( 'same-origin', 'none' ), true ) ) {
			$this->show_bundle_confirmation( $key, $coupon );
		}

		$added = 0;
		foreach ( $bundles[ $key ] as $id ) {
			$product = wc_get_product( $id );
			if ( $product && $product->is_purchasable() && $product->is_in_stock() && WC()->cart->add_to_cart( $id ) ) {
				++$added;
			}
		}

		$labels = array_merge( HTL_Shop_Tools_Settings::SERIES_NAMES, array(
			'orach' => 'שאלות מהחיים',
			'all'   => 'כל הסדרות',
			'gift'  => 'סט מתנה – כל הסדרות',
		) );
		if ( $added ) {
			wc_add_notice( sprintf( 'הוספנו לסל %d פריטים מחבילת ״%s״.', $added, $labels[ $key ] ), 'success' );
		}
		if ( $added < count( $bundles[ $key ] ) ) {
			wc_add_notice( 'חלק מהפריטים לא נוספו לסל.', 'error' );
		}
		if ( $added && '' !== $coupon && ! WC()->cart->has_discount( $coupon ) ) {
			WC()->cart->apply_coupon( $coupon );
		}

		wp_safe_redirect( wc_get_cart_url(), 303 );
		exit;
	}

	private function show_bundle_confirmation( string $key, string $coupon ): void {
		nocache_headers();
		$args = array( 'add_bundle' => $key );
		if ( '' !== $coupon ) {
			$args['coupon'] = $coupon;
		}
		$action = add_query_arg( $args, wc_get_cart_url() );
		$form = '<form method="post" action="' . esc_url( $action ) . '">'
			. wp_nonce_field( 'htl_add_bundle_' . $key, 'htl_bundle_nonce', false, false )
			. '<button type="submit">הוספת הסדרה לעגלה</button></form>';
		wp_die( $form, 'הוספת ספרים לעגלה', array( 'response' => 200 ) );
	}
}
