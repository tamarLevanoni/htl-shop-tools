<?php

defined( 'ABSPATH' ) || exit;

final class HTL_Shop_Tools_Gift_Coupon {
	private const OPTION = 'htl_private_gift_coupon';
	private const SAVE = 'htl_manage_private_gift_coupon';
	private const PREFIX = 'htl-gift-';

	public static function initialize(): void {
		add_action( 'admin_post_' . self::SAVE, array( self::class, 'save_settings' ) );
		add_filter( 'woocommerce_get_shop_coupon_data', array( self::class, 'coupon_data' ), 10, 2 );
		add_filter( 'woocommerce_coupon_is_valid', array( self::class, 'validate_coupon' ), 100, 2 );
		add_action( 'woocommerce_before_calculate_totals', array( self::class, 'remove_invalid_coupons' ), 5 );
	}

	private static function get_settings(): array {
		$defaults = array( 'owner_id' => 0, 'code' => '', 'enabled' => true );
		return array_intersect_key( (array) get_option( self::OPTION, array() ), $defaults ) + $defaults;
	}

	private static function is_plugin_code( $code ): bool {
		return is_string( $code ) && 1 === preg_match( '/^htl-gift-[0-9a-f]{32}$/iD', trim( $code ) );
	}

	private static function can_use( $code ): bool {
		if ( ! self::is_plugin_code( $code ) ) {
			return false;
		}

		$settings = self::get_settings();
		$user_id = get_current_user_id();

		return $settings['enabled'] && $user_id > 0
			&& $user_id === (int) $settings['owner_id']
			&& hash_equals( $settings['code'], strtolower( trim( $code ) ) );
	}

	public static function coupon_data( $data, $code ) {
		if ( ! self::is_plugin_code( $code ) ) {
			return $data;
		}
		if ( ! self::can_use( $code ) ) {
			return false;
		}

		// WooCommerce treats filter-created coupons as virtual. Disabling the plugin disables this code.
		return array(
			'discount_type'  => 'percent',
			'amount'         => 100,
			'free_shipping'  => true,
			'individual_use' => true,
		);
	}

	public static function validate_coupon( $valid, WC_Coupon $coupon ): bool {
		$code = $coupon->get_code();
		return (bool) $valid && ( ! self::is_plugin_code( $code ) || self::can_use( $code ) );
	}

	public static function remove_invalid_coupons( WC_Cart $cart ): void {
		$applied = $cart->get_applied_coupons();
		$allowed = array_filter(
			$applied,
			static function ( $code ): bool {
				return ! self::is_plugin_code( $code ) || self::can_use( $code );
			}
		);
		if ( $allowed !== $applied ) {
			$cart->set_applied_coupons( array_values( $allowed ) );
		}
	}

	public static function show_settings( string $status ): void {
		$settings = self::get_settings();
		$owner_id = (int) $settings['owner_id'];
		?>
		<hr>
		<h2>קופון מתנה אישי</h2>
		<?php if ( 'gift-issued' === $status ) : ?>
			<div class="notice notice-success is-dismissible"><p>קופון המתנה הונפק.</p></div>
		<?php elseif ( 'gift-revoked' === $status ) : ?>
			<div class="notice notice-success is-dismissible"><p>קופון המתנה בוטל.</p></div>
		<?php elseif ( 'gift-options' === $status ) : ?>
			<div class="notice notice-success is-dismissible"><p>הגדרות הקופון נשמרו.</p></div>
		<?php endif; ?>
		<p>100% הנחה על המוצרים ומשלוח חינם באזור שבו מוגדר משלוח חינם באמצעות קופון. רק החשבון שמנפיק את הקוד יכול להשתמש בו בקופה.</p>
		<?php if ( $owner_id && $owner_id !== get_current_user_id() ) : ?>
			<p>קופון המתנה משויך לחשבון אחר.</p>
			<?php return; ?>
		<?php endif; ?>
		<?php if ( $settings['code'] ) : ?>
			<p><strong>הקוד שלך</strong> <code dir="ltr"><?php echo esc_html( $settings['code'] ); ?></code></p>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE ); ?>">
			<?php wp_nonce_field( self::SAVE ); ?>
			<?php if ( $settings['code'] ) : ?>
				<p><label><input type="checkbox" name="coupon_enabled" value="1" <?php checked( $settings['enabled'] ); ?>> לאפשר שימוש בקופון בקופה</label><br>
					<small>אפשר להשהות את הקופון ולהפעיל מחדש את אותו קוד.</small></p>
				<button type="submit" name="htl_gift_command" value="settings" class="button button-primary">שמירת הגדרות הקופון</button>
				<button type="submit" name="htl_gift_command" value="issue" class="button">החלפת הקוד</button>
				<button type="submit" name="htl_gift_command" value="revoke" class="button">ביטול הקופון</button>
			<?php else : ?>
				<button type="submit" name="htl_gift_command" value="issue" class="button button-primary">הנפקת קופון לחשבון שלי</button>
			<?php endif; ?>
		</form>
		<?php
	}

	public static function save_settings(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'אין לך הרשאה לנהל את קופון המתנה.' );
		}
		check_admin_referer( self::SAVE );

		$user_id = get_current_user_id();
		$settings = self::get_settings();
		$owner_id = (int) $settings['owner_id'];
		$command = $_POST['htl_gift_command'] ?? '';
		if ( ! $user_id || ( $owner_id && $owner_id !== $user_id ) ) {
			wp_die( 'קופון המתנה משויך לחשבון אחר.' );
		}
		if ( ! in_array( $command, array( 'issue', 'revoke', 'settings' ), true ) || ( 'issue' !== $command && ! $owner_id ) ) {
			wp_die( 'פעולת הקופון אינה תקינה.' );
		}
		if ( $command === 'settings' ) {
			$settings['enabled'] = ( $_POST['coupon_enabled'] ?? '' ) === '1';
			update_option( self::OPTION, $settings, false );
			wp_safe_redirect( \HTL\Shop\page_url( 'sales', [ 'status' => 'gift-options' ] ) );
			exit;
		}

		$new_settings = array_replace( $settings, array(
			'owner_id' => $user_id,
			'code'     => 'issue' === $command ? self::PREFIX . bin2hex( random_bytes( 16 ) ) : '',
		) );
		if ( $owner_id ) {
			update_option( self::OPTION, $new_settings, false );
		} elseif ( ! self::claim_coupon( $new_settings ) ) {
			wp_die( 'לא ניתן לשייך את הקופון. יש לטעון מחדש את דף ההגדרות.' );
		}

		$status = 'issue' === $command ? 'gift-issued' : 'gift-revoked';
		wp_safe_redirect( \HTL\Shop\page_url( 'sales', [ 'status' => $status ] ) );
		exit;
	}

	private static function claim_coupon( array $settings ): bool {
		global $wpdb;

		// The unique option name makes the first claim exclusive, even for simultaneous requests.
		$inserted = $wpdb->query(
			$wpdb->prepare(
				"INSERT IGNORE INTO `{$wpdb->options}` (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
				self::OPTION,
				maybe_serialize( $settings )
			)
		);
		wp_cache_delete( self::OPTION, 'options' );
		wp_cache_delete( 'notoptions', 'options' );
		return 1 === $inserted;
	}
}
