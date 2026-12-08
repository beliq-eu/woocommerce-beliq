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
 * the order number counting as 1, and the document names the invoice it
 * replaces in BG-3, EN 16931's use for a corrected preceding invoice. Nobody
 * holds a document that was never downloaded, so making it again keeps its
 * number and its BG-3.
 */
final class InvoiceNumbering
{
    public function issue(string $orderNumber, InvoiceHistory $history, string $day): InvoiceIssue
    {
        $numbers = $this->bySuffix($orderNumber, $history);
        if ($numbers === []) {
            return new InvoiceIssue($orderNumber, $day, null, true);
        }

        $highest = (int) array_key_last($numbers);
        $latest = $numbers[$highest];
        if ($this->stayedInTheShop($history)) {
            unset($numbers[$highest]);
            $preceding = $numbers === [] ? null : $numbers[array_key_last($numbers)];

            return new InvoiceIssue($latest->number, $day, $preceding, false);
        }

        return new InvoiceIssue($orderNumber . '-' . ($highest + 1), $day, $latest, true);
    }

    /**
     * The order's issued numbers by suffix, lowest first. A stored document with
     * no issued row was made by 0.2.4 or earlier and carried the order number.
     * A number in neither of the order's forms, issued before the order was
     * renumbered, is left out.
     *
     * @return array<int, IssuedInvoice>
     */
    private function bySuffix(string $orderNumber, InvoiceHistory $history): array
    {
        $numbers = [];
        foreach ($history->issued as $issued) {
            $suffix = self::suffix($orderNumber, $issued->number);
            if ($suffix !== null) {
                $numbers[$suffix] = $issued;
            }
        }
        if ($history->holdsDocument && !isset($numbers[1])) {
            $numbers[1] = new IssuedInvoice($orderNumber, null);
        }
        ksort($numbers);

        return $numbers;
    }

    /** A document made by 0.2.4 or earlier has no download record and counts as downloaded. */
    private function stayedInTheShop(InvoiceHistory $history): bool
    {
        return $history->holdsDocument && !$history->downloadRecorded && $history->issued !== [];
    }

    /** The suffix of a number in one of the order's two forms, the order number counting as 1, matched without regard to case. */
    private static function suffix(string $orderNumber, string $number): ?int
    {
        if (preg_match('/^' . preg_quote($orderNumber, '/') . '(?:-([1-9][0-9]*))?$/iuD', $number, $match) !== 1) {
            return null;
        }

        return isset($match[1]) ? (int) $match[1] : 1;
    }
}
