<?php

namespace ThLod\Cheetah;

use function HTL\Shop\{automatic_operation, has_confirmed_payment, operation_settings};

defined('ABSPATH') || exit;

function split_free_shipping(array $packages, array $routes, bool $offer_pickup = true): array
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

            if (! $offer_pickup) {
                continue;
            }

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
    $config = settings();
    $offer_pickup = checkout_enabled($config);
    // Filter after WooCommerce restores cached rates so the picker and rates agree on every request.
    if (! $offer_pickup) {
        $unavailable = array_fill_keys(pickup_rates($config), true);
        foreach ($packages as &$package) {
            if (is_array($package)) {
                $package['rates'] = array_diff_key($package['rates'] ?? [], $unavailable);
            }
        }
        unset($package);
    }
    return split_free_shipping($packages, shipping_routes($config), $offer_pickup);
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

function eligible_order(\WC_Order $order, array $config, bool $automatic = true): bool
{
    // Existing carrier records must never trigger a second shipment.
    if ($order->has_status(blocked_order_statuses())
        || ($config['trigger_statuses'] && ! $order->has_status($config['trigger_statuses']))
        || shipment_route($order, $config) === ''
        || $order->get_meta('_shipos_response')
        || (float) $order->get_total_refunded() > 0) {
        return false;
    }

    $created = $order->get_date_created();
    if (! $created || ($automatic && $created->getTimestamp() < $config['start'])) {
        return false;
    }
    $is_test_order = $order->get_meta('_th_lod_cheetah_test_order') === 'yes';
    if (($config['mode'] === 'test') !== $is_test_order) {
        return false;
    }

    return has_confirmed_payment($order) && ((float) $order->get_total() === 0.0 || $order->get_payment_method() === 'cardcom');
}

function queue_shipment(int $order_id): void
{
    $config = settings();
    if (! automatic_operation('dispatch') || ! active_mode($config) || ! function_exists('as_enqueue_async_action')) {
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
    if (automatic_operation('pickup') && $to === 'processing' && local_pickup_status($order) !== '' && function_exists('as_enqueue_async_action')) {
        as_enqueue_async_action(LOCAL_PICKUP_JOB, [$id], GROUP, true);
    }
}, 30, 4);

function pickup_status_available(\WC_Order $order): string
{
    if (! $order->has_status('processing') || ! has_confirmed_payment($order)) {
        return '';
    }
    $target = local_pickup_status($order);
    return isset(wc_get_order_statuses()['wc-' . $target]) ? $target : '';
}

function apply_pickup_status(int $id, bool $automatic = false): array|\WP_Error
{
    return with_shipment_order($id, static function (\WC_Order $order) use ($automatic) {
        $allowed = $automatic ? automatic_operation('pickup') : operation_settings()['pickup'] !== 'off';
        $target = $allowed ? pickup_status_available($order) : '';
        if ($target === '' || ! $order->update_status($target, '', ! $automatic)) {
            return new \WP_Error('pickup_status', 'השיוך למוקד כבוי או שההזמנה אינה מתאימה לשיוך.');
        }
        return ['order_status' => wc_get_order_status_name($target)];
    });
}

