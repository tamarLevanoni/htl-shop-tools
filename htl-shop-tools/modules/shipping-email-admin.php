<?php

namespace HTL\Shop\Shipping_Email;

defined( 'ABSPATH' ) || exit;

const ADMIN_ACTION = 'htl_shipping_email_settings';

function admin_access(): bool {
	return current_user_can( 'manage_options' ) && current_user_can( 'manage_woocommerce' );
}

function redirect( string $notice ): void {
	wp_safe_redirect( \HTL\Shop\page_url( 'shipping', [ 'htl_email_notice' => $notice ] ) . '#htl-shipping-email' );
	exit;
}

function field( array $input, string $name ): string {
	return is_string( $input[ $name ] ?? null ) ? trim( $input[ $name ] ) : '';
}

function save_settings( array $input ): string {
	$previous = settings();
	$config = [
		'enabled'   => field( $input, 'enabled' ) === '1',
		'recipient' => field( $input, 'recipient' ),
		'time'      => field( $input, 'time' ),
	];
	if ( ! valid_time( $config['time'] ) || ( $config['recipient'] !== '' && ! is_email( $config['recipient'] ) ) ) {
		return 'invalid';
	}
	$incomplete = $config['enabled'] && ! ready( $config );
	$config['enabled'] = $config['enabled'] && ! $incomplete;

	update_option( SETTINGS, $config, false );
	if ( ! $config['enabled'] || $config['time'] !== $previous['time'] ) {
		cancel_schedule();
	}
	ensure_schedule();
	return $incomplete ? 'incomplete' : 'saved';
}

add_action( 'admin_post_' . ADMIN_ACTION, static function (): void {
	if ( ! admin_access() ) {
		wp_die( 'נדרשת הרשאה לניהול החנות והאתר.', '', [ 'response' => 403 ] );
	}
	check_admin_referer( ADMIN_ACTION );
	$input = wp_unslash( $_POST );
	if ( field( $input, 'operation' ) === 'test' ) {
		$config = settings();
		if ( ! ready( $config ) ) {
			redirect( 'incomplete' );
		}
		redirect( send_test( $config ) ? 'test_sent' : 'test_error' );
	}
	redirect( save_settings( $input ) );
} );

function render_record( string $option, string $label ): void {
	$record = (array) get_option( $option, [] );
	if ( empty( $record['time'] ) ) {
		return;
	}
	?>
	<p><strong><?php echo esc_html( $label ); ?></strong> <?php echo esc_html( wp_date( 'd/m/Y H:i', $record['time'], timezone() ) ); ?>
		<?php if ( isset( $record['count'] ) ) : ?> · <?php echo esc_html( $record['count'] ); ?> הזמנות<?php endif; ?>
		· <?php echo esc_html( $record['error'] ?: 'הועבר למערכת הדואר של האתר' ); ?></p>
	<?php
}

function render_settings(): void {
	if ( ! admin_access() ) {
		return;
	}
	$config = settings();
	$notice = sanitize_key( is_string( $_GET['htl_email_notice'] ?? null ) ? wp_unslash( $_GET['htl_email_notice'] ) : '' );
	$notices = [
		'saved'      => [ 'success', 'הגדרות המייל נשמרו.' ],
		'invalid'    => [ 'error', 'הזינו כתובת מייל אחת תקינה ושעת שליחה תקינה.' ],
		'incomplete' => [ 'warning', 'הזינו כתובת מייל ושמרו לפני הפעלת השליחה או שליחת מייל בדיקה.' ],
		'test_sent'  => [ 'success', 'מייל הבדיקה הועבר למערכת הדואר של האתר. בדקו שהגיע לתיבה.' ],
		'test_error' => [ 'error', 'שליחת מייל הבדיקה נכשלה. בדקו את הגדרות הדואר של האתר.' ],
	];
	?>
	<details class="htl-panel" id="htl-shipping-email" <?php echo isset( $notices[ $notice ] ) ? 'open' : ''; ?>>
		<summary><strong>עדכון משלוחים במייל</strong></summary>
		<?php if ( isset( $notices[ $notice ] ) ) : ?>
			<div class="notice notice-<?php echo esc_attr( $notices[ $notice ][0] ); ?> inline"><p><?php echo esc_html( $notices[ $notice ][1] ); ?></p></div>
		<?php endif; ?>
		<p>בכל יום שלישי נשלח עדכון לנמען אחד על הזמנות ששולמו בשבוע האחרון ועדיין ממתינות למשלוח, עם קישור להדפסת מסמכי המשלוח. העדכון נשלח גם כשאין הזמנות חדשות.</p>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="<?php echo esc_attr( ADMIN_ACTION ); ?>">
			<?php wp_nonce_field( ADMIN_ACTION ); ?>
			<div class="htl-form-grid">
				<label>כתובת המייל של אחראי המשלוחים<input dir="ltr" type="email" name="recipient" maxlength="254" value="<?php echo esc_attr( $config['recipient'] ); ?>"></label>
				<label>שעת שליחה ביום שלישי (שעון ישראל)<input dir="ltr" type="time" name="time" required value="<?php echo esc_attr( $config['time'] ); ?>"></label>
			</div>
			<p><label><input type="checkbox" name="enabled" value="1" <?php checked( $config['enabled'] ); ?>> הפעלת שליחה שבועית</label></p>
			<button class="button button-primary" type="submit" name="operation" value="save">שמירת הגדרות</button>
		</form>
		<?php if ( ready( $config ) ) : ?>
			<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
				<input type="hidden" name="action" value="<?php echo esc_attr( ADMIN_ACTION ); ?>">
				<?php wp_nonce_field( ADMIN_ACTION ); ?>
				<p><button class="button" type="submit" name="operation" value="test">שליחת מייל בדיקה לנמען השמור</button></p>
			</form>
		<?php endif; ?>
		<?php
		if ( $config['enabled'] && function_exists( 'as_next_scheduled_action' ) ) {
			$next = as_next_scheduled_action( HOOK, null, GROUP );
			if ( is_int( $next ) ) {
				printf( '<p>השליחה הבאה בתור של WooCommerce נקבעה ל־%s.</p>', esc_html( wp_date( 'd/m/Y H:i', $next, timezone() ) ) );
			} elseif ( $next === false ) {
				echo '<p>שליחה שבועית מופעלת. תור WooCommerce עדיין לא מכיל מועד שליחה.</p>';
			}
		}
		render_record( TEST, 'מייל בדיקה אחרון' );
		render_record( REPORT, 'עדכון שבועי אחרון' );
		?>
	</details>
	<?php
}
