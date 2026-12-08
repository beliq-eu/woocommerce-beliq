<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Invoice;

/**
 * What an order's meta says about its beliq invoices: whether a document is
 * stored, whether its first download was recorded, and every number issued for
 * the order, oldest first. A document made by 0.2.4 or earlier has neither a
 * download record nor an issued row.
 */
final readonly class InvoiceHistory
{
    /** @param list<IssuedInvoice> $issued */
    public function __construct(
        public bool $holdsDocument,
        public bool $downloadRecorded,
        public array $issued,
    ) {
    }
}
