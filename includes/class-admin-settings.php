<?php
if (!defined('ABSPATH')) {
    exit;
}

class Kayano_Admin_Settings {

    public function __construct() {
        add_action('admin_menu', [$this, 'add_menu']);
        add_action('admin_init', [$this, 'register_settings']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue_admin_scripts']);
        add_action('wp_ajax_kayano_test_connection', [$this, 'ajax_test_connection']);
    }

    public function add_menu() {
        add_menu_page(
            __('KAYANO 在庫連携設定', 'kayano-inventory-sync'),
            __('KAYANO IMS', 'kayano-inventory-sync'),
            'manage_options',
            'kayano-inventory-sync',
            [$this, 'render_page'],
            'dashicons-update',
            56
        );
    }

    public function register_settings() {
        register_setting('kayano_sync_settings_group', 'kayano_api_base_url', [
            'sanitize_callback' => 'esc_url_raw',
            'default'           => 'https://kayano-ims.com',
        ]);
        register_setting('kayano_sync_settings_group', 'kayano_api_token', [
            'sanitize_callback' => 'sanitize_text_field',
        ]);
        register_setting('kayano_sync_settings_group', 'kayano_auto_order_sync', [
            'sanitize_callback' => 'absint',
            'default'           => 1,
        ]);
    }

    public function enqueue_admin_scripts($hook) {
        if ($hook !== 'toplevel_page_kayano-inventory-sync') {
            return;
        }

        wp_register_script('kayano-sync-admin', '', [], KAYANO_SYNC_VERSION, true);
        wp_enqueue_script('kayano-sync-admin');

        $nonce      = wp_create_nonce('kayano_test_nonce');
        $checking   = esc_js(__('接続確認中...', 'kayano-inventory-sync'));
        $comm_error = esc_js(__('通信エラーが発生しました。', 'kayano-inventory-sync'));

        $inline_js = "
        document.addEventListener('DOMContentLoaded', function() {
            const btn = document.getElementById('kayano-test-btn');
            if (!btn) return;
            btn.addEventListener('click', function() {
                const resultSpan = document.getElementById('kayano-test-result');
                const url = document.getElementById('kayano_api_base_url').value;
                const token = document.getElementById('kayano_api_token').value;

                resultSpan.style.color = '#666';
                resultSpan.textContent = '{$checking}';

                const formData = new FormData();
                formData.append('action', 'kayano_test_connection');
                formData.append('nonce', '{$nonce}');
                formData.append('url', url);
                formData.append('token', token);

                fetch(ajaxurl, { method: 'POST', body: formData })
                    .then(res => res.json())
                    .then(data => {
                        if (data.success) {
                            resultSpan.style.color = 'green';
                            resultSpan.textContent = '✓ ' + data.data.message;
                        } else {
                            resultSpan.style.color = 'red';
                            resultSpan.textContent = '✕ ' + data.data.message;
                        }
                    })
                    .catch(() => {
                        resultSpan.style.color = 'red';
                        resultSpan.textContent = '✕ {$comm_error}';
                    });
            });
        });
        ";

        wp_add_inline_script('kayano-sync-admin', $inline_js);
    }

    public function render_page() {
        $base_url      = get_option('kayano_api_base_url', 'https://kayano-ims.com');
        $api_token     = get_option('kayano_api_token', '');
        $auto_sync     = get_option('kayano_auto_order_sync', 1);
        $wp_rest_base  = rest_url('kayano-sync/v1');
        $last_sync_log = get_option('kayano_last_sync_log', __('まだ同期履歴はありません。', 'kayano-inventory-sync'));
        ?>
        <div class="wrap">
            <h1><?php esc_html_e('KAYANO 在庫連携設定', 'kayano-inventory-sync'); ?></h1>
            <p><?php esc_html_e('在庫管理システム「KAYANO」と当サイトのWooCommerceを連携します。プラグインは無料でご利用いただけます。', 'kayano-inventory-sync'); ?></p>

            <form method="post" action="options.php">
                <?php settings_fields('kayano_sync_settings_group'); ?>
                <table class="form-table">
                    <tr>
                        <th scope="row"><?php esc_html_e('KAYANO サーバーURL', 'kayano-inventory-sync'); ?></th>
                        <td>
                            <input type="url" name="kayano_api_base_url" id="kayano_api_base_url" value="<?php echo esc_attr($base_url); ?>" class="regular-text" placeholder="https://kayano-ims.com" required />
                            <p class="description">
                                <?php
                                echo wp_kses_post(
                                    sprintf(
                                        /* translators: %s: default URL */
                                        __('通常は初期値（<code>%s</code>）のままで問題ありません。', 'kayano-inventory-sync'),
                                        'https://kayano-ims.com/'
                                    )
                                );
                                ?>
                            </p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('API連携トークン', 'kayano-inventory-sync'); ?></th>
                        <td>
                            <input type="password" name="kayano_api_token" id="kayano_api_token" value="<?php echo esc_attr($api_token); ?>" class="regular-text" required />
                            <p class="description"><?php esc_html_e('KAYANO管理画面の「外部連携 ＞ WooCommerce設定」で発行されたトークンを貼り付けてください。', 'kayano-inventory-sync'); ?></p>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('注文のリアルタイム自動送信', 'kayano-inventory-sync'); ?></th>
                        <td>
                            <label>
                                <input type="checkbox" name="kayano_auto_order_sync" value="1" <?php checked(1, $auto_sync); ?> />
                                <?php esc_html_e('WooCommerceで注文が入った際、自動的にKAYANOへ在庫減算データを送信する', 'kayano-inventory-sync'); ?>
                            </label>
                        </td>
                    </tr>
                    <tr>
                        <th scope="row"><?php esc_html_e('接続テスト', 'kayano-inventory-sync'); ?></th>
                        <td>
                            <button type="button" id="kayano-test-btn" class="button button-secondary"><?php esc_html_e('KAYANOサーバーと接続テストを実行', 'kayano-inventory-sync'); ?></button>
                            <span id="kayano-test-result" style="margin-left: 10px; font-weight: bold;"></span>
                        </td>
                    </tr>
                </table>
                <?php submit_button(__('設定を保存', 'kayano-inventory-sync')); ?>
            </form>

            <hr />

            <h2><?php esc_html_e('KAYANO側へ登録する情報（コピー用）', 'kayano-inventory-sync'); ?></h2>
            <p><?php esc_html_e('KAYANOの管理画面側に以下のWordPressエンドポイントURLを登録してください。', 'kayano-inventory-sync'); ?></p>
            <table class="form-table">
                <tr>
                    <th scope="row"><?php esc_html_e('WordPress側 APIベースURL', 'kayano-inventory-sync'); ?></th>
                    <td>
                        <input type="text" readonly value="<?php echo esc_attr($wp_rest_base); ?>" class="regular-text" onclick="this.select();" />
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('直近の同期ステータス', 'kayano-inventory-sync'); ?></th>
                    <td>
                        <code><?php echo esc_html($last_sync_log); ?></code>
                    </td>
                </tr>
            </table>
        </div>
        <?php
    }
    public function ajax_test_connection() {
        check_ajax_referer('kayano_test_nonce', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('権限がありません。', 'kayano-inventory-sync')]);
        }

