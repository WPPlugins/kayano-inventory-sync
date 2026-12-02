<?php
if (!defined('ABSPATH')) {
    exit;
}

class Kayano_REST_Endpoints {

    public function __construct() {
        add_action('rest_api_init', [$this, 'register_routes']);
    }

    public function register_routes() {
        register_rest_route('kayano-sync/v1', '/ping', [
            'methods'             => 'GET',
            'callback'            => [$this, 'handle_ping'],
            'permission_callback' => [$this, 'check_woocommerce_permission'],
        ]);

        register_rest_route('kayano-sync/v1', '/stock/bulk', [
            'methods'             => 'POST',
            'callback'            => [$this, 'handle_bulk_stock'],
            'permission_callback' => [$this, 'check_woocommerce_permission'],
        ]);

        register_rest_route('kayano-sync/v1', '/products/bulk', [
            'methods'             => 'POST',
            'callback'            => [$this, 'handle_bulk_products'],
            'permission_callback' => [$this, 'check_woocommerce_permission'],
        ]);

        register_rest_route('kayano-sync/v1', '/products/list', [
            'methods'             => 'GET',
            'callback'            => [$this, 'handle_list_products'],
            'permission_callback' => [$this, 'check_woocommerce_permission'],
        ]);
    }

    public function check_woocommerce_permission() {
        return current_user_can('manage_woocommerce');
    }

    public function handle_ping() {
        return rest_ensure_response([
            'status'      => 'ok',
            'plugin'      => 'KAYANO Inventory Sync',
            'woocommerce' => class_exists('WooCommerce'),
        ]);
    }

    public function handle_bulk_stock($request) {
        $params = $request->get_json_params();
        $items  = $params['items'] ?? [];
        $results = ['updated' => 0, 'not_found' => []];

        foreach ($items as $item) {
            $sku   = sanitize_text_field($item['sku'] ?? '');
            $stock = isset($item['stock']) ? intval($item['stock']) : null;

            if (empty($sku) || $stock === null) {
                continue;
            }

            // 1. 通常のSKUで検索
            $product_id = wc_get_product_id_by_sku($sku);

            // 2. 見つからない場合、仮SKU（WC-12345 または 親SKU-12345）の末尾IDから逆引き
            if (!$product_id) {
                if (preg_match('/^WC-(\d+)$/', $sku, $m)) {
                    $product_id = intval($m);
                } elseif (preg_match('/-(\d+)$/', $sku, $m)) {
                    $candidate_id = intval($m);
                    if (wc_get_product($candidate_id)) {
                        $product_id = $candidate_id;
                    }
                }
            }

            if (!$product_id) {
                $results['not_found'][] = $sku;
                continue;
            }

            $product = wc_get_product($product_id);
            if (!$product) {
                $results['not_found'][] = $sku;
                continue;
            }

            if ($product->is_type('variable')) {
                $product->set_manage_stock(false);
                $product->save();
                continue;
            }
            $product->set_manage_stock(true);
            $product->set_stock_quantity($stock);
            $product->save();
            $results['updated']++;
        }

        return rest_ensure_response($results);
    }

