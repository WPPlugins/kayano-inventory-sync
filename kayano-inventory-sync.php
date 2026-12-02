<?php
/**
 * Plugin Name: KAYANO Inventory Sync
 * Plugin URI: https://kayano-ims.com
 * Description: Two-way real-time inventory, product, and order synchronization between WooCommerce and the KAYANO Inventory Management System.
 * Version: 1.0.6
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: KAYANO System
 * License: GPLv2 or later
 * License URI: https://gnu.org
 * Text Domain: kayano-inventory-sync
 * Domain Path: /languages
 */

if (!defined('ABSPATH')) {
    exit;
}

define('KAYANO_SYNC_VERSION', '1.0.6');
define('KAYANO_SYNC_PLUGIN_DIR', plugin_dir_path(__FILE__));

$kayano_required_files = [
    KAYANO_SYNC_PLUGIN_DIR . 'includes/class-admin-settings.php',
    KAYANO_SYNC_PLUGIN_DIR . 'includes/class-rest-endpoints.php',
    KAYANO_SYNC_PLUGIN_DIR . 'includes/class-order-webhook.php',
];

foreach ($kayano_required_files as $kayano_file) {
    if (file_exists($kayano_file)) {
        require_once $kayano_file;
    }
}

class Kayano_Inventory_Sync_Plugin {

    public function __construct() {
        add_action('plugins_loaded', [$this, 'init']);
    }

    public function init() {
        load_plugin_textdomain('kayano-inventory-sync', false, dirname(plugin_basename(__FILE__)) . '/languages');

        if (!class_exists('WooCommerce')) {
            add_action('admin_notices', [$this, 'woocommerce_missing_notice']);
            return;
        }

        if (!class_exists('Kayano_Admin_Settings') || !class_exists('Kayano_REST_Endpoints') || !class_exists('Kayano_Order_Webhook')) {
            add_action('admin_notices', [$this, 'missing_files_notice']);
            return;
        }

        new Kayano_Admin_Settings();
        new Kayano_REST_Endpoints();
        new Kayano_Order_Webhook();
    }

    public function woocommerce_missing_notice() {
        echo '<div class="notice notice-error"><p>' . wp_kses_post(__('<strong>KAYANO Inventory Sync</strong> requires the <strong>WooCommerce</strong> plugin to be activated.', 'kayano-inventory-sync')) . '</p></div>';
    }

    public function missing_files_notice() {
        echo '<div class="notice notice-error"><p>' . wp_kses_post(__('<strong>KAYANO Inventory Sync</strong> has been deactivated because required files in the includes folder are missing. Please check your plugin installation.', 'kayano-inventory-sync')) . '</p></div>';
    }
}

new Kayano_Inventory_Sync_Plugin();

add_filter('determine_current_user', function($user_id) {
    if (empty($_SERVER['PHP_AUTH_USER']) && !empty($_SERVER['HTTP_X_KAYANO_AUTH'])) {
        $header = sanitize_text_field(wp_unslash($_SERVER['HTTP_X_KAYANO_AUTH']));
        if (stripos($header, 'Basic ') === 0) {
            $decoded = base64_decode(substr($header, 6), true);
            if ($decoded !== false && strpos($decoded, ':') !== false) {
                list($raw_user, $raw_pw) = explode(':', $decoded, 2);
                $_SERVER['PHP_AUTH_USER'] = sanitize_user(wp_unslash($raw_user));
                $_SERVER['PHP_AUTH_PW']   = $raw_pw;
            }
        }
    }
    return $user_id;
}, 1);

