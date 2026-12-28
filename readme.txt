=== beliq e-invoicing for WooCommerce ===
Contributors: beliq
Tags: e-invoicing, xrechnung, zugferd, peppol, woocommerce
Requires at least: 6.5
Tested up to: 7.2
Requires PHP: 8.2
Stable tag: 0.2.5
License: MIT
License URI: https://opensource.org/licenses/MIT

Turn WooCommerce orders into validated EN 16931 e-invoices (XRechnung, ZUGFeRD, Factur-X, Peppol BIS). Delivery through beliq is in development.

== Description ==

beliq e-invoicing for WooCommerce turns a WooCommerce order into a structured EN 16931 electronic invoice using the beliq API. When an order reaches the status you choose, the plugin maps the order onto invoice semantics, calls beliq to produce the document, validates it against the business rules, and stores it with the order for download.

beliq does five things with an e-invoice: generate, validate, parse, convert and deliver (in development). This plugin runs the first two: it generates and validates the document and stores it with the order. It does not send, file, or archive it. Until delivery through beliq is available, Peppol transmission, e-mail delivery, and tax-authority reporting stay with you.

beliq validates every document against the EN 16931 business rules and the rules of the chosen format before it returns it. That helps you meet e-invoicing obligations, but no plugin can guarantee legal compliance: whether your invoices meet the rules that apply to your business stays your responsibility. The rule sets beliq validates against, with their versions and dates, are listed at https://docs.beliq.eu/compliance/validation-artifacts/.

Supported output formats:

* XRechnung (XML)
* ZUGFeRD / Factur-X (hybrid PDF)
* Peppol BIS Billing (XML)

Features:

* Automatic generation when an order becomes processing or completed. When beliq cannot be reached or is unavailable, the plugin tries again later, for up to about an hour, and shows each failure on the order.
* A business-only default: generate only when the buyer looks like a business (VAT ID or company), or widen it to every order.
* Seller legal details, payment account, and VAT category for zero-rated lines, all configurable.
* Reads a buyer VAT ID and a buyer reference (for example a Leitweg-ID) from order meta keys you name, so data another plugin stores can flow onto the invoice. XRechnung and Peppol BIS orders without a buyer reference get no invoice.
* Sends the order's own figures: each line's net as WooCommerce rounds it, the order's own VAT rates and tax, and its total. The plugin rounds nothing. An order it cannot state that way, such as one with no buyer name or a line below zero, gets no invoice, and the order note says why (after "Generate now", the log does). The profile Extended is not offered, since the plugin sends no due date or payment terms, which its rules need. beliq refuses an amount with more than two decimals, and a rounding amount on the Basic WL profile.
* Manual generate and regenerate from the order screen, with a capability-checked download.
* High-Performance Order Storage (HPOS) compatible.

A beliq API key is required. The free tier is enough to evaluate the plugin.

== External services ==

This plugin connects to the beliq API at https://api.beliq.eu, a third-party service operated by beliq, to generate and validate your e-invoices. The plugin cannot produce a document without it.

When an invoice is generated (automatically when an order reaches the status you configure, again later from a scheduled action when that attempt could not reach beliq or beliq was unavailable, or manually from the order screen), the plugin sends that order's invoice data to the beliq API: the seller details you configure, the buyer's billing details and VAT ID, the order line items, and the amounts and taxes. The request is authenticated with your beliq API key. beliq returns the generated document, which the plugin stores with the order. No data is sent to beliq at any other time, and nothing is sent to any other service.

For how beliq handles this data, see the beliq Terms of Service at https://beliq.eu/legal/terms-of-service/ and the Privacy Policy at https://beliq.eu/legal/privacy-policy/.

== Installation ==

1. Install and activate WooCommerce.
2. Upload the plugin to wp-content/plugins and activate it, or install it from the plugin directory.
3. Go to WooCommerce > Settings > Integration > beliq e-invoicing.
4. Enter your beliq API key and your seller legal details.
5. Choose the document format and the order status that generation runs on, then enable automatic generation.

== Frequently Asked Questions ==

= Does this send my invoices to my customers? =

