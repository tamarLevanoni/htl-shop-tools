<?php

namespace HTL\Shop;

use function ThLod\Cheetah\{active_mode, live_shipment, mark_shipment_handed_off, posted_setting, read_shipment_label, refresh_tracking, saved_tracking, settings};

defined('ABSPATH') || exit;

const DASHBOARD_ACTION = 'htl_shop_orders';
const DASHBOARD_LIMIT = PACKING_LIMIT;

function dashboard_assets(): void
{
    wp_enqueue_style('th-lod-cheetah-dashboard', plugins_url('dashboard.css', __FILE__), [], HTL_SHOP_TOOLS_VERSION);
    wp_register_script('th-lod-cheetah-pdf-lib', plugins_url('vendor/pdf-lib.min.js', __FILE__), [], '1.17.1', true);
    wp_register_script('th-lod-cheetah-label-sheet', plugins_url('label-sheet.js', __FILE__), ['th-lod-cheetah-pdf-lib'], '0.3.3', true);
    wp_enqueue_script('th-lod-cheetah-dashboard', plugins_url('dashboard.js', __FILE__), ['th-lod-cheetah-label-sheet'], HTL_SHOP_TOOLS_VERSION, true);
    wp_localize_script('th-lod-cheetah-dashboard', 'thLodCheetahDashboard', [
        'url' => admin_url('admin-ajax.php'),
        'action' => DASHBOARD_ACTION,
        'nonce' => wp_create_nonce(DASHBOARD_ACTION),
    ]);
}

function dashboard_page(): void
{
    if (! current_user_can('edit_shop_orders')) {
        wp_die('נדרשת הרשאה לניהול הזמנות.', '', ['response' => 403]);
    }

    $statuses = [];
    foreach (wc_get_order_statuses() as $key => $label) {
        $statuses[substr($key, 3)] = $label;
    }
    $shipping = array_intersect(['processing', 'shipping-home', 'pickup-point', 'shipping', 'send'], array_keys($statuses));
    $selected = isset($_GET['shipment_status']) && is_string($_GET['shipment_status'])
        ? sanitize_key(wp_unslash($_GET['shipment_status'])) : '';
    $filter = $selected === 'all' ? array_keys($statuses) : (isset($statuses[$selected]) ? [$selected] : ($shipping ?: ['processing']));
    $page = isset($_GET['paged']) && is_scalar($_GET['paged']) ? max(1, absint($_GET['paged'])) : 1;
    $result = wc_get_orders([
        'status' => array_map(static fn (string $status): string => 'wc-' . $status, $filter),
        'limit' => DASHBOARD_LIMIT,
        'page' => $page,
        'paginate' => true,
        'orderby' => 'date',
        'order' => 'DESC',
        'type' => 'shop_order',
    ]);
    ?>
    <div class="wrap th-lod-cheetah-dashboard" id="th-lod-cheetah-dashboard" dir="rtl">
        <h2>הזמנות</h2>
        <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="th-lod-dashboard-filter">
            <input type="hidden" name="page" value="<?php echo esc_attr(\HTL\Shop\MENU); ?>">
            <input type="hidden" name="tab" value="orders">
            <label for="th-lod-shipment-status">סטטוס הזמנה</label>
            <select name="shipment_status" id="th-lod-shipment-status">
                <option value="">טיפול והעברה</option>
                <option value="all" <?php selected($selected, "all"); ?>>כל הסטטוסים</option>
                <?php foreach ($statuses as $value => $label) : ?>
                    <option value="<?php echo esc_attr($value); ?>" <?php selected($selected, $value); ?>><?php echo esc_html($label); ?></option>
                <?php endforeach; ?>
            </select>
            <button class="button" type="submit">סינון</button>
            <span><?php echo esc_html(number_format_i18n($result->total)); ?> הזמנות</span>
        </form>
        <?php if (! $result->orders) : ?>
            <p>אין הזמנות בסטטוסים שנבחרו.</p>
        <?php else : ?>
            <div class="th-lod-dashboard-tools">
                <label class="th-lod-select-all"><input id="th-lod-select-orders" type="checkbox"> בחירת כל ההזמנות בעמוד</label>
                <button type="button" class="button button-primary" data-cheetah-action="handoff">סימון כהועברו למשלוח</button>
                <button type="button" class="button" data-cheetah-action="refresh">רענון סטטוסים לנבחרות</button>
                <button type="button" class="button" data-cheetah-action="labels">מדבקות צ׳יטה A4</button>
                <?php packing_batch_form(); ?>
            </div>
            <div id="th-lod-dashboard-feedback" aria-live="polite" role="status"></div>
            <div class="th-lod-dashboard-table">
                <table class="widefat fixed striped">
                    <thead><tr>
                        <td class="manage-column check-column"></td>
                        <th scope="col">הזמנה</th>
                        <th scope="col">לקוח ומשלוח</th>
                        <th scope="col">סטטוס הזמנה</th>
                        <th scope="col">מעקב צ׳יטה</th>
                        <th scope="col">תעודת אריזה</th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($result->orders as $order) :
                        if (current_user_can('edit_shop_order', $order->get_id())) {
                            dashboard_row($order);
                        }
                    endforeach; ?>
                    </tbody>
                </table>
            </div>
            <?php dashboard_label_dialog(); ?>
            <?php if ($result->max_num_pages > 1) : ?>
                <nav class="tablenav-pages th-lod-dashboard-pages" aria-label="עמודי תוצאות">
                    <?php
                    echo wp_kses_post(paginate_links([
                        'base' => str_replace('99999999', '%#%', dashboard_url(['shipment_status' => $selected, 'paged' => 99999999])),
                        'format' => '',
                        'current' => min($page, $result->max_num_pages),
                        'total' => $result->max_num_pages,
                        'prev_text' => 'הקודם',
                        'next_text' => 'הבא',
                    ]));
                    ?>
                </nav>
            <?php endif; ?>
        <?php endif; ?>
    </div>
    <?php
}

