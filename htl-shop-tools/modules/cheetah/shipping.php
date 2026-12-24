<?php

namespace ThLod\Cheetah;

defined('ABSPATH') || exit;

function split_free_shipping(array $packages, array $routes): array
{
    foreach ($packages as &$package) {
        if (empty($package['rates'])) {
            continue;
        }
        $rates = [];
        foreach ($package['rates'] as $rate_id => $rate) {
            $rates[$rate_id] = $rate;
            if (($routes[$rate_id] ?? '') !== 'choice' || $rate->get_method_id() !== 'free_shipping'
                || (float) $rate->get_cost() !== 0.0 || (float) array_sum((array) $rate->get_taxes()) !== 0.0) {
                continue;
            }

            $home = clone $rate;
            $home->set_label('משלוח חינם עד הבית');
            $home->add_meta_data(FREE_DESTINATION_META, 'home');
            $rates[$rate_id] = $home;

            $pickup = clone $rate;
            $pickup->set_id($rate_id . FREE_PICKUP_SUFFIX);
            $pickup->set_label('משלוח חינם לנקודת איסוף של צ׳יטה');
            $pickup->add_meta_data(FREE_DESTINATION_META, 'pickup');
            $rates[$pickup->get_id()] = $pickup;
        }
        $package['rates'] = $rates;
    }
    unset($package);
    return $packages;
}

add_filter('woocommerce_shipping_packages', static function (array $packages): array {
    // WooCommerce reads some rates from session cache before calling this filter.
    return checkout_enabled() ? split_free_shipping($packages, shipping_routes(settings())) : $packages;
}, 20);

function shipment_route(\WC_Order $order, array $config): string
{
    $items = $order->get_shipping_methods();
    if (count($items) !== 1) {
        return '';
    }
    $item = reset($items);
    $rate = $item->get_method_id() . ':' . $item->get_instance_id();
    $route = shipping_routes($config)[$rate] ?? '';
    if ($route === '') {
        return '';
    }
    if ($item->get_method_id() === 'free_shipping') {
        $destination = $item->get_meta(FREE_DESTINATION_META);
        if (in_array($destination, ['home', 'pickup'], true)) {
            return $destination;
        }
    }
    return $route === 'choice' ? '' : $route;
}

function eligible_order(\WC_Order $order, array $config): bool
{
    // Existing carrier records must never trigger a second shipment.
    if ($order->has_status(blocked_order_statuses())
        || ($config['trigger_statuses'] && ! $order->has_status($config['trigger_statuses']))
        || shipment_route($order, $config) === ''
        || $order->get_meta('_shipos_response')
        || $order->get_meta('cardcom_charge_captured') === 'no'
        || $order->get_meta('_set_Capture_Charge') === '1'
        || (float) $order->get_total_refunded() > 0) {
        return false;
    }

    $created = $order->get_date_created();
    if (! $created || $created->getTimestamp() < $config['start']) {
        return false;
    }
    $is_test_order = $order->get_meta('_th_lod_cheetah_test_order') === 'yes';
    if (($config['mode'] === 'test') !== $is_test_order) {
        return false;
    }

    return $order->get_date_paid() && ((float) $order->get_total() === 0.0 || $order->get_payment_method() === 'cardcom');
}

function queue_shipment(int $order_id): void
{
    $config = settings();
    if (! active_mode($config) || ! function_exists('as_enqueue_async_action')) {
        return;
    }
    $order = wc_get_order($order_id);
    $mode = $config['mode'];
    if (! $order instanceof \WC_Order || ! eligible_order($order, $config)
        || $order->get_meta('_th_lod_cheetah_' . $mode)) {
        return;
    }

    $arguments = [$order_id, $mode, $config['start']];
    if (function_exists('as_has_scheduled_action') && as_has_scheduled_action(JOB, $arguments, GROUP)) {
        return;
    }
    if (! as_enqueue_async_action(JOB, $arguments, GROUP)) {
        shipment_note($order, $mode, 'לא ניתן להוסיף את המשלוח לתור של WooCommerce.');
    }
}

add_action('woocommerce_payment_complete', __NAMESPACE__ . '\queue_shipment', 20);
add_action('woocommerce_order_status_changed', __NAMESPACE__ . '\queue_shipment', 20);

function local_pickup_status(\WC_Order $order): string
{
    $methods = $order->get_shipping_methods();
    if (count($methods) !== 1) {
        return '';
    }
    $method = reset($methods);
    if ($method->get_method_id() !== 'local_pickup') {
        return '';
    }
    return match ((int) $method->get_instance_id()) {
        1 => 'self-pickup-lod',
        2 => 'self-pickup-betel',
        15 => 'self-pickup-sdero',
        default => 'self-pickup',
    };
}

// Use a separate job so the processing transition can finish its email and payment hooks.
add_action('woocommerce_order_status_changed', static function (int $id, string $from, string $to, \WC_Order $order): void {
    if ($to === 'processing' && local_pickup_status($order) !== '' && function_exists('as_enqueue_async_action')) {
        as_enqueue_async_action(LOCAL_PICKUP_JOB, [$id], GROUP, true);
    }
}, 30, 4);

add_action(LOCAL_PICKUP_JOB, static function (int $id): void {
    $order = wc_get_order($id);
    if (! $order instanceof \WC_Order || ! $order->has_status('processing') || ! $order->get_date_paid()
        || $order->get_meta('cardcom_charge_captured') === 'no' || $order->get_meta('_set_Capture_Charge') === '1') {
        return;
    }
    $target = local_pickup_status($order);
    if ($target !== '' && isset(wc_get_order_statuses()['wc-' . $target])) {
        $order->update_status($target);
    }
});

