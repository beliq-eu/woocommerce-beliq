# Changelog

## Unreleased

- The invoice carries the order's own figures. Each line's price is its net for the whole quantity, as WooCommerce rounds it under the store's decimals, with the quantity as the price base quantity (BT-149); up to 0.2.5 the plugin divided out a unit price and rounded it half up, so 7 x 8.39 missed the line's 58.76 and Peppol BIS refused it (PEPPOL-EN16931-R120). Each line's rate is the one the order's tax item records; up to 0.2.5 it was read from the current tax settings, or worked out from the amounts (19.06 % for a 19 % line). The VAT at each rate is the order's stored tax, and the totals are exact sums; up to 0.2.5 the plugin computed the tax from the rate, which could miss the shop's by a cent (13.19 against 13.20). Where the order's total differs from the lines and the VAT by a rounding, the difference goes in the rounding amount (BT-114).
- The buyer reference (BT-10) is only the value in the order meta key the merchant names. Up to 0.2.5 an order without it sent `customer-<id>` or the order number, neither of which is a reference the buyer gave. An XRechnung or Peppol BIS order without one now gets no invoice, and the order says which setting to fill.
- An order with no billing company and no billing first or last name gets no invoice. Up to 0.2.5 it went out with the buyer name `Customer`.
- An order gets no invoice, and says why, when a line is below zero (a fee booked as a discount: an invoice line cannot have a negative price), when a line is taxed at more than one rate or under a rate the order holds no tax item for, when a VAT rate on its lines has no tax of the order or the reverse, and when it has more than one VAT rate and the tax at a rate has more decimals than the store's prices, as WooCommerce holds it with "Round tax at subtotal level" on: no figure of the order then states the tax at each rate. The order's figures decide this, not the setting.
- An order whose total differs from its lines and VAT by more than rounding makes, half a minor unit for each line and each VAT rate, gets no invoice, and the order note names the difference. Such a gap is no rounding: a total not recalculated after an edit, for one.
- An order with a tax item from before WooCommerce 3.7, which records no rate, gets no invoice, and the order note names the rate id. Up to 0.2.5 the rate came from the tax settings as they stand now.
- beliq refuses an amount with more than two decimals (a store set to 3 decimals), and a rounding amount on the Basic WL profile, which has no field for one. Up to 0.2.5 the plugin rounded every amount to two decimals and sent no rounding amount, so such an order got an invoice; now beliq refuses it.
- The business-only setting is applied before the order is read for its invoice, so a consumer order it skips is never refused.
- The profile Extended is no longer offered. No Extended invoice from the plugin passed: Factur-X's Extended rules apply BR-CO-25, which needs a due date (BT-9) or payment terms (BT-20) when an amount is due, and the plugin sends neither. A shop that chose Extended gets no ZUGFeRD or Factur-X invoice until it chooses EN 16931 or Basic WL, and the order says so.
- A failure on the order says what beliq answered: its error code, the HTTP status and its message, and for an invoice beliq rejected, the rules it failed, as in `INVALID_INVOICE (HTTP 422): Generated invoice failed validation (BR-CO-25)`. Up to 0.2.5 the order showed the error code and the HTTP status only.
- `Tested up to` is 7.2. Plugin Check, its runtime checks, the plugin's surfaces and its admin paths pass on WordPress 7.2 with WooCommerce 11.3.2, with an empty `debug.log`. `WC tested up to` stays 11.2 until the order-to-invoice smoke runs on WooCommerce 11.3.

## 0.2.5 (2026-12-08)

