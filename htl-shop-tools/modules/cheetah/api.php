<?php

namespace ThLod\Cheetah;

defined('ABSPATH') || exit;

function api_request(string $program, array $args, string $mode, string $token = '', int $limit = 262144): array|\WP_Error
{
    $host = $mode === 'test' ? 'https://ts.cheetahdelivery.co.il' : 'https://chita-il.com';
    $url = $host . '/RunCom.Server/Request.aspx?APPNAME=run&PRGNAME=' . rawurlencode($program)
        . '&ARGUMENTS=' . implode(',', array_map('rawurlencode', $args));

    return wp_safe_remote_get($url, [
        'headers' => $token === '' ? [] : ['Authorization' => 'Bearer ' . $token],
        'timeout' => 15,
        'redirection' => 0,
        'limit_response_size' => $limit,
    ]);
}

function response_xml(array|\WP_Error $response): \SimpleXMLElement|false
{
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200
        || ! function_exists('simplexml_load_string')) {
        return false;
    }
    $body = wp_remote_retrieve_body($response);
    if ($body === '' || stripos($body, '<!DOCTYPE') !== false) {
        return false;
    }
    return @simplexml_load_string($body, \SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
}

function pickup_points(): array
{
    $key = 'th_lod_cheetah_points_v1';
    $cached = get_transient($key);
    if (is_array($cached)) {
        return $cached;
    }

    // The public catalogue is used in both modes. Test shipment creation uses the test host.
    $xml = response_xml(api_request('ws_spotslist', ['-Aall'], 'live', '', 4194304));
    if ($xml === false || ! isset($xml->spots) || (string) $xml->shgiya_yn === 'y') {
        return [];
    }

    $points = [];
    foreach ($xml->spots->spot_detail as $point) {
        $id = trim((string) $point->n_code);
        $name = sanitize_text_field((string) $point->name);
        $city = sanitize_text_field((string) $point->city);
        if (! preg_match('/^[0-9]{1,10}$/D', $id) || $name === '' || $city === '') {
            continue;
        }
        $points[$id] = [
            'id' => $id,
            'name' => $name,
            'city' => $city,
            'address' => sanitize_text_field(trim((string) $point->street . ' ' . (string) $point->house)),
        ];
    }
    if ($points) {
        set_transient($key, $points, 6 * HOUR_IN_SECONDS);
    }
    return $points;
}

function account(array $config): array
{
    return $config['mode'] === 'test'
        ? ['13010', $config['test_token']]
        : [$config['customer'], $config['live_token']];
}

function api_text(string $value, int $max): string
{
    $value = trim(preg_replace('/\s+/u', ' ', str_replace([',', '&'], ' ', $value)) ?? '');
    return preg_match('/^.{0,' . $max . '}/us', $value, $match) ? $match[0] : '';
}

