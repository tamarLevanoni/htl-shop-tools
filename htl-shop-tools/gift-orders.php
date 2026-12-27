<?php

namespace HTL\Shop;

defined( 'ABSPATH' ) || exit;

const GIFT_OPTION = 'htl_shop_gift_fields';
const GIFT_LINE = '_htl_shop_gift_details';
const GIFT_ORDER_SNAPSHOT = '_htl_shop_gift_legacy';
const GIFT_ORDER = '_htl_shop_gift_order';
const GIFT_CITY = '_htl_shop_gift_city';
const GIFT_TARGET = '_htl_shop_gift_target';
const GIFT_ORG = '_htl_shop_gift_organisation';

function gift_defaults(): array {
	return [
		'enabled'  => true,
		'redirect' => true,
		'products' => [ 5806 ],
		'targets'  => [
			'community' => 'בית הכנסת של היישוב או הקהילה',
			'rabbi'     => 'רב בית הכנסת או הקהילה',
			'school'    => 'מוסד חינוכי או ישיבה',
			'staff'     => 'מנהל, רב מוסד, ר״מ, מורה או רכז',
		],
		'fields'   => [
			'contact'     => [ 'label' => 'שם איש הקשר', 'type' => 'text', 'required' => true, 'targets' => [ 'community', 'school' ], 'filter' => '' ],
			'person_name' => [ 'label' => 'שם', 'type' => 'text', 'required' => true, 'targets' => [ 'rabbi', 'staff' ], 'filter' => '' ],
			'role'        => [ 'label' => 'התפקיד שלך', 'type' => 'text', 'required' => false, 'targets' => [ 'community', 'rabbi', 'school', 'staff' ], 'filter' => '' ],
			'email'       => [ 'label' => 'אימייל', 'type' => 'email', 'required' => true, 'targets' => [], 'filter' => '' ],
			'phone'       => [ 'label' => 'טלפון', 'type' => 'tel', 'required' => true, 'targets' => [], 'filter' => '' ],
			'city'        => [ 'label' => 'עיר', 'type' => 'text', 'required' => true, 'targets' => [], 'filter' => 'city' ],
			'community'   => [ 'label' => 'שם בית הכנסת או הקהילה', 'type' => 'text', 'required' => true, 'targets' => [ 'community', 'rabbi' ], 'filter' => 'organisation' ],
			'rabbi'       => [ 'label' => 'שם הרב', 'type' => 'text', 'required' => true, 'targets' => [ 'rabbi' ], 'filter' => '' ],
			'institution' => [ 'label' => 'שם המוסד', 'type' => 'text', 'required' => true, 'targets' => [ 'school', 'staff' ], 'filter' => 'organisation' ],
		],
	];
}

function gift_config(): array {
	$config = get_option( GIFT_OPTION );
	return is_array( $config ) ? $config + gift_defaults() : gift_defaults();
}

function gift_product( int $id ): bool {
	$config = gift_config();
	return $config['enabled'] && in_array( $id, $config['products'], true );
}

function gift_payload( array $raw, array $config ): array|\WP_Error {
	$target = sanitize_key( is_string( $raw['target'] ?? null ) ? $raw['target'] : '' );
	$errors = new \WP_Error();
	if ( $config['targets'] && ! isset( $config['targets'][ $target ] ) ) {
		$errors->add( 'gift_target', 'בחרו למי מיועדת סדרת המתנה.' );
	}
	$data = [ 'target' => $target, 'target_label' => $config['targets'][ $target ] ?? '', 'fields' => [] ];
	$values = is_array( $raw['fields'] ?? null ) ? $raw['fields'] : [];
	foreach ( $config['fields'] as $key => $field ) {
		if ( $field['targets'] && ! in_array( $target, $field['targets'], true ) ) {
			continue;
		}
		$value = is_string( $values[ $key ] ?? null ) ? $values[ $key ] : '';
		$value = limit_gift_text( $field['type'] === 'textarea' ? sanitize_textarea_field( $value ) : sanitize_text_field( $value ), $field['type'] === 'textarea' ? 500 : 150 );
		if ( $value === '' && $field['required'] ) {
			$errors->add( 'gift_' . $key, 'יש למלא את השדה ״' . $field['label'] . '״.' );
		} elseif ( $value !== '' && $field['type'] === 'email' && ! is_email( $value ) ) {
			$errors->add( 'gift_' . $key, 'הזינו כתובת אימייל תקינה בשדה ״' . $field['label'] . '״.' );
		} elseif ( $value !== '' && $field['type'] === 'tel' && ! preg_match( '/^\+?[0-9]{7,15}$/D', preg_replace( '/[ ().-]/', '', $value ) ) ) {
			$errors->add( 'gift_' . $key, 'הזינו מספר טלפון תקין בשדה ״' . $field['label'] . '״.' );
		}
		if ( $value !== '' ) {
			$data['fields'][ $key ] = [ 'label' => $field['label'], 'value' => $value, 'filter' => $field['filter'] ];
		}
	}
	return $errors->has_errors() ? $errors : $data;
}

