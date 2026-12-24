<?php

namespace HTL\Shop;

defined( 'ABSPATH' ) || exit;

const PACKING_OPTION = 'htl_shop_packing_slip';
const PACKING_ACTION = 'htl_shop_print_packing';
const PACKING_FORM = 'htl-shop-print-selected';
const PACKING_LIMIT = 25;

function packing_settings(): array {
	$address = array_filter( [
		get_option( 'woocommerce_store_address', '' ),
		get_option( 'woocommerce_store_address_2', '' ),
		trim( get_option( 'woocommerce_store_city', '' ) . ' ' . get_option( 'woocommerce_store_postcode', '' ) ),
	] );
	return (array) get_option( PACKING_OPTION, [] ) + [
		'sender' => get_bloginfo( 'name' ) ?: 'חיים של תורה בלוד',
		'address' => $address ? implode( ', ', $address ) : 'שפרינצק 8, לוד 7139208',
		'contact' => '',
		'title' => 'תעודת אריזה',
		'footer' => '',
		'logo_id' => 0,
		'show_logo' => true,
		'show_method' => false,
		'show_date' => false,
	];
}

function packing_logo( array $settings ): string {
	if ( ! $settings['show_logo'] ) {
		return '';
	}
	return ( $settings['logo_id'] ? wp_get_attachment_image_url( $settings['logo_id'], 'medium' ) : '' )
		?: plugins_url( 'assets/store-logo.png', HTL_SHOP_TOOLS_FILE );
}

function packing_url( int $order_id ): string {
	return add_query_arg( [
		'action' => PACKING_ACTION,
		'order' => $order_id,
		'_wpnonce' => wp_create_nonce( PACKING_ACTION . '_' . $order_id ),
	], admin_url( 'admin-post.php' ) );
}

function packing_batch_form(): void {
	?>
	<form id="<?php echo esc_attr( PACKING_FORM ); ?>" data-htl-print-batch method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" target="_blank" rel="noopener">
		<input type="hidden" name="action" value="<?php echo esc_attr( PACKING_ACTION ); ?>">
		<?php wp_nonce_field( PACKING_ACTION, '_wpnonce', false ); ?>
		<button type="submit" class="button">הדפסת תעודות אריזה</button>
	</form>
	<?php
}

function packing_order( int $id ): ?\WC_Order {
	$order = $id > 0 && current_user_can( 'edit_shop_order', $id ) ? wc_get_order( $id ) : false;
	return $order instanceof \WC_Order && $order->get_type() === 'shop_order' ? $order : null;
}

add_action( 'admin_post_' . PACKING_ACTION, static function (): void {
	if ( ! function_exists( 'wc_get_order' ) || ! current_user_can( 'edit_shop_orders' ) ) {
		wp_die( 'נדרשת הרשאה לעריכת הזמנות.', '', [ 'response' => 403 ] );
	}

	if ( ( $_SERVER['REQUEST_METHOD'] ?? '' ) === 'POST' ) {
		check_admin_referer( PACKING_ACTION );
		$ids = isset( $_POST['orders'] ) && is_array( $_POST['orders'] ) ? wp_unslash( $_POST['orders'] ) : [];
	} else {
		$id = isset( $_GET['order'] ) && is_scalar( $_GET['order'] ) ? absint( $_GET['order'] ) : 0;
		check_admin_referer( PACKING_ACTION . '_' . $id );
		$ids = [ $id ];
	}

	if ( ! $ids || count( $ids ) > PACKING_LIMIT ) {
		wp_die( 'בחרו בין הזמנה אחת ל־25 הזמנות להדפסה.', '', [ 'response' => 400 ] );
	}
	$orders = [];
	foreach ( $ids as $id ) {
		$order = is_scalar( $id ) ? packing_order( absint( $id ) ) : null;
		if ( ! $order ) {
			wp_die( 'אין גישה לאחת ההזמנות שנבחרו.', '', [ 'response' => 403 ] );
		}
		$orders[ $order->get_id() ] = $order;
	}

	packing_response_headers();
	render_packing_document( $orders, packing_settings() );
	exit;
} );

function packing_response_headers(): void {
	nocache_headers();
	header( 'Cache-Control: private, no-store, no-cache, must-revalidate, max-age=0' );
	header( 'Referrer-Policy: no-referrer' );
	header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
	header( 'Content-Type: text/html; charset=UTF-8' );
}

