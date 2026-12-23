<?php declare(strict_types=1);

namespace Beliq\Core\Invoice;

/**
 * A store order normalized to what EN 16931 needs, independent of any platform.
 * WooOrderAdapter fills this from a WooCommerce order, read through the
 * OrderData seam; the mapper turns it into a beliq generate body. dueDate,
 * issueDate are ISO dates (YYYY-MM-DD). Every amount is a figure the shop holds,
 * as the shop rounds it.
 *
 * zeroRateCategory is the VAT category used for lines taxed at 0%. It defaults to
 * Z (zero-rated). The merchant owns this choice. Reverse charge is not
 * auto-detected: a wrong guess in a compliance tool is worse than none.
 */
final readonly class SourceOrder
{
    /**
     * @param list<SourceLine> $lines
     * @param list<RateTax> $rateTaxes the VAT the shop charged, per rate
     * @param float $orderTotal what the shop charged in all
     * @param int $priceDecimals the decimals the shop rounds its prices and taxes to
     */
    public function __construct(
        public string $number,
        public string $issueDate,
        public string $currencyCode,
        public Party $seller,
        public Party $buyer,
        public array $lines,
        public array $rateTaxes,
        public float $orderTotal,
        public int $priceDecimals,
        public ?string $dueDate = null,
        public ?PaymentMeans $paymentMeans = null,
        public ?string $paymentTerms = null,
        public ?string $buyerReference = null,
        public ?string $orderReference = null,
        public ?string $note = null,
        public string $zeroRateCategory = 'Z',
    ) {
    }
}
