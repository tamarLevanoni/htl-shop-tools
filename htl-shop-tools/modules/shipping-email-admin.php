<?php

namespace HTL\Shop\Shipping_Email;

defined( 'ABSPATH' ) || exit;

const ADMIN_ACTION = 'htl_shipping_email_settings';

function admin_access(): bool {
	return current_user_can( 'manage_options' ) && current_user_can( 'manage_woocommerce' );
}

function redirect( string $notice, string $id = '', string $preview = '' ): void {
	$query = [ 'htl_email_notice' => $notice, 'htl_email_id' => $id ];
	if ( $preview !== '' ) {
		$query['htl_email_preview'] = $preview;
	}
	wp_safe_redirect( \HTL\Shop\page_url( 'shipping', $query )
		. '#htl-shipping-email' . ( $id !== '' ? '-' . $id : '' ) );
	exit;
}

function field( array $input, string $name ): string {
	return is_string( $input[ $name ] ?? null ) ? trim( $input[ $name ] ) : '';
}

function addresses( string $value, array &$seen ): ?array {
	$list = preg_split( '/[\s,;]+/', $value, -1, PREG_SPLIT_NO_EMPTY );
	$addresses = [];
	foreach ( $list as $address ) {
		if ( ! is_email( $address ) ) {
			return null;
		}
		$key = strtolower( $address );
		if ( ! isset( $seen[ $key ] ) ) {
			$seen[ $key ] = true;
			$addresses[] = $address;
		}
	}
	return $addresses;
}

function options( array $input, string $field, array $allowed ): array {
	$selected = is_array( $input[ $field ] ?? null ) ? array_filter( $input[ $field ], 'is_string' ) : [];
	return array_values( array_intersect( $allowed, $selected ) );
}

function save_settings( array $input, array $emails, string &$id ): string {
	$seen = [];
	$to = addresses( field( $input, 'to' ), $seen );
	$cc = addresses( field( $input, 'cc' ), $seen );
	$bcc = addresses( field( $input, 'bcc' ), $seen );
	$time = field( $input, 'time' );
	$days_back = field( $input, 'lookback' );
	$lookback = preg_match( '/\A[0-9]{1,2}\z/', $days_back ) ? (int) $days_back : 0;
	$date_field = field( $input, 'date_field' );
	$delivery = field( $input, 'delivery' );
	$report_type = field( $input, 'report_type' );
	if ( $to === null || $cc === null || $bcc === null ) {
		return 'invalid_addresses';
	}
	if ( ! valid_time( $time ) || $lookback < 1 || $lookback > 90
		|| ! isset( DATE_FIELDS[ $date_field ], DELIVERY_FILTERS[ $delivery ], REPORT_TYPES[ $report_type ] ) ) {
		return 'invalid';
	}
	$config = [
		'enabled'     => field( $input, 'enabled' ) === '1',
		'manual'      => field( $input, 'manual' ) === '1',
		'to'          => $to,
		'cc'          => $cc,
		'bcc'         => $bcc,
		'days'        => options( $input, 'days', array_keys( WEEKDAYS ) ),
		'time'        => $time,
		'subject'     => sanitize_text_field( field( $input, 'subject' ) ),
		'message'     => sanitize_textarea_field( field( $input, 'message' ) ),
		'statuses'    => options( $input, 'statuses', array_keys( wc_get_order_statuses() ) ),
		'date_field'  => $date_field,
		'lookback'    => $lookback,
		'delivery'    => $delivery,
		'report_type' => $report_type,
		'print_link'  => field( $input, 'print_link' ) === '1',
		'send_empty'  => field( $input, 'send_empty' ) === '1',
	];
	$incomplete = $config['enabled'] && ! ready( $config );
	$config['enabled'] = $config['enabled'] && ! $incomplete;

	$previous = $emails[ $id ] ?? defaults();
	if ( $id === 'new' ) {
		$id = wp_generate_uuid4();
	}
	$emails[ $id ] = $config;
	update_option( SETTINGS, [ 'emails' => $emails ], false );
	if ( ! $config['enabled'] || $config['time'] !== $previous['time'] || $config['days'] !== $previous['days'] ) {
		cancel_schedule( $id );
	}
	ensure_schedule();
	return $incomplete ? 'incomplete' : 'saved';
}