function shipment_reference(\WC_Order $order): string
{
    $number = (string) $order->get_order_number();
    return preg_match('/^[0-9]{1,30}$/D', $number) ? $number : (string) $order->get_id();
}

function shipment_lock(int $order_id, string $mode): string
{
    return 'th_lod_cheetah_claim_' . $mode . '_' . $order_id;
}

function shipment_note(\WC_Order $order, string $mode, string $message): void
{
    $prefix = $mode === 'test' ? 'צ׳יטה בדיקה: ' : 'צ׳יטה: ';
    $order->add_order_note($prefix . $message, 0);
}

function save_shipment(\WC_Order $order, array $config, string $number, string $reference): void
{
    $mode = $config['mode'];
    [$customer] = account($config);
    $order->update_meta_data('_th_lod_cheetah_' . $mode, [
        'number' => $number,
        'reference' => $reference,
        'customer' => $customer,
        'recorded_at' => time(),
    ]);
    $order->save_meta_data();
    shipment_note($order, $mode, 'נוצר משלוח ' . $number . '. אסמכתא ' . $reference . '.');
    delete_option(shipment_lock($order->get_id(), $mode));
    if ($mode === 'live') {
        schedule_tracking($order->get_id(), $number, $config);
    }
}

function run_shipment(int $order_id, string $mode, int $started): void
{
    $config = settings();
    if (! active_mode($config) || $mode !== $config['mode'] || $started !== $config['start']) {
        return;
    }

    $order = wc_get_order($order_id);
    if (! $order instanceof \WC_Order || ! eligible_order($order, $config)
        || $order->get_meta('_th_lod_cheetah_' . $mode)) {
        return;
    }

    $reference = shipment_reference($order);
    $arguments = shipment_arguments($order, $config, shipment_route($order, $config) === 'pickup', $reference);
    if (is_wp_error($arguments)) {
        $code = $arguments->get_error_code();
        if ($order->get_meta('_th_lod_cheetah_invalid_' . $mode) !== $code) {
            $order->update_meta_data('_th_lod_cheetah_invalid_' . $mode, $code);
            $order->save_meta_data();
            shipment_note($order, $mode, $arguments->get_error_message());
        }
        return;
    }

    $lock = shipment_lock($order_id, $mode);
    if (! add_option($lock, '1', '', false)) {
        return;
    }

    // Reload after taking the claim in case another worker just saved the tracking number.
    $order->read_meta_data(true);
    if ($order->get_meta('_th_lod_cheetah_' . $mode)) {
        delete_option($lock);
        return;
    }

    [, $token] = account($config);
    $xml = response_xml(api_request('ship_create_anonymous', $arguments, $mode, $token));
    if ($xml !== false) {
        $answer = $xml->mydata->answer;
        $number = (string) $answer->ship_create_num;
        $code = (string) $answer->ship_create_error_code;
        if (valid_shipment_number($number) && trim($code) === '' && (string) $xml->mydata->shgiya_yn === 'n') {
            save_shipment($order, $config, $number, $reference);
            return;
        }

        if ($number === '0' && preg_match('/^[0-9]+$/D', $code) && ! in_array($code, ['500', '600'], true)) {
            $reason = match ($code) {
                '100' => 'שם היישוב',
                '200' => 'שם הרחוב',
                '300', '900', '1000' => 'נקודת האיסוף',
                '1500' => 'הרשאת חשבון צ׳יטה',
                '1600', '1700' => 'הסכם התעריפים וקודי המשלוח',
                default => 'פרטי המשלוח מול צ׳יטה',
            };
            shipment_note($order, $mode, 'המשלוח נדחה (קוד ' . $code . '). בדקו את ' . $reason . '.');
            delete_option($lock);
            return;
        }
    }

    // A timeout or duplicate response can mean the carrier created a shipment. Look up the reference only.
    shipment_note($order, $mode, 'תוצאת השידור אינה ודאית. תתבצע בדיקה לפי אסמכתא ' . $reference . '.');
    as_schedule_single_action(time() + 60, JOB . '_recover', [$order_id, $mode, $started, 1, $reference], GROUP);
}

add_action(JOB, __NAMESPACE__ . '\run_shipment', 10, 3);

function recover_shipment(int $order_id, string $mode, int $started, int $attempt, string $reference = ''): void
{
    $config = settings();
    if (! active_mode($config) || $mode !== $config['mode'] || $started !== $config['start']) {
        return;
    }
    $order = wc_get_order($order_id);
    if (! $order instanceof \WC_Order || $order->get_meta('_th_lod_cheetah_' . $mode)
        || ! get_option(shipment_lock($order_id, $mode))) {
        return;
    }

    if ($reference === '') {
        shipment_note($order, $mode, 'לא נשמרה אסמכתא לבדיקה. בדקו בפורטל צ׳יטה לפני כל שידור נוסף.');
        return;
    }
    $number = find_shipment($reference, $config);
    if ($number !== '') {
        save_shipment($order, $config, $number, $reference);
        return;
    }
    if ($attempt === 1) {
        as_schedule_single_action(time() + 300, JOB . '_recover', [$order_id, $mode, $started, 2, $reference], GROUP);
        return;
    }

    shipment_note($order, $mode, 'לא ניתן לאמת את השידור לפי אסמכתא ' . $reference . '. בדקו בפורטל צ׳יטה לפני כל שידור נוסף.');
}

add_action(JOB . '_recover', __NAMESPACE__ . '\recover_shipment', 10, 5);
