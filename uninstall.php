<?php
if (!defined("WP_UNINSTALL_PLUGIN")) {
    exit;
}

$fpos_sf_product_id = (int) get_option("fpos_storefront_placeholder_id", 0);
if ($fpos_sf_product_id > 0 && get_post_type($fpos_sf_product_id) === "product") {
    wp_delete_post($fpos_sf_product_id, true);
}
delete_option("fpos_storefront_placeholder_id");
delete_option("fpos_storefront_settings");