function preview_key( string $token ): string {
	return 'htl_mail_preview_' . get_current_user_id() . '_' . $token;
}

function saved_preview( string $id, array $config, string $token ): array {
	if ( ! $config['manual'] || ! ready( $config, false ) || ! wp_is_uuid( $token, 4 ) ) {
		return [];
	}
	$preview = get_transient( preview_key( $token ) );
	return is_array( $preview ) && $preview['id'] === $id && $preview['config'] === $config ? $preview['report'] : [];
}

add_action( 'admin_post_' . ADMIN_ACTION, static function (): void {
	if ( ! admin_access() ) {
		wp_die( 'נדרשת הרשאה לניהול החנות והאתר.', '', [ 'response' => 403 ] );
	}
	$input = wp_unslash( $_POST );
	$id = field( $input, 'email_id' );
	check_admin_referer( ADMIN_ACTION . ':' . $id );
	$emails = settings();
	$operation = field( $input, 'operation' );
	if ( $operation === 'save' && ( isset( $emails[ $id ] ) || $id === 'new' ) ) {
		$notice = save_settings( $input, $emails, $id );
		redirect( $notice, $id );
	}
	if ( ! isset( $emails[ $id ] ) ) {
		redirect( 'missing' );
	}
	if ( $operation === 'preview' ) {
		$config = $emails[ $id ];
		if ( ! $config['manual'] || ! ready( $config, false ) ) {
			redirect( 'manual_unavailable', $id );
		}
		try {
			$report = prepare_report( $config, new \DateTimeImmutable( 'now', timezone() ) );
			$token = wp_generate_uuid4();
			$saved = set_transient( preview_key( $token ), compact( 'id', 'config', 'report' ), 15 * MINUTE_IN_SECONDS );
		} catch ( \Throwable $exception ) {
			$saved = false;
		}
		redirect( $saved ? 'preview' : 'preview_error', $id, $saved ? $token : '' );
	}
	if ( $operation === 'send' ) {
		$token = field( $input, 'preview' );
		$config = $emails[ $id ];
		$report = saved_preview( $id, $config, $token );
		if ( ! $report || ! empty( $report['details']['skipped'] ) || ! delete_transient( preview_key( $token ) ) ) {
			redirect( 'preview_expired', $id );
		}
		try {
			$sent = send( $config, $report['text'], $report['orders'] );
		} catch ( \Throwable $exception ) {
			$sent = false;
		}
		record( option_key( MANUAL, $id ), $sent ? '' : 'שליחת מייל הדוח נכשלה.', $report['details'] );
		redirect( $sent ? 'report_sent' : 'report_error', $id );
	}
	if ( $operation === 'test' ) {
		$config = $emails[ $id ];
		if ( ! ( $config['enabled'] || $config['manual'] ) || ! ready( $config, false ) ) {
			redirect( 'incomplete', $id );
		}
		redirect( send_test( $id, $config ) ? 'test_sent' : 'test_error', $id );
	}
	if ( $operation === 'delete' ) {
		if ( field( $input, 'confirm_delete' ) !== '1' ) {
			redirect( 'confirm_delete', $id );
		}
		unset( $emails[ $id ] );
		update_option( SETTINGS, [ 'emails' => $emails ], false );
		cancel_schedule( $id );
		delete_option( option_key( REPORT, $id ) );
		delete_option( option_key( TEST, $id ) );
		delete_option( option_key( MANUAL, $id ) );
		redirect( 'deleted' );
	}
	redirect( 'invalid' );
} );

function render_record( string $option, string $label ): void {
	$record = (array) get_option( $option, [] );
	if ( empty( $record['time'] ) ) {
		return;
	}
	$status = ! empty( $record['skipped'] ) ? 'דולג כי לא נמצאו הזמנות' : 'הועבר למערכת הדואר של האתר';
	?>
	<p><strong><?php echo esc_html( $label ); ?></strong> <?php echo esc_html( wp_date( 'd/m/Y H:i', $record['time'], timezone() ) ); ?>
		<?php if ( isset( $record['count'] ) ) : ?> · <?php echo esc_html( $record['count'] ); ?> הזמנות<?php endif; ?>
		· <?php echo esc_html( $record['error'] ?: $status ); ?></p>
	<?php
}

