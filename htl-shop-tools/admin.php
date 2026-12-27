<?php

namespace HTL\Shop;

defined( 'ABSPATH' ) || exit;

const MENU = 'htl-shop-tools';

function page_url( string $tab = 'orders', array $query = [] ): string {
	return add_query_arg( [ 'page' => MENU, 'tab' => $tab ] + $query, admin_url( 'admin.php' ) );
}

function active_tab(): string {
	$tab = isset( $_GET['tab'] ) && is_string( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'orders';
	return isset( tabs()[ $tab ] ) ? $tab : 'orders';
}

function tabs(): array {
	$tabs = [ 'orders' => 'הזמנות', 'gifts' => 'סדרות מתנה' ];
	if ( current_user_can( 'manage_woocommerce' ) ) {
		$tabs += [ 'shipping' => 'משלוחים וקופה', 'sales' => 'מבצעים ומשלוחי מתנה', 'settings' => 'הגדרות' ];
	}
	return $tabs;
}

add_action( 'admin_menu', static function (): void {
	if ( ! class_exists( 'WooCommerce' ) ) {
		return;
	}
	$hook = add_submenu_page( 'woocommerce', 'כלי חנות', 'כלי חנות', 'edit_shop_orders', MENU, __NAMESPACE__ . '\\admin_page' );
	if ( ! $hook ) {
		return;
	}
	add_action( 'load-' . $hook, __NAMESPACE__ . '\\load_admin' );
	add_action( 'admin_enqueue_scripts', static function ( string $screen ) use ( $hook ): void {
		if ( $hook === $screen ) {
			wp_enqueue_style( 'htl-shop-admin', plugins_url( 'assets/admin.css', HTL_SHOP_TOOLS_FILE ), [], HTL_SHOP_TOOLS_VERSION );
			wp_enqueue_script( 'htl-shop-admin', plugins_url( 'assets/admin.js', HTL_SHOP_TOOLS_FILE ), [], HTL_SHOP_TOOLS_VERSION, true );
			if ( active_tab() === 'orders' ) {
				dashboard_assets();
			}
			if ( active_tab() === 'gifts' ) {
				wp_enqueue_script( 'htl-shop-gift-admin', plugins_url( 'assets/gift-admin.js', HTL_SHOP_TOOLS_FILE ), [], HTL_SHOP_TOOLS_VERSION, true );
			}
			if ( in_array( active_tab(), [ 'sales', 'gifts' ], true ) ) {
				wp_enqueue_script( 'wc-enhanced-select' );
				wp_enqueue_style( 'woocommerce_admin_styles' );
			}
			if ( active_tab() === 'settings' ) {
				wp_enqueue_media();
				wp_enqueue_script( 'htl-shop-logo', plugins_url( 'assets/logo.js', HTL_SHOP_TOOLS_FILE ), [], HTL_SHOP_TOOLS_VERSION, true );
			}
		}
	} );
} );

function load_admin(): void {
	if ( active_tab() === 'shipping' ) {
		\ThLod\Cheetah\restore_settings_notices();
	}
}

function admin_page(): void {
	$tab = active_tab();
	?>
	<div class="wrap htl-shop" dir="rtl">
		<div class="htl-shop-layout">
			<aside class="htl-shop-sidebar">
				<div class="htl-shop-brand">
					<img src="<?php echo esc_url( plugins_url( 'assets/store-logo.png', HTL_SHOP_TOOLS_FILE ) ); ?>" alt="" width="38" height="38">
					<h1>כלי חנות</h1>
				</div>
				<nav class="htl-tabs" aria-label="כלי חנות">
					<?php foreach ( tabs() as $key => $label ) : ?>
						<a href="<?php echo esc_url( page_url( $key ) ); ?>" <?php echo $key === $tab ? 'aria-current="page"' : ''; ?>><?php echo esc_html( $label ); ?></a>
					<?php endforeach; ?>
				</nav>
			</aside>
			<div class="htl-shop-content">
		<?php
		switch ( $tab ) {
			case 'gifts':
				render_gift_orders();
				break;
			case 'shipping':
				render_operation_settings();
				render_category_shipping();
				\HTL\Shop\Shipping_Email\render_settings();
				\ThLod\Cheetah\settings_page();
				\HTL_Checkout_Address_Rules::render_admin();
				break;
			case 'sales':
				\HTL_Shop_Tools_Settings::render();
				break;
			case 'settings':
				render_packing_settings();
				break;
			default:
				dashboard_page();
		}
		?>
			</div>
		</div>
	</div>
	<?php
}
