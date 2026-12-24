<?php

namespace HTL\Shop\Shipping_Email;

defined( 'ABSPATH' ) || exit;

const SETTINGS = 'htl_shipping_email_settings';
const REPORT = 'htl_shipping_email_last_report';
const TEST = 'htl_shipping_email_last_test';
const HOOK = 'htl_shipping_email_weekly';
const GROUP = 'htl-shipping-email';
const CLAIM_PREFIX = 'htl_shipping_email_week_';

require_once __DIR__ . '/shipping-email-admin.php';

function settings(): array {
	return (array) get_option( SETTINGS, [] ) + [
		'enabled'   => false,
		'recipient' => '',
		'time'      => '09:00',
	];
}

function valid_time( string $value ): bool {
	return preg_match( '/\A(?:[01][0-9]|2[0-3]):[0-5][0-9]\z/', $value ) === 1;
}

function ready( array $config ): bool {
	return is_email( $config['recipient'] ) && valid_time( $config['time'] );
}

function timezone(): \DateTimeZone {
	return new \DateTimeZone( 'Asia/Jerusalem' );
}

function next_slot( \DateTimeImmutable $now, string $send_time ): \DateTimeImmutable {
	$now = $now->setTimezone( timezone() );
	[ $hour, $minute ] = array_map( 'intval', explode( ':', $send_time ) );
	$today = $now->setTime( $hour, $minute );
	return $now->format( 'N' ) === '2' && $today > $now
		? $today
		: $now->modify( 'next Tuesday' )->setTime( $hour, $minute );
}

function ensure_schedule(): void {
	$config = settings();
	if ( ! $config['enabled'] || ! ready( $config ) || ! function_exists( 'as_schedule_single_action' ) ) {
		return;
	}
	$timestamp = next_slot( new \DateTimeImmutable( 'now', timezone() ), $config['time'] )->getTimestamp();
	if ( ! as_has_scheduled_action( HOOK, [ $timestamp ], GROUP ) ) {
		as_schedule_single_action( $timestamp, HOOK, [ $timestamp ], GROUP, true );
	}
}

function cancel_schedule(): void {
	if ( did_action( 'action_scheduler_init' ) && function_exists( 'as_unschedule_all_actions' ) ) {
		as_unschedule_all_actions( HOOK );
	}
}

add_action( 'action_scheduler_init', __NAMESPACE__ . '\\ensure_schedule' );
register_deactivation_hook( HTL_SHOP_TOOLS_FILE, __NAMESPACE__ . '\\cancel_schedule' );

function pending_orders( \DateTimeImmutable $end ): array {
	$start = $end->modify( '-7 days' );
	$ids = wc_get_orders( [
		'type'      => 'shop_order',
		'status'    => [ 'wc-processing', 'wc-shipping-home', 'wc-pickup-point', 'wc-shipping' ],
		'date_paid' => $start->getTimestamp() . '...' . ( $end->getTimestamp() - 1 ),
		'orderby'   => 'ID',
		'order'     => 'DESC',
		'limit'     => -1,
		'return'    => 'ids',
	] );
	$count = 0;
	$numbers = [];
	foreach ( $ids as $id ) {
		$order = wc_get_order( $id );
		if ( ! $order || ! $order->has_status( [ 'processing', 'shipping-home', 'pickup-point', 'shipping' ] )
			|| $order->get_meta( 'cardcom_charge_captured' ) === 'no'
			|| $order->get_meta( '_set_Capture_Charge' ) === '1'
			|| $order->get_meta( '_th_lod_cheetah_test_order' ) === 'yes' ) {
			continue;
		}

		foreach ( $order->get_shipping_methods() as $method ) {
			if ( in_array( $method->get_method_id(), [ '', 'local_pickup', 'pickup_location' ], true ) ) {
				continue;
			}
			++$count;
			if ( count( $numbers ) < 10 ) {
				$number = (string) $order->get_order_number();
				$numbers[] = '#' . ( preg_match( '/\A[\pL\pN_-]{1,30}\z/u', $number ) ? $number : $id );
			}
			break;
		}
	}
	return [ $count, $numbers ];
}

function summary( int $count, array $numbers ): string {
	if ( $count === 0 ) {
		return 'אין הזמנות חדשות שממתינות למשלוח.';
	}
	$remaining = $count - count( $numbers );
	return 'הזמנות חדשות שממתינות למשלוח: ' . $count . '. מספרי הזמנות: ' . implode( ', ', $numbers )
		. ( $remaining > 0 ? ' ועוד ' . $remaining : '' ) . '.';
}

function send( string $recipient, string $subject, string $summary ): bool {
	$print_url = \HTL\Shop\page_url( 'orders' ) . '#th-lod-cheetah-dashboard';
	$message = sprintf(
		'<div lang="he" dir="rtl"><p>%s</p><p><a href="%s">להדפסת מסמכי המשלוח</a></p></div>',
		esc_html( $summary ),
		esc_url( $print_url )
	);
	return wp_mail( $recipient, $subject, $message, [ 'Content-Type: text/html; charset=UTF-8' ] );
}

function record( string $option, string $error, array $details = [] ): void {
	if ( $error !== '' ) {
		wc_get_logger()->warning( $error, [ 'source' => GROUP ] );
	}
	update_option( $option, [ 'time' => time(), 'error' => $error ] + $details, false );
}

function send_test( array $config ): bool {
	try {
		$sent = send( $config['recipient'], 'בדיקה: עדכון משלוחים', 'זהו מייל בדיקה של עדכון המשלוחים השבועי.' );
	} catch ( \Throwable $error ) {
		$sent = false;
	}
	record( TEST, $sent ? '' : 'שליחת מייל הבדיקה נכשלה. בדקו את הגדרות הדואר של האתר.' );
	return $sent;
}

function run_weekly( int $timestamp, ?\DateTimeImmutable $now = null ): void {
	$config = settings();
	if ( ! $config['enabled'] || ! ready( $config ) ) {
		return;
	}
	ensure_schedule();
	$now = ( $now ?? new \DateTimeImmutable( 'now', timezone() ) )->setTimezone( timezone() );
	$slot = ( new \DateTimeImmutable( '@' . $timestamp ) )->setTimezone( timezone() );
	if ( $slot->format( 'N H:i' ) !== '2 ' . $config['time'] || $slot > $now || $slot->format( 'Y-m-d' ) !== $now->format( 'Y-m-d' ) ) {
		return;
	}

	$claim = CLAIM_PREFIX . $slot->format( 'Ymd' );
	// Keep the claim after a mail error because the transport may have already accepted the message.
	if ( ! add_option( $claim, '1', '', false ) ) {
		return;
	}
	$last = (array) get_option( REPORT, [] );
	if ( ! empty( $last['claim'] ) && preg_match( '/\A' . CLAIM_PREFIX . '[0-9]{8}\z/', $last['claim'] ) ) {
		delete_option( $last['claim'] );
	}
	$details = [ 'claim' => $claim ];
	try {
		[ $count, $numbers ] = pending_orders( $slot );
		$details['count'] = $count;
		$sent = send( $config['recipient'], 'עדכון משלוחים שבועי', summary( $count, $numbers ) );
		$error = $sent ? '' : 'שליחת עדכון המשלוחים במייל נכשלה. בדקו את הגדרות הדואר של האתר.';
	} catch ( \Throwable $exception ) {
		$error = 'הכנת עדכון המשלוחים או שליחתו נכשלה. בדקו את יומן WooCommerce.';
	}
	record( REPORT, $error, $details );
}

add_action( HOOK, __NAMESPACE__ . '\\run_weekly' );
