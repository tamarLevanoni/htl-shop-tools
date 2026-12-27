<?php

namespace HTL\Shop\Shipping_Email;

defined( 'ABSPATH' ) || exit;

const SETTINGS = 'htl_shipping_email_settings';
const REPORT = 'htl_shipping_email_last_report';
const TEST = 'htl_shipping_email_last_test';
const MANUAL = 'htl_shipping_email_last_manual';
const HOOK = 'htl_shipping_email_weekly';
const GROUP = 'htl-shipping-email';
const CLAIM_PREFIX = 'htl_shipping_email_week_';
const LEGACY_ID = 'original';
const WEEKDAYS = [ 7 => 'ראשון', 1 => 'שני', 2 => 'שלישי', 3 => 'רביעי', 4 => 'חמישי', 5 => 'שישי', 6 => 'שבת' ];
const DEFAULT_STATUSES = [ 'wc-processing', 'wc-shipping-home', 'wc-pickup-point', 'wc-shipping' ];
const DATE_FIELDS = [ 'date_paid' => 'שולמו בטווח', 'date_created' => 'נוצרו בטווח (כולל הזמנות שטרם שולמו)' ];
const DELIVERY_FILTERS = [ 'shipping' => 'משלוח בלבד', 'pickup' => 'איסוף עצמי בלבד', 'any' => 'כל ההזמנות' ];
const REPORT_TYPES = [
	'details'      => 'כמות ופירוט לכל הזמנה',
	'numbers_only' => 'כמות ומספרי הזמנות',
	'count'        => 'כמות בלבד',
	'none'         => 'מייל טקסט ללא דוח הזמנות',
];

require_once __DIR__ . '/shipping-email-admin.php';

function defaults(): array {
	return [
		'enabled'     => false,
		'manual'      => true,
		'to'          => [],
		'cc'          => [],
		'bcc'         => [],
		'days'        => [ 2 ],
		'time'        => '09:00',
		'subject'     => 'עדכון משלוחים שבועי',
		'message'     => '',
		'statuses'    => DEFAULT_STATUSES,
		'date_field'  => 'date_paid',
		'lookback'    => 7,
		'delivery'    => 'shipping',
		'report_type' => 'numbers_only',
		'print_link'  => true,
		'send_empty'  => true,
	];
}

function settings(): array {
	$stored = (array) get_option( SETTINGS, [] );
	if ( isset( $stored['emails'] ) && is_array( $stored['emails'] ) ) {
		$emails = [];
		foreach ( $stored['emails'] as $id => $email ) {
			// Upgrade the original weekly report while preserving number-only reports for other emails.
			if ( ( $email['report_type'] ?? 'numbers' ) === 'numbers' ) {
				$email['report_type'] = $id === LEGACY_ID ? 'details' : 'numbers_only';
			}
			$emails[ $id ] = $email + defaults();
		}
		return $emails;
	}
	return [ LEGACY_ID => [
		'enabled'     => $stored['enabled'] ?? false,
		'to'          => ! empty( $stored['recipient'] ) ? [ $stored['recipient'] ] : [],
		'time'        => $stored['time'] ?? '09:00',
		'report_type' => 'details',
	] + defaults() ];
}