// KAYANO管理画面からの注文完了＋追跡番号反映エンドポイント
add_action('rest_api_init', function() {
    register_rest_route('kayano-sync/v1', '/complete-order', [
        'methods'  => 'POST',
        'permission_callback' => '__return_true',
        'callback' => function(WP_REST_Request $request) {
            $saved_token = trim((string) get_option('kayano_api_token', ''));
            $auth_header = (string) $request->get_header('authorization');
            $x_token     = (string) $request->get_header('x-kayano-token');
            $req_token   = trim($x_token ?: preg_replace('/^Bearer\s+/i', '', $auth_header));

            if ($saved_token === '' || !hash_equals($saved_token, $req_token)) {
                return new WP_REST_Response(['ok' => false, 'error' => 'Unauthorized'], 401);
            }

            $params   = $request->get_json_params() ?: [];
            $order_id = absint($params['order_id'] ?? 0);
            $tracking = trim((string) ($params['tracking_numbers'] ?? ''));
            $should_complete = array_key_exists('complete', $params) ? (bool) $params['complete'] : true;

            if (!$order_id) {
                return new WP_REST_Response(['ok' => false, 'error' => 'Invalid order_id'], 400);
            }
            $order = wc_get_order($order_id);
            if (!$order) {
                return new WP_REST_Response(['ok' => false, 'error' => 'Order not found'], 404);
            }

            if ($tracking !== '') {
                $prev_trk = trim((string) $order->get_meta('_kayano_tracking_numbers'));
                $order->update_meta_data('_kayano_tracking_numbers', $tracking);
                $order->save();
                if (!$should_complete && $prev_trk !== $tracking) {
                    $order->add_order_note(sprintf(__('Tracking number registered by KAYANO Inventory System (%s)', 'kayano-inventory-sync'), str_replace("\n", ' / ', $tracking)));
                }
            }

            if ($should_complete && $order->get_status() !== 'completed') {
                $note = $tracking !== ''
                    ? sprintf(__('Shipped via KAYANO Inventory System (Tracking: %s)', 'kayano-inventory-sync'), str_replace("\n", ' / ', $tracking))
                    : __('Shipped via KAYANO Inventory System', 'kayano-inventory-sync');
                $order->update_status('completed', $note);
            }

            return new WP_REST_Response(['ok' => true, 'order_id' => $order_id, 'status' => $order->get_status()], 200);
        },
    ]);
});

function kayano_build_tracking_url($carrier_label, $tracking_no) {
    $clean = preg_replace('/[^0-9A-Za-z]/', '', (string) $tracking_no);
    if ($clean === '') return '';
    if (strpos($carrier_label, '佐川') !== false) {
        return 'https://' . 'k2k.sagawa-exp.co.jp/p/web/okurijosearch.do?okurijoNo=' . rawurlencode($clean);
    }
    if (strpos($carrier_label, '郵便') !== false) {
        return 'https://' . 'trackings.post.japanpost.jp/services/srv/search/direct?reqCodeNo1=' . rawurlencode($clean) . '&locale=ja';
    }
    return 'https://' . 'member.kms.kuronekoyamato.co.jp/parcel/detail?pno=' . rawurlencode($clean);
}

function kayano_render_tracking_html($tracking_raw) {
    $lines = preg_split('/\r\n|\r|\n/', trim((string) $tracking_raw));
    $html = '';
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;
        list($raw_carrier, $raw_no) = array_pad(explode(':', $line, 2), 2, '');
        $carrier = trim((string) $raw_carrier);
        $no = trim((string) $raw_no);
        if ($no !== '') {
            $url = kayano_build_tracking_url($carrier, $no);
            $html .= '<div style="margin-bottom:4px;">'
                . esc_html($carrier) . '：'
                . '<a href="' . esc_url($url) . '" target="_blank" rel="noopener" style="color:#0056b3;font-weight:bold;text-decoration:underline;">'
                . esc_html($no) . ' (' . esc_html__('Track Package', 'kayano-inventory-sync') . ')</a></div>';
        } else {
            $html .= '<div>' . esc_html($line) . '</div>';
        }
    }
    return $html;
}

add_action('woocommerce_email_after_order_table', function($order, $sent_to_admin, $plain_text, $email) {
    if (!$order || !is_a($order, 'WC_Order')) return;
    $tracking = trim((string) $order->get_meta('_kayano_tracking_numbers'));
    if ($tracking === '') return;
    if ($plain_text) {
        echo "\n[" . esc_html__('Shipping & Tracking Number', 'kayano-inventory-sync') . "]\n";
        foreach (preg_split('/\r\n|\r|\n/', $tracking) as $line) {
            $line = trim($line);
            if ($line === '') continue;
            list($raw_carrier, $raw_no) = array_pad(explode(':', $line, 2), 2, '');
        $carrier = trim((string) $raw_carrier);
        $no = trim((string) $raw_no);
            if ($no !== '') {
                echo $carrier . ': ' . $no . ' (' . kayano_build_tracking_url($carrier, $no) . ")\n";
            } else {
                echo $line . "\n";
            }
        }
    } else {
        echo '<div style="margin:16px 0;padding:12px 16px;border:1px solid #cce5ff;background:#f4f9ff;border-radius:6px;">';
        echo '<strong style="display:block;margin-bottom:6px;color:#004085;">' . esc_html__('Shipping & Package Tracking Number', 'kayano-inventory-sync') . '</strong>';
        echo '<div style="font-size:14px;">' . kayano_render_tracking_html($tracking) . '</div>';
        echo '</div>';
    }
}, 10, 4);

add_action('woocommerce_order_details_after_order_table', function($order) {
    if (!$order || !is_a($order, 'WC_Order')) return;
    $tracking = trim((string) $order->get_meta('_kayano_tracking_numbers'));
    if ($tracking === '') return;
    echo '<section class="woocommerce-order-tracking" style="margin:16px 0;padding:12px 16px;border:1px solid #ddd;border-radius:6px;">';
    echo '<h3>' . esc_html__('Shipping & Package Tracking Number', 'kayano-inventory-sync') . '</h3>';
    echo '<div>' . kayano_render_tracking_html($tracking) . '</div>';
    echo '</section>';
}, 10, 1);