function limit_gift_text( string $text, int $limit ): string {
	return function_exists( 'mb_substr' ) ? mb_substr( $text, 0, $limit ) : implode( '', array_slice( preg_split( '//u', $text, -1, PREG_SPLIT_NO_EMPTY ) ?: [], 0, $limit ) );
}

function gift_post(): array {
	$value = $_POST['htl_gift'] ?? [];
	return is_array( $value ) ? wp_unslash( $value ) : [];
}

function render_gift_fields( array $config, array $previous = [] ): void {
	$target = is_string( $previous['target'] ?? null ) ? $previous['target'] : '';
	?>
	<fieldset class="htl-gift-fields" data-htl-gift dir="rtl">
		<legend>פרטי סדרת המתנה</legend>
		<?php if ( $config['targets'] ) : ?>
			<fieldset class="htl-gift-targets">
				<legend>למי מיועדת הסדרה? <span aria-hidden="true">*</span></legend>
				<div class="htl-gift-grid">
					<?php foreach ( $config['targets'] as $key => $label ) : ?>
						<label class="htl-gift-target">
							<input type="radio" name="htl_gift[target]" value="<?php echo esc_attr( $key ); ?>" <?php checked( $target, $key ); ?> required data-htl-target>
							<span><?php echo esc_html( $label ); ?></span>
						</label>
					<?php endforeach; ?>
				</div>
			</fieldset>
		<?php endif; ?>
		<div class="htl-gift-grid">
		<?php foreach ( $config['fields'] as $key => $field ) :
			$value = $previous['fields'][ $key ] ?? '';
			$value = is_string( $value ) ? $value : '';
			$input_name = 'htl_gift[fields][' . $key . ']';
			$is_conditional = $field['targets'] !== [];
			?>
			<label data-htl-field="<?php echo esc_attr( implode( ' ', $field['targets'] ) ); ?>" data-required="<?php echo $field['required'] ? '1' : '0'; ?>">
				<span><?php echo esc_html( $field['label'] ); ?><?php if ( $field['required'] ) : ?> <span aria-hidden="true">*</span><?php endif; ?></span>
				<?php if ( $field['type'] === 'textarea' ) : ?>
					<textarea name="<?php echo esc_attr( $input_name ); ?>" maxlength="500" rows="2" <?php echo $field['required'] && ! $is_conditional ? 'required' : ''; ?>><?php echo esc_textarea( $value ); ?></textarea>
				<?php else : ?>
					<input name="<?php echo esc_attr( $input_name ); ?>" type="<?php echo esc_attr( $field['type'] ); ?>" value="<?php echo esc_attr( $value ); ?>" maxlength="150" <?php echo $field['required'] && ! $is_conditional ? 'required' : ''; ?>>
				<?php endif; ?>
			</label>
		<?php endforeach; ?>
		</div>
	</fieldset>
	<?php
}

add_action( 'wp_enqueue_scripts', static function (): void {
	if ( function_exists( 'is_product' ) && is_product() && gift_product( get_queried_object_id() ) ) {
		wp_enqueue_style( 'htl-gift-product', plugins_url( 'assets/gift-product.css', HTL_SHOP_TOOLS_FILE ), [], HTL_SHOP_TOOLS_VERSION );
		wp_enqueue_script( 'htl-gift-product', plugins_url( 'assets/gift-product.js', HTL_SHOP_TOOLS_FILE ), [], HTL_SHOP_TOOLS_VERSION, true );
	}
} );

add_action( 'woocommerce_before_add_to_cart_button', static function (): void {
	global $product;
	if ( $product instanceof \WC_Product && gift_product( $product->get_id() ) ) {
		render_gift_fields( gift_config(), gift_post() );
	}
} );

add_filter( 'woocommerce_product_add_to_cart_url', static function ( string $url, \WC_Product $product ): string {
	return gift_product( $product->get_id() ) ? $product->get_permalink() : $url;
}, 10, 2 );
add_filter( 'woocommerce_product_add_to_cart_text', static function ( string $text, \WC_Product $product ): string {
	return gift_product( $product->get_id() ) ? 'מילוי פרטי המתנה' : $text;
}, 10, 2 );
add_filter( 'woocommerce_product_supports', static function ( bool $supported, string $feature, \WC_Product $product ): bool {
	return $supported && ! ( $feature === 'ajax_add_to_cart' && gift_product( $product->get_id() ) );
}, 10, 3 );

add_filter( 'woocommerce_add_to_cart_redirect', static function ( $url, $product = null ) {
	if ( gift_config()['redirect'] && $product instanceof \WC_Product && gift_product( $product->get_parent_id() ?: $product->get_id() ) ) {
		return wc_get_checkout_url();
	}
	return $url;
}, 99, 2 );

