<?php

namespace HTL\Shop;

use Automattic\WooCommerce\Utilities\OrderUtil;

defined( 'ABSPATH' ) || exit;

function query_order_meta( array $args, array $meta ): array {
	if ( class_exists( OrderUtil::class ) && OrderUtil::custom_orders_table_usage_is_enabled() ) {
		$args['meta_query'] = $meta;
	} else {
		$args['htl_meta_query'] = $meta;
	}
	return $args;
}

add_filter( 'woocommerce_order_data_store_cpt_get_orders_query', static function ( array $query, array $vars ): array {
	if ( ! empty( $vars['htl_meta_query'] ) ) {
		$query['meta_query'] = array_merge( $query['meta_query'] ?? [], $vars['htl_meta_query'] );
	}
	return $query;
}, 10, 2 );

function filter_text( string $key ): string {
	return isset( $_GET[ $key ] ) && is_string( $_GET[ $key ] ) ? limit_gift_text( sanitize_text_field( wp_unslash( $_GET[ $key ] ) ), 150 ) : '';
}

function render_gift_orders(): void {
	$config = gift_config();
	$editing = filter_text( 'view' ) === 'fields' && current_user_can( 'manage_woocommerce' );
	?>
	<div class="htl-heading"><h2><?php echo $editing ? 'עריכת שדות המתנה' : 'הזמנות סדרת מתנה'; ?></h2>
	<?php if ( current_user_can( 'manage_woocommerce' ) ) : ?>
		<a class="button" href="<?php echo esc_url( page_url( 'gifts', $editing ? [] : [ 'view' => 'fields' ] ) ); ?>"><?php echo $editing ? 'חזרה להזמנות' : 'עריכת שדות המתנה'; ?></a>
	<?php endif; ?>
	</div>
	<?php if ( filter_text( 'saved' ) === '1' ) : ?><div class="notice notice-success inline"><p>שדות המתנה נשמרו.</p></div><?php endif; ?>
	<?php
	if ( $editing ) {
		render_gift_editor( $config );
		return;
	}
	$filters = [ 'target' => filter_text( 'target' ), 'city' => filter_text( 'city' ), 'organisation' => filter_text( 'organisation' ) ];
	$meta = [ [ 'key' => GIFT_ORDER, 'value' => 'yes' ] ];
	foreach ( [ 'target' => GIFT_TARGET, 'city' => GIFT_CITY, 'organisation' => GIFT_ORG ] as $key => $meta_key ) {
		if ( $filters[ $key ] !== '' ) {
			$meta[] = [ 'key' => $meta_key, 'value' => $filters[ $key ], 'compare' => $key === 'target' ? '=' : 'LIKE' ];
		}
	}
	$page = max( 1, absint( filter_text( 'paged' ) ) );
	$result = wc_get_orders( query_order_meta( [ 'type' => 'shop_order', 'limit' => 25, 'page' => $page, 'paginate' => true, 'orderby' => 'date', 'order' => 'DESC' ], $meta ) );
	$rows = [];
	foreach ( $result->orders as $order ) {
		if ( ! current_user_can( 'edit_shop_order', $order->get_id() ) ) {
			continue;
		}
		foreach ( gift_records( $order ) as $record ) {
			$facets = [ 'city' => [], 'organisation' => [] ];
			foreach ( $record['fields'] as $field ) {
				if ( isset( $facets[ $field['filter'] ] ) ) {
					$facets[ $field['filter'] ][] = $field['value'];
				}
			}
			$city = implode( ' / ', array_unique( $facets['city'] ) );
			$organisation = implode( ' / ', array_unique( $facets['organisation'] ) );
			if ( ( $filters['target'] !== '' && $filters['target'] !== $record['target'] )
				|| ( $filters['city'] !== '' && stripos( $city, $filters['city'] ) === false )
				|| ( $filters['organisation'] !== '' && stripos( $organisation, $filters['organisation'] ) === false ) ) {
				continue;
			}
			$rows[] = [ $order, $record['target_label'], $organisation, $city ];
		}
	}
	?>
	<form method="get" action="<?php echo esc_url( admin_url( 'admin.php' ) ); ?>" class="htl-filters">
		<input type="hidden" name="page" value="<?php echo esc_attr( MENU ); ?>"><input type="hidden" name="tab" value="gifts">
		<label>מיועד ל
			<select name="target"><option value="">כל היעדים</option>
			<?php foreach ( $config['targets'] + (array) get_option( 'htl_shop_gift_target_history', [] ) + gift_defaults()['targets'] as $id => $label ) : ?>
				<option value="<?php echo esc_attr( $id ); ?>" <?php selected( $filters['target'], $id ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?></select>
		</label>
		<label>עיר <input name="city" value="<?php echo esc_attr( $filters['city'] ); ?>"></label>
		<label>שם מוסד או קהילה <input name="organisation" value="<?php echo esc_attr( $filters['organisation'] ); ?>"></label>
		<button class="button button-primary" type="submit">סינון</button>
		<a href="<?php echo esc_url( page_url( 'gifts' ) ); ?>">ניקוי</a>
	</form>
	<?php if ( ! $rows ) : ?>
		<p>אין הזמנות מתנה בתוצאות.</p>
	<?php else : ?>
		<div class="htl-table"><table class="widefat striped"><thead><tr><th>הזמנה</th><th>מיועד ל</th><th>מוסד או קהילה</th><th>עיר</th><th>סטטוס הזמנה</th></tr></thead><tbody>
		<?php foreach ( $rows as [ $order, $target, $organisation, $city ] ) : ?>
			<tr>
				<td><a href="<?php echo esc_url( $order->get_edit_order_url() ); ?>"><bdi>#<?php echo esc_html( $order->get_order_number() ); ?></bdi></a></td>
				<td><?php echo esc_html( $target ); ?></td>
				<td><?php echo esc_html( $organisation ); ?></td>
				<td><?php echo esc_html( $city ); ?></td>
				<td><?php echo esc_html( wc_get_order_status_name( $order->get_status() ) ); ?></td>
			</tr>
		<?php endforeach; ?>
		</tbody></table></div>
	<?php endif; ?>
		<?php if ( $result->max_num_pages > 1 ) :
			echo wp_kses_post( paginate_links( [
				'base' => str_replace( '99999999', '%#%', page_url( 'gifts', $filters + [ 'paged' => 99999999 ] ) ),
				'format' => '', 'current' => $page, 'total' => $result->max_num_pages,
			] ) );
		endif; ?>
	<?php
}

function target_editor( string $key, string $label = '' ): void {
	?>
	<div class="htl-editor-row" data-htl-row data-htl-target-row>
		<label>אפשרות בחירה <input data-htl-target-label="<?php echo esc_attr( $key ); ?>" name="targets[<?php echo esc_attr( $key ); ?>]" value="<?php echo esc_attr( $label ); ?>" maxlength="120" required></label>
		<button type="button" class="button-link-delete" data-htl-remove>הסרה</button>
	</div>
	<?php
}

function field_editor( string $key, array $field, array $targets ): void {
	$name = 'fields[' . $key . ']';
	?>
	<div class="htl-editor-row htl-field-row" data-htl-row>
		<label>שם השדה <input name="<?php echo esc_attr( $name . '[label]' ); ?>" value="<?php echo esc_attr( $field['label'] ); ?>" maxlength="100" required></label>
		<label>סוג
			<select name="<?php echo esc_attr( $name . '[type]' ); ?>">
			<?php foreach ( [ 'text' => 'טקסט קצר', 'textarea' => 'טקסט ארוך', 'email' => 'אימייל', 'tel' => 'טלפון' ] as $type => $label ) : ?>
				<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $field['type'], $type ); ?>><?php echo esc_html( $label ); ?></option>
			<?php endforeach; ?></select>
		</label>
		<details>
			<summary>הצגה לפי יעד</summary>
			<div data-htl-audience="<?php echo esc_attr( $name . '[targets][]' ); ?>">
				<?php foreach ( $targets as $id => $label ) : ?>
					<label>
						<input type="checkbox" name="<?php echo esc_attr( $name . '[targets][]' ); ?>" value="<?php echo esc_attr( $id ); ?>" <?php checked( in_array( $id, $field['targets'], true ) ); ?>>
						<?php echo esc_html( $label ); ?>
					</label>
				<?php endforeach; ?>
			</div>
		</details>
		<label>שימוש בסינון
			<select name="<?php echo esc_attr( $name . '[filter]' ); ?>">
				<?php foreach ( [ '' => 'ללא', 'city' => 'עיר', 'organisation' => 'מוסד או קהילה' ] as $type => $label ) : ?>
					<option value="<?php echo esc_attr( $type ); ?>" <?php selected( $field['filter'], $type ); ?>><?php echo esc_html( $label ); ?></option>
				<?php endforeach; ?>
			</select>
		</label>
		<label><input type="checkbox" name="<?php echo esc_attr( $name . '[required]' ); ?>" value="1" <?php checked( $field['required'] ); ?>> חובה</label>
		<div class="htl-row-controls"><button class="button" type="button" data-htl-up aria-label="העלאת שדה">↑</button>
			<button class="button" type="button" data-htl-down aria-label="הורדת שדה">↓</button>
			<button type="button" class="button-link-delete" data-htl-remove>הסרה</button></div>
	</div>
	<?php
}

