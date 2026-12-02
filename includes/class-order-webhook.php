<?php
if (!defined('ABSPATH')) {
    exit;
}

class Kayano_Order_Webhook {

    public function __construct() {
        // 新規注文確定時（保留中・処理中・完了のすべてに対応）
        add_action('woocommerce_order_status_on-hold', [$this, 'handle_order_created'], 10, 1);
        add_action('woocommerce_order_status_processing', [$this, 'handle_order_created'], 10, 1);
        add_action('woocommerce_order_status_completed', [$this, 'handle_order_completed'], 10, 1);

        // 注文キャンセル・返金時（在庫戻し用）
        add_action('woocommerce_order_status_cancelled', [$this, 'handle_order_cancelled'], 10, 1);
        add_action('woocommerce_order_status_refunded', [$this, 'handle_order_cancelled'], 10, 1);
    }

    /**
     * 注文発生時の送信処理（重複送信防止付き）
     */
    public function handle_order_created($order_id) {
        if (!get_option('kayano_auto_order_sync', 1)) {
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        // すでに送信済みの注文はスキップ（on-hold → processing に変わった際の二重減算防止）
        if ($order->get_meta('_kayano_synced') === '1') {
            return;
        }

        $success = $this->send_webhook($order, 'order_created');
        if ($success) {
            $order->update_meta_data('_kayano_synced', '1');
            if ($order->get_status() === 'completed') {
                $order->update_meta_data('_kayano_completed_synced', '1');
            }
            $order->save();
        }
    }

    /**
     * 注文完了時の送信処理（未同期なら新規作成、同期済みならKAYANO側の納品伝票を完了化）
     */
    public function handle_order_completed($order_id) {
        if (!get_option('kayano_auto_order_sync', 1)) {
            return;
        }
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }
        if ($order->get_meta('_kayano_synced') !== '1') {
            $this->handle_order_created($order_id);
            return;
        }
        if ($order->get_meta('_kayano_completed_synced') === '1') {
            return;
        }
        $success = $this->send_webhook($order, 'order_completed');
        if ($success) {
            $order->update_meta_data('_kayano_completed_synced', '1');
            $order->save();
        }
    }

