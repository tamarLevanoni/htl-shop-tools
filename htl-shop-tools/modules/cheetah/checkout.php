<?php

namespace ThLod\Cheetah;

defined('ABSPATH') || exit;

const SELECTIONS = 'th_lod_cheetah_pickup_selections';
const PICKUP_NONCE = 'th_lod_cheetah_pickup';

function checkout_enabled(?array $config = null): bool
{
    $config ??= settings();
    return active_mode($config) && ($config['mode'] === 'live' || current_user_can('manage_options'));
}

function selection_pages(): bool
{
    return function_exists('is_cart') && (is_cart() || (is_checkout() && ! is_wc_endpoint_url()))
        && checkout_enabled() && (bool) pickup_rates(settings());
}

add_action('wp_enqueue_scripts', static function (): void {
    if (! selection_pages()) {
        return;
    }

    wp_enqueue_style('th-lod-cheetah-pickup', plugins_url('checkout.css', __FILE__), [], '0.2.2');
    wp_enqueue_script('th-lod-cheetah-checkout', plugins_url('checkout.js', __FILE__), ['jquery'], '0.2.2', true);
    wp_localize_script('th-lod-cheetah-checkout', 'thLodCheetah', [
        'catalogueUrl' => \WC_AJAX::get_endpoint('th_lod_cheetah_points'),
        'saveUrl' => \WC_AJAX::get_endpoint('th_lod_cheetah_point'),
        'nonce' => wp_create_nonce(PICKUP_NONCE),
    ]);
});

function pickup_selection(int $package, string $rate): array
{
    $selections = (array) WC()->session?->get(SELECTIONS, []);
    return (array) ($selections[$package][$rate] ?? []);
}

function pickup_address(array $point): string
{
    return implode(', ', array_filter([$point['name'], $point['city'], $point['address']], 'strlen'));
}

add_action('woocommerce_after_shipping_rate', static function (\WC_Shipping_Rate $method, int $package): void {
    $rate = $method->get_id();
    if (! checkout_enabled() || ! in_array($rate, pickup_rates(settings()), true)) {
        return;
    }

    $selection = pickup_selection($package, $rate);
    ?>
    <div class="th-lod-pickup" data-cheetah-rate="<?php echo esc_attr($rate); ?>" data-cheetah-package="<?php echo esc_attr($package); ?>">
        <button type="button" class="th-lod-pickup-trigger" aria-haspopup="dialog" aria-controls="th-lod-pickup-dialog">
            <?php echo $selection ? 'שינוי נקודת איסוף' : 'בחירת נקודת איסוף'; ?>
        </button>
        <span class="th-lod-pickup-choice" aria-live="polite"><?php echo esc_html($selection['description'] ?? ''); ?></span>
        <input type="hidden" name="th_lod_cheetah_points[<?php echo esc_attr($package); ?>][<?php echo esc_attr($rate); ?>]" value="<?php echo esc_attr($selection['id'] ?? ''); ?>">
    </div>
    <?php
}, 10, 2);

add_action('wp_footer', static function (): void {
    if (! selection_pages()) {
        return;
    }
    ?>
    <dialog id="th-lod-pickup-dialog" class="th-lod-pickup-dialog" aria-labelledby="th-lod-pickup-title" dir="rtl">
        <div class="th-lod-pickup-heading">
            <h2 id="th-lod-pickup-title">בחירת נקודת איסוף</h2>
            <button type="button" class="th-lod-pickup-close" aria-label="סגירה">×</button>
        </div>
        <label for="th-lod-pickup-search">עיר או יישוב</label>
        <input id="th-lod-pickup-search" type="search" placeholder="הקלידו שם יישוב" autocomplete="off" aria-controls="th-lod-pickup-results">
        <div id="th-lod-pickup-status" role="status" aria-live="polite"></div>
        <div id="th-lod-pickup-results" class="th-lod-pickup-results"></div>
    </dialog>
    <?php
});

function request_point(): void
{
    check_ajax_referer(PICKUP_NONCE, 'nonce');
    if (! checkout_enabled()) {
        wp_send_json_error(null, 403);
    }

    $points = pickup_points();
    if (! $points) {
        wp_send_json_error(null, 503);
    }
    wp_send_json_success(array_values($points));
}