function render_gift_editor( array $config ): void {
	?>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>" class="htl-panel" data-htl-gift-editor>
		<input type="hidden" name="action" value="htl_save_gift_fields">
		<?php wp_nonce_field( 'htl_save_gift_fields' ); ?>
		<p><label><input type="checkbox" name="enabled" value="1" <?php checked( $config['enabled'] ); ?>> להציג ולאסוף פרטי סדרת מתנה</label><br>
			<small>אפשר לכבות את הטופס תוך שמירה על ההגדרות והפרטים שכבר נאספו.</small></p>
		<p><label><input type="checkbox" name="redirect" value="1" <?php checked( $config['redirect'] ); ?>> לעבור לקופה אחרי הוספת סדרת מתנה לסל</label></p>
		<label>מוצרים עם פרטי מתנה
			<select class="wc-product-search" multiple name="products[]" data-action="woocommerce_json_search_products" data-placeholder="חיפוש מוצר" style="width: min(100%, 34em)">
			<?php foreach ( $config['products'] as $id ) :
				$product = wc_get_product( $id ); ?>
				<option value="<?php echo esc_attr( $id ); ?>" selected><?php echo esc_html( $product ? $product->get_name() : '#' . $id ); ?></option>
			<?php endforeach; ?></select>
		</label>
		<h3>למי מיועדת הסדרה</h3>
		<div data-htl-target-list><?php foreach ( $config['targets'] as $key => $label ) { target_editor( $key, $label ); } ?></div>
		<template data-htl-target-template><?php target_editor( '__key__' ); ?></template>
		<button type="button" class="button" data-htl-add="target">הוספת יעד</button>
		<h3>שדות בעמוד המוצר</h3>
		<p>אם לא נבחר יעד לשדה, השדה יופיע לכל הלקוחות.</p>
		<div data-htl-field-list><?php foreach ( $config['fields'] as $key => $field ) { field_editor( $key, $field, $config['targets'] ); } ?></div>
		<template data-htl-field-template><?php field_editor( '__key__', [ 'label' => '', 'type' => 'text', 'required' => false, 'targets' => [], 'filter' => '' ], $config['targets'] ); ?></template>
		<button type="button" class="button" data-htl-add="field">הוספת שדה</button>
		<?php submit_button( 'שמירת שדות המתנה' ); ?>
	</form>
	<?php
}