add_filter( 'woocommerce_add_to_cart_validation', static function ( bool $valid, int $id ): bool {
	if ( ! $valid || ! gift_product( $id ) ) {
		return $valid;
	}
	$result = gift_payload( gift_post(), gift_config() );
	if ( ! is_wp_error( $result ) ) {
		return true;
	}
	foreach ( $result->get_error_messages() as $message ) {
		wc_add_notice( esc_html( $message ), 'error' );
	}
	return false;
}, 10, 2 );

add_filter( 'woocommerce_add_cart_item_data', static function ( array $data, int $id ): array {
	if ( gift_product( $id ) ) {
		$gift = gift_payload( gift_post(), gift_config() );
		if ( is_wp_error( $gift ) ) {
			throw new \Exception( 'מלאו את פרטי סדרת המתנה בעמוד המוצר לפני ההוספה לסל.' );
		}
		$data[ GIFT_LINE ] = $gift;
	}
	return $data;
}, 10, 2 );

add_action( 'woocommerce_check_cart_items', static function (): void {
	foreach ( WC()->cart->get_cart() as $item ) {
		if ( gift_product( (int) $item['product_id'] ) && ! is_array( $item[ GIFT_LINE ] ?? null ) ) {
			$message = sprintf( 'יש למלא את פרטי סדרת המתנה ב<a href="%s">עמוד המוצר</a> ולהוסיף אותה מחדש לסל.', esc_url( get_permalink( $item['product_id'] ) ) );
			if ( ! wc_has_notice( $message, 'error' ) ) {
				wc_add_notice( $message, 'error' );
			}
		}
	}
} );

add_filter( 'woocommerce_get_item_data', static function ( array $display, array $item ): array {
	$target = $item[ GIFT_LINE ]['target_label'] ?? '';
	if ( $target !== '' ) {
		$display[] = [ 'key' => 'מיועד ל', 'value' => esc_html( $target ) ];
	}
	foreach ( $item[ GIFT_LINE ]['fields'] ?? [] as $field ) {
		if ( $field['filter'] === 'organisation' ) {
			$display[] = [ 'key' => esc_html( $field['label'] ), 'value' => esc_html( $field['value'] ) ];
		}
	}
	return $display;
}, 10, 2 );

add_action( 'woocommerce_checkout_create_order_line_item', static function ( \WC_Order_Item_Product $item, string $key, array $data ): void {
	if ( is_array( $data[ GIFT_LINE ] ?? null ) ) {
		$item->add_meta_data( GIFT_LINE, $data[ GIFT_LINE ], true );
	}
}, 10, 3 );

function gift_records( \WC_Order $order ): array {
	$records = [];
	foreach ( $order->get_items() as $item ) {
		$details = $item->get_meta( GIFT_LINE );
		if ( is_array( $details ) ) {
			$records[] = $details + [ 'product' => $item->get_name() ];
		}
	}
	if ( ! $records ) {
		$snapshot = $order->get_meta( GIFT_ORDER_SNAPSHOT );
		if ( is_array( $snapshot ) ) {
			$records[] = $snapshot + [ 'product' => 'סדרת מתנה' ];
		}
	}
	return $records;
}

function index_gift_order( \WC_Order $order ): void {
	$records = gift_records( $order );
	foreach ( [ GIFT_CITY, GIFT_TARGET, GIFT_ORG ] as $key ) {
		$order->delete_meta_data( $key );
	}
	if ( ! $records ) {
		$order->delete_meta_data( GIFT_ORDER );
		return;
	}
	$order->update_meta_data( GIFT_ORDER, 'yes' );
	$index = [];
	foreach ( $records as $record ) {
		if ( ! empty( $record['target'] ) ) {
			$index[ GIFT_TARGET ][] = $record['target'];
		}
		foreach ( $record['fields'] as $field ) {
			$key = match ( $field['filter'] ) {
				'city' => GIFT_CITY,
				'organisation' => GIFT_ORG,
				default => '',
			};
			if ( $key !== '' ) {
				$index[ $key ][] = $field['value'];
			}
		}
	}
	foreach ( $index as $key => $values ) {
		foreach ( array_unique( $values ) as $value ) {
			$order->add_meta_data( $key, $value );
		}
	}
}

add_action( 'woocommerce_checkout_create_order', __NAMESPACE__ . '\\index_gift_order', 20 );
add_action( 'woocommerce_store_api_checkout_update_order_meta', __NAMESPACE__ . '\\index_gift_order', 20 );

add_action( 'woocommerce_admin_order_data_after_billing_address', static function ( \WC_Order $order ): void {
	foreach ( gift_records( $order ) as $record ) {
		echo '<section class="htl-gift-order"><h3>פרטי סדרת המתנה</h3><p><strong>' . esc_html( $record['product'] ) . '</strong>';
		if ( $record['target_label'] !== '' ) {
			echo '<br>' . esc_html( $record['target_label'] );
		}
		echo '</p><dl>';
		foreach ( $record['fields'] as $field ) {
			echo '<dt><strong>' . esc_html( $field['label'] ) . '</strong></dt><dd>' . nl2br( esc_html( $field['value'] ) ) . '</dd>';
		}
		echo '</dl></section>';
	}
} );