function save_point(): void
{
    check_ajax_referer(PICKUP_NONCE, 'nonce');
    if (! checkout_enabled() || ! WC()->session || ! WC()->cart) {
        wp_send_json_error(null, 403);
    }

    $package = $_POST['package'] ?? '';
    $rate = $_POST['rate'] ?? '';
    $point_id = $_POST['point'] ?? '';
    if (! is_string($package) || ! preg_match('/^[0-9]{1,5}$/D', $package) || ! is_string($rate) || ! is_string($point_id)) {
        wp_send_json_error(null, 400);
    }
    $package = (int) $package;
    $rate = wp_unslash($rate);
    $point_id = wp_unslash($point_id);
    if (! isset(WC()->cart->get_shipping_packages()[$package])
        || ! in_array($rate, pickup_rates(settings()), true)
        || ! preg_match('/^[0-9]{1,10}$/D', $point_id)) {
        wp_send_json_error(null, 400);
    }
    $base_rate = str_ends_with($rate, FREE_PICKUP_SUFFIX) ? substr($rate, 0, -strlen(FREE_PICKUP_SUFFIX)) : $rate;
    $cached_package = WC()->session->get('shipping_for_package_' . $package, []);
    if (! isset($cached_package['rates'][$base_rate])) {
        wp_send_json_error(['message' => 'אפשרות המשלוח השתנתה. עדכנו את הסל ובחרו נקודה שוב.'], 409);
    }

    $point = pickup_points()[$point_id] ?? null;
    if (! $point) {
        wp_send_json_error(['message' => 'נקודת האיסוף אינה זמינה כרגע. בחרו נקודה אחרת.'], 409);
    }

    $selection = ['id' => $point['id'], 'description' => pickup_address($point)];
    $selections = (array) WC()->session->get(SELECTIONS, []);
    $selections[$package][$rate] = $selection;
    WC()->session->set(SELECTIONS, $selections);
    wp_send_json_success($selection);
}

add_action('wc_ajax_th_lod_cheetah_points', __NAMESPACE__ . '\request_point');
add_action('wc_ajax_th_lod_cheetah_point', __NAMESPACE__ . '\save_point');
add_action('woocommerce_cart_emptied', static function (): void {
    if (WC()->session) {
        WC()->session->__unset(SELECTIONS);
    }
});

function checkout_points(array $data): array
{
    $rates = pickup_rates(settings());
    $packages = array_filter((array) ($data['shipping_method'] ?? []), static function ($rate) use ($rates): bool {
        return in_array($rate, $rates, true);
    });
    if (! $packages) {
        return [];
    }
    if (! checkout_enabled()) {
        return array_fill_keys(array_keys($packages), null);
    }

    // WooCommerce validates the checkout nonce. The catalogue is authoritative for the saved point.
    $posted = isset($_POST['th_lod_cheetah_points']) && is_array($_POST['th_lod_cheetah_points'])
        ? $_POST['th_lod_cheetah_points'] : [];
    $points = pickup_points();
    $selection = [];
    foreach ($packages as $package => $rate) {
        $point_id = $posted[$package][$rate] ?? '';
        if ($point_id === '') {
            $point_id = pickup_selection((int) $package, $rate)['id'] ?? '';
        }
        $point_id = is_string($point_id) ? wp_unslash($point_id) : '';
        $selection[$package] = $points[$point_id] ?? null;
    }
    return $selection;
}

add_action('woocommerce_after_checkout_validation', static function (array $data, \WP_Error $errors): void {
    if (in_array(null, checkout_points($data), true)) {
        $errors->add('th_lod_cheetah_point', checkout_enabled()
            ? 'יש לבחור נקודת איסוף של צ׳יטה או לבחור שיטת משלוח אחרת.'
            : 'משלוח לנקודת צ׳יטה אינו זמין כרגע. בחרו שיטת משלוח אחרת.');
    }
}, 10, 2);

add_action('woocommerce_checkout_create_order', static function (\WC_Order $order, array $data): void {
    $config = settings();
    if ($config['mode'] === 'test' && active_mode($config) && current_user_can('manage_options')) {
        $order->update_meta_data('_th_lod_cheetah_test_order', 'yes');
    }
    $points = checkout_points($data);
    if (! $points) {
        // WooCommerce can reuse an unpaid order after the customer changes the shipping method.
        $order->delete_meta_data('_th_lod_cheetah_point_id');
        $order->delete_meta_data('_th_lod_cheetah_point_name');
        return;
    }
    if (in_array(null, $points, true)) {
        throw new \Exception('נקודת האיסוף אינה זמינה. בחרו נקודה אחרת והמשיכו בתשלום.');
    }

    // The dispatch job supports a single shipment per WooCommerce order.
    $order->update_meta_data('_th_lod_cheetah_point_id', reset($points)['id']);
    $order->update_meta_data('_th_lod_cheetah_point_name', implode(' · ', array_map(__NAMESPACE__ . '\pickup_address', $points)));
}, 10, 2);

add_action('woocommerce_order_details_after_order_table', static function (\WC_Order $order): void {
    $config = settings();
    $point = (string) $order->get_meta('_th_lod_cheetah_point_name');
    if ($config['customer_tracking']) {
        $shipment = $order->get_meta('_th_lod_cheetah_live');
        if (is_array($shipment) && valid_shipment_number((string) ($shipment['number'] ?? ''))) {
            echo '<p><strong>מספר משלוח צ׳יטה</strong> <bdi>' . esc_html($shipment['number']) . '</bdi></p>';
            $status = $order->get_meta('_th_lod_cheetah_tracking_live');
            if (is_array($status)) {
                if (! empty($status['label'])) {
                    echo '<p><strong>סטטוס משלוח</strong> ' . esc_html($status['label']) . '</p>';
                }
                if (! empty($status['pickup_name'])) {
                    $point = trim($status['pickup_name'] . ' ' . ($status['pickup_address'] ?? ''));
                }
            }
        }
    }
    if ($config['customer_pickup_point'] && $point !== '') {
        echo '<p><strong>נקודת איסוף של צ׳יטה</strong> ' . esc_html($point) . '</p>';
    }
});
