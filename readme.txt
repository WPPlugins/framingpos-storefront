=== Framing POS Storefront for WooCommerce ===
Contributors: framingpos
Tags: woocommerce, custom framing, picture framing, point of sale, product configurator
Requires at least: 6.2
Tested up to: 7.1
Requires PHP: 7.4
Requires Plugins: woocommerce
Stable tag: 1.1.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Customers design a custom frame on your WooCommerce site and pay at your checkout; paid orders go to Framing POS as a work order and invoice.

== Description ==

Framing POS Storefront for WooCommerce connects your WooCommerce shop to your Framing POS account. It is for picture framing shops that already use Framing POS.

* Shows the Framing POS frame designer on any page with the shortcode `[framingpos_storefront]`.
* Customers add each designed frame to the normal WooCommerce cart. All frames use one hidden "Custom Frame" product, each with its own price and configuration, so no product is created per frame.
* Customers can change a frame in the designer and update that cart line before they check out.
* Your existing WooCommerce checkout, payment methods and tax settings are used. Nothing is replaced.
* After payment, the order is sent to Framing POS. The frame configuration, final price, payment reference (payment method and transaction ID) and links between the WooCommerce order and the Framing POS work order and invoice are kept on both sides.
* Online purchasing is optional per shop. Shops that only want quote requests leave it off in Framing POS.

Prices are calculated by Framing POS and signed. This plugin checks the signature, the shop and the age of every frame again when the cart is calculated, so a price cannot be changed in the browser.

Compatible with High-Performance Order Storage and the Cart and Checkout blocks.

A Framing POS account with the Visualization add-on and the public storefront turned on is required.

== External services ==

This plugin connects to the Framing POS service (https://framingpos.com) operated by Framing POS. The service is required for the plugin to work.

1. Frame designer. The page that contains the `[framingpos_storefront]` shortcode loads the designer from your Framing POS address in an iframe. Your visitor's browser contacts Framing POS when the page is viewed, and the designer sends the visitor's frame choices and price back to the page so it can be added to the cart.

2. Connecting your site. When you press "Connect to Framing POS", your browser is sent to Framing POS with your site address. After you confirm in Framing POS, your site sends a one-time code to Framing POS and receives your storefront code and connector key in return.

3. Paid orders. When a WooCommerce order that contains a designed frame is paid (processing or completed), the plugin sends this to Framing POS: the order ID and number, the order edit link, the currency, the customer's name, email address and phone number, the payment method title, transaction ID and order total, the shipping total and shipping tax, and for each frame the signed frame token, quantity and amount paid. This is used to create the customer, work order, invoice and payment in your Framing POS account. Requests are signed with your connector key.

No data is sent for orders that contain no designed frame, and nothing is sent before you connect the plugin.

Terms of service: https://framingpos.com/terms-of-service
Privacy policy: https://framingpos.com/privacy-policy

== Installation ==

1. Install and activate WooCommerce, then install and activate this plugin.
2. In Framing POS open Settings, Storefront, turn the public storefront on and save.
3. In WordPress open WooCommerce, Framing POS and press "Connect to Framing POS". Sign in to Framing POS if asked and confirm the connection.
4. Create a page, add the shortcode `[framingpos_storefront]` and publish it.
5. Optional: enter that page's address under "Designer page" so customers get an "Order this framing again" link on their orders.

Your site must use HTTPS.

== Frequently Asked Questions ==

= Do I need to create a product? =

No. The plugin creates one hidden product called "Custom Frame" on activation and recreates it if it is deleted. Do not edit its price.

= Can customers change a frame after adding it to the cart? =

Yes. Change the options in the designer and press "Update Cart Item". Only that cart line changes.

= What if the connection button does not work? =

Open "Advanced" on the plugin page and paste the Framing POS address, storefront code and connector key from Framing POS, Settings, Storefront.

= What happens to a frame in a cart for more than 24 hours? =

Frame prices are valid for 24 hours. After that the line is removed from the cart and the customer designs it again.

== Changelog ==

= 1.1.0 =
* Shipping charged at checkout is sent to Framing POS and added to the invoice.

= 1.0.0 =
* One hidden Custom Frame product for all frames.
* Signed prices re-checked in the cart and in block checkout.
* Update a frame in the cart in place.
* Payment reference sent to Framing POS.
* Connect to Framing POS button.
* HPOS and Cart and Checkout blocks compatibility declared.
