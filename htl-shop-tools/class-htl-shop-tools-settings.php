<?php

defined( 'ABSPATH' ) || exit;

final class HTL_Shop_Tools_Settings {
	private const KEY = 'htl_shop_tools';
	private const CAPABILITY = 'manage_woocommerce';
	private const DEFAULTS = array(
		'bundle_links' => false,
		'groups'       => array(
			'orach'   => array( 'ids' => array( 3724, 3832, 5660 ) ),
			'choshen' => array( 'ids' => array( 3708, 3720, 3722, 3723, 3831, 5740, 5792, 6318 ) ),
			'emet'    => array( 'ids' => array( 5387 ) ),
		),
	);

	public const SERIES_NAMES = array( 'orach' => 'אורח חיים', 'choshen' => 'חושן משפט', 'emet' => 'אמת' );

	public static function initialize(): void {
		add_action( 'admin_init', array( self::class, 'register' ) );
		add_filter( 'option_page_capability_' . self::KEY, static fn(): string => self::CAPABILITY );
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
		$settings = array( 'bundle_links' => ! empty( $input['bundle_links'] ), 'groups' => array() );

		foreach ( self::SERIES_NAMES as $key => $name ) {
			$group = $input['groups'][ $key ] ?? array();
			$settings['groups'][ $key ]['ids'] = self::ids( $group['ids'] ?? array() );
		}
		return $settings;
	}

	public static function shipping_options(): array {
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
				<p><label><input type="checkbox" name="<?php echo esc_attr( self::KEY . '[bundle_links]' ); ?>" value="1" <?php checked( $s['bundle_links'] ); ?>> הפעלת קישורים להוספת סדרות לעגלה</label></p>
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
				<?php submit_button(); ?>
			</form>
			<?php HTL_Shop_Tools_Gift_Coupon::show_settings( \HTL\Shop\filter_text( 'status' ) ); ?>
		</div>
		<?php
	}
}
