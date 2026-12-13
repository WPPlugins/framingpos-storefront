<?php
/**
 * Plugin Name: Framing POS Storefront for WooCommerce
 * Description: Embeds the Framing POS frame designer in your WooCommerce site and sends paid framing orders to Framing POS as work orders and invoices.
 * Version: 1.1.0
 * Requires at least: 6.2
 * Requires PHP: 7.4
 * Requires Plugins: woocommerce
 * Author: Framing POS
 * Author URI: https://framingpos.com
 * License: GPLv2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: framingpos-storefront
 * WC requires at least: 8.0
 */

if (!defined("ABSPATH")) {
    exit;
}

define("FPOS_SF_VERSION", "1.1.0");
define("FPOS_SF_FILE", __FILE__);
define("FPOS_SF_OPTION", "fpos_storefront_settings");
define("FPOS_SF_PRODUCT_OPTION", "fpos_storefront_placeholder_id");
define("FPOS_SF_DEFAULT_URL", "https://framingpos.com");
define("FPOS_SF_MAX_ATTEMPTS", 5);
define("FPOS_SF_TOKEN_MAX_AGE", DAY_IN_SECONDS);
define("FPOS_SF_TOKEN_SKEW", 300);

add_action("before_woocommerce_init", function () {
    if (class_exists("\\Automattic\\WooCommerce\\Utilities\\FeaturesUtil")) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility("custom_order_tables", FPOS_SF_FILE, true);
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility("cart_checkout_blocks", FPOS_SF_FILE, true);
    }
});

function fpos_sf_settings() {
    $stored = get_option(FPOS_SF_OPTION, []);
    $stored = is_array($stored) ? $stored : [];
    return [
        "fpos_url" => untrailingslashit((string) ($stored["fpos_url"] ?? "")),
        "slug" => (string) ($stored["slug"] ?? ""),
        "key" => (string) ($stored["key"] ?? ""),
        "designer_url" => (string) ($stored["designer_url"] ?? "")
    ];
}

function fpos_sf_save_settings($changes) {
    $stored = get_option(FPOS_SF_OPTION, []);
    $stored = is_array($stored) ? $stored : [];
    update_option(FPOS_SF_OPTION, array_merge($stored, $changes), false);
}

function fpos_sf_b64url_decode($data) {
    $decoded = base64_decode(strtr((string) $data, "-_", "+/"), true);
    return $decoded === false ? null : $decoded;
}

function fpos_sf_b64url_encode($data) {
    return rtrim(strtr(base64_encode($data), "+/", "-_"), "=");
}

function fpos_sf_verify($token, $secret) {
    if (!is_string($token) || $secret === "" || substr_count($token, ".") !== 1) {
        return null;
    }
    [$body, $signature] = explode(".", $token);
    if (!hash_equals(fpos_sf_b64url_encode(hash_hmac("sha256", $body, $secret, true)), $signature)) {
        return null;
    }
    $payload = json_decode((string) fpos_sf_b64url_decode($body), true);
    return is_array($payload) ? $payload : null;
}

function fpos_sf_validate_token($token) {
    $settings = fpos_sf_settings();
    $payload = fpos_sf_verify($token, $settings["key"]);
    if (!is_array($payload) || $settings["slug"] === "" || ($payload["ch"] ?? "") !== "woocommerce" || ($payload["s"] ?? "") !== $settings["slug"]) {
        return null;
    }
    if (!is_numeric($payload["p"] ?? null) || (float) $payload["p"] <= 0) {
        return null;
    }
    $issued = $payload["iat"] ?? null;
    if (!is_numeric($issued) || (int) $issued > time() + FPOS_SF_TOKEN_SKEW || time() - (int) $issued > FPOS_SF_TOKEN_MAX_AGE) {
        return null;
    }
    return $payload;
}

function fpos_sf_summary_lines($payload) {
    $lines = [];
    foreach (is_array($payload["l"] ?? null) ? $payload["l"] : [] as $line) {
        if (is_scalar($line) && trim((string) $line) !== "") {
            $lines[] = sanitize_text_field((string) $line);
        }
    }
    return $lines;
}

