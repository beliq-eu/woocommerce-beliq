<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Invoice;

/**
 * Decides the invoice number (BT-1), issue date (BT-2) and preceding invoice
 * (BG-3) of an order's next document.
 *
 * BT-2 is the day the document is made, the day the invoice is issued. The
 * first document carries the order number. Once a document left the shop,
 * which the plugin sees as its first download, a document made again is a new
 * invoice: the order can have changed since, and Article 226(2) of Directive
 * 2006/112/EC requires a number that identifies the invoice uniquely. EN 16931
 * sets no form for that number. The plugin takes the next one,
 * `<order number>-<n>`, one more than the highest suffix issued for the order,
 * the order number counting as 1. The document names the invoice it replaces,
 * the last one issued for the order, in BG-3, EN 16931's use for a corrected
 * preceding invoice. Nobody
 * holds a document that was never downloaded, so making it again keeps its
 * number and its BG-3.
 */
final class InvoiceNumbering
{
    public function issue(string $orderNumber, InvoiceHistory $history, string $day): InvoiceIssue
    {
        $issued = $this->inIssueOrder($orderNumber, $history);
        if ($issued === []) {
            return new InvoiceIssue($orderNumber, $day, null, true);
        }

        $latest = $issued[count($issued) - 1];
        if ($this->stayedInTheShop($history)) {
            return new InvoiceIssue($latest->number, $day, $issued[count($issued) - 2] ?? null, false);
        }

        return new InvoiceIssue($this->nextNumber($orderNumber, $issued), $day, $latest, true);
    }

    /**
     * The order's issued invoices, oldest first. The order number of a document
     * made by 0.2.4 or earlier was never recorded: it comes first when a
     * document is stored and no number is, and when the numbers recorded in the
     * order's form start above the order number itself.
     *
     * @return list<IssuedInvoice>
     */
    private function inIssueOrder(string $orderNumber, InvoiceHistory $history): array
    {
        $suffixes = self::suffixes($orderNumber, $history->issued);
        $unrecorded = $history->issued === [] ? $history->holdsDocument : $suffixes !== [] && min($suffixes) > 1;

        return $unrecorded ? [new IssuedInvoice($orderNumber, null), ...$history->issued] : $history->issued;
    }

    /**
     * The order number while no invoice of the order carried it, as after the
     * order was renumbered, otherwise one more than the highest suffix issued in
     * its form.
     *
     * @param list<IssuedInvoice> $issued
     */
    private function nextNumber(string $orderNumber, array $issued): string
    {
        $suffixes = self::suffixes($orderNumber, $issued);

        return $suffixes === [] ? $orderNumber : $orderNumber . '-' . (max($suffixes) + 1);
    }

    /** A document made by 0.2.4 or earlier has no download record and counts as downloaded. */
    private function stayedInTheShop(InvoiceHistory $history): bool
    {
        return $history->holdsDocument && !$history->downloadRecorded && $history->issued !== [];
    }

    /**
     * The suffixes of the numbers in one of the order's two forms, the order
     * number counting as 1, matched without regard to case.
     *
     * @param list<IssuedInvoice> $issued
     * @return list<int>
     */
    private static function suffixes(string $orderNumber, array $issued): array
    {
        $suffixes = [];
        foreach ($issued as $invoice) {
            if (preg_match('/^' . preg_quote($orderNumber, '/') . '(?:-([1-9][0-9]*))?$/iuD', $invoice->number, $match) === 1) {
                $suffixes[] = isset($match[1]) ? (int) $match[1] : 1;
            }
        }

        return $suffixes;
    }
}
