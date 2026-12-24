<?php
/**
 * Plugin Name: כלי חנות – חיים של תורה
 * Description: ניהול משלוחים, הזמנות, תעודות אריזה, סדרות ומבצעים לחנות חיים של תורה.
 * Version: 2.0.7
 * Requires at least: 6.5
 * Requires PHP: 8.1
 * Requires Plugins: woocommerce
 * Update URI: https://th-lod.org/plugin-updates/htl-shop-tools/
 * License: GPL-2.0-or-later
 * Text Domain: htl-shop-tools
 */

defined( 'ABSPATH' ) || exit;

define( 'HTL_SHOP_TOOLS_FILE', __FILE__ );
define( 'HTL_SHOP_TOOLS_VERSION', '2.0.7' );

require_once __DIR__ . '/updates.php';
require_once __DIR__ . '/modules/shipping-email.php';
require_once __DIR__ . '/class-htl-shop-tools-settings.php';
require_once __DIR__ . '/class-htl-shop-tools-series.php';
require_once __DIR__ . '/gift-shipping.php';
require_once __DIR__ . '/class-htl-shop-tools-promotions.php';
require_once __DIR__ . '/class-htl-shop-tools-gift-coupon.php';
require_once __DIR__ . '/gift-orders.php';
require_once __DIR__ . '/gift-admin.php';
require_once __DIR__ . '/packing-slips.php';
require_once __DIR__ . '/modules/cheetah/dashboard.php';
require_once __DIR__ . '/order-statuses.php';
require_once __DIR__ . '/admin.php';

add_action( 'before_woocommerce_init', static function (): void {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', HTL_SHOP_TOOLS_FILE, true );
	}
} );

add_action(
	'plugins_loaded',
	static function (): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		HTL_Shop_Tools_Settings::initialize();
		require_once __DIR__ . '/modules/cheetah/bootstrap.php';
		require_once __DIR__ . '/modules/address/rules.php';
		HTL_Checkout_Address_Rules::initialize();
		HTL_Shop_Tools_Promotions::initialize();
		HTL_Shop_Tools_Gift_Coupon::initialize();
		$settings = HTL_Shop_Tools_Settings::get();

		if ( $settings['bundle_links'] ) {
			( new HTL_Shop_Tools_Series( $settings ) )->initialize();
		}

		if ( $settings['community_shipping'] ) {
			add_filter( 'woocommerce_package_rates', 'HTL\\Shop\\filter_gift_shipping', 10, 2 );
		}
	}
);
