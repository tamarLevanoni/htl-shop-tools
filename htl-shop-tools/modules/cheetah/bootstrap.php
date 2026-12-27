<?php
namespace ThLod\Cheetah;

defined('ABSPATH') || exit;

const SETTINGS = 'th_lod_cheetah_settings';
const JOB = 'th_lod_cheetah_ship_order';
const TRACK_JOB = 'th_lod_cheetah_track_order';
const LOCAL_PICKUP_JOB = 'th_lod_cheetah_route_pickup';
const GROUP = 'th-lod-cheetah';
const HOME_RATE = 'flat_rate:4';
const PICKUP_RATE = 'flat_rate:5';
const FREE_RATE = 'free_shipping:16';
const FREE_PICKUP_SUFFIX = ':th_lod_pickup';
const FREE_DESTINATION_META = '_th_lod_cheetah_free_destination';

require __DIR__ . '/api.php';
require __DIR__ . '/checkout.php';
require __DIR__ . '/shipping.php';
require __DIR__ . '/tracking.php';
require __DIR__ . '/admin.php';

function settings(): array
{
    return (array) get_option(SETTINGS, []) + [
        'mode' => 'off',
        'customer' => '',
        'live_token' => '',
        'test_token' => '',
        'start' => 0,
        'free_destination' => 'choice',
        'home_service' => '140',
        'home_cargo' => '199',
        'pickup_service' => '240',
        'pickup_cargo' => '198',
        'routes' => null,
        'trigger_statuses' => [],
        'tracking_hours' => 6,
        'customer_tracking' => false,
        'customer_pickup_point' => true,
    ];
}

function shipping_routes(array $config): array
{
    $routes = is_array($config['routes']) ? $config['routes'] : [HOME_RATE => 'home', PICKUP_RATE => 'pickup'];
    $routes[FREE_RATE] = $config['free_destination'];
    return $routes;
}

function pickup_rates(array $config): array
{
    $routes = shipping_routes($config);
    return [
        ...array_keys($routes, 'pickup', true),
        ...array_map(static fn (string $rate): string => $rate . FREE_PICKUP_SUFFIX, array_keys($routes, 'choice', true)),
    ];
}

function blocked_order_statuses(): array
{
    return ['checkout-draft', 'pending', 'on-hold', 'failed', 'cancelled', 'refunded', 'trash'];
}

function fulfillment_statuses(): array
{
    $statuses = [];
    foreach (wc_get_order_statuses() as $name => $label) {
        $status = substr($name, 3);
        if (! in_array($status, blocked_order_statuses(), true)) {
            $statuses[$status] = $label;
        }
    }
    return $statuses;
}

function active_mode(array $config): bool
{
    return match ($config['mode']) {
        'test' => $config['test_token'] !== '',
        'live' => $config['customer'] !== '' && $config['live_token'] !== '',
        default => false,
    };
}

