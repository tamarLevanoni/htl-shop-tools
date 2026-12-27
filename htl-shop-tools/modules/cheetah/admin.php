<?php

namespace ThLod\Cheetah;

defined('ABSPATH') || exit;

function settings_url(): string
{
    return \HTL\Shop\page_url('shipping');
}

function settings_page(): void
{
    if (! current_user_can('manage_woocommerce')) {
        wp_die('נדרשת הרשאה לניהול החנות.', '', ['response' => 403]);
    }
    $config = settings();
    ?>
    <div class="wrap" id="htl-cheetah-settings">
        <h2>משלוחים ומעקב בצ׳יטה</h2>
        <?php if (! function_exists('simplexml_load_string')) : ?>
            <div class="notice notice-error"><p>שרת האתר זקוק להרחבת PHP SimpleXML כדי לעבוד עם צ׳יטה.</p></div>
        <?php endif; ?>
        <?php settings_errors('th_lod_cheetah'); ?>
        <?php if (current_user_can('manage_options') && $config['mode'] === 'test' && $config['test_token'] === '') : ?>
            <div class="notice notice-info"><p>מצב בדיקה ממתין לטוקן בדיקה. הזינו אותו כאן ושמרו כדי להציג בחירת נקודת איסוף בקופה בחשבון מנהל.</p></div>
        <?php endif; ?>
        <p>מצב בדיקה חל על הזמנות חדשות שנוצרו בקופה בחשבון מנהל. צ׳יטה מקבלת פרטי נמען סינתטיים בבדיקה.</p>
        <p>שידור אוטומטי חל על הזמנות חדשות ששולמו בכרטיס או בביט ועל הזמנות ללא תשלום, לפי המיפוי וסטטוסי ההזמנה שתבחרו.</p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="th_lod_cheetah_save">
            <?php wp_nonce_field('th_lod_cheetah_save'); ?>
            <input type="hidden" name="scope" value="shipping">
            <?php render_shipping_routes($config); ?>
            <?php render_status_settings($config); ?>
            <?php submit_button('שמירת הגדרות משלוח ומעקב'); ?>
        </form>
        <?php if (current_user_can('manage_options')) : ?>
        <details>
        <summary>פרטי חיבור לצ׳יטה</summary>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <input type="hidden" name="action" value="th_lod_cheetah_save">
            <?php wp_nonce_field('th_lod_cheetah_save'); ?>
            <input type="hidden" name="scope" value="connection">
            <table class="form-table" role="presentation">
                <tr><th scope="row"><label for="cheetah_mode">סביבת חיבור</label></th><td>
                    <select id="cheetah_mode" name="mode" required>
                        <option value="" disabled <?php selected($config['mode'], 'off'); ?>>בחירת סביבה</option>
                        <option value="live" <?php selected($config['mode'], 'live'); ?>>ייצור</option>
                        <option value="test" <?php selected($config['mode'], 'test'); ?>>בדיקה</option>
                    </select>
                </td></tr>
                <tr><th scope="row"><label for="cheetah_customer">מספר לקוח</label></th><td>
                    <input id="cheetah_customer" name="customer" inputmode="numeric" pattern="[0-9]{1,8}" maxlength="8" value="<?php echo esc_attr($config['customer']); ?>">
                </td></tr>
                <?php foreach (['test_token' => 'טוקן בדיקה', 'live_token' => 'טוקן לחשבון צ׳יטה'] as $field => $label) : ?>
                    <tr><th scope="row"><label for="<?php echo esc_attr($field); ?>"><?php echo esc_html($label); ?></label></th><td>
                        <input id="<?php echo esc_attr($field); ?>" type="password" name="<?php echo esc_attr($field); ?>" class="regular-text" autocomplete="new-password">
                        <p class="description"><?php echo $config[$field] !== '' ? 'שמור. הזינו טוקן כדי להחליף אותו.' : 'טרם הוזן.'; ?></p>
                    </td></tr>
                <?php endforeach; ?>
                <?php foreach (['home_service' => 'קוד משלוח עד הבית', 'home_cargo' => 'קוד מטען עד הבית', 'pickup_service' => 'קוד משלוח לנקודת איסוף', 'pickup_cargo' => 'קוד מטען לנקודת איסוף'] as $field => $label) : ?>
                    <tr><th scope="row"><label for="<?php echo esc_attr($field); ?>"><?php echo esc_html($label); ?></label></th><td>
                        <input id="<?php echo esc_attr($field); ?>" name="<?php echo esc_attr($field); ?>" inputmode="numeric" pattern="[0-9]{1,5}" required maxlength="5" value="<?php echo esc_attr($config[$field]); ?>">
                    </td></tr>
                <?php endforeach; ?>
            </table>
            <?php submit_button('שמירת פרטי החיבור'); ?>
        </form>
        <?php render_connection_checks($config); ?>
        </details>
        <?php endif; ?>
    </div>
    <?php
}

