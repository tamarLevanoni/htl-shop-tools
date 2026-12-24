<?php

defined( 'ABSPATH' ) || exit;

final class HTL_Shop_Tools_Settings {
	private const KEY = 'htl_shop_tools';
	public const PAGE = 'htl-shop-tools';
	private const CAPABILITY = 'manage_woocommerce';
	private const DEFAULTS = array(
		'bundle_links'       => false,
		'community_shipping' => false,
		'groups'             => array(
			'orach'   => array( 'ids' => array( 3724, 3832, 5660 ) ),
			'choshen' => array( 'ids' => array( 3708, 3720, 3722, 3723, 3831, 5740, 5792, 6318 ) ),
			'emet'    => array( 'ids' => array( 5387 ) ),
		),
		'shipping_class'    => 'sidra',
		'shipping_rates'    => array( 'flat_rate:4', 'local_pickup:15', 'local_pickup:2', 'local_pickup:1' ),
	);

	public const SERIES_NAMES = array( 'orach' => 'אורח חיים', 'choshen' => 'חושן משפט', 'emet' => 'אמת' );

	public static function initialize(): void {
		add_action( 'admin_init', array( self::class, 'register' ) );
		add_filter( 'option_page_capability_' . self::KEY, static fn(): string => self::CAPABILITY );
		add_action( 'add_option_' . self::KEY, array( self::class, 'refresh_shipping_cache' ), 10, 0 );
		add_action( 'update_option_' . self::KEY, array( self::class, 'refresh_shipping_cache' ), 10, 0 );
	}

	public static function refresh_shipping_cache(): void {
		WC_Cache_Helper::get_transient_version( 'shipping', true );
	}

	public static function get(): array {
		$saved = array_intersect_key( (array) get_option( self::KEY, array() ), self::DEFAULTS );
		$settings = array_replace( self::DEFAULTS, $saved );
		$settings['groups'] = [];
		foreach ( self::DEFAULTS['groups'] as $key => $group ) {
			$settings['groups'][ $key ] = [ 'ids' => $saved['groups'][ $key ]['ids'] ?? $group['ids'] ];
		}
		return $settings;
	}

	public static function register(): void {
		register_setting(
			self::KEY,
			self::KEY,
			array( 'type' => 'array', 'sanitize_callback' => array( self::class, 'sanitize' ) )
		);
	}

	private static function ids( $values ): array {
		if ( is_string( $values ) ) {
			$values = preg_split( '/[\s,]+/', trim( $values ), -1, PREG_SPLIT_NO_EMPTY );
		}
		$ids = array();
		foreach ( (array) $values as $value ) {
			$id = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
			if ( false !== $id ) {
				$ids[ $id ] = $id;
			}
		}
		return array_values( $ids );
	}

	public static function sanitize( $input ): array {
		$input = (array) $input;
		$settings = self::get();

		foreach ( array( 'bundle_links', 'community_shipping' ) as $key ) {
			$settings[ $key ] = ! empty( $input[ $key ] );
		}
		foreach ( self::SERIES_NAMES as $key => $name ) {
			$group = $input['groups'][ $key ] ?? array();
			$settings['groups'][ $key ]['ids'] = self::ids( $group['ids'] ?? array() );
		}
		$settings['shipping_class'] = sanitize_title( $input['shipping_class'] ?? '' );
		$enabled = array_keys( array_filter( self::shipping_options(), static fn( array $method ): bool => $method['enabled'] ) );
		$retained = array_diff( $settings['shipping_rates'], $enabled );
		$selected = array_intersect( array_filter( (array) ( $input['shipping_rates'] ?? [] ), 'is_string' ), $enabled );
		$settings['shipping_rates'] = array_values( array_unique( array_merge( $retained, $selected ) ) );

		if ( $settings['community_shipping'] && ( ! $settings['shipping_class'] || ! $selected ) ) {
			$settings['community_shipping'] = false;
			add_settings_error( self::KEY, 'shipping-incomplete', 'כדי להגביל את שיטות המשלוח לסדרת המתנה, בחרי את קבוצת המשלוח שלה ולפחות שיטה אחת.' );
		}
		return $settings;
	}

	private static function shipping_options(): array {
		$options = array();
		foreach ( array_merge( array_values( WC_Shipping_Zones::get_zones() ), array( array( 'id' => 0 ) ) ) as $zone_data ) {
			$zone = WC_Shipping_Zones::get_zone( (int) $zone_data['id'] );
			foreach ( $zone->get_shipping_methods() as $method ) {
				$key = $method->id . ':' . $method->get_instance_id();
				$options[ $key ] = [
					'label'   => $method->get_title(),
					'zone'    => $zone->get_zone_name(),
					'enabled' => 'yes' === $method->enabled,
				];
			}
		}
		return $options;
	}