function fpos_sf_create_placeholder() {
    if (!class_exists("WC_Product_Simple")) {
        return 0;
    }
    $product = new WC_Product_Simple();
    $product->set_name(__("Custom Frame", "framingpos-storefront"));
    $product->set_status("publish");
    $product->set_catalog_visibility("hidden");
    $product->set_virtual(false);
    $product->set_tax_status("taxable");
    $product->set_regular_price("0");
    $product->set_manage_stock(false);
    $product->set_sold_individually(true);
    $product->set_reviews_allowed(false);
    $product_id = (int) $product->save();
    if ($product_id > 0) {
        update_option(FPOS_SF_PRODUCT_OPTION, $product_id, false);
    }
    return $product_id;
}

function fpos_sf_stored_placeholder_id() {
    $product_id = (int) get_option(FPOS_SF_PRODUCT_OPTION, 0);
    return $product_id > 0 && get_post_status($product_id) === "publish" ? $product_id : 0;
}

function fpos_sf_placeholder_id() {
    $product_id = fpos_sf_stored_placeholder_id();
    return $product_id > 0 ? $product_id : fpos_sf_create_placeholder();
}

function fpos_sf_adding($set = null) {
    static $adding = false;
    if ($set !== null) {
        $adding = (bool) $set;
    }
    return $adding;
}

function fpos_sf_is_frame_line($cart_item) {
    $product_id = (int) get_option(FPOS_SF_PRODUCT_OPTION, 0);
    return !empty($cart_item["fpos_token"]) || ($product_id > 0 && (int) ($cart_item["product_id"] ?? 0) === $product_id);
}

function fpos_sf_line_is_valid($cart_item) {
    $payload = fpos_sf_validate_token((string) ($cart_item["fpos_token"] ?? ""));
    if ($payload === null || !isset($cart_item["fpos_price"])) {
        return null;
    }
    return wc_format_decimal($cart_item["fpos_price"], 2) === wc_format_decimal($payload["p"], 2) ? $payload : null;
}

function fpos_sf_apply_prices($cart) {
    if (is_admin() && !wp_doing_ajax()) {
        return;
    }
    $contents = $cart->get_cart();
    $removed = false;
    foreach ($contents as $key => $cart_item) {
        if (!fpos_sf_is_frame_line($cart_item)) {
            continue;
        }
        $payload = fpos_sf_line_is_valid($cart_item);
        if ($payload === null) {
            unset($contents[$key]);
            $removed = true;
            continue;
        }
        $price = (float) wc_format_decimal($payload["p"], 2);
        if ((float) $cart_item["data"]->get_price("edit") !== $price) {
            $cart_item["data"]->set_price($price);
        }
    }
    if ($removed) {
        $cart->set_cart_contents($contents);
        if (function_exists("wc_add_notice")) {
            wc_add_notice(__("A frame in your cart is no longer valid and was removed. Please design it again.", "framingpos-storefront"), "error");
        }
    }
}
add_action("woocommerce_before_calculate_totals", "fpos_sf_apply_prices", 20);

function fpos_sf_cart_add($cart, $token, $previous_token) {
    $payload = fpos_sf_validate_token($token);
    if ($payload === null) {
        return ["ok" => false, "status" => 400];
    }
    $summary = fpos_sf_summary_lines($payload);
    $line_data = [
        "fpos_token" => $token,
        "fpos_summary" => $summary,
        "fpos_price" => wc_format_decimal($payload["p"], 2),
        "fpos_title" => sanitize_text_field((string) ($payload["t"] ?? ""))
    ];

    if ($previous_token !== "") {
        $contents = $cart->get_cart();
        foreach ($contents as $key => $cart_item) {
            if (($cart_item["fpos_token"] ?? "") === $previous_token) {
                $contents[$key] = array_merge($cart_item, $line_data);
                $cart->set_cart_contents($contents);
                $cart->calculate_totals();
                return ["ok" => true, "updated" => true];
            }
        }
    }

    $product_id = fpos_sf_placeholder_id();
    if ($product_id <= 0) {
        return ["ok" => false, "status" => 500];
    }
    fpos_sf_adding(true);
    $added = $cart->add_to_cart($product_id, 1, 0, [], array_merge($line_data, ["fpos_key" => wp_generate_uuid4()]));
    fpos_sf_adding(false);
    return $added ? ["ok" => true, "updated" => false] : ["ok" => false, "status" => 500];
}