add_action( 'admin_post_htl_save_gift_fields', static function (): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( 'נדרשת הרשאה לניהול החנות.', '', [ 'response' => 403 ] );
	}
	check_admin_referer( 'htl_save_gift_fields' );
	$input = wp_unslash( $_POST );
	$targets = [];
	foreach ( array_slice( (array) ( $input['targets'] ?? [] ), 0, 32, true ) as $key => $label ) {
		if ( is_string( $label ) && sanitize_key( $key ) !== '' && sanitize_text_field( $label ) !== '' ) {
			$targets[ sanitize_key( $key ) ] = limit_gift_text( sanitize_text_field( $label ), 120 );
		}
	}
	$fields = [];
	foreach ( array_slice( (array) ( $input['fields'] ?? [] ), 0, 64, true ) as $key => $field ) {
		if ( ! is_array( $field ) || ! is_string( $field['label'] ?? null ) || sanitize_key( $key ) === '' ) {
			continue;
		}
		$label = limit_gift_text( sanitize_text_field( $field['label'] ), 100 );
		if ( $label === '' ) {
			continue;
		}
		$fields[ sanitize_key( $key ) ] = [
			'label' => $label,
			'type' => in_array( $field['type'] ?? '', [ 'text', 'textarea', 'tel', 'email' ], true ) ? $field['type'] : 'text',
			'required' => ( $field['required'] ?? '' ) === '1',
			'targets' => array_values( array_intersect( array_filter( (array) ( $field['targets'] ?? [] ), 'is_string' ), array_keys( $targets ) ) ),
			'filter' => in_array( $field['filter'] ?? '', [ 'city', 'organisation' ], true ) ? $field['filter'] : '',
		];
	}
	$products = array_values( array_unique( array_filter( array_map( 'absint', array_filter( (array) ( $input['products'] ?? [] ), 'is_scalar' ) ), 'wc_get_product' ) ) );
	$previous = gift_config();
	$enabled = ( $input['enabled'] ?? '' ) === '1';
	$redirect = ( $input['redirect'] ?? '' ) === '1';
	update_option( 'htl_shop_gift_target_history', $targets + $previous['targets'] + (array) get_option( 'htl_shop_gift_target_history', [] ), false );
	update_option( GIFT_OPTION, compact( 'enabled', 'redirect', 'targets', 'fields', 'products' ), false );
	wp_safe_redirect( page_url( 'gifts', [ 'view' => 'fields', 'saved' => 1 ] ) );
	exit;
} );
