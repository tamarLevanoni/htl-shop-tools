<?php

defined( 'ABSPATH' ) || exit;

final class HTL_Shop_Tools_Promotions {
	private const OPTION = 'htl_book_quantity_pricing';
	private const SAVE = 'htl_save_book_quantity_pricing';
	private const DEFAULTS = array(
		'enabled'              => false,
		'product_ids'          => array(),
		'category_ids'         => array(),
		'excluded_product_ids' => array(),
		'minimum'              => 5,
		'unit_price'           => '10',
	);

	public static function initialize(): void {
		add_action( 'admin_post_' . self::SAVE, array( self::class, 'save_settings' ) );
		add_action( 'woocommerce_before_calculate_totals', array( self::class, 'apply_discount' ), 100 );
	}

	public static function show_settings(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'אין לך הרשאה לערוך את הגדרות המבצע.' );
		}

		$settings = self::get_settings( true );
		$status = \HTL\Shop\filter_text( 'status' );
		$categories = get_terms( array( 'taxonomy' => 'product_cat', 'hide_empty' => false ) );
		?>
		<div class="wrap">
			<h2>מבצע כמות לספרים</h2>
			<?php if ( 'saved' === $status ) : ?>
				<div class="notice notice-success is-dismissible"><p>הגדרות המבצע נשמרו.</p></div>
			<?php elseif ( 'invalid' === $status ) : ?>
				<div class="notice notice-error"><p>יש להזין כמות חיובית ומחיר תקין, ולבחור מוצרים או קטגוריות לפני הפעלת המבצע.</p></div>
			<?php endif; ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( self::SAVE ); ?>">
				<?php wp_nonce_field( self::SAVE ); ?>
				<table class="form-table" role="presentation">
					<tr>
						<th scope="row">מצב המבצע</th>
						<td>
							<label>
								<input type="checkbox" name="htl_enabled" value="1" <?php checked( $settings['enabled'] ); ?>>
								להחיל את המבצע אוטומטית בעגלה
							</label>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="htl-promotion-categories">קטגוריות משתתפות</label></th>
						<td>
							<?php if ( is_wp_error( $categories ) ) : ?>
								<p>רשימת הקטגוריות אינה זמינה כרגע.</p>
								<?php foreach ( $settings['category_ids'] as $id ) : ?>
									<input type="hidden" name="htl_categories[]" value="<?php echo esc_attr( $id ); ?>">
								<?php endforeach; ?>
							<?php else : ?>
								<select id="htl-promotion-categories" name="htl_categories[]" multiple class="wc-enhanced-select"
									style="width: 100%; max-width: 520px;" data-placeholder="בחירת קטגוריות"
									aria-describedby="htl-promotion-categories-help">
									<?php foreach ( $categories as $category ) : ?>
										<?php $id = (int) $category->term_id; ?>
										<option value="<?php echo esc_attr( $id ); ?>" <?php selected( in_array( $id, $settings['category_ids'], true ) ); ?>>
											<?php echo esc_html( $category->name ); ?>
										</option>
									<?php endforeach; ?>
								</select>
								<p class="description" id="htl-promotion-categories-help">המבצע כולל גם מוצרים בתתי־קטגוריות ובמוצרים שתוסיפי לקטגוריה בעתיד.</p>
							<?php endif; ?>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="htl-promotion-products">מוצרים שנבחרו ידנית</label></th>
						<td>
							<?php self::product_picker( 'htl-promotion-products', 'htl_products', $settings['product_ids'] ); ?>
							<p class="description">הכמויות מהמוצרים שנבחרו ידנית ומהקטגוריות נספרות יחד.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="htl-promotion-exclusions">מוצרים מוחרגים</label></th>
						<td>
							<?php self::product_picker( 'htl-promotion-exclusions', 'htl_excluded_products', $settings['excluded_product_ids'] ); ?>
							<p class="description">מוצרים מוחרגים שומרים על מחירם ואינם נספרים לסף, גם אם הם שייכים לקטגוריה משתתפת.</p>
						</td>
					</tr>
					<tr>
						<th scope="row"><label for="htl-minimum">כמות מינימלית</label></th>
						<td><input id="htl-minimum" name="htl_minimum" type="number" min="1" step="1" required
							value="<?php echo esc_attr( $settings['minimum'] ); ?>" class="small-text"></td>
					</tr>
					<tr>
						<th scope="row"><label for="htl-unit-price">מחיר ליחידה במבצע</label></th>
						<td>
							<input id="htl-unit-price" name="htl_unit_price" type="number" min="0" step="any" required
								value="<?php echo esc_attr( $settings['unit_price'] ); ?>" class="small-text">
							<?php echo esc_html( get_woocommerce_currency() ); ?>
						</td>
					</tr>
				</table>
				<?php submit_button( 'שמירת המבצע' ); ?>
			</form>
		</div>
		<?php
	}

	private static function product_picker( string $control, string $field, array $ids ): void {
		?>
		<select id="<?php echo esc_attr( $control ); ?>" name="<?php echo esc_attr( $field . '[]' ); ?>" multiple
			class="wc-product-search" style="width: 100%; max-width: 520px;"
			data-action="woocommerce_json_search_products_and_variations" data-placeholder="חיפוש לפי שם מוצר">
			<?php foreach ( $ids as $id ) : ?>
				<?php $product = wc_get_product( $id ); ?>
				<option value="<?php echo esc_attr( $id ); ?>" selected>
					<?php echo esc_html( $product ? $product->get_formatted_name() : '#' . $id ); ?>
				</option>
			<?php endforeach; ?>
		</select>
		<?php
	}

	private static function posted_ids( string $field, callable $exists ): array {
		$ids = array();
		foreach ( (array) wp_unslash( $_POST[ $field ] ?? array() ) as $value ) {
			$id = filter_var( $value, FILTER_VALIDATE_INT, array( 'options' => array( 'min_range' => 1 ) ) );
			if ( false !== $id && $exists( $id ) ) {
				$ids[ $id ] = $id;
			}
		}
		return array_values( $ids );
	}

	public static function save_settings(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			wp_die( 'אין לך הרשאה לערוך את הגדרות המבצע.' );
		}
		check_admin_referer( self::SAVE );

		$enabled = '1' === ( $_POST['htl_enabled'] ?? '' );
		$product_ids = self::posted_ids( 'htl_products', 'wc_get_product' );
		$excluded_ids = self::posted_ids( 'htl_excluded_products', 'wc_get_product' );
		$category_ids = self::posted_ids( 'htl_categories', static fn( int $id ): bool => (bool) term_exists( $id, 'product_cat' ) );

		$minimum = filter_var(
			wp_unslash( $_POST['htl_minimum'] ?? '' ),
			FILTER_VALIDATE_INT,
			array( 'options' => array( 'min_range' => 1 ) )
		);
		$unit_price = wp_unslash( $_POST['htl_unit_price'] ?? '' );
		if ( false === $minimum || ! is_string( $unit_price )
			|| ! preg_match( '/^\d+(?:[.,]\d+)?$/D', $unit_price )
			|| ! is_finite( (float) str_replace( ',', '.', $unit_price ) )
			|| ( $enabled && ! $category_ids && ! array_diff( $product_ids, $excluded_ids ) ) ) {
			self::redirect_to_settings( 'invalid' );
		}

		update_option(
			self::OPTION,
			array(
				'enabled'              => $enabled,
				'product_ids'          => $product_ids,
				'category_ids'         => $category_ids,
				'excluded_product_ids' => $excluded_ids,
				'minimum'              => $minimum,
				'unit_price'           => wc_format_decimal( str_replace( ',', '.', $unit_price ), wc_get_price_decimals() ),
			)
		);
		self::redirect_to_settings( 'saved' );
	}

	private static function redirect_to_settings( string $status ): void {
		wp_safe_redirect( \HTL\Shop\page_url( 'sales', [ 'status' => $status ] ) );
		exit;
	}

	private static function get_settings( bool $for_form = false ): array {
		$saved = (array) get_option( self::OPTION, array() );
		$defaults = self::DEFAULTS;
		if ( $for_form && in_array( wp_parse_url( home_url(), PHP_URL_HOST ), array( 'th-lod.org', 'www.th-lod.org' ), true ) ) {
			$defaults['excluded_product_ids'] = array( 4134, 3833, 5806 );
		}
		return wp_parse_args( $saved, $defaults );
	}

	private static function categories_with_descendants( array $selected ): array {
		$ids = $selected;
		foreach ( $selected as $category_id ) {
			$children = get_term_children( $category_id, 'product_cat' );
			if ( ! is_wp_error( $children ) ) {
				$ids = array_merge( $ids, array_map( 'intval', $children ) );
			}
		}
		return array_unique( $ids );
	}

	private static function qualifying_items( WC_Cart $cart, array $settings ): array {
		if ( ! $settings['enabled'] || ( ! $settings['product_ids'] && ! $settings['category_ids'] ) ) {
			return array();
		}

		$selected = array_fill_keys( $settings['product_ids'], true );
		$excluded = array_fill_keys( $settings['excluded_product_ids'], true );
		$categories = self::categories_with_descendants( $settings['category_ids'] );
		$quantity = 0;
		$eligible = array();
		foreach ( $cart->get_cart() as $item ) {
			$product_id = $item['product_id'];
			$variation_id = $item['variation_id'] ?? 0;
			if ( isset( $excluded[ $product_id ] ) || isset( $excluded[ $variation_id ] ) ) {
				continue;
			}
			if ( isset( $selected[ $product_id ] ) || isset( $selected[ $variation_id ] )
				|| ( $categories && has_term( $categories, 'product_cat', $product_id ) ) ) {
				$eligible[] = $item;
				$quantity += $item['quantity'];
			}
		}
		return $quantity >= $settings['minimum'] ? $eligible : array();
	}

	public static function apply_discount( WC_Cart $cart ): void {
		// A cart can be recalculated more than once before the request ends.
		static $previous_prices = null;
		$previous_prices ??= new WeakMap();

		$settings = self::get_settings();
		foreach ( $cart->get_cart() as $item ) {
			$product = $item['data'];
			if ( isset( $previous_prices[ $product ] ) ) {
				$last_change = $previous_prices[ $product ];
				if ( (float) $product->get_price( 'edit' ) === (float) $last_change['discounted'] ) {
					$product->set_price( $last_change['original'] );
				}
				unset( $previous_prices[ $product ] );
			}
		}

		foreach ( self::qualifying_items( $cart, $settings ) as $item ) {
			$product = $item['data'];
			$original_price = $product->get_price( 'edit' );
			if ( is_numeric( $original_price ) && (float) $original_price > (float) $settings['unit_price'] ) {
				$previous_prices[ $product ] = array(
					'original'   => $original_price,
					'discounted' => $settings['unit_price'],
				);
				$product->set_price( $settings['unit_price'] );
			}
		}
	}
}