    /**
     * 注文キャンセル・返金時の送信処理
     */
    public function handle_order_cancelled($order_id) {
        if (!get_option('kayano_auto_order_sync', 1)) {
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        // 一度もKAYANOへ送信していない注文ならキャンセル通知も不要
        if ($order->get_meta('_kayano_synced') !== '1') {
            return;
        }

        if ($order->get_meta('_kayano_cancelled_synced') === '1') {
            return;
        }

        $success = $this->send_webhook($order, 'order_cancelled');
        if ($success) {
            $order->update_meta_data('_kayano_cancelled_synced', '1');
            $order->save();
        }
    }

    /**
     * KAYANO（Django）サーバーへJSONデータをPOST送信
     */
    private function send_webhook($order, $event_type) {
        $base_url = rtrim(get_option('kayano_api_base_url', ''), '/');
        $token    = get_option('kayano_api_token', '');

        if (empty($base_url) || empty($token)) {
            return false;
        }

        $items = [];
        foreach ($order->get_items() as $item) {
            $product = $item->get_product();
            if (!$product) {
                continue;
            }

            // 商品取り込み時と同じルールでSKUを解決（子SKUが空欄でも確実に紐づける）
            $sku = trim((string) $product->get_sku());
            if (empty($sku)) {
                if ($product->is_type('variation')) {
                    $parent_id = $product->get_parent_id();
                    $parent_product = $parent_id ? wc_get_product($parent_id) : null;
                    $parent_sku = $parent_product ? trim((string) $parent_product->get_sku()) : '';
                    if (!empty($parent_sku)) {
                        $sku = $parent_sku . '-' . $product->get_id();
                    } else {
                        $sku = 'WC-' . $parent_id . '-' . $product->get_id();
                    }
                } else {
                    $sku = 'WC-' . $product->get_id();
                }
            }

            $qty_val = max(1, (int) $item->get_quantity());
            $unit_price = (float) $item->get_subtotal() / $qty_val;
            $items[] = [
                'sku'      => $sku,
                'name'     => $item->get_name(),
                'quantity' => $item->get_quantity(),
                'price'    => $unit_price,
                'subtotal' => $item->get_subtotal(),
            ];
        }

        if (empty($items)) {
            return false;
        }

        $shipping_data = [
            'first_name' => (string) $order->get_shipping_first_name(),
            'last_name'  => (string) $order->get_shipping_last_name(),
            'company'    => (string) $order->get_shipping_company(),
            'postcode'   => (string) $order->get_shipping_postcode(),
            'country'    => (string) $order->get_shipping_country(),
            'state'      => (string) $order->get_shipping_state(),
            'city'       => (string) $order->get_shipping_city(),
            'address_1'  => (string) $order->get_shipping_address_1(),
            'address_2'  => (string) $order->get_shipping_address_2(),
            'phone'      => method_exists($order, 'get_shipping_phone') ? (string) $order->get_shipping_phone() : '',
        ];

        $billing_data = [
            'first_name' => (string) $order->get_billing_first_name(),
            'last_name'  => (string) $order->get_billing_last_name(),
            'company'    => (string) $order->get_billing_company(),
            'postcode'   => (string) $order->get_billing_postcode(),
            'country'    => (string) $order->get_billing_country(),
            'state'      => (string) $order->get_billing_state(),
            'city'       => (string) $order->get_billing_city(),
            'address_1'  => (string) $order->get_billing_address_1(),
            'address_2'  => (string) $order->get_billing_address_2(),
            'phone'      => (string) $order->get_billing_phone(),
            'email'      => (string) $order->get_billing_email(),
        ];

        $payload = [
            'event'       => $event_type,
            'order_id'    => (string) $order->get_order_number(),
            'wc_order_id' => (string) $order->get_id(),
            'order_date'  => $order->get_date_created() ? $order->get_date_created()->date('c') : current_time('c'),
            'status'      => $order->get_status(),
            'total_price'        => $order->get_total(),
            'shipping_total'     => (string) $order->get_shipping_total(),
            'shipping_tax'       => (string) $order->get_shipping_tax(),
            'prices_include_tax' => function_exists('wc_prices_include_tax') ? wc_prices_include_tax() : false,
            'shipping'           => $shipping_data,
            'billing'     => $billing_data,
            'items'       => $items,
        ];

        $clean_base = preg_replace('#/woocommerce/?$#', '', $base_url);
        $url        = $clean_base . '/woocommerce/api/wp-sync/webhook/';
        $json_body = wp_json_encode($payload);

        $response = wp_remote_post($url, [
            'method'      => 'POST',
            'timeout'     => 20,
            'httpversion' => '1.0',
            'headers'     => [
                'Content-Type'    => 'application/json',
                'Accept'          => 'application/json',
                'Accept-Encoding' => 'identity',
                'Expect'          => '',
                'Connection'      => 'close',
                'Authorization'   => 'Bearer ' . $token,
                'X-Kayano-Token'  => $token,
            ],
            'body'        => $json_body,
        ]);

        if (is_wp_error($response)) {
            $raw_response = false;
            $curl_errno   = 1;
            $curl_error   = $response->get_error_message();
            $code         = 0;
        } else {
            $raw_response = wp_remote_retrieve_body($response);
            $curl_errno   = 0;
            $curl_error   = '';
            $code         = (int) wp_remote_retrieve_response_code($response);
        }

        // XServer CGI環境でレスポンス末尾切断(errno 18)が起きても、HTTP 200で処理完了していれば成功とみなす
        if ($curl_errno !== 0 && !($curl_errno === 18 && $code === 200)) {
            update_option(
                'kayano_last_sync_log',
                sprintf(
                    /* translators: 1: timestamp, 2: error message */
                    __('%1$s Send error: cURL error %2$d: %3$s', 'kayano-inventory-sync'),
                    current_time('Y-m-d H:i:s'),
                    $curl_errno,
                    $curl_error
                )
            );
            return false;
        }

        $body = json_decode((string) $raw_response, true);

        if ($code === 200) {
            update_option(
                'kayano_last_sync_log',
                sprintf(
                    /* translators: 1: timestamp, 2: event type, 3: order ID */
                    __('%1$s Sync succeeded (%2$s / Order #%3$s)', 'kayano-inventory-sync'),
                    current_time('Y-m-d H:i:s'),
                    $event_type,
                    $order->get_id()
                )
            );
            return true;
        } else {
            $msg = $body['error'] ?? ($body['message'] ?? "HTTP {$code}");
            update_option(
                'kayano_last_sync_log',
                sprintf(
                    /* translators: 1: timestamp, 2: error message */
                    __('%1$s Sync limit/error: %2$s', 'kayano-inventory-sync'),
                    current_time('Y-m-d H:i:s'),
                    $msg
                )
            );
            return false;
        }
    }
}