function shipping_methods(): array
{
    if (! class_exists('\WC_Shipping_Zones')) {
        return [];
    }

    $zones = \WC_Shipping_Zones::get_zones();
    $other = new \WC_Shipping_Zone(0);
    $zones[] = ['zone_name' => $other->get_zone_name(), 'shipping_methods' => $other->get_shipping_methods()];
    $methods = [];
    foreach ($zones as $zone) {
        foreach ($zone['shipping_methods'] as $method) {
            $methods[$method->id . ':' . $method->get_instance_id()] = [
                'label' => $method->get_title(),
                'zone' => $zone['zone_name'],
                'enabled' => $method->enabled === 'yes',
                'free' => $method->id === 'free_shipping',
                'supported' => ! in_array($method->id, ['local_pickup', 'pickup_location'], true),
            ];
        }
    }
    return $methods;
}

function render_shipping_routes(array $config): void
{
    $routes = shipping_routes($config);
    ?>
    <h2>מיפוי שיטות משלוח</h2>
    <p>בחרו אילו שיטות שולחות ישירות לצ׳יטה ובדקו שקודי המשלוח תואמים להסכם.</p>
    <div class="htl-table"><table class="widefat striped">
        <thead><tr><th scope="col">שיטה ב־WooCommerce</th><th scope="col">אזור</th><th scope="col">זמינות</th><th scope="col">טיפול בצ׳יטה</th></tr></thead>
        <tbody>
        <?php foreach (shipping_methods() as $key => $method) : ?>
            <tr>
                <th scope="row"><?php echo esc_html($method['label']); ?> <code><?php echo esc_html($key); ?></code></th>
                <td><?php echo esc_html($method['zone']); ?></td>
                <td><?php echo $method['enabled'] ? 'פעילה' : 'כבויה'; ?></td>
                <td>
                    <?php if ($method['supported']) : ?>
                        <select aria-label="<?php echo esc_attr($method['label']); ?>" name="routes[<?php echo esc_attr($key); ?>]">
                            <option value="">ללא שידור לצ׳יטה</option>
                            <option value="home" <?php selected($routes[$key] ?? '', 'home'); ?>>עד הבית</option>
                            <option value="pickup" <?php selected($routes[$key] ?? '', 'pickup'); ?>>בחירת נקודת צ׳יטה בקופה</option>
                            <?php if ($method['free']) : ?>
                                <option value="choice" <?php selected($routes[$key] ?? '', 'choice'); ?>>משלוח חינם לבחירה: עד הבית או לנקודת איסוף</option>
                            <?php endif; ?>
                        </select>
                    <?php else : ?>
                        מנוהלת מחוץ לתוסף
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table></div>
    <?php
}