function render_form_fields( string $id ): void {
	?>
	<input type="hidden" name="action" value="<?php echo esc_attr( ADMIN_ACTION ); ?>">
	<input type="hidden" name="email_id" value="<?php echo esc_attr( $id ); ?>">
	<?php wp_nonce_field( ADMIN_ACTION . ':' . $id ); ?>
	<?php
}

function render_select( string $name, string $label, array $choices, string $value ): void {
	?>
	<label><?php echo esc_html( $label ); ?>
		<select name="<?php echo esc_attr( $name ); ?>">
			<?php foreach ( $choices as $choice => $text ) : ?>
				<option value="<?php echo esc_attr( $choice ); ?>" <?php selected( $value, $choice ); ?>><?php echo esc_html( $text ); ?></option>
			<?php endforeach; ?>
		</select>
	</label>
	<?php
}

function render_choices( string $name, string $label, array $choices, array $selected ): void {
	?>
	<fieldset class="htl-block-field">
		<legend><strong><?php echo esc_html( $label ); ?></strong></legend>
		<div class="htl-rate-list">
			<?php foreach ( $choices as $key => $text ) : ?>
				<label><input type="checkbox" name="<?php echo esc_attr( $name ); ?>[]" value="<?php echo esc_attr( $key ); ?>" <?php checked( in_array( $key, $selected, true ) ); ?>> <?php echo esc_html( $text ); ?></label>
			<?php endforeach; ?>
		</div>
	</fieldset>
	<?php
}