function fpos_sf_ajax_add_to_cart() {
    check_ajax_referer("fpos_sf_cart", "nonce");
    if (!function_exists("WC") || WC()->cart === null) {
        wp_send_json_error(["message" => __("The cart is not available.", "framingpos-storefront")], 500);
    }
    $token = sanitize_text_field(wp_unslash($_POST["token"] ?? ""));
    $previous_token = sanitize_text_field(wp_unslash($_POST["previous_token"] ?? ""));
    $result = fpos_sf_cart_add(WC()->cart, $token, $previous_token);
    if (!$result["ok"]) {
        wp_send_json_error(["message" => __("This frame could not be added. Please try again.", "framingpos-storefront")], $result["status"]);
    }
    wp_send_json_success(["cart_url" => wc_get_cart_url(), "updated" => $result["updated"]]);
}
add_action("wp_ajax_fpos_sf_add_to_cart", "fpos_sf_ajax_add_to_cart");
add_action("wp_ajax_nopriv_fpos_sf_add_to_cart", "fpos_sf_ajax_add_to_cart");

add_filter("woocommerce_add_to_cart_validation", function ($passed, $product_id) {
    return (int) $product_id === fpos_sf_stored_placeholder_id() && !fpos_sf_adding() ? false : $passed;
}, 10, 2);

add_action("woocommerce_store_api_validate_add_to_cart", function ($product) {
    if ($product instanceof WC_Product && $product->get_id() === fpos_sf_stored_placeholder_id() && !fpos_sf_adding()) {
        throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException("fpos_sf_direct_add", esc_html__("This item can only be added from the frame designer.", "framingpos-storefront"), 400);
    }
});

add_action("woocommerce_store_api_validate_cart_item", function ($product, $cart_item) {
    if (is_array($cart_item) && fpos_sf_is_frame_line($cart_item) && fpos_sf_line_is_valid($cart_item) === null) {
        throw new \Automattic\WooCommerce\StoreApi\Exceptions\RouteException("fpos_sf_invalid_frame", esc_html__("A frame in your cart is no longer valid. Please design it again.", "framingpos-storefront"), 400);
    }
}, 10, 2);

add_filter("woocommerce_is_purchasable", function ($purchasable, $product) {
    return $product instanceof WC_Product && $product->get_id() === (int) get_option(FPOS_SF_PRODUCT_OPTION, 0) ? true : $purchasable;
}, 10, 2);

add_filter("woocommerce_get_price_html", function ($price_html, $product) {
    return $product instanceof WC_Product && $product->get_id() === (int) get_option(FPOS_SF_PRODUCT_OPTION, 0) ? "" : $price_html;
}, 10, 2);

add_filter("wp_sitemaps_posts_query_args", function ($args, $post_type) {
    if ($post_type === "product") {
        $args["post__not_in"] = array_merge(is_array($args["post__not_in"] ?? null) ? $args["post__not_in"] : [], [(int) get_option(FPOS_SF_PRODUCT_OPTION, 0)]);
    }
    return $args;
}, 10, 2);

add_action("template_redirect", function () {
    $product_id = (int) get_option(FPOS_SF_PRODUCT_OPTION, 0);
    if ($product_id > 0 && is_singular("product") && (int) get_queried_object_id() === $product_id) {
        wp_safe_redirect(home_url("/"));
        exit;
    }
});

add_filter("woocommerce_get_item_data", function ($item_data, $cart_item) {
    foreach (is_array($cart_item["fpos_summary"] ?? null) ? $cart_item["fpos_summary"] : [] as $line) {
        $parts = explode(": ", (string) $line, 2);
        $item_data[] = count($parts) === 2 ? ["key" => $parts[0], "value" => $parts[1]] : ["key" => __("Framing", "framingpos-storefront"), "value" => (string) $line];
    }
    return $item_data;
}, 10, 2);

add_action("woocommerce_checkout_create_order_line_item", function ($item, $cart_item_key, $values) {
    if (empty($values["fpos_token"])) {
        return;
    }
    $item->add_meta_data("_fpos_token", $values["fpos_token"], true);
    $item->add_meta_data("_fpos_price", (string) ($values["fpos_price"] ?? ""), true);
    if (!empty($values["fpos_title"])) {
        $item->set_name($values["fpos_title"]);
    }
    foreach (is_array($values["fpos_summary"] ?? null) ? $values["fpos_summary"] : [] as $line) {
        $parts = explode(": ", (string) $line, 2);
        $item->add_meta_data(count($parts) === 2 ? $parts[0] : __("Framing", "framingpos-storefront"), count($parts) === 2 ? $parts[1] : (string) $line);
    }
}, 10, 3);

function fpos_sf_order_has_frames($order) {
    foreach ($order->get_items() as $item) {
        if ($item->get_meta("_fpos_token")) {
            return true;
        }
    }
    return false;
}