- A document made again after the stored one was downloaded is a new invoice. It carries the next number, `<order number>-2`, then `-3`, one more than the highest number issued for the order, and it names the invoice it replaces as the preceding invoice reference (BG-3): that invoice's number (BT-25), and its issue date (BT-26) where the plugin recorded one. An order note names the replaced invoice; the plugin does not cancel it. Up to 0.2.4 a regenerate sent the order number again, so a merchant who had sent the first document had two different invoices out under one number. A document made again before its first download keeps its number and sends no new BG-3, since nobody holds it. A document made by 0.2.4 or earlier recorded neither its download nor its issue date: it counts as downloaded, and the BG-3 that names it has no issue date. No standard sets the form `<order number>-<n>`; it extends the order-number series the first document uses.
- The issue date (BT-2) is the day the document is made, in the site's time zone. Up to 0.2.4 it was the day the order was created, for every document of the order. A retry after the site's midnight sends a different date, so beliq does not count it as a repeat of the earlier request: if that one was charged and its answer lost, the retry is charged again.
- The download is named by the invoice number (`invoice-1001-2.xml`). The order number stays the payment reference (BT-83) and the buyer reference fallback (BT-10).
- Each issued number and the issue date its document carried are kept in order meta (`_beliq_invoice_issued`, one row per number), with the time of the stored document's first download (`_beliq_invoice_downloaded_at`). The rows stay when a later document overwrites the earlier one.
- A manual generate, from the beliq box or from WooCommerce's order actions, and a download hold the order's database lock, as an automatic attempt does. A request that finds the order busy does nothing and says so. A status change that finds the order busy makes its first automatic attempt about 5 minutes later, from an Action Scheduler action (hook `beliq_first_invoice`): it finds the stored invoice and stops, or makes its attempt and shows a failure on the order. Up to 0.2.4 a manual generate took no lock, and a status change that found the order busy made no attempt.

## 0.2.4 (2026-11-25)

- Each amount the plugin sends to beliq is written as its shortest decimal (19.99 as 19.99), whatever the host's `serialize_precision`. Up to 0.2.3, on a host with `serialize_precision` set to 17, PHP's `json_encode` wrote 19.99 into the request as 19.989999999999998. The plugin writes each float itself, as `json_encode` writes it at `serialize_precision` -1 (20.00 as 20), and leaves `serialize_precision` as the host set it.

## 0.2.3 (2026-11-23)

- A 429 `DOCUMENT_CEILING_REACHED` is not tried again, the same as `QUOTA_EXCEEDED`. beliq answers it when an account with usage billing reaches its extra-document cap or the ceiling above it, and no wait clears it before the billing window turns, so the three retries only delayed the order note that says why. The beliq SDKs treat it the same way since `@beliq/sdk` 0.7.4 and `beliq` 0.7.2.
- The plugin is named "beliq e-invoicing for WooCommerce", so the WordPress.org directory, which lists plugins for every platform, shows which store it is for. The slug `beliq-e-invoicing` and the text domain stay. The readme tag `factur-x` gives its place to `woocommerce`; `zugferd` covers the same format.
- The readme, the plugin header and the settings screen say that delivery through beliq is in development, next to what the plugin does today: it generates and validates the document and does not send it. Before, they said only that sending stays with the merchant, which read as if beliq would never deliver.

## 0.2.2 (2026-11-08)

- The plugin header's `Plugin URI` is https://docs.beliq.eu/integrations/woocommerce/, the plugin's own page. It was https://beliq.eu, the same as `Author URI`, which the WordPress.org submission form refuses.

## 0.2.1 (2026-11-07)

- The tag `v0.2.1` was pushed on the 0.2.0 commit by mistake, and Packagist does not let a published version change its commit. So 0.2.1 holds the 0.2.0 code, and the `Plugin URI` fix meant for it is in 0.2.2.

## 0.2.0 (2026-11-07)

