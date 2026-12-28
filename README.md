# woocommerce-beliq

A WooCommerce plugin that turns store orders into EN 16931 e-invoices (XRechnung, ZUGFeRD, Factur-X, Peppol BIS) through the [beliq](https://beliq.eu) API. It generates and validates the documents and does not send them. Delivery through beliq is in development; until it is available, sending, filing, and archiving stay with you.

## Status

Version 0.2.5 is on Packagist as [`beliq/woocommerce-beliq`](https://packagist.org/packages/beliq/woocommerce-beliq), built from the tag `v0.2.5`, and in the WordPress.org plugin directory as [beliq e-invoicing for WooCommerce](https://wordpress.org/plugins/beliq-e-invoicing/) (slug `beliq-e-invoicing`) since 2026-11-15. What is built:

- The plugin boots as a WordPress plugin, declares HPOS compatibility, exposes a settings screen under WooCommerce > Settings > Integration, generates a document when an order reaches the configured status, and stores it for a capability-checked download from the order screen.
- The live smoke in `smoke/` drives a real WordPress + WooCommerce store through the whole order-to-document path. On 2026-11-05 it passed 38 of 38 checks against the production beliq API on WordPress 7.1.4 and WooCommerce 11.2.2.
- The official wp.org Plugin Check runs on the distribution in CI (`plugin-check/run.sh --ignore-calendar --with-surfaces`, which fails on any error or warning) and weekly with the calendar-driven check included (`.github/workflows/wporg-currency.yml`). With WooCommerce installed it also runs Plugin Check's runtime checks, drives the admin screens over HTTP with `WP_DEBUG` on, and fails on any line in `debug.log`.

## Install

From the WordPress.org directory: in wp-admin go to Plugins > Add New Plugin, search for "beliq e-invoicing", install and activate it. With WP-CLI:

```
wp plugin install beliq-e-invoicing --activate
```

The directory copy lives in `wp-content/plugins/beliq-e-invoicing/` and updates through WordPress.

With Composer, from the directory that holds your WordPress project's `composer.json`:

```
composer require beliq/woocommerce-beliq
wp plugin activate woocommerce-beliq
```

The package requires `composer/installers`, which puts the plugin in `wp-content/plugins/woocommerce-beliq/`, or wherever the project's `installer-paths` sends `type:wordpress-plugin` (Bedrock uses `web/app/plugins/`). Composer asks once whether to allow the `composer/installers` plugin; allow it, or run `composer config allow-plugins.composer/installers true` first. WooCommerce must be active. The settings are under WooCommerce > Settings > Integration.

The Composer copy and the directory copy sit in different folders, so WordPress lists them as two plugins. To switch, deactivate and delete one before installing the other. The plugin has no uninstall routine, so its settings, order notes and stored invoices stay.

## How it works

- Settings live in a `WC_Integration` (`src/Integration/InvoiceIntegration.php`); `WooPluginConfigProvider` reads them into the typed `PluginConfig`, coercing WooCommerce's `yes` / `no` checkbox values.
- `OrderStatusTrigger` fires on `woocommerce_order_status_changed`; when the order reaches the configured status it hands the order to `InvoiceAttempts`, and it never lets a failure break the transition (errors go to the WooCommerce log, source `beliq`).
- `InvoiceAttempts` (`src/Retry/`) makes the first attempt in the status change and, when beliq cannot be reached or is unavailable, the later ones from an Action Scheduler action (hook `beliq_retry_invoice`, group `beliq`). See "When beliq is unavailable" below.
- `WcOrderData` / `WcLineData` wrap a `WC_Order` behind the `OrderData` / `LineData` seam (line net as `WC_Order::get_line_total()` rounds it, rate from the order's own tax item, the order's stored tax and total, buyer VAT and reference from the configured meta keys), so `WooOrderAdapter` maps against plain data.
- `InvoiceGenerator` applies the business-only gate, maps the order, has `InvoiceNumbering` pick the invoice number, issue date and preceding invoice, calls beliq, and hands the bytes to `DocumentStore`, which writes them to a protected uploads subdirectory and records the location and the number in order meta. See "Invoice numbers and dates" below.
- `OrderMetabox` shows the status and a download button; `OrderActions` serves the capability-checked download and a manual (re)generate, and adds the native WooCommerce order-action entry.

## What the invoice carries

Every amount on the invoice is one the order holds:

- Each line's price is its net for the whole quantity, as WooCommerce rounds it under the store's decimals (`WC_Order::get_line_total()`), with the quantity as the price base quantity (BT-149). WooCommerce stores no unit price, so the plugin divides none out. A coupon is already in each line's net.
- Each line's VAT rate is the one the order's own tax item records, so it stays right after the rate is changed or deleted in the tax settings.
- The VAT at each rate is the order's stored tax. The totals are exact sums of the lines and the VAT. Where the order's total differs from them by a rounding, the difference is the rounding amount (BT-114).
- The buyer reference (BT-10) is the value in the order meta key you name, and nothing else.

The plugin rounds nothing and computes no tax. An order it cannot state this way gets no invoice. On an automatic attempt the order note and the beliq box say why; on "Generate now" the notice points to WooCommerce > Status > Logs (source: beliq), which holds the reason:

- the profile Extended, which the plugin no longer offers: Factur-X's Extended rules need a due date (BT-9) or payment terms (BT-20) when an amount is due (BR-CO-25), and the plugin sends neither;
- no billing company and no billing first or last name;
- XRechnung or Peppol BIS with no buyer reference;
- a line below zero, such as a fee booked as a discount (an invoice line cannot have a negative price);
- a line taxed at more than one rate, or under a tax rate the order holds no tax item for;
- a tax item that records no rate, as tax items made before WooCommerce 3.7 do;
- a VAT rate on the lines with no tax of the order at that rate, or the reverse;
- more than one VAT rate, with the tax at a rate held at more decimals than the store's prices, as WooCommerce holds it with "Rounding: Round tax at subtotal level, instead of rounding per line" on: no figure of the order then states the tax at each rate. The order's figures decide this, not the setting;
- a total that differs from the lines and the VAT by more than rounding makes, which is half a cent (at 2 decimals) for each line and each VAT rate: a total not recalculated after the order was edited, for one.

beliq itself refuses an amount with more than two decimals (a store set to 3 decimals), and a rounding amount on the Basic WL profile, which has no field for one. The business-only setting is applied first, so a consumer order it skips is never refused.

## When beliq is unavailable

When an automatic invoice's first attempt fails, the failure goes on the order, and a failure a wait can help is tried again later. What is retried, and when (`src/Core/Retry/RetrySchedule.php`), follows the beliq SDKs (`@beliq/sdk` 0.7.4, `beliq` 0.7.2) with two departures: the first attempt's own timeout is retried as a request that may have run (the SDKs never retry their own timeout, but the order request's 30 s can be shorter than beliq's own deadlines), and a TLS failure is never retried (the Node SDK retries it by count). A failure that is not retried, or that outlasts its retries, leaves the order without an automatic invoice; the beliq box shows it next to "Generate now":

- An outage a wait can outlast is tried at about 2, 5, 10, 14, 30 and 60 minutes after the first attempt, or later when beliq's `Retry-After` asks for longer: a 503 `DATABASE_UNAVAILABLE`, a 502 or 503 without a beliq error code, and a connection that could not be opened.
- A failure that may have run at beliq is tried at most 3 times, and only within the first 15 minutes, however late the queue runs: `ENGINE_UNAVAILABLE` or another coded 502 or 503, a 429 other than `QUOTA_EXCEEDED` and `DOCUMENT_CEILING_REACHED`, a connection lost after the request was sent, and the first attempt's own timeout. beliq does not charge a repeat of a request it charged in the last 15 minutes, with a key of the same mode, up to 10 repeats ([Repeated requests](https://docs.beliq.eu/api-reference/errors/#repeated-requests-are-not-charged-again)); a later repeat of a request whose answer was lost would be charged again.
- The first attempt runs in the status change with a 30 s timeout; the later attempts have the 90 s of the SDKs. A later attempt's own timeout is final, since beliq may still be working on the document.
- An outage failure after one that may have run (a lost connection, then a refused one, say) still gets the 30 and 60-minute slots. If the earlier request was charged and its answer lost, an attempt past 15 minutes that succeeds is charged again: one more unit, for an invoice that would otherwise not be made.
- A slot that passed while beliq asked for a longer wait, or while no runner ran, is skipped rather than run straight after. A `Retry-After` that would push an attempt past the 60-minute slot ends the retries.
- Nothing else is retried: a 429 `QUOTA_EXCEEDED` or `DOCUMENT_CEILING_REACHED` lasts until the billing window turns or the account raises its cap or its plan, a 4xx would send the same order data to the same answer, and a TLS failure or a malformed base URL is not fixed by waiting.

Each failure goes on the order, as an order note and in the beliq box, with the next attempt's time or "No further automatic attempt". A failure beliq answered shows its error code, the HTTP status and beliq's message, and for an invoice beliq rejected (422 `INVALID_INVOICE`), the rules it failed, cut to 255 characters. A stored invoice clears it. Each automatic attempt holds a database lock (`GET_LOCK`) for its order and queues the next attempt before it calls beliq, so a process killed mid-call leaves the next attempt in place and two automatic attempts never run for one order at once. A manual generate and a download take the same lock (see "Invoice numbers and dates"). A database without `GET_LOCK` runs the attempts without it. The slots and timeouts are beliq's choice, sized from its own outages; no standard sets them.

Action Scheduler runs from WP-Cron, which runs on page loads, so on a quiet shop an attempt can run late. A system cron that calls `wp-cron.php` or `wp action-scheduler run` every minute keeps it on time. A runner killed mid-call leaves its Action Scheduler claim open, and Action Scheduler starts no new batch until it releases that claim (after 5 minutes by default).

## Invoice numbers and dates

An order's first document carries the order number as its invoice number (BT-1). Its issue date (BT-2) is the day the document is made, in the site's time zone (WordPress's `current_datetime()`), which EN 16931 defines as the date the invoice was issued. A retry after the site's midnight sends a different date, so beliq does not count it as a repeat of the earlier request (see "When beliq is unavailable").

Making a document again ("Regenerate" in the beliq box, or "Generate beliq e-invoice" in WooCommerce's order actions) depends on whether the stored document was downloaded, which is the one way it leaves the shop:

- Before its first download, nobody holds the document. The new one keeps its number and takes the day it is made.
- After its first download, the order can have changed since, so the new document is a new invoice. It takes the next number, `<order number>-<n>`, one more than the highest suffix issued for the order, the order number counting as 1 and suffixes matched without regard to case. It names the invoice it replaces, the last one issued for the order, in the preceding invoice reference (BG-3), which EN 16931 uses for a corrected preceding invoice: that invoice's number (BT-25), and its issue date (BT-26) where the plugin recorded one. An order note names the replaced invoice. The plugin does not cancel it; that stays with you.

The new document overwrites the stored one, and the download is named by the invoice number (`invoice-1001-2.xml`). The order number stays the payment reference (BT-83). The invoice type (BT-3) stays 380, a commercial invoice.

No standard sets the form `<order number>-<n>`. It extends the order-number series the first document uses; whether that series meets your invoice-numbering obligations is yours to judge. With WooCommerce's own order numbers, which are the order IDs, `<order>-<n>` cannot be another order's number. A plugin that changes order numbers through the `woocommerce_order_number` filter could give another order a number of that form; the plugin does not compare numbers across orders. Such a plugin can also change an order's number after its first invoice. The next document then carries the new order number, or the next `-<n>` once an invoice carried it, and names the last invoice issued for the order, under whichever number, as the one it replaces.

The order meta keeps one `_beliq_invoice_issued` row per number issued for the order, with the issue date its document carried, and the time of the stored document's first download as `_beliq_invoice_downloaded_at`. The rows stay when a later document overwrites the earlier one. A document made by 0.2.4 or earlier recorded neither: it counts as downloaded, and a BG-3 that names it has no issue date.

A manual generate and a download hold the order's database lock, as an automatic attempt does, so a number is picked and stored, or a download recorded, by one request at a time. The order's meta is read again once the lock is held. A request that finds the order busy does nothing and says so. A status change that finds the order busy makes its first automatic attempt about 5 minutes later, from an Action Scheduler action (hook `beliq_first_invoice`, group `beliq`): it finds the stored invoice and stops, or makes its attempt and shows a failure on the order.

## Development

```
composer test          # PHPUnit (offline: mapper, client, config, provider, adapter)
composer phpcs          # WordPress security + i18n sniffs over the runtime code, src/Core included
composer phpstan        # PHPStan at level 8 over the plugin file and src/, against the WordPress and WooCommerce stubs
composer archive:check  # git archive HEAD (what Packagist ships) = the wp.org distribution + composer.json, README.md, CHANGELOG.md
```

The offline suite needs no WordPress: the runtime classes reference WooCommerce symbols only inside method bodies, so the tests that exercise the pure logic (`PluginConfig`, `WooPluginConfigProvider`, the adapter, the mapper, the client) never load them. A live smoke against the beliq API is gated on `BELIQ_API_KEY`; `smoke/run.sh retry` runs the later-invoice cases in a real store against a stub on the host, with no key.