function fpos_sf_push_order($order_id, $attempt = 1) {
    $order = wc_get_order($order_id);
    $settings = fpos_sf_settings();
    if (!$order || $order->get_meta("_fpos_invoice_id") !== "" || $settings["fpos_url"] === "" || $settings["key"] === "") {
        return;
    }

    $items = [];
    foreach ($order->get_items() as $item) {
        $token = $item->get_meta("_fpos_token");
        if (!$token) {
            continue;
        }
        $items[] = [
            "token" => $token,
            "quantity" => $item->get_quantity(),
            "product_id" => (string) $item->get_product_id(),
            "paid" => wc_format_decimal((float) $item->get_total() + (float) $item->get_total_tax(), 2),
            "paid_pre_tax" => wc_format_decimal((float) $item->get_total(), 2)
        ];
    }
    if (empty($items)) {
        return;
    }

    $body = wp_json_encode([
        "order_id" => (string) $order->get_id(),
        "order_number" => (string) $order->get_order_number(),
        "edit_url" => $order->get_edit_order_url(),
        "currency" => $order->get_currency(),
        "customer" => [
            "name" => trim($order->get_billing_first_name() . " " . $order->get_billing_last_name()),
            "email" => $order->get_billing_email(),
            "phone" => $order->get_billing_phone()
        ],
        "payment" => [
            "transaction_id" => (string) $order->get_transaction_id(),
            "paid" => $order->get_payment_method() !== "cod",
            "method" => (string) $order->get_payment_method(),
            "method_title" => (string) $order->get_payment_method_title(),
            "total" => wc_format_decimal($order->get_total(), 2)
        ],
        "shipping" => [
            "total" => wc_format_decimal((float) $order->get_shipping_total(), 2),
            "tax" => wc_format_decimal((float) $order->get_shipping_tax(), 2)
        ],
        "items" => $items
    ]);
    $response = wp_remote_post($settings["fpos_url"] . "/wp-json/webhook/v1/woocommerce-order-paid", [
        "timeout" => 30,
        "headers" => [
            "Content-Type" => "application/json",
            "X-FPOS-Storefront" => $settings["slug"],
            "X-FPOS-Signature" => base64_encode(hash_hmac("sha256", $body, $settings["key"], true))
        ],
        "body" => $body
    ]);
    $code = is_wp_error($response) ? 0 : (int) wp_remote_retrieve_response_code($response);
    $result = $code === 0 ? null : json_decode(wp_remote_retrieve_body($response), true);

    if ($code === 200 && !empty($result["success"]) && is_array($result["links"] ?? null)) {
        $links = $result["links"];
        $work_orders = is_array($links["work_orders"] ?? null) ? $links["work_orders"] : [];
        $order->update_meta_data("_fpos_invoice_id", (string) ($links["invoice_id"] ?? ""));
        $order->update_meta_data("_fpos_invoice_url", esc_url_raw((string) ($links["invoice_url"] ?? "")));
        $order->update_meta_data("_fpos_work_orders", $work_orders);
        $note = "Framing POS invoice #" . esc_html((string) ($links["invoice_id"] ?? "")) . ": " . esc_url((string) ($links["invoice_url"] ?? ""));
        foreach ($work_orders as $work_order) {
            $note .= "<br>Framing POS work order #" . esc_html((string) ($work_order["id"] ?? "")) . ": " . esc_url((string) ($work_order["url"] ?? ""));
        }
        $order->add_order_note($note);
        $order->save();
        return;
    }

    if (in_array($code, [400, 401, 404, 422], true)) {
        $order->add_order_note(__("Framing POS could not import this order. Please enter it in Framing POS manually.", "framingpos-storefront") . " HTTP " . (int) $code);
        return;
    }
    if ($attempt < FPOS_SF_MAX_ATTEMPTS && function_exists("as_schedule_single_action")) {
        as_schedule_single_action(time() + 300 * $attempt, "fpos_sf_retry_push", [$order_id, $attempt + 1], "fpos-storefront");
        return;
    }
    $order->add_order_note(__("Framing POS did not receive this order after several attempts. Please enter it in Framing POS manually.", "framingpos-storefront"));
}
add_action("fpos_sf_retry_push", "fpos_sf_push_order", 10, 2);

