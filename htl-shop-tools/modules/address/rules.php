<?php
defined( 'ABSPATH' ) || exit;

final class HTL_Checkout_Address_Rules {
	private const KEY = 'htl_checkout_address_rules';
	private const FIELDS = array(
		'billing_city'      => 'עיר',
		'billing_address_1' => 'כתובת רחוב',
		'billing_address_2' => 'מספר בית',
		'billing_postcode'  => 'מיקוד',
		'billing_address_3' => 'דירה, קומה וכניסה',
	);
	private const DELIVERY = array( 'flat_rate:4', 'flat_rate:5', 'free_shipping:16' );
	private const PICKUP = array( 'local_pickup:1', 'local_pickup:2', 'local_pickup:13', 'local_pickup:14', 'local_pickup:15' );
	private const MODES = array( '' => 'לפי הגדרת השדה', 'required' => 'חובה', 'optional' => 'רשות' );

	public static function initialize(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			return;
		}

		add_action( 'admin_init', array( self::class, 'register' ) );
		add_filter( 'option_page_capability_' . self::KEY, static fn(): string => 'manage_woocommerce' );

		if ( self::settings()['enabled'] ) {
			add_action( 'woocommerce_before_checkout_form', array( self::class, 'start_checkout_form' ), 1 );
			add_action( 'woocommerce_after_checkout_form', array( self::class, 'finish_checkout_form' ) );
			add_action( 'woocommerce_after_checkout_validation', array( self::class, 'validate' ), 100, 2 );
		}
	}

	public static function start_checkout_form(): void {
		add_filter( 'woocommerce_form_field_args', array( self::class, 'render_field_requirement' ), 100, 2 );
		self::render_checkout_script();
	}

	public static function finish_checkout_form(): void {
		remove_filter( 'woocommerce_form_field_args', array( self::class, 'render_field_requirement' ), 100 );
		self::render_checkout_script();
	}

	public static function render_field_requirement( array $args, string $field ): array {
		$rules = self::settings()['rules'][ $field ] ?? array();
		if ( ! $rules ) {
			return $args;
		}

		$mode = self::field_mode( $rules, self::selected_rates() );
		if ( '' !== $mode ) {
			$args['custom_attributes']['data-htl-base-mode'] = empty( $args['required'] ) ? 'optional' : 'required';
			$args['custom_attributes']['data-htl-rendered-mode'] = $mode;
			$args['required'] = 'required' === $mode;
		}
		return $args;
	}

	private static function settings(): array {
		$settings = get_option( self::KEY, false );
		if ( is_array( $settings ) ) {
			return $settings;
		}

		$delivery = array_fill_keys( self::DELIVERY, 'required' );
		$pickup   = array_fill_keys( self::PICKUP, 'optional' );
		$rules    = array_fill_keys( array_keys( self::FIELDS ), $delivery + $pickup );
		$rules['billing_address_3'] = array_fill_keys( array_merge( self::DELIVERY, self::PICKUP ), 'optional' );

		return array( 'enabled' => false, 'rules' => $rules );
	}

	public static function register(): void {
		register_setting( self::KEY, self::KEY, array( 'type' => 'array', 'sanitize_callback' => array( self::class, 'sanitize' ) ) );
	}

	public static function sanitize( $input ): array {
		$rules = array();
		foreach ( self::FIELDS as $field => $label ) {
			foreach ( (array) ( $input['rules'][ $field ] ?? array() ) as $rate => $mode ) {
				if ( preg_match( '/^[a-z0-9_-]+(?::[a-z0-9_-]+)*$/D', (string) $rate ) && in_array( $mode, array( 'required', 'optional' ), true ) ) {
					$rules[ $field ][ $rate ] = $mode;
				}
			}
		}

		return array( 'enabled' => ! empty( $input['enabled'] ), 'rules' => $rules );
	}

	private static function shipping_methods(): array {
		$methods = array();
		$zones   = array_merge( array_values( WC_Shipping_Zones::get_zones() ), array( array( 'id' => 0 ) ) );
		foreach ( $zones as $zone_data ) {
			$zone = WC_Shipping_Zones::get_zone( (int) $zone_data['id'] );
			foreach ( $zone->get_shipping_methods( true ) as $method ) {
				$instance = $method->get_instance_id();
				$id       = $instance ? $method->id . ':' . $instance : $method->id;
				$methods[ $id ] = $method->get_title() . ' — ' . $zone->get_zone_name();
			}
		}
		return $methods;
	}

	public static function render_admin(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'אין לך הרשאה לערוך את הגדרות החנות.' );
		}

		$settings = self::settings();
		$methods  = self::shipping_methods();
		$billing  = (array) get_option( 'wc_fields_billing', array() );
		?>
		<div class="wrap" id="htl-address-rules">
			<h2>כללי כתובת לחיוב</h2>
			<?php settings_errors(); ?>
			<form action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>" method="post">
				<?php settings_fields( self::KEY ); ?>
				<p><label><input type="checkbox" name="htl_checkout_address_rules[enabled]" value="1" <?php checked( $settings['enabled'] ); ?>> הפעלת הכללים בקופה</label></p>
				<p>פתחי שדה כדי לבחור אם הוא חובה או רשות בכל שיטת משלוח. שיטות שלא קיבלו כלל משתמשות בהגדרת השדה הרגילה.</p>
				<?php foreach ( self::FIELDS as $field => $fallback_label ) : ?>
					<details>
						<summary><?php echo esc_html( $billing[ $field ]['label'] ?? $fallback_label ); ?></summary>
						<table class="form-table" role="presentation">
							<?php foreach ( $methods as $rate => $title ) : ?>
								<?php $id = $field . '-' . sanitize_html_class( $rate ); ?>
								<tr>
									<th scope="row"><label for="<?php echo esc_attr( $id ); ?>"><?php echo esc_html( $title ); ?></label></th>
									<td>
										<select id="<?php echo esc_attr( $id ); ?>" name="<?php echo esc_attr( self::KEY . '[rules][' . $field . '][' . $rate . ']' ); ?>">
											<?php foreach ( self::MODES as $mode => $label ) : ?>
												<option value="<?php echo esc_attr( $mode ); ?>" <?php selected( $settings['rules'][ $field ][ $rate ] ?? '', $mode ); ?>><?php echo esc_html( $label ); ?></option>
											<?php endforeach; ?>
										</select>
									</td>
								</tr>
							<?php endforeach; ?>
						</table>
					</details>
				<?php endforeach; ?>
				<?php submit_button(); ?>
			</form>
		</div>
		<?php
	}

	public static function render_checkout_script(): void {
		static $printed = false;
		$rules = self::settings()['rules'];
		if ( $printed || ! $rules ) {
			return;
		}

		$script = file_get_contents( __DIR__ . '/checkout.js' );
		if ( false === $script ) {
			return;
		}

		$printed = true;
		wp_print_inline_script_tag(
			'(function (rules) {' . $script . '})(' . wp_json_encode( $rules, JSON_HEX_TAG ) . ');',
			array( 'id' => 'htl-checkout-address-rules-js' )
		);
	}

	private static function selected_rates(): array {
		if ( ! WC()->cart || ! WC()->cart->needs_shipping() || ! WC()->session ) {
			return array();
		}

		$packages = WC()->shipping()->get_packages();
		$chosen   = (array) WC()->session->get( 'chosen_shipping_methods' );
		$rates    = array();
		foreach ( $packages as $index => $package ) {
			$id = $chosen[ $index ] ?? '';
			if ( ! ( ( $package['rates'][ $id ] ?? null ) instanceof WC_Shipping_Rate ) ) {
				return array();
			}
			$rates[] = $id;
		}
		return $rates;
	}

	private static function field_mode( array $rules, array $rates ): string {
		$modes = array_unique( array_map(
			static fn( $rate ) => $rules[ $rate ] ?? $rules[ preg_replace( '/:th_lod_pickup$/D', '', $rate ) ] ?? '',
			$rates
		) );
		if ( in_array( 'required', $modes, true ) ) {
			return 'required';
		}
		return array( 'optional' ) === $modes ? 'optional' : '';
	}

	public static function validate( array $data, WP_Error $errors ): void {
		$rates = self::selected_rates();
		if ( ! $rates ) {
			return;
		}

		$fields = WC()->checkout()->get_checkout_fields( 'billing' );
		foreach ( self::settings()['rules'] as $field => $rules ) {
			if ( ! isset( $fields[ $field ] ) ) {
				continue;
			}

			$mode  = self::field_mode( $rules, $rates );
			$code  = $field . '_required';
			if ( 'optional' === $mode ) {
				$errors->remove( $code );
			} elseif ( 'required' === $mode && '' === trim( (string) ( $data[ $field ] ?? '' ) ) && ! $errors->get_error_message( $code ) ) {
				$label = $fields[ $field ]['label'] ?? self::FIELDS[ $field ];
				$errors->add( $code, sprintf( 'יש למלא את השדה %s.', esc_html( $label ) ), array( 'id' => $field ) );
			}
		}
	}
}

