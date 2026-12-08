<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Invoice;

/** Decides the invoice number (BT-1), issue date (BT-2) and preceding invoice (BG-3) of an order's next document. */
final class InvoiceNumbering
{
    public function issue(string $orderNumber, InvoiceHistory $history, string $day): InvoiceIssue
    {
        return new InvoiceIssue($orderNumber, $day, null, true);
    }
}