function fpos_sf_queue_push($order_id) {
    $order = wc_get_order($order_id);
    if (!$order || $order->get_meta("_fpos_invoice_id") !== "" || !fpos_sf_order_has_frames($order)) {
        return;
    }
    if (!function_exists("as_enqueue_async_action")) {
        fpos_sf_push_order((int) $order_id);
        return;
    }
    if (function_exists("as_has_scheduled_action") && as_has_scheduled_action("fpos_sf_retry_push", [(int) $order_id, 1], "fpos-storefront")) {
        return;
    }
    as_enqueue_async_action("fpos_sf_retry_push", [(int) $order_id, 1], "fpos-storefront");
}

add_action("woocommerce_payment_complete", "fpos_sf_queue_push");

add_action("woocommerce_order_status_changed", function ($order_id, $from, $to) {
    if (in_array($to, ["processing", "completed"], true)) {
        fpos_sf_queue_push($order_id);
    }
}, 10, 3);

function fpos_sf_order_links_html($order, $for_customer) {
    $work_orders = $order->get_meta("_fpos_work_orders");
    if (!is_array($work_orders) || empty($work_orders)) {
        return "";
    }
    $settings = fpos_sf_settings();
    $html = "";
    if (!$for_customer) {
        $html .= '<p><a href="' . esc_url($order->get_meta("_fpos_invoice_url")) . '" target="_blank" rel="noopener">' . esc_html(__("Framing POS invoice", "framingpos-storefront") . " #" . $order->get_meta("_fpos_invoice_id")) . '</a></p>';
    }
    foreach ($work_orders as $work_order) {
        if (!is_array($work_order)) {
            continue;
        }
        if (!$for_customer) {
            $html .= '<p><a href="' . esc_url($work_order["url"] ?? "") . '" target="_blank" rel="noopener">' . esc_html(__("Framing POS work order", "framingpos-storefront") . " #" . (string) ($work_order["id"] ?? "")) . '</a></p>';
            continue;
        }
        $query = [];
        parse_str((string) wp_parse_url((string) ($work_order["reorder_url"] ?? ""), PHP_URL_QUERY), $query);
        if ($settings["designer_url"] !== "" && !empty($query["reorder"])) {
            $html .= '<p><a href="' . esc_url(add_query_arg("fpos_reorder", rawurlencode((string) $query["reorder"]), $settings["designer_url"])) . '">' . esc_html__("Order this framing again", "framingpos-storefront") . '</a></p>';
        }
    }
    return $html;
}

add_action("add_meta_boxes", function () {
    $screen = function_exists("wc_get_page_screen_id") ? wc_get_page_screen_id("shop-order") : "shop_order";
    add_meta_box("fpos-storefront-links", "Framing POS", function ($post_or_order) {
        $order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order($post_or_order->ID);
        $html = $order ? fpos_sf_order_links_html($order, false) : "";
        echo $html !== "" ? wp_kses_post($html) : "<p>" . esc_html__("Not sent to Framing POS.", "framingpos-storefront") . "</p>";
    }, $screen, "side");
});

add_action("woocommerce_order_details_after_order_table", function ($order) {
    echo wp_kses_post(fpos_sf_order_links_html($order, true));
});

function fpos_sf_settings_url($args = []) {
    return add_query_arg(array_merge(["page" => "fpos-storefront"], $args), admin_url("admin.php"));
}

add_action("admin_menu", function () {
    add_submenu_page("woocommerce", "Framing POS", "Framing POS", "manage_woocommerce", "fpos-storefront", "fpos_sf_settings_page");
});

add_filter("plugin_action_links_" . plugin_basename(FPOS_SF_FILE), function ($links) {
    array_unshift($links, '<a href="' . esc_url(fpos_sf_settings_url()) . '">' . esc_html__("Settings", "framingpos-storefront") . '</a>');
    return $links;
});

function fpos_sf_require_admin() {
    if (!current_user_can("manage_woocommerce")) {
        wp_die(esc_html__("You do not have permission to do this.", "framingpos-storefront"), "", ["response" => 403]);
    }
}