function valid_time( string $value ): bool {
	return preg_match( '/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $value ) === 1;
}

function selected_statuses( array $config ): array {
	return array_values( array_intersect( $config['statuses'], array_keys( wc_get_order_statuses() ) ) );
}

function ready( array $config, bool $scheduled = true ): bool {
	if ( ! function_exists( 'wc_get_order_statuses' ) || ! $config['to'] || array_filter( $config['to'], 'is_email' ) !== $config['to']
		|| ( $scheduled && ( ! $config['days'] || ! valid_time( $config['time'] ) ) ) || $config['subject'] === '' ) {
		return false;
	}
	return $config['report_type'] === 'none'
		? $config['message'] !== '' || $config['print_link']
		: selected_statuses( $config ) !== [];
}

function timezone(): \DateTimeZone {
	return new \DateTimeZone( 'Asia/Jerusalem' );
}

function at_send_time( \DateTimeImmutable $day, string $send_time ): \DateTimeImmutable {
	[ $hour, $minute ] = array_map( 'intval', explode( ':', $send_time ) );
	return $day->setTime( $hour, $minute );
}

function next_slot( \DateTimeImmutable $now, array $days, string $send_time ): \DateTimeImmutable {
	$now = $now->setTimezone( timezone() );
	$slot = at_send_time( $now, $send_time );
	while ( $slot <= $now || ! in_array( (int) $slot->format( 'N' ), $days, true ) ) {
		$slot = at_send_time( $slot->modify( '+1 day' ), $send_time );
	}
	return $slot;
}

function schedule_args( string $id, int $timestamp ): array {
	// The original email can already have a queued action from before the upgrade.
	return $id === LEGACY_ID ? [ $timestamp ] : [ $timestamp, $id ];
}

function ensure_schedule(): void {
	if ( ! \HTL\Shop\background_allowed() || ! function_exists( 'as_schedule_single_action' ) ) {
		return;
	}
	$now = new \DateTimeImmutable( 'now', timezone() );
	foreach ( settings() as $id => $config ) {
		if ( ! $config['enabled'] || ! ready( $config ) ) {
			continue;
		}
		$timestamp = next_slot( $now, $config['days'], $config['time'] )->getTimestamp();
		$args = schedule_args( $id, $timestamp );
		if ( ! as_has_scheduled_action( HOOK, $args, GROUP ) ) {
			as_schedule_single_action( $timestamp, HOOK, $args, GROUP, true );
		}
	}
}

function cancel_schedule( ?string $id = null ): void {
	if ( ! did_action( 'action_scheduler_init' ) || ! function_exists( 'as_get_scheduled_actions' ) ) {
		return;
	}
	if ( $id === null ) {
		as_unschedule_all_actions( HOOK, [], GROUP );
		return;
	}
	$actions = as_get_scheduled_actions( [ 'hook' => HOOK, 'group' => GROUP, 'status' => 'pending', 'per_page' => -1 ] );
	foreach ( $actions as $action ) {
		$args = $action->get_args();
		if ( ( $args[1] ?? LEGACY_ID ) === $id ) {
			as_unschedule_action( HOOK, $args, GROUP );
		}
	}
}

add_action( 'action_scheduler_init', __NAMESPACE__ . '\\ensure_schedule' );
register_deactivation_hook( HTL_SHOP_TOOLS_FILE, static function (): void { cancel_schedule(); } );

function matches_delivery( \WC_Order $order, string $delivery ): bool {
	if ( $delivery === 'any' ) {
		return true;
	}
	foreach ( $order->get_shipping_methods() as $method ) {
		$method_id = $method->get_method_id();
		$is_pickup = in_array( $method_id, [ 'local_pickup', 'pickup_location' ], true );
		if ( $method_id !== '' && ( $delivery === 'pickup' ) === $is_pickup ) {
			return true;
		}
	}
	return false;
}

function order_details( \WC_Order $order ): array {
	$date = $order->get_date_created();
	$items = [];
	foreach ( $order->get_items( 'line_item' ) as $item ) {
		$items[] = [ $item->get_name(), $item->get_quantity() ];
	}
	return [
		'number'    => $order->get_order_number(),
		'recipient' => trim( $order->get_formatted_shipping_full_name() ) ?: trim( $order->get_formatted_billing_full_name() ),
		'date'      => $date ? wp_date( 'd/m/Y', $date->getTimestamp(), timezone() ) : '',
		'status'    => wc_get_order_status_name( $order->get_status() ),
		'delivery'  => $order->get_shipping_method(),
		'url'       => $order->get_edit_order_url(),
		'items'     => $items,
	];
}

function matching_orders( array $config, \DateTimeImmutable $end ): array {
	$statuses = selected_statuses( $config );
	if ( ! $statuses ) {
		return [ 0, [], [] ];
	}
	$start = $end->modify( '-' . $config['lookback'] . ' days' );
	$ids = wc_get_orders( [
		'type'                => 'shop_order',
		'status'              => $statuses,
		$config['date_field'] => $start->getTimestamp() . '...' . ( $end->getTimestamp() - 1 ),
		'orderby'             => 'ID',
		'order'               => 'DESC',
		'limit'               => -1,
		'return'              => 'ids',
	] );
	$statuses = array_map( static fn( string $status ): string => substr( $status, 3 ), $statuses );
	$count = 0;
	$numbers = [];
	$orders = [];
	foreach ( $ids as $id ) {
		$order = wc_get_order( $id );
		if ( ! $order || ! $order->has_status( $statuses ) || $order->get_meta( '_th_lod_cheetah_test_order' ) === 'yes'
			|| ( $config['date_field'] === 'date_paid' && ( $order->get_meta( 'cardcom_charge_captured' ) === 'no'
				|| $order->get_meta( '_set_Capture_Charge' ) === '1' ) ) || ! matches_delivery( $order, $config['delivery'] ) ) {
			continue;
		}
		++$count;
		if ( $config['report_type'] === 'details' ) {
			$orders[] = order_details( $order );
		} elseif ( $config['report_type'] === 'numbers_only' && count( $numbers ) < 10 ) {
			$number = (string) $order->get_order_number();
			$numbers[] = '#' . ( preg_match( '/\A[\pL\pN_-]{1,30}\z/u', $number ) ? $number : $id );
		}
	}
	return [ $count, $numbers, $orders ];
}

function summary( int $count, array $numbers ): string {
	if ( $count === 0 ) {
		return 'אין הזמנות שתואמות לסינון שנבחר.';
	}
	$text = 'הזמנות שתואמות לסינון שנבחר: ' . $count . '.';
	if ( ! $numbers ) {
		return $text;
	}
	$remaining = $count - count( $numbers );
	return $text . ' מספרי הזמנות: ' . implode( ', ', $numbers )
		. ( $remaining > 0 ? ' ועוד ' . $remaining : '' ) . '.';
}

function render_order_details( array $orders ): string {
	$html = '';
	foreach ( $orders as $order ) {
		$number = '<bdi>#' . esc_html( $order['number'] ) . '</bdi>';
		$url = esc_url( $order['url'] );
		if ( $url !== '' ) {
			$number = '<a href="' . $url . '">' . $number . '</a>';
		}
		$html .= '<h3>הזמנה ' . $number . '</h3><p>';
		$fields = [
			'שם המקבל'    => $order['recipient'],
			'תאריך הזמנה' => $order['date'],
			'סטטוס'       => $order['status'],
			'שיטת מסירה'  => $order['delivery'],
		];
		$lines = [];
		foreach ( $fields as $label => $value ) {
			$lines[] = esc_html( $label . ': ' . ( $value !== '' ? $value : 'לא צוין' ) );
		}
		$html .= implode( '<br>', $lines ) . '</p>';
		if ( $order['items'] ) {
			$html .= '<ul>';
			foreach ( $order['items'] as [ $name, $quantity ] ) {
				$html .= '<li>' . esc_html( $name . ' × ' . $quantity ) . '</li>';
			}
			$html .= '</ul>';
		}
	}
	return $html;
}

function mail_content( array $config, string $report, array $orders, bool $test = false ): string {
	$sections = [];
	if ( $test ) {
		$sections[] = '<p>זהו מייל בדיקה. נתוני ההזמנות המוצגים להמחשה בלבד.</p>';
	}
	foreach ( [ $config['message'], $report ] as $text ) {
		if ( $text !== '' ) {
			$sections[] = '<p>' . nl2br( esc_html( $text ) ) . '</p>';
		}
	}
	$sections[] = render_order_details( $orders );
	if ( $config['print_link'] ) {
		$print_url = \HTL\Shop\page_url( 'orders' ) . '#th-lod-cheetah-dashboard';
		$sections[] = '<p><a href="' . esc_url( $print_url ) . '">להדפסת מסמכי המשלוח</a></p>';
	}
	return '<div lang="he" dir="rtl">' . implode( '', $sections ) . '</div>';
}

function send( array $config, string $report = '', array $orders = [], bool $test = false ): bool {
	$headers = [ 'Content-Type: text/html; charset=UTF-8' ];
	foreach ( [ 'cc' => 'Cc', 'bcc' => 'Bcc' ] as $field => $header ) {
		if ( $config[ $field ] ) {
			$headers[] = $header . ': ' . implode( ', ', $config[ $field ] );
		}
	}
	$subject = ( $test ? 'בדיקה: ' : '' ) . $config['subject'];
	return wp_mail( $config['to'], $subject, mail_content( $config, $report, $orders, $test ), $headers );
}

function prepare_report( array $config, \DateTimeImmutable $end ): array {
	if ( $config['report_type'] === 'none' ) {
		return [ 'text' => '', 'orders' => [], 'details' => [] ];
	}
	[ $count, $numbers, $orders ] = matching_orders( $config, $end );
	return [ 'text' => summary( $count, $numbers ), 'orders' => $orders,
		'details' => [ 'count' => $count, 'skipped' => $count === 0 && ! $config['send_empty'] ] ];
}

function option_key( string $option, string $id ): string {
	return $id === LEGACY_ID ? $option : $option . '_' . $id;
}

function record( string $option, string $error, array $details = [] ): void {
	if ( $error !== '' ) {
		wc_get_logger()->warning( $error, [ 'source' => GROUP ] );
	}
	update_option( $option, [ 'time' => time(), 'error' => $error ] + $details, false );
}

function send_test( string $id, array $config ): bool {
	$type = $config['report_type'];
	$report = $type === 'none' ? '' : summary( 2, $type === 'numbers_only' ? [ '#101', '#102' ] : [] );
	$orders = [];
	if ( $type === 'details' ) {
		$example = [
			'date'     => wp_date( 'd/m/Y', null, timezone() ),
			'status'   => 'בטיפול',
			'delivery' => 'משלוח עד הבית',
			'url'      => '',
		];
		$orders = [
			[ 'number' => 101, 'recipient' => 'מקבל לדוגמה א׳', 'items' => [ [ 'ספר לדוגמה א׳', 2 ] ] ] + $example,
			[ 'number' => 102, 'recipient' => 'מקבל לדוגמה ב׳', 'items' => [ [ 'ספר לדוגמה ב׳', 1 ] ] ] + $example,
		];
	}
	try {
		$sent = send( $config, $report, $orders, true );
	} catch ( \Throwable $error ) {
		$sent = false;
	}
	record( option_key( TEST, $id ), $sent ? '' : 'שליחת מייל הבדיקה נכשלה. בדקו את הגדרות הדואר של האתר.' );
	return $sent;
}

function run_weekly( int $timestamp, string $id = LEGACY_ID, ?\DateTimeImmutable $now = null ): void {
	$config = settings()[ $id ] ?? null;
	if ( ! \HTL\Shop\background_allowed() || ! $config || ! $config['enabled'] || ! ready( $config ) ) {
		return;
	}
	ensure_schedule();
	$now = ( $now ?? new \DateTimeImmutable( 'now', timezone() ) )->setTimezone( timezone() );
	$slot = ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( timezone() );
	if ( ! in_array( (int) $slot->format( 'N' ), $config['days'], true ) || at_send_time( $slot, $config['time'] ) != $slot
		|| $slot > $now || $slot->format( 'Y-m-d' ) !== $now->format( 'Y-m-d' ) ) {
		return;
	}

	$prefix = CLAIM_PREFIX . ( $id === LEGACY_ID ? '' : $id . '_' );
	$claim = $prefix . $slot->format( 'Ymd' );
	// Keep the claim after a mail error because the transport may have already accepted the message.
	if ( ! add_option( $claim, '1', '', false ) ) {
		return;
	}
	$option = option_key( REPORT, $id );
	$last = (array) get_option( $option, [] );
	if ( isset( $last['claim'] ) && $last['claim'] !== $claim
		&& preg_match( '/\A' . preg_quote( $prefix, '/' ) . '[0-9]{8}\z/', $last['claim'] ) ) {
		delete_option( $last['claim'] );
	}
	$details = [ 'claim' => $claim ];
	try {
		$report = prepare_report( $config, $slot );
		$details += $report['details'];
		if ( ! empty( $details['skipped'] ) ) {
			record( $option, '', $details );
			return;
		}
		$sent = send( $config, $report['text'], $report['orders'] );
		$error = $sent ? '' : 'שליחת העדכון במייל נכשלה. בדקו את הגדרות הדואר של האתר.';
	} catch ( \Throwable $exception ) {
		$error = 'הכנת העדכון או שליחתו נכשלה. בדקו את יומן WooCommerce.';
	}
	record( $option, $error, $details );
}

add_action( HOOK, __NAMESPACE__ . '\\run_weekly', 10, 2 );
