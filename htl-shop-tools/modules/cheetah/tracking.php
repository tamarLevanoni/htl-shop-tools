<?php

namespace ThLod\Cheetah;

defined('ABSPATH') || exit;

const HANDOFF_STATUS = 'send';
const HANDOFF_META = '_th_lod_cheetah_handoff';
const UNDELIVERED_COMPLETION_META = '_th_lod_cheetah_closed_undelivered';
const OPEN_SHIPMENT_STATUSES = ['processing', 'shipping-home', 'pickup-point', 'shipping', HANDOFF_STATUS];

function shipment_outcome(array $tracking): string
{
    return match (true) {
        ! empty($tracking['cancelled']) => 'cancelled',
        ! empty($tracking['returned']) => 'returned',
        ! empty($tracking['delivered']) => 'delivered',
        default => '',
    };
}

function can_update_shipment_status(\WC_Order $order): bool
{
    return $order->has_status(OPEN_SHIPMENT_STATUSES) && $order->get_date_paid()
        && $order->get_meta('cardcom_charge_captured') !== 'no'
        && $order->get_meta('_set_Capture_Charge') !== '1'
        && (float) $order->get_total_refunded() === 0.0;
}

add_filter('woocommerce_email_enabled_customer_completed_order', static function (bool $enabled, $order): bool {
    // WooCommerce's completion email tells the customer their order was shipped.
    return $enabled && ! ($order instanceof \WC_Order && $order->has_status('completed')
        && $order->get_meta(UNDELIVERED_COMPLETION_META) === 'yes');
}, 10, 2);

add_action('woocommerce_order_status_changed', static function (int $id, string $from, string $to, \WC_Order $order): void {
    if ($from === 'completed' && $order->get_meta(UNDELIVERED_COMPLETION_META) === 'yes') {
        $order->delete_meta_data(UNDELIVERED_COMPLETION_META);
        $order->save_meta_data();
    }
}, 10, 4);

function with_shipment_order(int $id, callable $work): array|\WP_Error
{
    global $wpdb;
    // Release on connection close as well, so an interrupted request cannot strand the order.
    $lock = 'th_lod_cheetah_' . md5($wpdb->prefix . ':' . $id);
    if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $lock)) !== '1') {
        return new \WP_Error('tracking_busy', 'ההזמנה מתעדכנת כרגע. נסו שוב.');
    }
    try {
        $order = wc_get_order($id);
        if (! $order instanceof \WC_Order) {
            return new \WP_Error('missing_order', 'ההזמנה לא נמצאה.');
        }
        // A refresh reads the order before calling the carrier. Reload after the lock for the transition.
        $order->get_data_store()->read($order);
        $order->read_meta_data(true);
        return $work($order);
    } finally {
        $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
    }
}

function live_shipment(\WC_Order $order): array
{
    $shipment = $order->get_meta('_th_lod_cheetah_live');
    if (is_array($shipment) && valid_shipment_number((string) ($shipment['number'] ?? ''))) {
        return ['number' => (string) $shipment['number'], 'customer' => (string) ($shipment['customer'] ?? ''),
            'recorded_at' => (int) ($shipment['recorded_at'] ?? 0)];
    }
    return [];
}

function saved_tracking(\WC_Order $order): array
{
    return (array) $order->get_meta('_th_lod_cheetah_tracking_live');
}