function render_packing_document( array $orders, array $settings, bool $preview = false ): void {
	$logo = packing_logo( $settings );
	?>
	<!doctype html>
	<html dir="rtl" lang="he">
	<head>
		<meta charset="utf-8">
		<meta name="viewport" content="width=device-width, initial-scale=1">
		<title><?php echo esc_html( $settings['title'] ); ?></title>
		<link rel="stylesheet" href="<?php echo esc_url( add_query_arg( 'ver', HTL_SHOP_TOOLS_VERSION, plugins_url( 'assets/packing.css', HTL_SHOP_TOOLS_FILE ) ) ); ?>">
		<script src="<?php echo esc_url( add_query_arg( 'ver', HTL_SHOP_TOOLS_VERSION, plugins_url( 'assets/packing-print.js', HTL_SHOP_TOOLS_FILE ) ) ); ?>" defer></script>
	</head>
	<body>
		<div class="htl-print-tools">
			<button type="button" data-htl-print>הדפסה / שמירה כ־PDF</button>
			<span><?php echo esc_html( $preview ? 'תצוגה מקדימה · נתוני דוגמה' : ( count( $orders ) === 1 ? 'תעודה אחת' : count( $orders ) . ' תעודות' ) ); ?></span>
		</div>
		<main>
			<?php foreach ( $orders as $order ) :
				$recipient = trim( $order->get_formatted_shipping_full_name() ) ?: trim( $order->get_formatted_billing_full_name() );
				$date = $order->get_date_created();
				?>
				<article class="htl-slip">
					<header class="htl-slip-heading">
						<div>
							<strong><?php echo esc_html( $settings['sender'] ); ?></strong>
							<?php if ( $settings['address'] ) : ?><div><?php echo esc_html( $settings['address'] ); ?></div><?php endif; ?>
							<?php if ( $settings['contact'] ) : ?><div><?php echo esc_html( $settings['contact'] ); ?></div><?php endif; ?>
						</div>
						<?php if ( $logo ) : ?><img src="<?php echo esc_url( $logo ); ?>" alt="" width="66" height="66"><?php endif; ?>
					</header>
					<h1><?php echo esc_html( $settings['title'] ); ?></h1>
					<dl>
						<div><dt>הזמנה</dt><dd><bdi>#<?php echo esc_html( $preview ? '1234' : $order->get_order_number() ); ?></bdi></dd></div>
						<div><dt>מקבל</dt><dd><?php echo esc_html( $recipient ?: '—' ); ?></dd></div>
						<?php if ( $settings['show_date'] && $date ) : ?>
							<div><dt>תאריך הזמנה</dt><dd><?php echo esc_html( wc_format_datetime( $date, 'd/m/Y' ) ); ?></dd></div>
						<?php endif; ?>
						<?php if ( $settings['show_method'] && $order->get_shipping_method() ) : ?>
							<div><dt>שיטת משלוח</dt><dd><?php echo esc_html( $order->get_shipping_method() ); ?></dd></div>
						<?php endif; ?>
					</dl>
					<table>
						<thead><tr><th scope="col">פריט</th><th scope="col">כמות</th></tr></thead>
						<tbody><?php foreach ( $order->get_items( 'line_item' ) as $item ) : ?>
							<tr><td><?php echo esc_html( $item->get_name() ); ?></td><td><?php echo esc_html( $item->get_quantity() ); ?></td></tr>
						<?php endforeach; ?></tbody>
					</table>
					<?php if ( $settings['footer'] ) : ?><footer><?php echo nl2br( esc_html( $settings['footer'] ) ); ?></footer><?php endif; ?>
				</article>
			<?php endforeach; ?>
		</main>
	</body>
	</html>
	<?php
}

add_action( 'woocommerce_admin_order_data_after_shipping_address', static function ( \WC_Order $order ): void {
	if ( current_user_can( 'edit_shop_orders' ) && current_user_can( 'edit_shop_order', $order->get_id() ) ) {
		printf( '<p><a class="button" href="%s" target="_blank" rel="noopener">הדפסת תעודת אריזה</a></p>', esc_url( packing_url( $order->get_id() ) ) );
	}
} );

