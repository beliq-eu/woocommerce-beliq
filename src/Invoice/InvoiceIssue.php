<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Invoice;

/** The number, issue date and preceding invoice of the document about to be made. */
final readonly class InvoiceIssue
{
    public function __construct(
        public string $number,
        public string $issueDate,
        public ?IssuedInvoice $preceding,
        public bool $newNumber,
    ) {
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    public function applyTo(array $body): array
    {
        return $body;
    }
}