function shipment_arguments(\WC_Order $order, array $config, bool $pickup, string $reference): array|\WP_Error
{
    [$customer] = account($config);
    $ship_to = $order->get_shipping_address_1() !== '';
    $name = trim($ship_to
        ? $order->get_shipping_first_name() . ' ' . $order->get_shipping_last_name()
        : $order->get_billing_first_name() . ' ' . $order->get_billing_last_name());
    $city = $ship_to ? $order->get_shipping_city() : $order->get_billing_city();
    $street = $ship_to ? $order->get_shipping_address_1() : $order->get_billing_address_1();
    $address_extra = $ship_to ? $order->get_shipping_address_2() : $order->get_billing_address_2();
    $address_detail = $ship_to ? (string) $order->get_meta('_shipping_address_3') : '';
    $billing_street = $order->get_billing_address_1();
    if ($address_detail === '' && (! $ship_to || $billing_street === ''
        || ($street === $billing_street && $city === $order->get_billing_city() && $address_extra === $order->get_billing_address_2()))) {
        $address_detail = (string) $order->get_meta('_billing_address_3');
    }
    $phone = $order->get_shipping_phone() ?: $order->get_billing_phone();
    $country = $ship_to ? $order->get_shipping_country() : $order->get_billing_country();
    $point = $pickup ? (string) $order->get_meta('_th_lod_cheetah_point_id') : '';

    if ($pickup && ! preg_match('/^[0-9]{1,10}$/D', $point)) {
        return new \WP_Error('missing_point', 'לא נשמרה נקודת איסוף בהזמנה.');
    }

    // The site's second address field usually holds a house number. Preserve other entries as remarks.
    $house = '';
    if (preg_match('/^[0-9]{1,4}[א-תA-Za-z]?$/uD', trim($address_extra))) {
        $house = trim($address_extra);
        $address_extra = '';
    }
    $phone = preg_replace('/[^0-9+]/', '', $phone);
    $phone = preg_replace('/^(?:\+972|00972|972)0?/', '0', $phone);
    $email = $order->get_billing_email();
    $notes = trim($address_detail . ' ' . $address_extra . ' ' . $order->get_customer_note());

    if ($config['mode'] === 'test') {
        // Do not transmit a real customer's personal data to the shared test account.
        [$name, $city, $street, $house, $phone, $email, $notes, $country] =
            ['לקוח בדיקה', 'תל אביב', 'ארלוזורוב', '25', '0500000000', 'test@example.com', '', 'IL'];
    }
    if ($country !== 'IL' || api_text($name, 20) === '' || api_text($city, 30) === ''
        || api_text($street, 30) === '' || ! preg_match('/^0[0-9]{8,9}$/D', $phone)) {
        return new \WP_Error('incomplete_address', 'בדקו שם נמען, עיר, רחוב, מדינה ומספר טלפון בהזמנה.');
    }
    if ($house === '' && ! preg_match('/[0-9]/', api_text($street, 30))) {
        return new \WP_Error('missing_house', 'לא נמצא מספר בית בכתובת המשלוח.');
    }

    $numeric = [1, 3, 4, 7, 8, 9, 10, 29, 30, 31, 34, 35, 39];
    $values = [
        1 => $customer,
        2 => 'מסירה',
        3 => $pickup ? $config['pickup_service'] : $config['home_service'],
        5 => 'אינטרנט',
        7 => $pickup ? $config['pickup_cargo'] : $config['home_cargo'],
        11 => api_text($name, 20),
        13 => api_text($city, 30),
        15 => api_text($street, 30),
        16 => $house,
        20 => $phone,
        22 => $reference,
        25 => api_text($notes, 80),
        35 => $point,
        36 => 'XML',
        40 => api_text($email, 100),
    ];
    $arguments = [];
    for ($field = 1; $field <= 42; $field++) {
        $arguments[] = (in_array($field, $numeric, true) ? '-N' : '-A') . ($values[$field] ?? '');
    }
    return $arguments;
}

function find_shipment(string $reference, array $config): string
{
    [$customer, $token] = account($config);
    $xml = response_xml(api_request('ship_status_xml', ['-N', '-A' . $reference, '-A', '-N' . $customer], $config['mode'], $token));
    if ($xml === false || (string) $xml->mydata->ref1 !== $reference
        || (string) $xml->mydata->customer_id !== $customer) {
        return '';
    }

    $number = (string) $xml->mydata->ship_no;
    return valid_shipment_number($number) ? $number : '';
}

function valid_shipment_number(string $number): bool
{
    return preg_match('/^[1-9][0-9]{0,14}$/D', $number) === 1;
}

function read_shipment_label(string $number, array $config): string|\WP_Error
{
    [, $token] = account($config);
    if (! valid_shipment_number($number) || $token === '') {
        return new \WP_Error('label_config', 'נדרשים מספר משלוח וטוקן של החשבון.');
    }

    $response = api_request('ship_print_ws', ['-N' . $number], $config['mode'], $token, 2097152);
    if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
        return new \WP_Error('label_unavailable', 'צ׳יטה לא החזירה מדבקה לחשבון הזה.');
    }
    $pdf = wp_remote_retrieve_body($response);
    if (! str_starts_with($pdf, '%PDF-') || ! str_contains(substr($pdf, -1024), '%%EOF')) {
        return new \WP_Error('invalid_label', 'קובץ המדבקה מצ׳יטה אינו PDF מלא.');
    }
    return $pdf;
}