function dashboard_url(array $args = []): string
{
    return \HTL\Shop\page_url('orders', $args);
}

function dashboard_row(\WC_Order $order): void
{
    $shipment = live_shipment($order);
    $tracking = $shipment ? saved_tracking($order) : [];
    $name = trim($order->get_formatted_shipping_full_name()) ?: trim($order->get_formatted_billing_full_name());
    $number = $order->get_order_number();
    ?>
    <tr data-order-id="<?php echo esc_attr($order->get_id()); ?>" data-order-number="<?php echo esc_attr($number); ?>">
        <th scope="row" class="check-column"><input type="checkbox" class="th-lod-dashboard-order" name="orders[]" value="<?php echo esc_attr($order->get_id()); ?>" form="<?php echo esc_attr(\HTL\Shop\PACKING_FORM); ?>" aria-label="<?php echo esc_attr('בחירת הזמנה ' . $number); ?>"></th>
        <td data-label="הזמנה"><a href="<?php echo esc_url($order->get_edit_order_url()); ?>"><strong><bdi>#<?php echo esc_html($number); ?></bdi></strong></a></td>
        <td data-label="לקוח ומשלוח"><?php echo esc_html($name); ?><br><?php echo esc_html($order->get_shipping_method()); ?></td>
        <td data-order-status data-label="סטטוס הזמנה"><?php echo esc_html(wc_get_order_status_name($order->get_status())); ?></td>
        <td data-label="מעקב צ׳יטה">
            <?php if ($shipment) : ?>
                <bdi><?php echo esc_html($shipment['number']); ?></bdi>
                <div class="th-lod-dashboard-tracking">
                    <span data-cheetah-status><?php echo esc_html(($tracking['label'] ?? '') ?: 'ממתין לרענון'); ?></span>
                    <strong data-cheetah-cancelled <?php echo empty($tracking['cancelled']) ? 'hidden' : ''; ?>>המשלוח בוטל בצ׳יטה</strong>
                    <small data-cheetah-checked><?php echo empty($tracking['checked_at']) ? '' : esc_html(wp_date('d/m/Y H:i', $tracking['checked_at'])); ?></small>
                </div>
                <button type="button" class="button button-small" data-cheetah-action="refresh-one" aria-label="<?php echo esc_attr('רענון מעקב להזמנה ' . $number); ?>">רענון</button>
            <?php else : ?>
                אין מספר משלוח צ׳יטה
            <?php endif; ?>
        </td>
        <td data-label="אריזה"><a href="<?php echo esc_url(\HTL\Shop\packing_url($order->get_id())); ?>" target="_blank" rel="noopener">תעודה</a></td>
    </tr>
    <?php
}