        $raw_url  = isset($_POST['url']) ? sanitize_text_field(wp_unslash($_POST['url'])) : '';
        $base_url = rtrim(esc_url_raw($raw_url), '/');
        $token    = isset($_POST['token']) ? sanitize_text_field(wp_unslash($_POST['token'])) : '';

        if (empty($base_url) || empty($token)) {
            wp_send_json_error(['message' => __('URLとトークンを入力してください。', 'kayano-inventory-sync')]);
        }

        $response = wp_remote_get($base_url . '/woocommerce/api/wp-sync/verify/', [
            'headers' => [
                'Authorization'  => 'Bearer ' . $token,
                'X-Kayano-Token' => $token,
                'Accept'         => 'application/json',
            ],
            'timeout' => 15,
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error([
                'message' => sprintf(
                    /* translators: %s: error message */
                    __('接続失敗: %s', 'kayano-inventory-sync'),
                    $response->get_error_message()
                )
            ]);
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code === 200 && !empty($body['valid'])) {
            $raw_plan = $body['plan_name'] ?? '';
            $raw_org  = $body['organization'] ?? '';

            if ($raw_plan === 'Proプラン') {
                $plan = __('Proプラン', 'kayano-inventory-sync');
            } elseif ($raw_plan === '無料プラン' || empty($raw_plan)) {
                $plan = __('無料プラン', 'kayano-inventory-sync');
            } else {
                $plan = $raw_plan;
            }

            $org = str_replace('未設定', __('未設定', 'kayano-inventory-sync'), $raw_org);

            wp_send_json_success([
                'message' => sprintf(
                    /* translators: 1: organization name, 2: plan name */
                    __('接続成功！（組織: %1$s / 現在のプラン: %2$s）', 'kayano-inventory-sync'),
                    esc_html($org),
                    esc_html($plan)
                )
            ]);
        } else {
            $err = $body['error'] ?? sprintf(
                /* translators: 1: HTTP status code, 2: endpoint URL */
                __('トークンが無効か、サーバーが応答しませんでした。（HTTP %1$s / 接続先: %2$s）', 'kayano-inventory-sync'),
                $code,
                $base_url . '/woocommerce/api/wp-sync/verify/'
            );
            wp_send_json_error(['message' => $err]);
        }
    }
}