function render_email( string $id, array $config, bool $open, string $token = '' ): void {
	$is_new = $id === 'new';
	$title = $is_new ? 'מייל קבוע חדש' : ( $config['subject'] ?: 'מייל ללא נושא' );
	$action_url = admin_url( 'admin-post.php' );
	?>
	<details class="htl-panel" id="htl-shipping-email-<?php echo esc_attr( $id ); ?>" <?php echo $open ? 'open' : ''; ?>>
		<summary><?php echo esc_html( $title ); ?><?php if ( ! $is_new ) : ?> · <?php echo $config['enabled'] && \HTL\Shop\background_allowed() ? 'מתוזמן' : ( $config['manual'] ? 'ידני' : 'כבוי' ); ?><?php endif; ?></summary>
		<form method="post" action="<?php echo esc_url( $action_url ); ?>">
			<?php render_form_fields( $id ); ?>
			<p><label><input type="checkbox" name="enabled" value="1" <?php checked( $config['enabled'] ); ?>> הפעלת שליחה קבועה</label></p>
			<p><label><input type="checkbox" name="manual" value="1" <?php checked( $config['manual'] ); ?>> לאפשר תצוגה מקדימה ושליחה ידנית</label></p>
			<div class="htl-form-grid">
				<label>נושא<input type="text" name="subject" value="<?php echo esc_attr( $config['subject'] ); ?>"></label>
				<label>שעת שליחה (שעון ישראל)<input dir="ltr" type="time" name="time" required value="<?php echo esc_attr( $config['time'] ); ?>"></label>
				<?php foreach ( [ 'to' => 'נמענים', 'cc' => 'עותק גלוי (CC)', 'bcc' => 'עותק מוסתר (BCC)' ] as $field => $label ) : ?>
					<label><?php echo esc_html( $label ); ?>
						<textarea name="<?php echo esc_attr( $field ); ?>" dir="ltr" rows="2"><?php echo esc_textarea( implode( "\n", $config[ $field ] ) ); ?></textarea>
					</label>
				<?php endforeach; ?>
			</div>
			<p class="description">אפשר להזין כמה כתובות בכל שדה, אחת בכל שורה או מופרדות בפסיק.</p>
			<?php render_choices( 'days', 'ימי שליחה', WEEKDAYS, $config['days'] ); ?>
			<label class="htl-block-field">טקסט נוסף למייל<textarea name="message" rows="3"><?php echo esc_textarea( $config['message'] ); ?></textarea></label>
			<?php render_choices( 'statuses', 'סטטוסים שייכללו בדוח ההזמנות', wc_get_order_statuses(), $config['statuses'] ); ?>
			<div class="htl-form-grid">
				<?php render_select( 'report_type', 'תוכן דוח ההזמנות', REPORT_TYPES, $config['report_type'] ); ?>
				<?php render_select( 'date_field', 'אילו הזמנות לבדוק לפי תאריך', DATE_FIELDS, $config['date_field'] ); ?>
				<label>טווח בדיקה (ימים)<input type="number" name="lookback" min="1" max="90" required value="<?php echo esc_attr( $config['lookback'] ); ?>"></label>
				<?php render_select( 'delivery', 'סוג מסירה', DELIVERY_FILTERS, $config['delivery'] ); ?>
			</div>
			<p class="description">דוח מפורט כולל את שם המקבל, תאריך ההזמנה, הסטטוס, שיטת המסירה, הפריטים והכמויות וקישור להזמנה ב־WooCommerce.</p>
			<p class="description">כדי לכלול הזמנות שטרם שולמו, בחרו ״נוצרו בטווח״ בסינון התאריך.</p>
			<p><label><input type="checkbox" name="print_link" value="1" <?php checked( $config['print_link'] ); ?>> הוספת קישור להדפסת מסמכי משלוח</label></p>
			<p><label><input type="checkbox" name="send_empty" value="1" <?php checked( $config['send_empty'] ); ?>> שליחת דוח גם כשאין הזמנות תואמות</label></p>
			<button class="button button-primary" type="submit" name="operation" value="save">שמירת המייל</button>
		</form>
		<?php if ( ! $is_new ) : ?>
			<form method="post" action="<?php echo esc_url( $action_url ); ?>">
				<?php render_form_fields( $id ); ?>
				<?php if ( $config['manual'] && ready( $config, false ) ) : ?>
					<p><button class="button" type="submit" name="operation" value="preview">תצוגה מקדימה של הדוח</button></p>
				<?php endif; ?>
				<?php if ( ( $config['enabled'] || $config['manual'] ) && ready( $config, false ) ) : ?>
					<p><button class="button" type="submit" name="operation" value="test">שליחת מייל בדיקה לפי ההגדרות שנשמרו</button></p>
				<?php endif; ?>
				<p class="htl-row-controls"><label><input type="checkbox" name="confirm_delete" value="1"> אישור מחיקת המייל הקבוע</label>
					<button class="button" type="submit" name="operation" value="delete">מחיקה</button></p>
			</form>
			<?php
			if ( $config['enabled'] && ! \HTL\Shop\background_allowed() ) {
				echo '<p>השליחה הקבועה מושהית כי פעולות הרקע כבויות.</p>';
			} elseif ( $config['enabled'] && ready( $config ) ) {
				$next = next_slot( new \DateTimeImmutable( 'now', timezone() ), $config['days'], $config['time'] )->getTimestamp();
				if ( function_exists( 'as_has_scheduled_action' ) && as_has_scheduled_action( HOOK, schedule_args( $id, $next ), GROUP ) ) {
					printf( '<p>השליחה הבאה בתור WooCommerce נקבעה ל־%s.</p>', esc_html( wp_date( 'd/m/Y H:i', $next, timezone() ) ) );
				} else {
					echo '<p>השליחה מופעלת. תור WooCommerce עדיין לא מכיל את המועד הבא.</p>';
				}
			}
			render_record( option_key( TEST, $id ), 'מייל בדיקה אחרון' );
			render_record( option_key( REPORT, $id ), 'דוח אחרון' );
			render_record( option_key( MANUAL, $id ), 'שליחה ידנית אחרונה' );
			$preview = saved_preview( $id, $config, $token );
			?>
			<?php if ( $preview ) : ?>
				<section class="htl-report-preview" aria-label="תצוגה מקדימה">
					<h3>תצוגה מקדימה · <?php echo esc_html( $config['subject'] ); ?></h3>
					<?php foreach ( [ 'to' => 'נמענים', 'cc' => 'עותק גלוי', 'bcc' => 'עותק מוסתר' ] as $key => $label ) : ?>
						<?php if ( $config[ $key ] ) : ?><p><strong><?php echo esc_html( $label ); ?></strong> <bdi><?php echo esc_html( implode( ', ', $config[ $key ] ) ); ?></bdi></p><?php endif; ?>
					<?php endforeach; ?>
					<?php echo wp_kses_post( mail_content( $config, $preview['text'], $preview['orders'] ) ); ?>
					<?php if ( empty( $preview['details']['skipped'] ) ) : ?>
						<form method="post" action="<?php echo esc_url( $action_url ); ?>">
							<?php render_form_fields( $id ); ?>
							<input type="hidden" name="preview" value="<?php echo esc_attr( $token ); ?>">
							<button class="button button-primary" type="submit" name="operation" value="send">אישור ושליחת הדוח הזה</button>
						</form>
					<?php endif; ?>
				</section>
			<?php endif; ?>
		<?php endif; ?>
	</details>
	<?php
}