    public function handle_bulk_products($request) {
        require_once ABSPATH . 'wp-admin/includes/media.php';
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $params   = $request->get_json_params();
        $products = $params['products'] ?? [];
        $results  = ['success' => 0, 'errors' => []];

        foreach ($products as $data) {
            $sku = sanitize_text_field($data['sku'] ?? '');
            if (empty($sku)) {
                $results['errors'][] = __('Skipped item with empty SKU', 'kayano-inventory-sync');
                continue;
            }

            try {
                $product_id = wc_get_product_id_by_sku($sku);
                $is_new     = !$product_id;
                $product    = $product_id ? wc_get_product($product_id) : new WC_Product_Simple();

                if ($is_new) {
                    global $wpdb;
                    $lookup_table = $wpdb->prefix . 'wc_product_meta_lookup';
                    // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                    $orphan_id = $wpdb->get_var(
                        $wpdb->prepare(
                            "SELECT product_id FROM {$lookup_table} WHERE sku = %s LIMIT 1",
                            $sku
                        )
                    );
                    if ($orphan_id && !get_post($orphan_id)) {
                        // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
                        $wpdb->delete($lookup_table, ['product_id' => $orphan_id], ['%d']);
                    }

                    $product->set_sku($sku);
                    $product->set_status('publish');
                }

                // 商品名（新規作成時、または name が送信された場合のみ）
                if ($is_new || array_key_exists('name', $data)) {
                    $product->set_name(sanitize_text_field($data['name'] ?? $sku));
                }

                // 金額（新規作成時、または price が送信された場合のみ）
                if ($is_new || array_key_exists('price', $data)) {
                    $price_str = strval($data['price'] ?? '0');
                    $product->set_regular_price($price_str);
                    $product->set_price($price_str);
                }

                // 商品説明（新規作成時、または description が送信された場合のみ）
                if ($is_new || array_key_exists('description', $data)) {
                    $product->set_description(wp_kses_post($data['description'] ?? ''));
                }

                // 在庫数（新規作成時、または stock が送信された場合のみ。ただし親variable商品は在庫追跡OFF）
                if ($product->is_type('variable')) {
                    $product->set_manage_stock(false);
                } elseif ($is_new || array_key_exists('stock', $data)) {
                    $product->set_manage_stock(true);
                    $product->set_stock_quantity(intval($data['stock'] ?? 0));
                }

                // ★ カテゴリー：WooCommerce側に「同じ名前のカテゴリー」がすでに存在する場合のみ紐づける（勝手な新規作成や削除はしない）
                if (!$product->is_type('variation') && !empty($data['category'])) {
                    $cat_name = trim(sanitize_text_field($data['category']));
                    if ($cat_name !== '' && $cat_name !== '未分類' && strtolower($cat_name) !== 'uncategorized') {
                        $term = get_term_by('name', $cat_name, 'product_cat');
                        if ($term && !is_wp_error($term)) {
                            $matched_id = intval($term->term_id);
                            if ($is_new) {
                                $product->set_category_ids([$matched_id]);
                            } else {
                                $existing_ids = array_map('intval', $product->get_category_ids());
                                $default_cat_id = intval(get_option('default_product_cat', 0));
                                $filtered_existing = array_filter($existing_ids, function($id) use ($default_cat_id) {
                                    return $id !== $default_cat_id;
                                });
                                if (!in_array($matched_id, $filtered_existing, true)) {
                                    $filtered_existing[] = $matched_id;
                                }
                                $product->set_category_ids(array_values($filtered_existing));
                            }
                        }
                    }
                }

                // 画像（images キーが含まれ、かつ空でない場合のみ更新）
                if (array_key_exists('images', $data) && is_array($data['images']) && !empty($data['images'])) {
                    $attachment_ids = [];
                    foreach ($data['images'] as $img_url) {
                        $att_id = $this->sideload_image_with_cache(esc_url_raw($img_url));
                        if ($att_id) {
                            $attachment_ids[] = $att_id;
                        }
                    }

                    if (!empty($attachment_ids)) {
                        $product->set_image_id(array_shift($attachment_ids));
                        $product->set_gallery_image_ids($attachment_ids);
                    }
                }

                $product->save();
                $results['success']++;

            } catch (Exception $e) {
                $results['errors'][] = $sku . ': ' . $e->getMessage();
            }
        }