	private static function toggle( string $key, string $label, array $settings ): void {
		?>
		<label><input type="checkbox" name="<?php echo esc_attr( self::KEY . '[' . $key . ']' ); ?>" value="1" <?php checked( $settings[ $key ] ); ?>> <?php echo esc_html( $label ); ?></label>
		<?php
	}

	public static function render(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( 'אין לך הרשאה לערוך את הגדרות החנות.' );
		}
		$s = self::get();
		?>
		<div class="wrap">
			<h2>מבצעים ומשלוחי מתנה</h2>
			<?php settings_errors( self::KEY ); ?>
			<?php HTL_Shop_Tools_Promotions::show_settings(); ?>
			<form action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>" method="post">
				<?php settings_fields( self::KEY ); ?>
				<h2>סדרות ספרים</h2>
				<p><?php self::toggle( 'bundle_links', 'הפעלת קישורים להוספת סדרות לעגלה', $s ); ?></p>
				<table class="form-table" role="presentation">
					<?php foreach ( self::SERIES_NAMES as $key => $name ) : ?>
						<tr>
							<th scope="row"><label for="<?php echo esc_attr( 'htl-series-' . $key ); ?>"><?php echo esc_html( $name ); ?></label></th>
							<td>
								<select multiple class="wc-product-search" style="width: 100%; max-width: 480px;"
									id="<?php echo esc_attr( 'htl-series-' . $key ); ?>"
									name="<?php echo esc_attr( self::KEY . '[groups][' . $key . '][ids][]' ); ?>"
									data-action="woocommerce_json_search_products" data-placeholder="חיפוש לפי שם מוצר">
									<?php foreach ( $s['groups'][ $key ]['ids'] as $id ) : ?>
										<?php $product = wc_get_product( $id ); ?>
										<option value="<?php echo esc_attr( $id ); ?>" selected>
											<?php echo esc_html( $product ? $product->get_name() : '#' . $id ); ?>
										</option>
									<?php endforeach; ?>
								</select>
							</td>
						</tr>
					<?php endforeach; ?>
				</table>
				<p>קישורים קיימים <code dir="ltr">?add_bundle=orach | choshen | emet | all | gift</code></p>
				<h2>משלוחים לסדרת המתנה</h2>
				<p><?php self::toggle( 'community_shipping', 'הגבלת שיטות המשלוח לסדרת המתנה', $s ); ?></p>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row"><label for="htl-shipping-class">קבוצת המשלוח של סדרת המתנה</label></th>
						<td>
							<select id="htl-shipping-class" name="htl_shop_tools[shipping_class]">
								<option value="">בחרי קבוצה</option>
								<?php $classes = wp_list_pluck( WC()->shipping()->get_shipping_classes(), 'name', 'slug' ); ?>
								<?php if ( $s['shipping_class'] && ! isset( $classes[ $s['shipping_class'] ] ) ) : ?>
									<?php $classes[ $s['shipping_class'] ] = $s['shipping_class']; ?>
								<?php endif; ?>
								<?php foreach ( $classes as $slug => $label ) : ?>
									<option value="<?php echo esc_attr( $slug ); ?>" <?php selected( $s['shipping_class'], $slug ); ?>><?php echo esc_html( $label ); ?></option>
								<?php endforeach; ?>
							</select>
						</td>
					</tr>
					<tr>
						<th scope="row">שיטות מותרות לסדרת המתנה</th>
						<td>
							<fieldset class="htl-rate-list">
								<legend class="screen-reader-text">שיטות מותרות לסדרת המתנה</legend>
								<?php foreach ( self::shipping_options() as $rate => $method ) : ?>
									<label>
										<input type="checkbox" name="htl_shop_tools[shipping_rates][]" value="<?php echo esc_attr( $rate ); ?>"
											<?php checked( $method['enabled'] && in_array( $rate, $s['shipping_rates'], true ) ); ?>
											<?php disabled( ! $method['enabled'] ); ?>>
										<?php echo esc_html( $method['label'] . ' · ' . $method['zone'] ); ?>
										<?php if ( ! $method['enabled'] ) : ?><small>כבויה ב־WooCommerce</small><?php endif; ?>
									</label>
								<?php endforeach; ?>
							</fieldset>
						</td>
					</tr>
				</table>
				<?php submit_button(); ?>
			</form>
			<?php HTL_Shop_Tools_Gift_Coupon::show_settings( \HTL\Shop\filter_text( 'status' ) ); ?>
		</div>
		<?php
	}
}