function read_shipment_status(string $number, array $config): array|\WP_Error
{
    [$customer, $token] = account($config);
    if (! valid_shipment_number($number) || $customer === '' || $token === '') {
        return new \WP_Error('tracking_config', 'נדרשים מספר משלוח תקין ופרטי חשבון מתאימים.');
    }

    $response = api_request('ship_status_xml', ['-N' . $number, '-A', '-A'], $config['mode'], $token);
    if (! is_wp_error($response) && wp_remote_retrieve_response_code($response) === 401) {
        return new \WP_Error('tracking_auth', 'צ׳יטה לא מצאה את המשלוח עבור החשבון הזה, או שהטוקן אינו תקין.');
    }

    $xml = response_xml($response);
    $data = $xml === false ? null : $xml->mydata;
    $returned_customer = trim((string) ($data->customer_id ?? ''));
    if ($data === null || (string) $data->ship_no !== $number || $returned_customer === ''
        || ltrim($returned_customer, '0') !== ltrim($customer, '0')
        || (string) $data->shgiya_yn === 'y') {
        return new \WP_Error('tracking_failed', 'לא התקבלה מצ׳יטה תשובת מעקב תקינה.');
    }

    $history = [];
    foreach ($data->status as $event) {
        $description = sanitize_text_field((string) $event->status_desc);
        if ($description !== '') {
            $history[] = [
                'code' => sanitize_text_field((string) $event->status_code),
                'label' => $description,
                'date' => sanitize_text_field((string) $event->status_date),
                'time' => sanitize_text_field((string) $event->status_time),
            ];
        }
    }
    return [
        'checked_at' => time(),
        'code' => sanitize_text_field((string) $data->current_stage_code),
        'label' => sanitize_text_field((string) $data->current_stage_desc),
        'estimated_date' => sanitize_text_field((string) $data->estimated_delivery_date),
        'pickup_name' => sanitize_text_field((string) $data->pudo_destination_desc),
        'pickup_code' => sanitize_text_field((string) $data->pudo_destination_code),
        'pickup_address' => sanitize_text_field((string) $data->pudo_destination_address),
        'pickup_notes' => sanitize_text_field((string) $data->pudo_notes),
        'pickup_days_left' => sanitize_text_field((string) $data->pudo_days_left),
        'pickup_return_date' => sanitize_text_field((string) $data->pudo_return_date),
        'delivered' => strtolower(trim((string) $data->ship_delivered_yn)) === 'y',
        'cancelled' => strtolower(trim((string) $data->ship_canceled_yn)) === 'y',
        'returned' => strtolower(trim((string) $data->ship_delivered_back_yn)) === 'y',
        'history' => array_slice($history, -20),
    ];
}

function refresh_tracking(\WC_Order $order, array $config, bool $allow_status_change): array|\WP_Error
{
    $mode = $config['mode'];
    $shipment = $mode === 'live' ? live_shipment($order) : $order->get_meta('_th_lod_cheetah_test');
    [$customer] = account($config);
    if (! is_array($shipment) || $customer !== ($shipment['customer'] ?? '')) {
        return new \WP_Error('missing_shipment', 'לא נמצא משלוח של חשבון זה בהזמנה.');
    }

    $result = read_shipment_status((string) ($shipment['number'] ?? ''), $config);
    if (is_wp_error($result)) {
        return $result;
    }

    if ($mode !== 'live') {
        $order->update_meta_data('_th_lod_cheetah_tracking_test', $result);
        $order->save_meta_data();
        return $result;
    }

    return with_shipment_order($order->get_id(), static function (\WC_Order $fresh) use ($shipment, $result, $allow_status_change) {
        if (live_shipment($fresh) !== $shipment) {
            return new \WP_Error('missing_shipment', 'משלוח צ׳יטה בהזמנה השתנה. רעננו שוב.');
        }
        $fresh->update_meta_data('_th_lod_cheetah_tracking_live', $result);
        $outcome = shipment_outcome($result);
        $complete = $allow_status_change && $outcome !== '' && can_update_shipment_status($fresh);
        if ($complete) {
            if ($outcome === 'delivered') {
                $fresh->delete_meta_data(UNDELIVERED_COMPLETION_META);
            } else {
                $fresh->update_meta_data(UNDELIVERED_COMPLETION_META, 'yes');
            }
        }
        $fresh->save_meta_data();
        if ($complete && ! $fresh->update_status('completed', 'הטיפול במשלוח הסתיים בצ׳יטה. התוצאה מופיעה בנתוני המעקב.')) {
            $fresh->delete_meta_data(UNDELIVERED_COMPLETION_META);
            $fresh->save_meta_data();
            return new \WP_Error('tracking_failed', 'סטטוס צ׳יטה נשמר, אך WooCommerce לא עדכן את ההזמנה.');
        }
        $result['order_status'] = wc_get_order_status_name($fresh->get_status());
        return $result;
    });
}