function dashboard_label_dialog(): void
{
    ?>
    <dialog id="th-lod-label-sheet" aria-labelledby="th-lod-label-sheet-title" dir="rtl">
        <form method="dialog">
            <h2 id="th-lod-label-sheet-title">מיקום התחלה בדף המדבקות</h2>
            <p>בחרו את התא הראשון הפנוי. ההדפסה ממלאת את הדף משמאל לימין, שורה אחר שורה.</p>
            <fieldset class="th-lod-label-grid" dir="ltr">
                <legend class="screen-reader-text">תא התחלה בדף A4</legend>
                <?php for ($position = 0; $position < 8; $position++) :
                    $title = 'שורה ' . (intdiv($position, 2) + 1) . ', ' . ($position % 2 === 0 ? 'שמאל' : 'ימין'); ?>
                    <label dir="rtl"><input type="radio" name="position" value="<?php echo esc_attr($position); ?>" <?php checked($position, 0); ?>>
                        <?php echo esc_html($title); ?></label>
                <?php endfor; ?>
            </fieldset>
            <details><summary>כיוון מדפסת</summary>
                <p><label>הזזה ימינה במ״מ <input type="number" name="offset_x" min="-2" max="2" step="0.1" value="0"></label></p>
                <p><label>הזזה למטה במ״מ <input type="number" name="offset_y" min="-2" max="2" step="0.1" value="0"></label></p>
            </details>
            <p>הדפיסו בגודל מקורי 100%.</p>
            <div class="th-lod-dashboard-tools">
                <button class="button button-primary" value="print">פתיחה להדפסה</button>
                <button class="button" value="cancel" formnovalidate>ביטול</button>
            </div>
        </form>
    </dialog>
    <?php
}

function dashboard_post_id(): int
{
    return isset($_POST['id']) && is_scalar($_POST['id']) ? absint($_POST['id']) : 0;
}

add_action('wp_ajax_' . DASHBOARD_ACTION, static function (): void {
    check_ajax_referer(DASHBOARD_ACTION, 'nonce');
    if (! current_user_can('edit_shop_orders')) {
        wp_send_json_error(['message' => 'נדרשת הרשאה לניהול הזמנות.'], 403);
    }
    $action = posted_setting('operation');
    $order = packing_order(dashboard_post_id());
    if (! $order) {
        wp_send_json_error(['message' => 'לא ניתן לגשת להזמנה.'], 404);
    }
    $config = settings();
    if ($action === 'handoff') {
        $state = mark_shipment_handed_off($order->get_id(), $config);
        if (is_wp_error($state)) {
            wp_send_json_error(['message' => $state->get_error_message()], 409);
        }
        wp_send_json_success($state);
    }

    $allow_status_change = $config['mode'] === 'live';
    $config['mode'] = 'live';
    $shipment = live_shipment($order);
    if (! $shipment || ! active_mode($config) || $shipment['customer'] !== $config['customer']) {
        wp_send_json_error(['message' => 'אין מספר משלוח לחשבון צ׳יטה המחובר.'], 409);
    }

    if ($action === 'label') {
        $pdf = read_shipment_label($shipment['number'], $config);
        if (is_wp_error($pdf)) {
            wp_send_json_error(['message' => $pdf->get_error_message()], 502);
        }
        nocache_headers();
        header('Content-Type: application/pdf');
        header('X-Content-Type-Options: nosniff');
        exit($pdf);
    }

    if ($action === 'status') {
        $status = refresh_tracking($order, $config, $allow_status_change);
        if (is_wp_error($status)) {
            wp_send_json_error(['message' => $status->get_error_message()], 502);
        }
        wp_send_json_success(['label' => $status['label'] ?: 'צ׳יטה לא מסרה תיאור סטטוס',
            'checked' => wp_date('d/m/Y H:i', $status['checked_at']), 'order_status' => $status['order_status'],
            'cancelled' => $status['cancelled']]);
    }

    wp_send_json_error(['message' => 'פעולה לא מוכרת.'], 400);
});