function kayano_add_order_tracking_column($columns) {
    $columns['kayano_tracking'] = __('Shipping & Tracking', 'kayano-inventory-sync');
    return $columns;
}
add_filter('manage_edit-shop_order_columns', 'kayano_add_order_tracking_column', 20);
add_filter('woocommerce_shop_order_list_table_columns', 'kayano_add_order_tracking_column', 20);

add_action('admin_head', function() {
    $screen = function_exists('get_current_screen') ? get_current_screen() : null;
    if (!$screen || (strpos($screen->id, 'shop_order') === false && strpos($screen->id, 'wc-orders') === false)) {
        return;
    }
    echo '<style>
        .wp-list-table .column-kayano_tracking { width: 165px; max-width: 185px; }
        .kayano-trk-row { display: flex; flex-wrap: wrap; align-items: center; gap: 3px 6px; margin-bottom: 5px; line-height: 1.35; }
        .kayano-trk-row:last-child { margin-bottom: 0; }
        .kayano-trk-badge { display: inline-block; padding: 1px 6px; font-size: 11px; font-weight: 600; border-radius: 4px; white-space: nowrap; }
        .kayano-trk-yamato { background: #fff4d6; color: #7a4f01; border: 1px solid #f5d68a; }
        .kayano-trk-sagawa { background: #e6f2ff; color: #004c99; border: 1px solid #b8daff; }
        .kayano-trk-jpost  { background: #ffeaea; color: #9b1c1c; border: 1px solid #f8b4b4; }
        .kayano-trk-other  { background: #f1f3f5; color: #343a40; border: 1px solid #dee2e6; }
        .kayano-trk-link { font-family: ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace; font-size: 12px; font-weight: 600; color: #1d4ed8; text-decoration: none; font-variant-numeric: tabular-nums; word-break: break-all; }
        .kayano-trk-link:hover { text-decoration: underline; color: #1e3a8a; }
    </style>';
});

function kayano_render_order_tracking_column($column, $order_or_id) {
    if ($column !== 'kayano_tracking') {
        return;
    }
    $order = is_a($order_or_id, 'WC_Order') ? $order_or_id : wc_get_order($order_or_id);
    if (!$order) {
        return;
    }
    $tracking = trim((string) $order->get_meta('_kayano_tracking_numbers'));
    if ($tracking === '') {
        echo '<span style="color:#adb5bd;">—</span>';
        return;
    }
    $lines = preg_split('/\r\n|\r|\n/', $tracking);
    foreach ($lines as $line) {
        $line = trim($line);
        if ($line === '') continue;
        list($raw_carrier, $raw_no) = array_pad(explode(':', $line, 2), 2, '');
        $carrier = trim((string) $raw_carrier);
        $no = trim((string) $raw_no);
        if ($no !== '') {
            $url = kayano_build_tracking_url($carrier, $no);
            $cls = 'kayano-trk-other';
            $short_label = $carrier;
            if (strpos($carrier, 'ヤマト') !== false) {
                $cls = 'kayano-trk-yamato';
                $short_label = __('Yamato', 'kayano-inventory-sync');
            } elseif (strpos($carrier, '佐川') !== false) {
                $cls = 'kayano-trk-sagawa';
                $short_label = __('Sagawa', 'kayano-inventory-sync');
            } elseif (strpos($carrier, 'クリックポスト') !== false) {
                $cls = 'kayano-trk-jpost';
                $short_label = __('Click Post', 'kayano-inventory-sync');
            } elseif (strpos($carrier, '郵便') !== false) {
                $cls = 'kayano-trk-jpost';
                $short_label = __('Japan Post', 'kayano-inventory-sync');
            }
            echo '<div class="kayano-trk-row">'
                . '<span class="kayano-trk-badge ' . $cls . '">' . esc_html($short_label) . '</span>'
                . '<a class="kayano-trk-link" href="' . esc_url($url) . '" target="_blank" rel="noopener" onclick="event.stopPropagation();" title="' . esc_attr($carrier . ': ' . $no) . '">'
                . esc_html($no) . '</a></div>';
        } else {
            echo '<div class="kayano-trk-row">' . esc_html($line) . '</div>';
        }
    }
}
add_action('manage_shop_order_posts_custom_column', 'kayano_render_order_tracking_column', 20, 2);
add_action('woocommerce_shop_order_list_table_custom_column', 'kayano_render_order_tracking_column', 20, 2);