function mark_shipment_handed_off(int $id, array $config): array|\WP_Error
{
    if (! isset(wc_get_order_statuses()['wc-' . HANDOFF_STATUS])) {
        return new \WP_Error('handoff_status', 'סטטוס ״הועבר למשלוח״ אינו מוגדר ב־WooCommerce.');
    }
    $result = with_shipment_order($id, static function (\WC_Order $order) use ($config) {
        $shipment = live_shipment($order);
        if (! $shipment || $config['customer'] === '' || $shipment['customer'] !== $config['customer']) {
            return new \WP_Error('missing_shipment', 'אין מספר משלוח לחשבון צ׳יטה המחובר.');
        }
        if (! can_update_shipment_status($order) || shipment_outcome(saved_tracking($order)) !== '') {
            return new \WP_Error('handoff_status', 'רק הזמנה ששולמה ומשלוחה עדיין פתוח יכולה לעבור לנקודת השירות.');
        }
        $changed = ! $order->has_status(HANDOFF_STATUS);
        if ($changed && ! $order->update_status(HANDOFF_STATUS, 'סומן בטבלת משלוחי צ׳יטה לאחר מסירה לנקודת השירות.', true)) {
            return new \WP_Error('handoff_failed', 'WooCommerce לא עדכן את ההזמנה.');
        }
        $handoff = (array) $order->get_meta(HANDOFF_META);
        if ($changed || ($handoff['number'] ?? '') !== $shipment['number']) {
            $order->update_meta_data(HANDOFF_META, ['number' => $shipment['number'], 'recorded_at' => time()]);
            $order->save_meta_data();
        }
        return ['number' => $shipment['number'], 'order_status' => wc_get_order_status_name(HANDOFF_STATUS), 'changed' => $changed];
    });
    if (! is_wp_error($result)) {
        schedule_tracking($id, $result['number'], $config);
    }
    return $result;
}

function schedule_tracking(int $order_id, string $number, array $config): void
{
    $hours = $config['tracking_hours'];
    if ($config['mode'] === 'live' && active_mode($config) && $hours > 0 && function_exists('as_schedule_single_action')) {
        // Align repeated requests to a shared slot so handoff and dispatch queue the same next check.
        $interval = $hours * HOUR_IN_SECONDS;
        $next = (intdiv(time(), $interval) + 1) * $interval;
        as_schedule_single_action($next, TRACK_JOB, [$order_id, $number, $next], GROUP, true);
    }
}

add_action(TRACK_JOB, static function (int $order_id, string $number): void {
    $config = settings();
    if ($config['mode'] !== 'live' || ! active_mode($config) || $config['tracking_hours'] === 0) {
        return;
    }

    $order = wc_get_order($order_id);
    if (! $order instanceof \WC_Order || ! can_update_shipment_status($order)) {
        return;
    }
    $shipment = live_shipment($order);
    $handoff = (array) $order->get_meta(HANDOFF_META);
    $handed_at = ($handoff['number'] ?? '') === $number ? (int) ($handoff['recorded_at'] ?? 0) : 0;
    if (($shipment['number'] ?? '') !== $number
        || max($handed_at, $shipment['recorded_at']) < time() - 30 * DAY_IN_SECONDS) {
        return;
    }

    $status = refresh_tracking($order, $config, true);
    if (is_wp_error($status)) {
        $order->update_meta_data('_th_lod_cheetah_tracking_error_live', $status->get_error_message());
        $order->save_meta_data();
        if (in_array($status->get_error_code(), ['tracking_failed', 'tracking_busy'], true)) {
            schedule_tracking($order_id, $number, $config);
        }
        return;
    }

    $order->delete_meta_data('_th_lod_cheetah_tracking_error_live');
    $order->save_meta_data();
    if (shipment_outcome($status) === '') {
        schedule_tracking($order_id, $number, $config);
    }
}, 10, 2);
