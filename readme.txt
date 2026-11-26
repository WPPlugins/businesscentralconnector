=== Synfynal Connector for Business Central ===
Contributors: synfynal
Tags: business central, dynamics 365, erp, woocommerce, b2b
Requires at least: 6.7
Tested up to: 7.1
Requires PHP: 8.1
Requires Plugins: woocommerce
Stable tag: 2.0.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

B2B price lists from Microsoft Dynamics 365 Business Central in WooCommerce: customer and group prices, quantity tiers and line discounts.

== Description ==

**Synfynal Connector for Business Central** brings your Business Central price lists to your WooCommerce store. Set up customer prices, group prices, quantity tiers and line discounts once, in Microsoft Dynamics 365 Business Central, and every B2B customer sees their own price in the store: on the product page, in the cart and at checkout.

The plugin works together with the [WooCommerce Connector for Business Central](https://marketplace.microsoft.com/en-US/product/PUBID.synfynal%7CAID.woocommerce-connector%7CPAPPID.91445282-543f-41e8-825c-a1186639bb82), Synfynal's app for Business Central, and you need that app to connect the store to Business Central. The app keeps the two in sync: items, prices, stock and customers go from Business Central to the store, and orders come back as sales orders. The plugin adds the pricing, so every customer keeps their own prices on the way.

= B2B price lists from Business Central =

* **Your sales price lists, in the store.** A price list for all customers, one customer, a customer price group or a customer discount group reaches the store as it is in Business Central, and changes follow with the next synchronization.
* **Prices and line discounts.** Prices per item or variant and line discounts per item, variant or item discount group, with minimum quantities, and starting and ending dates per price list.
* **Customer groups follow.** Customer price groups, customer discount groups and item discount groups, and each customer's membership, come from Business Central.
* **Both directions.** A price list created in the store can come back into Business Central, if you want it to.
* **One price, explained.** For every customer the store resolves one price. The **Price preview** screen shows which rule won and why every other rule lost.
* **Orders keep their prices.** A placed order keeps what it was charged; refunds use the captured amounts, never today's rules.
* **Clear checks.** Business Central checks the plugin in every store that synchronizes price lists and tells you what to fix: install it, update it, update WooCommerce, or turn pricing on.

= Also part of the connector =

* **Customer roles from Business Central**, mapped to Business Central customer price and discount groups.
* **Role-based pricing with ELEX WooCommerce Role Based Pricing.**
* **Polylang translations**: product data and categories copied to a product's translations when Business Central updates it.

= What you need =

* WooCommerce 7.9 or later, with price lists needing 8.0.
* The [WooCommerce Connector for Business Central](https://marketplace.microsoft.com/en-US/product/PUBID.synfynal%7CAID.woocommerce-connector%7CPAPPID.91445282-543f-41e8-825c-a1186639bb82) from Microsoft AppSource, with its **B2B Price List Sync** feature, and Business Central's new sales pricing experience turned on. See [synfynal.com/pricing](https://www.synfynal.com/pricing) for the plans.

= Updating from version 1 =

Update the plugin as usual. Everything version 1.2.0 did keeps working, with nothing to set up again. Do not delete version 1 to install this one: deleting version 1 removes the customer roles data that Business Central relies on.

= Compatibility =

* Declares compatibility with WooCommerce **High-Performance Order Storage (HPOS)**.
* Declares compatibility with the WooCommerce **Cart and Checkout Blocks**.

= Privacy =

The plugin sends nothing to any other service. Business Central reads and writes your store through the WooCommerce REST API, with an API key you create.

= Open source =

This plugin is licensed under the GPLv2 or later and contains no paid-gated code. The WooCommerce Connector app in Business Central is a paid subscription.

== Installation ==

1. Install and activate **WooCommerce** 7.9 or later, with price lists needing 8.0.
2. In **Plugins > Add New Plugin**, search for "Synfynal Connector for Business Central", then install and activate it.
3. In **WooCommerce > Settings > Pricing**, make sure **Enable Pricing module** is on.
4. In **WooCommerce > Settings > Advanced > REST API**, create a key with Read/Write permissions for an administrator, and enter it in the webstore setup of the WooCommerce Connector in Business Central. The [setup guide](https://www.synfynal.com/resources/help/set-up-woocommerce-connector) walks you through it.
5. In Business Central, on the **WooCommerce Connector Feature Management** page, turn on **B2B Price List Sync**. In the webstore setup, turn on **Synchronize Price Lists**, and set **Price Lists** under **Push Data to Webstore** to **Mapped Only**. Then choose the price lists to send on the **Webstore Price List Mapping** page.

**Requirements:** WordPress 6.7 or later, PHP 8.1 or later, and WooCommerce 7.9 or later, with price lists needing 8.0.

== Frequently Asked Questions ==

= Which Business Central price lists can go to the store? =

Sales price lists assigned to all customers, one customer, a customer price group or a customer discount group, without a currency, with prices excluding VAT and with lines for items, variants or item discount groups. Business Central tells you when you mark a price list that the store cannot represent, and why.

= Do I need Business Central? =

To synchronize with Business Central, yes: the plugin answers the WooCommerce Connector app in Business Central. The price lists also work on their own: you can create them in wp-admin and they apply on the storefront.

= What does the WooCommerce Connector synchronize? =

Products, variants, categories, attributes, images (with the Image Synchronization feature), prices, customers and coupons go from Business Central to the store. Orders and refunds come back into Business Central as sales documents. One Business Central company can serve several stores. See the [WooCommerce Connector on Microsoft AppSource](https://marketplace.microsoft.com/en-US/product/PUBID.synfynal%7CAID.woocommerce-connector%7CPAPPID.91445282-543f-41e8-825c-a1186639bb82).

= I run version 1. What changes when I update? =

Nothing you need to do. Customer roles, ELEX eligibility and the Polylang sync work as before. Deactivating the plugin no longer deletes the customer roles data, and uninstalling deletes data only when you turn on **Delete data on uninstall** under WooCommerce > Settings > Pricing.

Version 2 needs PHP 8.1 and WordPress 6.7. WordPress lets a store install the update only when it meets both.

= Will it change prices my catalog exports or other plugins read? =

No. Price lists apply on the storefront, the Store API, and the cart and checkout only. The general product REST API, CSV exports, WP-CLI and wp-admin see the stored regular price.

= Can Business Central and my staff both manage price lists? =

Yes. Every price list and rule records whether it was created in wp-admin or through the API, and a change from the API to one your staff created is refused unless it explicitly overrules it.

= Where do I get help? =

The [Synfynal help center](https://www.synfynal.com/resources/help) covers the WooCommerce Connector and this plugin. For questions about the plugin, use the support forum here.

== Screenshots ==

1. Your Microsoft Dynamics 365 Business Central items as products in the store. Name, price and stock come from Business Central, and the SKU is the item number.
2. In Microsoft Dynamics 365 Business Central: the Webstore Item Mapping page of the WooCommerce Connector, where you choose the items a store gets and see what was synchronized. Used with permission from Microsoft.
3. A wholesale customer's order in the store, at their own prices.
4. The same order in Microsoft Dynamics 365 Business Central as a sales order: the customer, the items, the quantities and the prices. Used with permission from Microsoft.
5. A customer created in the store from Microsoft Dynamics 365 Business Central, with the pricing group that matches their customer price group.
6. A product page as a signed-in wholesale customer sees it. With the savings display and quantity pricing on, they see their price beside the regular one, and their quantity prices.
7. Price lists under WooCommerce > Pricing: for everyone, a customer group or one customer.
8. Price preview: the price a customer gets for a product, and why every other rule lost.
9. In Microsoft Dynamics 365 Business Central: the Webstore Price List Mapping page of the WooCommerce Connector, where you choose the price lists each store gets. Used with permission from Microsoft.

== Changelog ==

= 2.0.0 =
* New: B2B price lists and rules for all customers, one customer or a customer group, with quantity tiers, discount classes, date windows, a price preview and a REST API.
* New: Business Central can read the plugin's version and what the store supports, to tell you what to fix.
* Everything 1.2.0 did works as before: customer roles, ELEX discount eligibility and the Polylang sync.
* Changed: the plugin is now called Synfynal Connector for Business Central. Its slug, settings and data stay as they are.
* Changed: deactivating no longer deletes the customer roles data, and uninstalling deletes data only when "Delete data on uninstall" is on.
* Changed: the connector can no longer give a customer a role with admin rights, such as shop manager or editor, or change a user who has them.
* Changed: requires PHP 8.1, WordPress 6.7 and WooCommerce. Price lists need WooCommerce 8.0.

= 1.2.0 =
* The Polylang sync also copies a product's categories to its translations, using each category's translation where one exists.

= 1.1.7 =
* When the WooCommerce Connector updates a product with `should_update`, the product's price, stock and other data are copied to its Polylang translations.

= 1.1.6 =
* Added the `/bccentralconnector/eligible-roles` endpoint to update the roles eligible for ELEX discounts.

= 1.1.5 =
* Added the `/bccentralconnector/user-roles` endpoint to return the store's user roles.
* Added the `/bccentralconnector/ping` endpoint to confirm that the plugin is installed.

= 1.1.4 =
* Added the `elex_discount_eligible` customer metadata to manage eligible users.

= 1.1 =
* Added activation and deactivation hooks to manage the `user_role` metadata.
* Added the plugin action link to the WooCommerce Connector.
* Improved REST API handling for metadata updates.

= 1.0.2 =
* Added a longer description on the plugin page.

= 1.0 =
* Initial release, with extended WooCommerce REST API metadata handling.

== Upgrade Notice ==

= 2.0.0 =
Update in place; do not delete version 1 first, as that removes the customer roles data. Deactivating no longer removes it. Adds B2B price lists. Needs PHP 8.1, WordPress 6.7 and WooCommerce 7.9.