function fpos_sf_connect_start() {
    fpos_sf_require_admin();
    check_admin_referer("fpos_sf_connect");
    if (strpos(site_url(), "https://") !== 0) {
        wp_safe_redirect(fpos_sf_settings_url(["fpos_status" => "https_required"]));
        exit;
    }
    $settings = fpos_sf_settings();
    $posted = esc_url_raw(sanitize_text_field(wp_unslash($_POST["fpos_url"] ?? "")), ["https"]);
    $fpos_url = untrailingslashit($posted !== "" ? $posted : ($settings["fpos_url"] !== "" ? $settings["fpos_url"] : FPOS_SF_DEFAULT_URL));
    $state = bin2hex(random_bytes(16));
    set_transient("fpos_sf_state_" . get_current_user_id(), ["state" => hash("sha256", $state), "fpos_url" => $fpos_url], 15 * MINUTE_IN_SECONDS);
    $target = add_query_arg([
        "fpos_connect" => "woocommerce",
        "site_url" => untrailingslashit(site_url()),
        "return_url" => admin_url("admin-post.php"),
        "state" => $state
    ], $fpos_url . "/settings/storefront");
    wp_redirect($target);
    exit;
}
add_action("admin_post_fpos_sf_connect_start", "fpos_sf_connect_start");

function fpos_sf_connect_return() {
    fpos_sf_require_admin();
    $state = sanitize_text_field(wp_unslash($_GET["state"] ?? ""));
    $code = sanitize_text_field(wp_unslash($_GET["code"] ?? ""));
    $transient = "fpos_sf_state_" . get_current_user_id();
    $record = get_transient($transient);
    delete_transient($transient);
    $failed = fpos_sf_settings_url(["fpos_status" => "failed"]);
    if (!is_array($record) || !hash_equals((string) ($record["state"] ?? ""), hash("sha256", $state)) || preg_match('/^[0-9a-f]{48}$/', $code) !== 1) {
        wp_safe_redirect($failed);
        exit;
    }

    $response = wp_remote_post($record["fpos_url"] . "/wp-json/webhook/v1/woocommerce-connect-exchange", [
        "timeout" => 20,
        "headers" => ["Content-Type" => "application/json"],
        "body" => wp_json_encode(["code" => $code, "state" => $state, "site_url" => untrailingslashit(site_url())])
    ]);
    $result = is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200 ? null : json_decode(wp_remote_retrieve_body($response), true);
    $slug = is_array($result) ? (string) ($result["slug"] ?? "") : "";
    $key = is_array($result) ? (string) ($result["key"] ?? "") : "";
    if (preg_match('/^[0-9A-Za-z]{12}$/', $slug) !== 1 || preg_match('/^[0-9a-f]{64}$/', $key) !== 1) {
        wp_safe_redirect($failed);
        exit;
    }

    fpos_sf_save_settings(["fpos_url" => $record["fpos_url"], "slug" => $slug, "key" => $key]);
    wp_safe_redirect(fpos_sf_settings_url(["fpos_status" => "connected"]));
    exit;
}
add_action("admin_post_fpos_sf_connect_return", "fpos_sf_connect_return");

function fpos_sf_save_form() {
    fpos_sf_require_admin();
    check_admin_referer("fpos_sf_save");
    $section = sanitize_key(wp_unslash($_POST["section"] ?? ""));
    if ($section === "designer") {
        fpos_sf_save_settings(["designer_url" => esc_url_raw(sanitize_text_field(wp_unslash($_POST["designer_url"] ?? "")))]);
    } else if ($section === "manual") {
        fpos_sf_save_settings([
            "fpos_url" => esc_url_raw(sanitize_text_field(wp_unslash($_POST["fpos_url"] ?? "")), ["https"]),
            "slug" => preg_replace('/[^0-9A-Za-z]/', '', sanitize_text_field(wp_unslash($_POST["slug"] ?? ""))),
            "key" => preg_replace('/[^0-9a-f]/', '', strtolower(sanitize_text_field(wp_unslash($_POST["key"] ?? ""))))
        ]);
    } else if ($section === "disconnect") {
        fpos_sf_save_settings(["slug" => "", "key" => ""]);
    }
    wp_safe_redirect(fpos_sf_settings_url(["fpos_status" => "saved"]));
    exit;
}
add_action("admin_post_fpos_sf_save", "fpos_sf_save_form");