- An automatic invoice whose first attempt meets a beliq outage is tried again later. The first attempt runs in the status change as before. When beliq cannot be reached or answers that it is unavailable, an Action Scheduler action tries again at about 2, 5, 10, 14, 30 and 60 minutes, or later when beliq's `Retry-After` asks for it. A failure that may have run at beliq (the first attempt's own timeout included) is tried at most 3 times and only within the first 15 minutes, however late the queue runs, and a rejection is not retried. A `Retry-After` beyond the 60-minute slot ends the retries. An outage failure that follows one that may have run still gets the 30 and 60-minute slots, which can cost one more unit if the earlier request was charged and its answer lost. The classes follow the beliq SDKs with two departures, the first attempt's own timeout and TLS failures; see the README's "When beliq is unavailable".
- Every failure of the automatic invoice shows on the order, as an order note and in the beliq box, with the next attempt's time. Before, it went to the WooCommerce log only, and the box said that no invoice had been generated yet.
- A transport failure says where the request stopped (the connection could not be opened, the connect timed out, the request timed out, the connection was lost, TLS), and a beliq error carries the response's `Retry-After`.
- Two status changes of one order at once make one attempt: each automatic attempt holds a database lock for its order.

## 0.1.0 (2026-11-05)

- The readme and the admin screens no longer call the output "compliant". The readme says the plugin helps with e-invoicing obligations but cannot guarantee legal compliance, as WordPress.org plugin guideline 9 requires, and links the dated list of rule sets beliq validates against.
- Totals sum the line nets as emitted. Each line net is rounded once and every sum is taken over the rounded values, so the invoice's line total (BT-106) and each VAT group's taxable amount equal the sum of the lines (BR-CO-10, BR-S-08). WooCommerce stores line nets past two decimals, and rounding their unrounded sum instead could land a cent away, which the validator rejects.
- `/v1/generate` is asked for the document's own media type. The endpoint returns the raw file by default but switches to a JSON envelope carrying the file base64-encoded as soon as the caller ranks `application/json` above the document type, so sharing the `Accept` header the JSON endpoints need would store that envelope in place of every invoice.
- Verified end to end against production `api.beliq.eu` on WordPress 7.1.4 and WooCommerce 11.2.2: 38 of 38 smoke checks, covering German XRechnung, French Peppol BIS, and German ZUGFeRD (hybrid PDF).
- The text domain is `beliq-e-invoicing`, matching the wp.org slug. A domain that does not match the slug is never imported into translate.wordpress.org, so no language pack could ever exist for it.
- beliq calls go through the WordPress HTTP API (`wp_remote_request`) rather than cURL directly, so a site's proxy configuration, `WP_HTTP_BLOCK_EXTERNAL` and the `http_request_args` filters apply to them.
- `Tested up to` is 7.1.
- A Composer install puts the plugin in `wp-content/plugins/woocommerce-beliq`, through `composer/installers` `^2.0`; without it the `wordpress-plugin` type landed in `vendor/`, where WordPress never looks. The site's `composer.json` has to allow that plugin (`config.allow-plugins`). `ext-curl` is only a development requirement now, since the plugin calls beliq through the WordPress HTTP API and only the tests use cURL.
- The Output setting resolves to XML on XRechnung and Peppol BIS. Neither has a hybrid PDF, so the API answered `output=pdf` for them with a 400 on every order. The setting's own label ("PDF (hybrid, where the format supports it)") already said this is what it means.
- Framework-agnostic core: invoice value objects, InvoiceMapper (EN 16931 category derivation, tax grouping, rounding, totals), BeliqClient over a cURL HTTP seam.
- WooCommerce order adapter: maps an order to the normalized invoice shape through a read-only seam, unit-tested without a WordPress runtime.
- Typed plugin settings with defaults and coercion.
- WooCommerce runtime: plugin bootstrap with the WordPress header and HPOS (`custom_order_tables`) compatibility declaration; a `WC_Integration` settings screen; `WcOrderData` / `WcLineData` wrappers over `WC_Order`; the `WooPluginConfigProvider` with `yes` / `no` checkbox coercion and the two order meta-key mappings (buyer VAT, buyer reference).
- Automatic generation on the configured order status, with the failure isolated from the transition; manual generate/regenerate from the order metabox and the WooCommerce order-action dropdown, with regeneration idempotency.
- Protected document storage in the uploads folder with a capability-checked download; i18n text domain and a WordPress.org `readme.txt`; WordPress security and i18n sniffs (PHPCS) in CI.