function render_status_settings(array $config): void
{
    $statuses = fulfillment_statuses();
    ?>
    <h2>סטטוסים ומעקב</h2>
    <table class="form-table" role="presentation">
        <tr><th scope="row">סטטוסים שמאפשרים שידור</th><td>
            <fieldset>
                <legend class="screen-reader-text">סטטוסים שמאפשרים שידור</legend>
                <?php foreach ($statuses as $status => $label) : ?>
                    <label><input type="checkbox" name="trigger_statuses[]" value="<?php echo esc_attr($status); ?>"
                        <?php checked(in_array($status, $config['trigger_statuses'], true)); ?>> <?php echo esc_html($label); ?></label><br>
                <?php endforeach; ?>
            </fieldset>
            <p class="description">כשהרשימה ריקה, שידור יתאפשר אחרי אישור תשלום בכל סטטוס שמתאים לביצוע הזמנה.</p>
        </td></tr>
        <tr><th scope="row">עדכון סטטוס הזמנה</th><td>
            <p>לאחר מסירת חבילות לנקודת השירות, אפשר לסמן ״הועבר למשלוח״ בטבלת משלוחי צ׳יטה.</p>
            <p>את מצב עדכון הסטטוס בוחרים ב<a href="#htl-operations-title">שליטה בפעולות החנות</a>. רענון ידני רק מעדכן את נתוני המעקב.</p>
        </td></tr>
        <tr><th scope="row"><label for="tracking_hours">רענון מעקב אוטומטי</label></th><td>
            <select id="tracking_hours" name="tracking_hours">
                <?php foreach ([6, 12, 24] as $hours) : ?>
                    <option value="<?php echo esc_attr($hours); ?>" <?php selected($config['tracking_hours'] ?: 6, $hours); ?>>כל <?php echo esc_html($hours); ?> שעות</option>
                <?php endforeach; ?>
            </select>
            <p class="description">במצב אוטומטי, משלוח חדש מתחיל מעקב עם יצירתו. כדי להתחיל מעקב אוטומטי למשלוח פתוח שכבר קיים, רעננו אותו פעם אחת ידנית. המעקב מסתיים אחרי מסירה, החזרה או ביטול, או אחרי 30 יום מהיצירה או מסימון ההעברה, לפי המאוחר.</p>
        </td></tr>
        <tr><th scope="row">מעקב ללקוח</th><td>
            <label><input type="checkbox" name="customer_tracking" value="1" <?php checked($config['customer_tracking']); ?>>
                להציג מספר משלוח וסטטוס בעמוד ההזמנה של הלקוח</label><br>
            <label><input type="checkbox" name="customer_pickup_point" value="1" <?php checked($config['customer_pickup_point']); ?>>
                להציג את פרטי נקודת האיסוף בעמוד ההזמנה של הלקוח</label>
        </td></tr>
    </table>
    <?php
}

function posted_setting(string $key): string
{
    $value = $_POST[$key] ?? '';
    return is_string($value) ? trim(wp_unslash($value)) : '';
}

function render_tracking_details(array $data): void
{
    $milestone = match (true) {
        ! empty($data['cancelled']) => 'בוטל',
        ! empty($data['returned']) => 'הוחזר',
        ! empty($data['delivered']) => 'נמסר',
        default => '',
    };
    $values = [
        'סטטוס אחרון' => $data['label'] ?? '',
        'קוד סטטוס' => $data['code'] ?? '',
        'תוצאת משלוח' => $milestone,
        'מסירה משוערת' => $data['estimated_date'] ?? '',
        'נקודת איסוף' => $data['pickup_name'] ?? '',
        'קוד נקודת איסוף' => ($data['pickup_code'] ?? '') === '0' ? '' : ($data['pickup_code'] ?? ''),
        'כתובת נקודת איסוף' => $data['pickup_address'] ?? '',
        'הערות נקודת איסוף' => $data['pickup_notes'] ?? '',
        'ימים שנותרו לאיסוף' => $data['pickup_days_left'] ?? '',
        'מועד החזרת חבילה מנקודת האיסוף' => $data['pickup_return_date'] ?? '',
    ];
    foreach ($values as $label => $value) {
        if ($value !== '') {
            printf('<p><strong>%s</strong><br>%s</p>', esc_html($label), esc_html($value));
        }
    }
    if (! empty($data['checked_at'])) {
        echo '<p>נבדק לאחרונה ' . esc_html(wp_date('d/m/Y H:i', $data['checked_at'])) . '</p>';
    }
    if (! empty($data['history'])) {
        echo '<details><summary>היסטוריית משלוח</summary><ul>';
        foreach ($data['history'] as $event) {
            echo '<li>' . esc_html(trim($event['date'] . ' ' . $event['time'] . ' · ' . $event['label'])) . '</li>';
        }
        echo '</ul></details>';
    }
}

