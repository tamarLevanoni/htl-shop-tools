<?php

namespace HTL\Shop;

defined( 'ABSPATH' ) || exit;

const CATEGORY_SHIPPING_OPTION = 'htl_category_shipping';

add_action( 'admin_init', static function (): void {
	register_setting( CATEGORY_SHIPPING_OPTION, CATEGORY_SHIPPING_OPTION, [ 'type' => 'array', 'sanitize_callback' => __NAMESPACE__ . '\\sanitize_category_shipping' ] );
} );
add_filter( 'option_page_capability_' . CATEGORY_SHIPPING_OPTION, static fn(): string => 'manage_woocommerce' );

function category_shipping_methods(): array {
	$routes = \ThLod\Cheetah\shipping_routes( \ThLod\Cheetah\settings() );
	$methods = [];
	foreach ( \HTL_Shop_Tools_Settings::shipping_options() as $key => $method ) {
		if ( ( $routes[ $key ] ?? '' ) === 'choice' ) {
			$methods[ $key ] = [ 'label' => 'משלוח חינם עד הבית' ] + $method;
			$methods[ $key . \ThLod\Cheetah\FREE_PICKUP_SUFFIX ] = [ 'label' => 'משלוח חינם לנקודת צ׳יטה' ] + $method;
		} else {
			$methods[ $key ] = $method;
		}
	}
	return $methods;
}

function sanitize_category_shipping( $input ): array {
	$methods = category_shipping_methods();
	$rules = [];
	foreach ( (array) $input as $id => $methods_for_category ) {
		if ( ! ctype_digit( (string) $id ) || ! term_exists( (int) $id, 'product_cat' ) || ! is_array( $methods_for_category ) ) {
			continue;
		}
		$selected = array_values( array_intersect( array_keys( $methods ), array_filter( $methods_for_category, 'is_string' ) ) );
		if ( $selected ) {
			$rules[ (int) $id ] = $selected;
		}
	}
	return $rules;
}

add_filter( 'woocommerce_shipping_packages', static function ( array $packages ): array {
	$rules = (array) get_option( CATEGORY_SHIPPING_OPTION, [] );
	foreach ( $packages as &$package ) {
		$matched_rules = [];
		$allow_free = true;
		foreach ( $package['contents'] ?? [] as $item ) {
			if ( ! $rules ) {
				$allow_free = false;
				break;
			}
			$categories = [];
			$terms = get_the_terms( (int) $item['product_id'], 'product_cat' );
			foreach ( is_array( $terms ) ? $terms : [] as $term ) {
				$categories[ $term->term_id ] = true;
				foreach ( get_ancestors( $term->term_id, 'product_cat', 'taxonomy' ) as $parent ) {
					$categories[ $parent ] = true;
				}
			}
			$item_rules = array_intersect_key( $rules, $categories );
			$matched_rules += $item_rules;
			$allow_free = $allow_free && (bool) $item_rules;
		}
		foreach ( $matched_rules as $allowed ) {
			$package['rates'] = array_intersect_key( $package['rates'] ?? [], array_fill_keys( $allowed, true ) );
		}
		if ( ! $allow_free ) {
			$package['rates'] = array_filter( $package['rates'] ?? [], static fn( \WC_Shipping_Rate $rate ): bool => $rate->get_method_id() !== 'free_shipping' );
		}
	}
	unset( $package );
	return $packages;
}, 30 );

function render_category_shipping_rule( ?\WP_Term $category, array $methods, array $selected ): void {
	?>
	<details class="htl-category-rule" data-category-rule="<?php echo esc_attr( $category ? (string) $category->term_id : '' ); ?>">
		<summary><span data-category-name><?php echo esc_html( $category ? $category->name : '' ); ?></span></summary>
		<div class="htl-category-rule-fields">
			<div class="htl-rate-list">
				<?php foreach ( $methods as $key => $method ) : ?>
					<label>
						<input type="checkbox" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $selected, true ) ); ?>
							<?php if ( $category ) : ?>name="<?php echo esc_attr( CATEGORY_SHIPPING_OPTION . '[' . $category->term_id . '][]' ); ?>"<?php endif; ?>>
						<?php echo esc_html( $method['label'] . ' · ' . $method['zone'] ); ?><?php if ( ! $method['enabled'] ) : ?> <small>כבויה ב־WooCommerce</small><?php endif; ?>
					</label>
				<?php endforeach; ?>
			</div>
			<button type="button" class="button" data-remove-category-rule>הסרת כלל לקטגוריה</button>
		</div>
	</details>
	<?php
}

function render_category_shipping(): void {
	$categories = get_terms( [ 'taxonomy' => 'product_cat', 'hide_empty' => false ] );
	$methods = category_shipping_methods();
	$rules = (array) get_option( CATEGORY_SHIPPING_OPTION, [] );
	?>
	<section class="htl-panel htl-category-shipping" id="htl-category-shipping" aria-labelledby="htl-category-shipping-title">
		<h2 id="htl-category-shipping-title">משלוחים לפי קטגוריה</h2>
		<p>קטגוריות בלי כלל מקבלות את כל שיטות המשלוח הזמינות באזור הלקוח, למעט משלוח חינם.</p>
		<p>כלל חל גם על קטגוריות משנה. בסל מעורב יוצגו השיטות המשותפות לכל המוצרים.</p>
		<?php if ( is_wp_error( $categories ) || ! $categories || ! $methods ) : ?>
			<p>אין קטגוריות או שיטות משלוח זמינות להגדרה.</p>
		<?php else : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'options.php' ) ); ?>" data-category-shipping="<?php echo esc_attr( CATEGORY_SHIPPING_OPTION ); ?>">
				<?php settings_fields( CATEGORY_SHIPPING_OPTION ); ?>
				<input type="hidden" name="<?php echo esc_attr( CATEGORY_SHIPPING_OPTION ); ?>[]" value="">
				<div class="htl-row-controls">
					<label class="screen-reader-text" for="htl-shipping-category">קטגוריה למשלוח</label>
					<select id="htl-shipping-category" data-shipping-category>
						<option value="">בחירת קטגוריה</option>
						<?php foreach ( $categories as $category ) : ?>
							<option value="<?php echo esc_attr( (string) $category->term_id ); ?>"><?php echo esc_html( $category->name ); ?></option>
						<?php endforeach; ?>
					</select>
					<button type="button" class="button" data-add-category-rule disabled>הוספת קטגוריה</button>
				</div>
				<p class="description">כדי לשמור כלל, סמנו לפחות שיטת משלוח אחת.</p>
				<div data-category-rules>
					<?php foreach ( $categories as $category ) : ?>
						<?php if ( ! empty( $rules[ $category->term_id ] ) ) : ?>
							<?php render_category_shipping_rule( $category, $methods, $rules[ $category->term_id ] ); ?>
						<?php endif; ?>
					<?php endforeach; ?>
				</div>
				<template data-category-rule-template>
					<?php render_category_shipping_rule( null, $methods, [] ); ?>
				</template>
				<?php submit_button( 'שמירת שיטות משלוח לקטגוריות' ); ?>
			</form>
		<?php endif; ?>
	</section>
	<?php
}
