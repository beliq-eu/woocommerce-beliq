<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Invoice;

/** The number, issue date and preceding invoice of the document about to be made. */
final readonly class InvoiceIssue
{
    /**
     * @param bool $newNumber false when the document keeps the number of the one
     *        it overwrites
     */
    public function __construct(
        public string $number,
        public string $issueDate,
        public ?IssuedInvoice $preceding,
        public bool $newNumber,
    ) {
    }

    /** The invoice a new number replaces, which the order note names. */
    public function replaces(): ?IssuedInvoice
    {
        return $this->newNumber ? $this->preceding : null;
    }

    /**
     * Puts the invoice number (BT-1), the issue date (BT-2) and the preceding
     * invoice reference (BG-3: BT-25, and BT-26 where it was recorded) on a
     * generate body. The order number stays the payment reference and the
     * buyer reference fallback.
     *
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function applyTo(array $body): array
    {
        if (!is_array($body['invoice'] ?? null)) {
            throw new \LogicException('The generate body has no invoice.');
        }
        $body['invoice']['number'] = $this->number;
        $body['invoice']['issueDate'] = $this->issueDate;
        if ($this->preceding !== null) {
            $reference = ['id' => $this->preceding->number];
            if ($this->preceding->issueDate !== null) {
                $reference['issueDate'] = $this->preceding->issueDate;
            }
            $body['invoice']['precedingInvoiceReference'] = $reference;
        }

        return $body;
    }
}