function fpos_sf_settings_page() {
    fpos_sf_require_admin();
    $settings = fpos_sf_settings();
    $connected = $settings["slug"] !== "" && $settings["key"] !== "" && $settings["fpos_url"] !== "";
    $status = sanitize_key(wp_unslash($_GET["fpos_status"] ?? ""));
    $messages = [
        "connected" => [__("Connected to Framing POS.", "framingpos-storefront"), "success"],
        "saved" => [__("Saved.", "framingpos-storefront"), "success"],
        "failed" => [__("The connection could not be completed. Please try again.", "framingpos-storefront"), "error"],
        "https_required" => [__("Your site must use HTTPS to connect to Framing POS.", "framingpos-storefront"), "error"]
    ];
    ?>
    <div class="wrap">
        <h1><?php esc_html_e("Framing POS Storefront", "framingpos-storefront"); ?></h1>
        <?php if (isset($messages[$status])) : ?>
            <div class="notice notice-<?php echo esc_attr($messages[$status][1]); ?>"><p><?php echo esc_html($messages[$status][0]); ?></p></div>
        <?php endif; ?>
        <p><?php esc_html_e("Put the shortcode [framingpos_storefront] on the page where customers design their frame.", "framingpos-storefront"); ?></p>

        <h2><?php esc_html_e("Connection", "framingpos-storefront"); ?></h2>
        <p>
            <?php
            if ($connected) {
                echo esc_html(__("Connected to", "framingpos-storefront") . " " . $settings["fpos_url"]);
            } else {
                esc_html_e("Not connected.", "framingpos-storefront");
            }
            ?>
        </p>
        <form method="post" action="<?php echo esc_url(admin_url("admin-post.php")); ?>">
            <input type="hidden" name="action" value="fpos_sf_connect_start">
            <?php wp_nonce_field("fpos_sf_connect"); ?>
            <p class="description"><?php esc_html_e("You will be sent to Framing POS to confirm. Sign in there as the shop owner.", "framingpos-storefront"); ?></p>
            <p><button class="button button-primary" type="submit"><?php echo $connected ? esc_html__("Reconnect to Framing POS", "framingpos-storefront") : esc_html__("Connect to Framing POS", "framingpos-storefront"); ?></button></p>
        </form>

        <h2><?php esc_html_e("Designer page", "framingpos-storefront"); ?></h2>
        <form method="post" action="<?php echo esc_url(admin_url("admin-post.php")); ?>">
            <input type="hidden" name="action" value="fpos_sf_save">
            <input type="hidden" name="section" value="designer">
            <?php wp_nonce_field("fpos_sf_save"); ?>
            <table class="form-table">
                <tr>
                    <th><label for="designer_url"><?php esc_html_e("Designer page address", "framingpos-storefront"); ?></label></th>
                    <td>
                        <input class="regular-text" id="designer_url" name="designer_url" value="<?php echo esc_attr($settings["designer_url"]); ?>" placeholder="https://yourshop.com/design-your-frame">
                        <p class="description"><?php esc_html_e("Used for the Order this framing again link on customer orders.", "framingpos-storefront"); ?></p>
                    </td>
                </tr>
            </table>
            <p><button class="button" type="submit"><?php esc_html_e("Save", "framingpos-storefront"); ?></button></p>
        </form>

        <details>
            <summary><?php esc_html_e("Advanced: enter the connection details by hand", "framingpos-storefront"); ?></summary>
            <form method="post" action="<?php echo esc_url(admin_url("admin-post.php")); ?>">
                <input type="hidden" name="action" value="fpos_sf_save">
                <input type="hidden" name="section" value="manual">
                <?php wp_nonce_field("fpos_sf_save"); ?>
                <table class="form-table">
                    <tr><th><label for="fpos_url"><?php esc_html_e("Framing POS address", "framingpos-storefront"); ?></label></th><td><input class="regular-text" id="fpos_url" name="fpos_url" value="<?php echo esc_attr($settings["fpos_url"]); ?>" placeholder="<?php echo esc_attr(FPOS_SF_DEFAULT_URL); ?>"></td></tr>
                    <tr><th><label for="slug"><?php esc_html_e("Storefront code", "framingpos-storefront"); ?></label></th><td><input class="regular-text" id="slug" name="slug" value="<?php echo esc_attr($settings["slug"]); ?>"></td></tr>
                    <tr><th><label for="key"><?php esc_html_e("Connector key", "framingpos-storefront"); ?></label></th><td><input class="regular-text" id="key" name="key" type="password" autocomplete="new-password" value="<?php echo esc_attr($settings["key"]); ?>"></td></tr>
                </table>
                <p><button class="button" type="submit"><?php esc_html_e("Save connection details", "framingpos-storefront"); ?></button></p>
            </form>
            <?php if ($connected) : ?>
                <form method="post" action="<?php echo esc_url(admin_url("admin-post.php")); ?>">
                    <input type="hidden" name="action" value="fpos_sf_save">
                    <input type="hidden" name="section" value="disconnect">
                    <?php wp_nonce_field("fpos_sf_save"); ?>
                    <p><button class="button" type="submit"><?php esc_html_e("Disconnect", "framingpos-storefront"); ?></button></p>
                </form>
            <?php endif; ?>
        </details>
    </div>
    <?php
}