        return rest_ensure_response($results);
    }

    private function sideload_image_with_cache($url) {
        if (empty($url)) {
            return false;
        }

        $existing = get_posts([
            'post_type'   => 'attachment',
            'meta_key'    => '_kayano_source_url',
            'meta_value'  => $url,
            'fields'      => 'ids',
            'numberposts' => 1,
        ]);

        if (!empty($existing)) {
            return $existing[0];
        }

        $attachment_id = media_sideload_image($url, 0, null, 'id');
        if (is_wp_error($attachment_id)) {
            return false;
        }

        update_post_meta($attachment_id, '_kayano_source_url', $url);
        return $attachment_id;
    }

    public function handle_list_products($request) {
        global $wpdb;

        $page     = max(1, intval($request->get_param('page') ?? 1));
        $per_page = min(100, max(1, intval($request->get_param('per_page') ?? 50)));
        $offset   = ($page - 1) * $per_page;

        $product_ids = $wpdb->get_col($wpdb->prepare(
            "SELECT ID FROM {$wpdb->posts}
             WHERE post_type = 'product'
               AND post_status NOT IN ('trash', 'auto-draft')
             ORDER BY ID DESC
             LIMIT %d OFFSET %d",
            $per_page,
            $offset
        ));

        $uam_table = $wpdb->prefix . 'uam_accessgroup_to_object';
        $has_uam_table = ($wpdb->get_var("SHOW TABLES LIKE '{$uam_table}'") === $uam_table);

        $items = [];

        foreach ($product_ids as $prod_id) {
            $product = wc_get_product($prod_id);
            if (!$product) {
                continue;
            }
            $parent_status = $product->get_status();

            // UAM（User Access Manager）で商品自体に制限グループが設定されているか判定
            $is_uam_restricted = false;
            if ($has_uam_table) {
                $uam_count = intval($wpdb->get_var($wpdb->prepare(
                    "SELECT COUNT(*) FROM {$uam_table} WHERE object_id = %d AND object_type IN ('product', 'post')",
                    $product->get_id()
                )));
                if ($uam_count > 0) {
                    $is_uam_restricted = true;
                }
            }

            // カテゴリー一覧の取得
            $cat_rows = $wpdb->get_col($wpdb->prepare(
                "SELECT t.name FROM {$wpdb->terms} t
                 INNER JOIN {$wpdb->term_taxonomy} tt ON t.term_id = tt.term_id
                 INNER JOIN {$wpdb->term_relationships} tr ON tt.term_taxonomy_id = tr.term_taxonomy_id
                 WHERE tr.object_id = %d AND tt.taxonomy = 'product_cat'
                 ORDER BY t.term_id ASC",
                $product->get_id()
            ));

            // カテゴリ自体にUAM制限がかかっているかも確認
            if (!$is_uam_restricted && $has_uam_table) {
                $term_ids = $wpdb->get_col($wpdb->prepare(
                    "SELECT tt.term_id FROM {$wpdb->term_taxonomy} tt
                     INNER JOIN {$wpdb->term_relationships} tr ON tt.term_taxonomy_id = tr.term_taxonomy_id
                     WHERE tr.object_id = %d AND tt.taxonomy = 'product_cat'",
                    $product->get_id()
                ));
                if (!empty($term_ids)) {
                    $in_clause = implode(',', array_map('intval', $term_ids));
                    $term_uam_count = intval($wpdb->get_var(
                        "SELECT COUNT(*) FROM {$uam_table} WHERE object_id IN ({$in_clause}) AND object_type IN ('product_cat', 'term', 'category')"
                    ));
                    if ($term_uam_count > 0) {
                        $is_uam_restricted = true;
                    }
                }
            }

            // ★修正1：配列ではなく先頭の文字列（$cat_rows[0]）をセットして余分なカッコを防止
            $category = '';
            if (!empty($cat_rows)) {
                $category = $cat_rows[0];
                foreach ($cat_rows as $c_name) {
                    if (strpos($c_name, '管理者') !== false || strpos($c_name, '運営者') !== false) {
                        $category = $c_name;
                        break;
                    }
                }
            }

            // 親商品の画像取得
            $parent_images = [];
            $parent_main_id = $product->get_image_id();
            if ($parent_main_id && ($url = wp_get_attachment_url($parent_main_id))) {
                $parent_images[] = $url;
            }
            foreach ($product->get_gallery_image_ids() as $gal_id) {
                if (($url = wp_get_attachment_url($gal_id)) && !in_array($url, $parent_images, true)) {
                    $parent_images[] = $url;
                }
            }

            $parent_sku = $product->get_sku() ?: ('WC-' . $product->get_id());
            $is_variable = $product->is_type('variable');
            $variations_data = [];

            // ★修正2：バリエーション商品の場合、子バリエーションを variations 配列にまとめる
            if ($is_variable) {
                foreach ($product->get_children() as $child_id) {
                    $v = wc_get_product($child_id);
                    if (!$v) {
                        continue;
                    }
                    $v_sku = $v->get_sku() ?: ('WC-' . $product->get_id() . '-' . $v->get_id());

                    // 属性（色・サイズなど）を連想配列で取得
                    $attrs = [];
                    foreach ($v->get_variation_attributes() as $attr_key => $attr_val) {
                        $clean_key = urldecode(str_replace('attribute_', '', $attr_key));
                        if ($attr_val !== '') {
                            // タクソノミー属性（pa_color等）の場合は表示用ラベルを取得
                            if (taxonomy_exists($clean_key)) {
                                $term = get_term_by('slug', $attr_val, $clean_key);
                                $attr_label = wc_attribute_label($clean_key);
                                $attrs[$attr_label] = $term ? $term->name : $attr_val;
                            } else {
                                $attrs[$clean_key] = $attr_val;
                            }
                        }
                    }

                    // バリエーション個別画像（なければ親画像を引き継ぐ）
                    $v_images = [];
                    $v_main_id = $v->get_image_id() ?: $parent_main_id;
                    if ($v_main_id && ($v_url = wp_get_attachment_url($v_main_id))) {
                        $v_images[] = $v_url;
                    }

                    $variations_data[] = [
                        'id'         => $v->get_id(),
                        'sku'        => $v_sku,
                        'permalink'  => get_permalink($v->get_id()),
                        'name'       => $v->get_name(),
                        'price'      => intval($v->get_regular_price() ?: $v->get_price() ?: 0),
                        'stock'      => intval($v->get_stock_quantity() ?? 0),
                        'attributes' => $attrs,
                        'images'     => $v_images,
                    ];
                }
            }

            // 親商品（または単体商品）として1レコード出力し、子は variations に格納する
            $items[] = [
                'id'             => $product->get_id(),
                'type'           => $product->get_type(), // 'simple' または 'variable'
                'sku'            => $parent_sku,
                'permalink'      => get_permalink($product->get_id()),
                'name'           => $product->get_name(),
                'status'         => ($parent_status === 'publish') ? 'publish' : $parent_status,
                'uam_restricted' => $is_uam_restricted,
                'all_categories' => $cat_rows,
                'price'          => intval($product->get_regular_price() ?: $product->get_price() ?: 0),
                'stock'          => intval($product->get_stock_quantity() ?? 0),
                'description'    => $product->get_description(),
                'category'       => $category,
                'images'         => $parent_images,
                'variations'     => $variations_data,
            ];
        }

        return rest_ensure_response([
            'status'   => 'ok',
            'page'     => $page,
            'count'    => count($product_ids),
            'products' => $items,
        ]);
    }
}