add_action(LOCAL_PICKUP_JOB, static function (int $id): void {
    if (automatic_operation('pickup')) {
        apply_pickup_status($id, true);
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

function save_shipment(\WC_Order $order, array $config, string $number, string $reference, bool $linked = false): void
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
    $action = $linked ? 'שויך משלוח קיים ' : 'נוצר משלוח ';
    shipment_note($order, $mode, $action . $number . '. אסמכתא ' . $reference . '.');
    delete_option(shipment_lock($order->get_id(), $mode));
    if ($mode === 'live') {
        schedule_tracking($order->get_id(), $number, $config);
    }
}

function run_shipment(int $order_id, string $mode, int $started): void
{
    $config = settings();
    if (! automatic_operation('dispatch') || $mode !== $config['mode'] || $started !== $config['start']) {
        return;
    }
    create_shipment($order_id, $config, true);
}

function create_shipment(int $order_id, array $config, bool $automatic = false): array|\WP_Error
{
    if (! active_mode($config) || operation_settings()['dispatch'] === 'off') {
        return new \WP_Error('dispatch_disabled', 'יצירת משלוחים בצ׳יטה כבויה.');
    }
    return with_shipment_order($order_id, static fn (\WC_Order $order) => dispatch_shipment($order, $config, $automatic));
}

function dispatch_shipment(\WC_Order $order, array $config, bool $automatic): array|\WP_Error
{
    $mode = $config['mode'];
    $order_id = $order->get_id();
    if (! eligible_order($order, $config, $automatic) || $order->get_meta('_th_lod_cheetah_' . $mode)) {
        return new \WP_Error('dispatch_order', 'ההזמנה אינה מתאימה לשידור או שכבר נוצר עבורה משלוח.');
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
        return $arguments;
    }

    $lock = shipment_lock($order_id, $mode);
    [$customer, $token] = account($config);
    $claim = ['reference' => $reference, 'customer' => $customer];
    if (! add_option($lock, $claim, '', false)) {
        return new \WP_Error('dispatch_pending', 'כבר נעשה ניסיון שידור להזמנה. בדקו לפי אסמכתא לפני שידור נוסף.');
    }

    $xml = response_xml(api_request('ship_create_anonymous', $arguments, $mode, $token));
    if ($xml !== false) {
        $answer = $xml->mydata->answer;
        $number = (string) $answer->ship_create_num;
        $code = (string) $answer->ship_create_error_code;
        if (valid_shipment_number($number) && trim($code) === '' && (string) $xml->mydata->shgiya_yn === 'n') {
            save_shipment($order, $config, $number, $reference);
            return ['number' => $number, 'order_status' => wc_get_order_status_name($order->get_status())];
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
            $message = 'המשלוח נדחה (קוד ' . $code . '). בדקו את ' . $reason . '.';
            shipment_note($order, $mode, $message);
            delete_option($lock);
            return new \WP_Error('dispatch_rejected', $message);
        }
    }

    // A timeout or duplicate response can mean the carrier created a shipment. Look up the reference only.
    $message = 'תוצאת השידור אינה ודאית. בדקו לפי אסמכתא ' . $reference . ' לפני שידור נוסף.';
    shipment_note($order, $mode, $message);
    return new \WP_Error('dispatch_uncertain', $message);
}

add_action(JOB, __NAMESPACE__ . '\run_shipment', 10, 3);

function open_shipment_reference(\WC_Order $order, array $config): string
{
    $mode = $config['mode'];
    if (! active_mode($config) || $order->get_meta('_th_lod_cheetah_' . $mode)) {
        return '';
    }
    $claim = get_option(shipment_lock($order->get_id(), $mode));
    [$customer] = account($config);
    if ($claim === '1') {
        return shipment_reference($order);
    }
    $reference = is_array($claim) && ($claim['customer'] ?? '') === $customer ? ($claim['reference'] ?? '') : '';
    return is_string($reference) && preg_match('/^[0-9]{1,30}$/D', $reference) ? $reference : '';
}

function check_shipment_reference(int $id, array $config, string $expected = ''): array|\WP_Error
{
    return with_shipment_order($id, static function (\WC_Order $order) use ($config, $expected) {
        $reference = open_shipment_reference($order, $config);
        if ($reference === '' || ($expected !== '' && $reference !== $expected)) {
            return new \WP_Error('dispatch_reference', 'אין שידור פתוח עם אסמכתא שניתנת לבדיקה.');
        }
        $number = find_shipment($reference, $config);
        if ($number === '') {
            return new \WP_Error('dispatch_not_found', 'לא נמצא משלוח לפי אסמכתא ' . $reference . '. בדקו בפורטל צ׳יטה. אם אין שם משלוח, צרו אחד עם אותה אסמכתא ובחרו שוב ״איתור משלוח״.');
        }
        save_shipment($order, $config, $number, $reference, true);
        return ['number' => $number];
    });
}
