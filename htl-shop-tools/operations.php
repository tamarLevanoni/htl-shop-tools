<?php

namespace HTL\Shop;

defined( 'ABSPATH' ) || exit;

const OPERATIONS_OPTION = 'htl_shop_operations';
const OPERATION_MODES = [ 'manual' => 'ידני', 'automatic' => 'אוטומטי', 'off' => 'כבוי' ];
const OPERATION_RULES = [
	'dispatch'      => [ 'יצירת משלוח בצ׳יטה', 'פעולה מתוך ההזמנה, או יצירה אחרי תשלום לפי שיטות המשלוח והסטטוסים שנבחרו.' ],
	'pickup'        => [ 'שיוך הזמנה למוקד איסוף עצמי', 'מעבר מ״בטיפול״ לסטטוס של המוקד שנבחר בקופה.' ],
	'tracking'      => [ 'רענון מעקב מצ׳יטה', 'רענון מציג את תוצאת צ׳יטה. שינוי סטטוס ההזמנה נקבע בנפרד.' ],
	'status_update' => [ 'עדכון סטטוס מצ׳יטה', 'מסירה, החזרה או ביטול מעבירים ל״הושלם״. בהחזרה או בביטול מייל ההשלמה נחסם. עדכון אוטומטי דורש גם רענון מעקב אוטומטי.' ],
];

function operation_settings(): array {
	$defaults = [
		'dispatch'      => 'automatic',
		'pickup'        => 'automatic',
		'tracking'      => 'manual',
		'status_update' => 'manual',
		'background'    => true,
		'handoff'       => true,
		'cardcom'       => true,
	];
	return array_intersect_key( (array) get_option( OPERATIONS_OPTION, [] ), $defaults ) + $defaults;
}

function background_allowed(): bool {
	return (bool) operation_settings()['background'];
}

function automatic_operation( string $key ): bool {
	$settings = operation_settings();
	return $settings['background'] && $settings[ $key ] === 'automatic';
}

function render_operation_settings(): void {
	$settings = operation_settings();
	?>
	<section class="htl-panel htl-operations" aria-labelledby="htl-operations-title">
		<div class="htl-heading"><h2 id="htl-operations-title">שליטה בפעולות החנות</h2></div>
		<?php if ( filter_text( 'operations_saved' ) === '1' ) : ?>
			<div class="notice notice-success inline"><p>בחירת מצבי ההפעלה נשמרה.</p></div>
		<?php endif; ?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="htl_save_operations">
			<?php wp_nonce_field( 'htl_save_operations' ); ?>
			<div class="htl-operation-switch">
				<label><input type="checkbox" name="background" value="1" <?php checked( $settings['background'] ); ?> <?php disabled( ! current_user_can( 'manage_options' ) ); ?>> <strong>אפשר פעולות אוטומטיות ברקע</strong></label>
				<span>המתג חל על פעולות ההזמנות ועל דוחות מתוזמנים של כלי חנות. פעולה שמוגדרת ״אוטומטי״ מושהית כשהמתג כבוי.</span>
			</div>
			<div class="htl-operation-grid">
				<?php foreach ( OPERATION_RULES as $key => [ $label, $description ] ) : ?>
					<div class="htl-operation-row">
						<div><label for="htl-operation-<?php echo esc_attr( $key ); ?>"><strong><?php echo esc_html( $label ); ?></strong></label><br>
							<small id="htl-operation-description-<?php echo esc_attr( $key ); ?>"><?php echo esc_html( $description ); ?></small></div>
						<select id="htl-operation-<?php echo esc_attr( $key ); ?>" name="<?php echo esc_attr( $key ); ?>" aria-describedby="htl-operation-description-<?php echo esc_attr( $key ); ?>">
							<?php foreach ( OPERATION_MODES as $value => $mode ) : ?>
								<option value="<?php echo esc_attr( $value ); ?>" <?php selected( $settings[ $key ], $value ); ?>><?php echo esc_html( $mode ); ?></option>
							<?php endforeach; ?>
						</select>
					</div>
				<?php endforeach; ?>
			</div>
			<p><label><input type="checkbox" name="handoff" value="1" <?php checked( $settings['handoff'] ); ?>> להציג פעולה ידנית ״הועבר למשלוח״ במסך ההזמנות</label></p>
			<p><label><input type="checkbox" name="cardcom" value="1" <?php checked( $settings['cardcom'] ); ?>> להחיל את כללי הסטטוס של כלי חנות על תשלומי קארדקום</label><br>
				<small>חיוב מושהה נשאר בהשהיה, והזמנה ששולמה וזקוקה לטיפול עוברת ל״בטיפול״. בלי הכלל, WooCommerce וקארדקום קובעות את הסטטוס.</small></p>
			<?php submit_button( 'שמירת מצבי הפעלה' ); ?>
		</form>
		<nav aria-label="הגדרות נוספות בכלי חנות" class="htl-operation-links">
			<a href="#htl-category-shipping">משלוחים לפי קטגוריה</a>
			<a href="#htl-shipping-email">דוחות במייל</a>
			<a href="#htl-cheetah-settings">צ׳יטה וקופה</a>
			<a href="#htl-address-rules">כללי כתובת</a>
			<a href="<?php echo esc_url( page_url( 'sales' ) ); ?>">הנחות, קופונים ומשלוחי מתנה</a>
			<a href="<?php echo esc_url( page_url( 'gifts', [ 'view' => 'fields' ] ) ); ?>">טופס סדרת מתנה</a>
			<a href="<?php echo esc_url( admin_url( 'admin.php?page=wc-settings&tab=email' ) ); ?>">מיילים ללקוחות ב־WooCommerce</a>
		</nav>
	</section>
	<?php
}

add_action( 'admin_post_htl_save_operations', static function (): void {
	if ( ! current_user_can( 'manage_woocommerce' ) ) {
		wp_die( 'נדרשת הרשאה לניהול החנות.', '', [ 'response' => 403 ] );
	}
	check_admin_referer( 'htl_save_operations' );
	$settings = [];
	foreach ( array_keys( OPERATION_RULES ) as $key ) {
		$value = $_POST[ $key ] ?? '';
		$settings[ $key ] = is_string( $value ) && isset( OPERATION_MODES[ $value ] ) ? $value : 'off';
	}
	foreach ( [ 'handoff', 'cardcom' ] as $key ) {
		$settings[ $key ] = ( $_POST[ $key ] ?? '' ) === '1';
	}
	$settings['background'] = current_user_can( 'manage_options' ) ? ( $_POST['background'] ?? '' ) === '1' : background_allowed();
	update_option( OPERATIONS_OPTION, $settings, false );
	if ( $settings['background'] ) {
		Shipping_Email\ensure_schedule();
	} else {
		Shipping_Email\cancel_schedule();
	}
	wp_safe_redirect( page_url( 'shipping', [ 'operations_saved' => '1' ] ) . '#htl-operations-title' );
	exit;
} );