function render_connection_checks(array $config): void
{
    $key = 'th_lod_cheetah_check_' . get_current_user_id();
    $result = get_transient($key);
    if (is_array($result)) {
        delete_transient($key);
    }
    ?>
    <hr>
    <h2 id="cheetah-checks">קטלוג נקודות איסוף ובדיקת מעקב</h2>
    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <input type="hidden" name="action" value="th_lod_cheetah_check">
        <?php wp_nonce_field('th_lod_cheetah_check'); ?>
        <p>
            <label for="cheetah_pickup_city">יישוב לחיפוש נקודות איסוף</label>
            <input id="cheetah_pickup_city" name="city" value="<?php echo esc_attr(is_array($result) ? ($result['city'] ?? '') : ''); ?>">
            <button type="submit" name="kind" value="catalogue" class="button">בדיקת קטלוג נקודות איסוף</button>
        </p>
        <?php if (active_mode(connection_check_config($config))) : ?>
            <p>
                <label for="cheetah_lookup_shipment">מספר משלוח קיים בחשבון</label>
                <input id="cheetah_lookup_shipment" name="shipment" inputmode="numeric" maxlength="15">
                <button type="submit" name="kind" value="lookup" class="button">בדיקת מעקב בקריאה בלבד</button>
            </p>
        <?php endif; ?>
    </form>
    <?php
    if (! is_array($result)) {
        return;
    }
    if (isset($result['error'])) {
        echo '<div class="notice notice-warning inline"><p>' . esc_html($result['error']) . '</p></div>';
        return;
    }
    if (isset($result['points'])) {
        $count = count($result['points']);
        echo '<p>נקודות בקטלוג: ' . esc_html((string) $result['total']) . ' · נקודות תואמות לחיפוש: '
            . esc_html((string) $result['matched']) . '</p>';
        if ($result['matched'] > $count) {
            echo '<p>מוצגות ' . esc_html((string) $count) . ' התוצאות הראשונות. סננו לפי יישוב כדי לצמצם את הרשימה.</p>';
        }
        if ($count > 0) {
            echo '<table class="widefat striped"><thead><tr><th scope="col">קוד</th><th scope="col">שם הנקודה</th><th scope="col">יישוב</th><th scope="col">כתובת</th></tr></thead><tbody>';
            foreach ($result['points'] as $point) {
                printf('<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                    esc_html($point['id']), esc_html($point['name']), esc_html($point['city']), esc_html($point['address']));
            }
            echo '</tbody></table>';
        }
        return;
    }
    echo '<h3>משלוח ' . esc_html($result['number']) . '</h3>';
    render_tracking_details($result['status']);
}

function connection_check_config(array $config): array
{
    // Lookups can use an existing production shipment while dispatch remains disabled.
    if ($config['mode'] === 'off') {
        $config['mode'] = 'live';
    }
    return $config;
}

add_action('admin_post_th_lod_cheetah_check', static function (): void {
    if (! current_user_can('manage_options')) {
        wp_die('נדרשת הרשאת מנהל.', '', ['response' => 403]);
    }
    check_admin_referer('th_lod_cheetah_check');

    if (posted_setting('kind') === 'catalogue') {
        $points = pickup_points();
        $city = sanitize_text_field(posted_setting('city'));
        $matches = $city === '' ? $points : array_filter($points, static function (array $point) use ($city): bool {
            return stripos($point['city'], $city) !== false;
        });
        $result = $points ? [
            'city' => $city, 'total' => count($points), 'matched' => count($matches), 'points' => array_slice($matches, 0, 20),
        ] : ['error' => 'קטלוג נקודות האיסוף של צ׳יטה אינו זמין כרגע.'];
    } else {
        $config = connection_check_config(settings());
        $number = posted_setting('shipment');
        $status = active_mode($config) ? read_shipment_status($number, $config)
            : new \WP_Error('inactive', 'לבדיקת מעקב נדרשים מספר לקוח וטוקן מתאים.');
        $result = is_wp_error($status) ? ['error' => $status->get_error_message()] : ['number' => $number, 'status' => $status];
    }

    set_transient('th_lod_cheetah_check_' . get_current_user_id(), $result, 2 * MINUTE_IN_SECONDS);
    wp_safe_redirect(settings_url() . '#cheetah-checks');
    exit;
});

function settings_redirect(string $message, bool $error = false): never
{
    add_settings_error('th_lod_cheetah', 'th_lod_cheetah_update', $message, $error ? 'error' : 'success');
    // Read and clear this user's notice on the redirected page.
    set_transient('th_lod_cheetah_notice_' . get_current_user_id(), get_settings_errors('th_lod_cheetah'), MINUTE_IN_SECONDS);
    wp_safe_redirect(settings_url());
    exit;
}

function restore_settings_notices(): void
{
    $key = 'th_lod_cheetah_notice_' . get_current_user_id();
    $notices = get_transient($key);
    delete_transient($key);
    foreach (is_array($notices) ? $notices : [] as $notice) {
        add_settings_error($notice['setting'], $notice['code'], $notice['message'], $notice['type']);
    }
}

add_action('admin_post_th_lod_cheetah_save', static function (): void {
    $scope = posted_setting('scope');
    if (! current_user_can('manage_woocommerce') || ($scope === 'connection' && ! current_user_can('manage_options'))
        || ! in_array($scope, ['connection', 'shipping'], true)) {
        wp_die('נדרשת הרשאה לעריכת הגדרות צ׳יטה.', '', ['response' => 403]);
    }
    check_admin_referer('th_lod_cheetah_save');

    $config = settings();
    $previous_mode = $config['mode'];
    $previous_customer = $config['customer'];
    if ($scope === 'connection') {
        $config['mode'] = posted_setting('mode');
        $config['customer'] = posted_setting('customer');
        if (! in_array($config['mode'], ['test', 'live'], true)
            || ! preg_match('/^[0-9]{0,8}$/D', $config['customer'])) {
            settings_redirect('בדקו את מספר הלקוח ואת מצב החיבור.', true);
        }

        foreach (['home_service', 'home_cargo', 'pickup_service', 'pickup_cargo'] as $code) {
            $config[$code] = posted_setting($code);
            if (! preg_match('/^[0-9]{1,5}$/D', $config[$code])) {
                settings_redirect('קודי המשלוח והמטען חייבים להיות מספריים.', true);
            }
        }

        foreach (['test_token', 'live_token'] as $field) {
            $token = posted_setting($field);
            if ($token !== '') {
                if (! preg_match('/^[A-Za-z0-9._~+\/-]+={0,2}$/D', $token)) {
                    settings_redirect('הזינו את הטוקן כפי שקיבלתם מצ׳יטה, בלי הקידומת Bearer.', true);
                }
                $config[$field] = $token;
            }
        }

        if (($config['mode'] === 'live' && ! active_mode($config))
            || (active_mode($config) && (! function_exists('simplexml_load_string') || ! function_exists('as_enqueue_async_action')))) {
            settings_redirect('השלימו את פרטי החיבור ובדקו ש־WooCommerce ו־SimpleXML פעילים.', true);
        }
        if ($previous_mode !== $config['mode'] || ($config['mode'] === 'live' && $previous_customer !== $config['customer'])) {
            $config['start'] = time();
        }
    } else {
        $config['routes'] = [];
        $posted_routes = isset($_POST['routes']) && is_array($_POST['routes']) ? wp_unslash($_POST['routes']) : [];
        foreach (shipping_methods() as $key => $method) {
            $route = $posted_routes[$key] ?? '';
            $allowed = $method['free'] ? ['home', 'pickup', 'choice'] : ['home', 'pickup'];
            if ($key === FREE_RATE) {
                $config['free_destination'] = in_array($route, $allowed, true) ? $route : '';
            } elseif ($method['supported'] && in_array($route, $allowed, true)) {
                $config['routes'][$key] = $route;
            }
        }
        $allowed_statuses = fulfillment_statuses();
        $posted_statuses = isset($_POST['trigger_statuses']) && is_array($_POST['trigger_statuses'])
            ? wp_unslash($_POST['trigger_statuses']) : [];
        $config['trigger_statuses'] = array_keys(array_filter($allowed_statuses, static function (string $status) use ($posted_statuses): bool {
            return in_array($status, $posted_statuses, true);
        }, ARRAY_FILTER_USE_KEY));
        unset($config['status_after_shipping'], $config['status_after_delivery']);
        $hours = posted_setting('tracking_hours');
        $config['tracking_hours'] = in_array($hours, ['6', '12', '24'], true) ? (int) $hours : 6;
        $config['customer_tracking'] = posted_setting('customer_tracking') === '1';
        $config['customer_pickup_point'] = posted_setting('customer_pickup_point') === '1';
    }

    update_option(SETTINGS, $config, false);
    \HTL_Shop_Tools_Settings::refresh_shipping_cache();
    settings_redirect('הגדרות צ׳יטה נשמרו.');
});

add_action('woocommerce_admin_order_data_after_shipping_address', static function (\WC_Order $order): void {
    $point = $order->get_meta('_th_lod_cheetah_point_name');
    if ($point) {
        echo '<p><strong>נקודת איסוף של צ׳יטה</strong><br>' . esc_html($point) . '</p>';
    }
    foreach (['live' => 'משלוח צ׳יטה', 'test' => 'משלוח צ׳יטה בבדיקה'] as $mode => $label) {
        $shipment = $order->get_meta('_th_lod_cheetah_' . $mode);
        if (! is_array($shipment) || ! valid_shipment_number($shipment['number'] ?? '')) {
            continue;
        }
        $url = add_query_arg([
            'action' => 'th_lod_cheetah_label',
            'order' => $order->get_id(),
            'mode' => $mode,
        ], admin_url('admin-post.php'));
        $url = wp_nonce_url($url, 'th_lod_cheetah_label_' . $order->get_id() . '_' . $mode);
        echo '<p><strong>' . esc_html($label) . '</strong><br>' . esc_html($shipment['number'])
            . ' · <a href="' . esc_url($url) . '">הורדת מדבקה</a></p>';
        if (! empty($shipment['reference'])) {
            echo '<p>אסמכתא <bdi>' . esc_html($shipment['reference']) . '</bdi></p>';
        }
        $tracking_url = wp_nonce_url(add_query_arg([
            'action' => 'th_lod_cheetah_track',
            'order' => $order->get_id(),
            'mode' => $mode,
        ], admin_url('admin-post.php')), 'th_lod_cheetah_track_' . $order->get_id() . '_' . $mode);
        if (settings()['mode'] !== 'off' && \HTL\Shop\operation_settings()['tracking'] !== 'off') {
            echo '<p><a href="' . esc_url($tracking_url) . '">רענון מעקב מצ׳יטה</a></p>';
        }
        $status = $order->get_meta('_th_lod_cheetah_tracking_' . $mode);
        if (is_array($status)) {
            render_tracking_details($status);
        }
        $error = $order->get_meta('_th_lod_cheetah_tracking_error_' . $mode);
        if ($error) {
            echo '<p>' . esc_html($error) . '</p>';
        }
    }
});

add_action('admin_post_th_lod_cheetah_track', static function (): void {
    if (! current_user_can('edit_shop_orders')) {
        wp_die('נדרשת הרשאה לעריכת הזמנות.', '', ['response' => 403]);
    }

    $id = isset($_GET['order']) && is_scalar($_GET['order']) ? absint($_GET['order']) : 0;
    $mode = $_GET['mode'] ?? '';
    if (! in_array($mode, ['live', 'test'], true)) {
        wp_die('סביבת משלוח לא תקינה.', '', ['response' => 400]);
    }
    check_admin_referer('th_lod_cheetah_track_' . $id . '_' . $mode);
    if (! current_user_can('edit_shop_order', $id)) {
        wp_die('נדרשת הרשאה לעריכת ההזמנה.', '', ['response' => 403]);
    }
    $order = wc_get_order($id);
    if (! $order instanceof \WC_Order) {
        wp_die('ההזמנה לא נמצאה.', '', ['response' => 404]);
    }

    $config = settings();
    if ($config['mode'] === 'off') {
        wp_die('החיבור לצ׳יטה כבוי.', '', ['response' => 409]);
    }
    $config['mode'] = $mode;
    $result = refresh_tracking($order, $config);
    $error = '_th_lod_cheetah_tracking_error_' . $mode;
    if (is_wp_error($result)) {
        $order->update_meta_data($error, $result->get_error_message());
    } else {
        $order->delete_meta_data($error);
    }
    $order->save_meta_data();
    wp_safe_redirect($order->get_edit_order_url());
    exit;
});

add_action('admin_post_th_lod_cheetah_label', static function (): void {
    if (! current_user_can('edit_shop_orders')) {
        wp_die('נדרשת הרשאה לעריכת הזמנות.', '', ['response' => 403]);
    }

    $id = isset($_GET['order']) && is_scalar($_GET['order']) ? absint($_GET['order']) : 0;
    $mode = $_GET['mode'] ?? '';
    if (! in_array($mode, ['live', 'test'], true)) {
        wp_die('סביבת משלוח לא תקינה.', '', ['response' => 400]);
    }
    check_admin_referer('th_lod_cheetah_label_' . $id . '_' . $mode);
    if (! current_user_can('edit_shop_order', $id)) {
        wp_die('נדרשת הרשאה לעריכת ההזמנה.', '', ['response' => 403]);
    }
    $order = wc_get_order($id);
    $shipment = $order instanceof \WC_Order ? $order->get_meta('_th_lod_cheetah_' . $mode) : false;
    if (! is_array($shipment) || ! valid_shipment_number($shipment['number'] ?? '')) {
        wp_die('לא נמצא מספר משלוח בהזמנה.', '', ['response' => 404]);
    }

    $config = settings();
    if ($config['mode'] === 'off') {
        wp_die('החיבור לצ׳יטה כבוי.', '', ['response' => 409]);
    }
    $config['mode'] = $mode;
    [$customer, $token] = account($config);
    if ($token === '' || $customer !== $shipment['customer']) {
        wp_die('בדקו את פרטי החשבון שבהם נוצר המשלוח.', '', ['response' => 409]);
    }

    $number = $shipment['number'];
    $pdf = read_shipment_label($number, $config);
    if (is_wp_error($pdf)) {
        wp_die(esc_html($pdf->get_error_message()), '', ['response' => 502]);
    }
    nocache_headers();
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="cheetah-' . $number . '.pdf"');
    header('X-Content-Type-Options: nosniff');
    echo $pdf;
    exit;
});