function render_packing_settings(): void {
	$settings = packing_settings();
	?>
	<h2>הגדרות תעודת אריזה</h2>
	<?php if ( filter_text( 'saved' ) === '1' ) : ?><div class="notice notice-success inline"><p>הגדרות התעודה נשמרו.</p></div><?php endif; ?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="htl-panel" rel="noopener" data-htl-logo>
		<input type="hidden" name="action" value="htl_shop_save_packing">
		<?php wp_nonce_field( 'htl_shop_save_packing' ); ?>
		<h3>מיתוג</h3>
		<input type="hidden" name="logo_id" value="<?php echo esc_attr( $settings['logo_id'] ); ?>">
		<input type="hidden" name="show_logo" value="<?php echo $settings['show_logo'] ? '1' : '0'; ?>">
		<div class="htl-row-controls">
			<img width="66" height="66" alt="לוגו התעודה" data-htl-logo-preview src="<?php echo esc_url( packing_logo( array_replace( $settings, [ 'show_logo' => true ] ) ) ); ?>" <?php echo $settings['show_logo'] ? '' : 'hidden'; ?>>
			<button type="button" class="button" data-htl-choose-logo>בחירה מספריית המדיה</button>
			<button type="button" class="button" data-htl-reset-logo data-url="<?php echo esc_url( plugins_url( 'assets/store-logo.png', HTL_SHOP_TOOLS_FILE ) ); ?>">לוגו ברירת מחדל</button>
			<button type="button" class="button-link-delete" data-htl-remove-logo>הסרת לוגו</button>
		</div>
		<div class="htl-form-grid">
			<?php foreach ( [ 'sender' => 'שם השולח', 'title' => 'כותרת המסמך', 'address' => 'כתובת השולח', 'contact' => 'פרטי קשר' ] as $key => $label ) : ?>
				<label><?php echo esc_html( $label ); ?><input name="<?php echo esc_attr( $key ); ?>" value="<?php echo esc_attr( $settings[ $key ] ); ?>" maxlength="200" <?php echo $key === 'title' ? 'required' : ''; ?>></label>
			<?php endforeach; ?>
		</div>
		<h3>תוכן התעודה</h3>
		<div class="htl-row-controls">
			<label><input type="checkbox" name="show_date" value="1" <?php checked( $settings['show_date'] ); ?>> תאריך הזמנה</label>
			<label><input type="checkbox" name="show_method" value="1" <?php checked( $settings['show_method'] ); ?>> שיטת משלוח</label>
		</div>
		<label class="htl-block-field">שורות קבועות בסוף המסמך<textarea name="footer" rows="4" maxlength="1000"><?php echo esc_textarea( $settings['footer'] ); ?></textarea></label>
		<p class="htl-row-controls">
			<button type="submit" class="button button-primary">שמירת עיצוב התעודה</button>
			<button type="submit" class="button" name="preview" value="1" formtarget="_blank">תצוגה מקדימה</button>
		</p>
	</form>
	<?php
}

add_action( 'admin_post_htl_shop_save_packing', static function (): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( 'נדרשת הרשאה לניהול החנות.', '', [ 'response' => 403 ] );
	}
	check_admin_referer( 'htl_shop_save_packing' );
	$input = wp_unslash( $_POST );
	$settings = [];
	foreach ( [ 'sender', 'title', 'address', 'contact', 'footer' ] as $key ) {
		$value = is_string( $input[ $key ] ?? null ) ? $input[ $key ] : '';
		$settings[ $key ] = $key === 'footer'
			? limit_gift_text( sanitize_textarea_field( $value ), 1000 )
			: limit_gift_text( sanitize_text_field( $value ), 200 );
	}
	$settings['title'] = $settings['title'] ?: 'תעודת אריזה';
	foreach ( [ 'show_logo', 'show_date', 'show_method' ] as $key ) {
		$settings[ $key ] = ( $input[ $key ] ?? '' ) === '1';
	}
	$logo_id = is_scalar( $input['logo_id'] ?? null ) ? absint( $input['logo_id'] ) : 0;
	$settings['logo_id'] = wp_attachment_is_image( $logo_id ) ? $logo_id : 0;
	if ( ( $input['preview'] ?? '' ) === '1' ) {
		$order = new \WC_Order();
		$order->set_billing_first_name( 'יעל' );
		$order->set_billing_last_name( 'לוי' );
		$order->set_date_created( time() );
		$item = new \WC_Order_Item_Product();
		$item->set_name( 'שאלות מהחיים, אורח חיים' );
		$item->set_quantity( 2 );
		$order->add_item( $item );
		$shipping = new \WC_Order_Item_Shipping();
		$shipping->set_method_title( 'משלוח עד הבית' );
		$order->add_item( $shipping );
		packing_response_headers();
		render_packing_document( [ $order ], $settings, true );
		exit;
	}
	update_option( PACKING_OPTION, $settings, false );
	wp_safe_redirect( page_url( 'settings', [ 'saved' => 1 ] ) );
	exit;
} );