function render_settings(): void {
	if ( ! admin_access() ) {
		return;
	}
	$emails = settings();
	$notice = sanitize_key( is_string( $_GET['htl_email_notice'] ?? null ) ? wp_unslash( $_GET['htl_email_notice'] ) : '' );
	$id = sanitize_key( is_string( $_GET['htl_email_id'] ?? null ) ? wp_unslash( $_GET['htl_email_id'] ) : '' );
	$token = sanitize_key( is_string( $_GET['htl_email_preview'] ?? null ) ? wp_unslash( $_GET['htl_email_preview'] ) : '' );
	$notices = [
		'saved'             => [ 'success', 'המייל נשמר.' ],
		'deleted'           => [ 'success', 'המייל הוסר והשליחה הקבועה שלו בוטלה.' ],
		'invalid'           => [ 'error', 'בדקו את השעה, טווח הימים וסוג הדוח ונסו לשמור שוב.' ],
		'invalid_addresses' => [ 'error', 'אחת מכתובות המייל אינה תקינה. בדקו את הכתובות ונסו לשמור שוב.' ],
		'incomplete'        => [ 'warning', 'כדי להפעיל שליחה או לשלוח בדיקה, הגדירו לפחות נמען אחד, נושא, יום שליחה ותוכן. בדוח הזמנות בחרו גם לפחות סטטוס אחד.' ],
		'confirm_delete'    => [ 'warning', 'סמנו את תיבת האישור כדי למחוק את המייל.' ],
		'missing'           => [ 'error', 'המייל הקבוע כבר אינו קיים.' ],
		'test_sent'         => [ 'success', 'מייל הבדיקה הועבר למערכת הדואר של האתר. בדקו שהגיע לתיבה.' ],
		'test_error'        => [ 'error', 'שליחת מייל הבדיקה נכשלה. בדקו את הגדרות הדואר של האתר.' ],
		'manual_unavailable' => [ 'warning', 'שליחה ידנית כבויה או שחסרות הגדרות דוח.' ],
		'preview_error'     => [ 'error', 'הכנת תצוגה מקדימה נכשלה.' ],
		'preview_expired'   => [ 'warning', 'התצוגה המקדימה כבר אינה זמינה לשליחה. פתחו תצוגה חדשה.' ],
		'report_sent'      => [ 'success', 'הדוח הועבר למערכת הדואר של האתר.' ],
		'report_error'     => [ 'error', 'שליחת הדוח נכשלה. בדקו את יומן WooCommerce.' ],
	];
	?>
	<details class="htl-panel" id="htl-shipping-email" <?php echo $id !== '' || isset( $notices[ $notice ] ) ? 'open' : ''; ?>>
		<summary><strong>מיילים קבועים על הזמנות</strong></summary>
		<?php if ( isset( $notices[ $notice ] ) ) : ?>
			<div class="notice notice-<?php echo esc_attr( $notices[ $notice ][0] ); ?> inline"><p><?php echo esc_html( $notices[ $notice ][1] ); ?></p></div>
		<?php endif; ?>
		<?php foreach ( $emails as $key => $config ) : ?>
			<?php render_email( $key, $config, $key === $id || ( $id === '' && count( $emails ) === 1 ), $key === $id ? $token : '' ); ?>
		<?php endforeach; ?>
		<?php if ( $id === 'new' ) : ?>
			<?php render_email( 'new', defaults(), true ); ?>
		<?php else : ?>
			<p><a class="button" href="<?php echo esc_url( \HTL\Shop\page_url( 'shipping', [ 'htl_email_id' => 'new' ] ) . '#htl-shipping-email-new' ); ?>">הוספת מייל קבוע</a></p>
		<?php endif; ?>
	</details>
	<?php
}