add_shortcode("framingpos_storefront", function () {
    $settings = fpos_sf_settings();
    if ($settings["fpos_url"] === "" || $settings["slug"] === "") {
        return "";
    }
    $parts = wp_parse_url($settings["fpos_url"]);
    $origin = is_array($parts) && !empty($parts["host"]) ? ($parts["scheme"] ?? "https") . "://" . $parts["host"] . (isset($parts["port"]) ? ":" . $parts["port"] : "") : "";
    $src = $settings["fpos_url"] . "/merchants/" . rawurlencode($settings["slug"]) . "?channel=woocommerce";
    if (function_exists("wc_prices_include_tax") && wc_prices_include_tax()) {
        $src .= "&tax_included=1";
    }
    if (!empty($_GET["fpos_reorder"])) {
        $src .= "&reorder=" . rawurlencode(sanitize_text_field(wp_unslash($_GET["fpos_reorder"])));
    }

    wp_register_script("fpos-storefront", false, [], FPOS_SF_VERSION, true);
    wp_enqueue_script("fpos-storefront");
    wp_add_inline_script("fpos-storefront", "window.fposStorefront = " . wp_json_encode([
        "origin" => $origin,
        "ajax" => admin_url("admin-ajax.php"),
        "nonce" => wp_create_nonce("fpos_sf_cart"),
        "cart" => wc_get_cart_url(),
        "i18n" => [
            "updating" => __("Updating your cart...", "framingpos-storefront"),
            "added" => __("Your frame is in the cart. View cart", "framingpos-storefront"),
            "updated" => __("Your cart item was updated. View cart", "framingpos-storefront"),
            "failed" => __("Could not add the frame to the cart.", "framingpos-storefront")
        ]
    ]) . ";\n" . <<<'JS'
(function () {
    var status = document.getElementById("fpos-storefront-status");
    var frame = document.getElementById("fpos-storefront-frame");
    var config = window.fposStorefront;
    function reply(message) {
        if (frame && frame.contentWindow) {
            frame.contentWindow.postMessage(Object.assign({ source: "framingpos-host", type: "cart-result" }, message), config.origin);
        }
    }
    function show(text) {
        status.textContent = text;
        status.style.display = text ? "block" : "none";
    }
    window.addEventListener("message", function (event) {
        var data = event.data;
        if (!status || event.origin !== config.origin || !frame || event.source !== frame.contentWindow || !data || data.source !== "framingpos" || data.channel !== "woocommerce" || !data.token) {
            return;
        }
        var body = new URLSearchParams();
        body.append("action", "fpos_sf_add_to_cart");
        body.append("nonce", config.nonce);
        body.append("token", data.token);
        body.append("previous_token", data.type === "update-cart-item" && data.previous_token ? data.previous_token : "");
        show(config.i18n.updating);
        fetch(config.ajax, { method: "POST", credentials: "same-origin", body: body })
            .then(function (response) { return response.json(); })
            .then(function (result) {
                if (result && result.success) {
                    var updated = !!(result.data && result.data.updated);
                    show("");
                    var link = document.createElement("a");
                    link.href = config.cart;
                    link.style.color = "inherit";
                    link.textContent = updated ? config.i18n.updated : config.i18n.added;
                    status.appendChild(link);
                    status.style.display = "block";
                    reply({ ok: true, updated: updated, cart_url: config.cart });
                } else {
                    var message = (result && result.data && result.data.message) || config.i18n.failed;
                    show(message);
                    reply({ ok: false, message: message });
                }
            })
            .catch(function () {
                show(config.i18n.failed);
                reply({ ok: false, message: config.i18n.failed });
            });
    });
})();
JS
    );

    return '<div class="fpos-storefront"><p id="fpos-storefront-status" style="display:none;margin:0 0 12px;padding:12px 16px;border-left:4px solid #0060b9;background:#eef5fc;color:#1d2327;font-size:15px"></p><iframe id="fpos-storefront-frame" title="' . esc_attr__("Frame designer", "framingpos-storefront") . '" src="' . esc_url($src) . '" style="width:100%;min-height:1700px;border:0" loading="lazy"></iframe></div>';
});

register_activation_hook(__FILE__, function () {
    wp_clear_scheduled_hook("fpos_sf_cleanup");
    if (fpos_sf_stored_placeholder_id() === 0) {
        fpos_sf_create_placeholder();
    }
});
