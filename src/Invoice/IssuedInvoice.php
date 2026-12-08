<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Invoice;

/**
 * An invoice number the plugin issued for an order, with the issue date (BT-2)
 * its document carried. The date is null for a document made by 0.2.4 or
 * earlier, which recorded none.
 */
final readonly class IssuedInvoice
{
    public function __construct(
        public string $number,
        public ?string $issueDate,
    ) {
    }
}