Not yet. Delivery through beliq is in development; https://docs.beliq.eu/compliance/scope/ shows what beliq does today and where delivery fits. For now the plugin sends the order's invoice data to the beliq API to generate and validate the document (see External services), and stores the returned document with the order. Delivering it to your customer, filing, and archiving stay with you.

= Do I need a beliq account? =

Yes, you need a beliq API key. The free tier is enough to evaluate the plugin.

= Which orders get an invoice? =

By default, only orders that look like a business purchase (a VAT ID or a company on the billing details). You can widen this to every order in the settings.

= What happens when beliq is unavailable when an order is paid? =

The order's status change goes through as always. The plugin notes the failure on the order and in the beliq box, with what beliq answered, and tries again with Action Scheduler at about 2, 5, 10, 14, 30 and 60 minutes after the first attempt, or later when beliq asks for a longer wait. A failure the order's data causes (beliq rejects the invoice) is not retried, since the same data would fail again; it stays on the order next to the "Generate now" button. A request that may have run at beliq (a lost connection, a timeout of the first attempt, or beliq's engine being unavailable) is retried at most three times, and only within the first 15 minutes: beliq does not charge a repeat of a request it charged in the last 15 minutes (with a key of the same mode, up to 10 repeats), and a repeat after that could be charged again. An outage that follows such a failure still gets the later attempts, so in that case one more unit can be charged for an invoice that would otherwise not be made.

Action Scheduler runs from WP-Cron, which runs when the site gets a visit. On a quiet shop a later attempt can run late. A real cron job that calls wp-cron.php, or `wp action-scheduler run`, every minute keeps it on time.

= What happens when I regenerate an invoice? =

Regenerating a document that was never downloaded keeps its invoice number. After the first download, a regenerate makes a new invoice with the next number (`<order>-2`, `-3`), dated the day it is made and referencing the invoice it replaces, which you still cancel yourself. An order note names the replaced invoice. A document made by version 0.2.4 or earlier counts as downloaded.

= Where is the document stored? =

In a protected subdirectory of your WordPress uploads folder. It is served only through a capability-checked download on the order screen, never linked publicly.

== Screenshots ==

1. The beliq integration settings under WooCommerce > Settings > Integration: the API key, seller legal details, payment account, and invoice generation options.
2. The beliq e-invoice box on the order screen (highlighted), showing the generation status and a capability-checked download.

== Changelog ==

= 0.2.5 =
* A document made again after the stored one was downloaded is a new invoice: it carries the next number (order number -2, then -3), and names the invoice it replaces as the preceding invoice reference (BG-3). An order note names the replaced invoice; the plugin does not cancel it. A document made again before its first download keeps its number. A document made by 0.2.4 or earlier counts as downloaded.
* The issue date (BT-2) is the day the document is made, in the site's time zone, instead of the day the order was created.
* The download is named by the invoice number. The order number stays the payment reference.
* A manual generate and a download hold the order's lock, as an automatic attempt does. A status change that finds the order busy makes its first automatic attempt about 5 minutes later.

= 0.2.4 =
* Each amount the plugin sends to beliq is written as its shortest decimal (19.99 as 19.99), whatever the host's serialize_precision. Up to 0.2.3, on a host with serialize_precision set to 17, 19.99 went into the request as 19.989999999999998.

= 0.2.3 =
* An automatic invoice refused because the account reached its extra-document ceiling (DOCUMENT_CEILING_REACHED) is not tried again, the same as a spent monthly quota: no wait clears it before the billing window turns.
* The plugin header carries the directory name, beliq e-invoicing for WooCommerce, and says that delivery through beliq is in development.

= 0.2.2 =
* The plugin header's Plugin URI points at the plugin's documentation page instead of the beliq home page, which is the Author URI.

= 0.2.0 =
* An automatic invoice that fails because beliq is unavailable is tried again later with Action Scheduler, at about 2, 5, 10, 14, 30 and 60 minutes, or later when beliq asks for a longer wait. A rejection is not retried.
* Every failure of the automatic invoice shows on the order, as an order note and in the beliq box, with the next attempt's time.
* Two status changes of one order at once make one attempt.

= 0.1.0 =
* Initial release: order-to-EN 16931 mapping, the beliq API client, the settings screen, automatic generation on the configured order status, manual generate/regenerate, protected download, and HPOS compatibility.
