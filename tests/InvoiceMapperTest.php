<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Tests;

use Beliq\Core\Exception\MissingOrderDataException;
use Beliq\Core\Invoice\Address;
use Beliq\Core\Invoice\Party;
use Beliq\Core\Invoice\PaymentMeans;
use Beliq\Core\Invoice\RateTax;
use Beliq\Core\Invoice\SourceLine;
use Beliq\Core\Invoice\SourceOrder;
use Beliq\Core\Service\InvoiceMapper;
use PHPUnit\Framework\TestCase;

final class InvoiceMapperTest extends TestCase
{
    private InvoiceMapper $mapper;

    protected function setUp(): void
    {
        $this->mapper = new InvoiceMapper();
    }

    public function testALineSendsItsNetAsThePriceForItsWholeQuantity(): void
    {
        $order = $this->order(
            [new SourceLine('Consulting', 10.0, 1000.0, 19.0, 'HUR')],
            [new RateTax(19.0, 190.0)],
            1190.0,
        );

        $body = $this->mapper->toGenerateBody($order, 'xrechnung', 'xml');

        self::assertSame('xrechnung', $body['standard']);
        self::assertSame('xml', $body['output']);
        self::assertArrayNotHasKey('profile', $body);

        $invoice = $body['invoice'];
        self::assertSame([[
            'description' => 'Consulting',
            'quantity' => 10.0,
            'unitCode' => 'HUR',
            'unitPrice' => 1000.0,
            'priceBaseQuantity' => 10.0,
            'lineTotal' => 1000.0,
            'vatRate' => 19.0,
            'vatCategoryCode' => 'S',
        ]], $invoice['lines']);
        self::assertSame([[
            'vatCategoryCode' => 'S',
            'vatRate' => 19.0,
            'taxableAmount' => 1000.0,
            'taxAmount' => 190.0,
        ]], $invoice['taxSummary']);
        self::assertSame(1000.0, $invoice['totalNetAmount']);
        self::assertSame(190.0, $invoice['totalTaxAmount']);
        self::assertSame(1190.0, $invoice['totalGrossAmount']);
        self::assertArrayNotHasKey('roundingAmount', $invoice);
    }

    public function testEachRateTakesTheShopsTaxAndTheGroupsAreSortedByRate(): void
    {
        $order = $this->order(
            [
                new SourceLine('Standard item', 1.0, 69.4, 19.0),
                new SourceLine('Reduced item', 1.0, 100.0, 7.0),
            ],
            [new RateTax(19.0, 13.2), new RateTax(7.0, 7.0)],
            189.6,
        );

        $invoice = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice'];

        // 69.4 x 19 % is 13.186; the shop charged 13.2, and that is what is sent.
        self::assertSame(7.0, $invoice['taxSummary'][0]['vatRate']);
        self::assertSame(7.0, $invoice['taxSummary'][0]['taxAmount']);
        self::assertSame(19.0, $invoice['taxSummary'][1]['vatRate']);
        self::assertSame(13.2, $invoice['taxSummary'][1]['taxAmount']);
        self::assertSame(169.4, $invoice['totalNetAmount']);
        self::assertSame(20.2, $invoice['totalTaxAmount']);
        self::assertSame(189.6, $invoice['totalGrossAmount']);
        self::assertArrayNotHasKey('roundingAmount', $invoice);
    }

    public function testSumsAreExactDecimalsNotFloatingPointSums(): void
    {
        // 69.4 + 13.2 as doubles is 82.60000000000001.
        $order = $this->order(
            [
                new SourceLine('A', 3.0, 8.39, 19.0),
                new SourceLine('B', 7.0, 58.76, 19.0),
                new SourceLine('C', 1.0, 2.25, 19.0),
            ],
            [new RateTax(19.0, 13.2)],
            82.6,
        );

        $invoice = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice'];

        self::assertSame(69.4, $invoice['taxSummary'][0]['taxableAmount']);
        self::assertSame(69.4, $invoice['totalNetAmount']);
        self::assertSame(82.6, $invoice['totalGrossAmount']);
    }

    /** @return iterable<string, array{float, float, float}> */
    public static function shopTotalsOffTheLines(): iterable
    {
        yield 'a cent above' => [13.19, 82.6, 0.01];
        yield 'a cent below' => [13.21, 82.6, -0.01];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('shopTotalsOffTheLines')]
    public function testTheShopsOrderTotalMinusTheGrossIsTheRoundingAmount(float $tax, float $orderTotal, float $rounding): void
    {
        $order = $this->order([new SourceLine('A', 1.0, 69.4, 19.0)], [new RateTax(19.0, $tax)], $orderTotal);

        $invoice = $this->mapper->toGenerateBody($order, 'zugferd')['invoice'];

        self::assertSame($rounding, $invoice['roundingAmount']);
    }

    /**
     * One line and one rate: each is at most half a cent off, so a rounding
     * amount of a cent is the most rounding makes.
     */
    public function testAGapOfOneCentPerTwoRoundedFiguresIsARounding(): void
    {
        $order = $this->order([new SourceLine('A', 1.0, 69.4, 19.0)], [new RateTax(19.0, 13.19)], 82.6);

        self::assertSame(0.01, $this->mapper->toGenerateBody($order, 'zugferd')['invoice']['roundingAmount']);
    }

    /** An order edited and saved without "Recalculate" keeps its old total. */
    public function testAGapLargerThanRoundingMakesIsRefused(): void
    {
        $order = $this->order([new SourceLine('A', 2.0, 200.0, 19.0)], [new RateTax(19.0, 38.0)], 119.0);

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Order INV-2026-001 totals 119, and its lines and VAT add up to 238. The difference, -119, is more than rounding makes (at most 0.01 for this order)');

        $this->mapper->toGenerateBody($order, 'zugferd');
    }

    public function testTwoCentsOnOneLineAndOneRateIsRefused(): void
    {
        $order = $this->order([new SourceLine('A', 1.0, 69.4, 19.0)], [new RateTax(19.0, 13.18)], 82.6);

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('The difference, 0.02, is more than rounding makes (at most 0.01 for this order)');

        $this->mapper->toGenerateBody($order, 'zugferd');
    }

    public function testAFigureIsSentAtThePrecisionTheShopHoldsIt(): void
    {
        // A shop set to 3 decimals: the plugin rounds nothing, and the engine
        // refuses a line net past two decimals (BR-DEC-23), naming it.
        $order = $this->order([new SourceLine('Odd', 3.0, 9.999, 19.0)], [new RateTax(19.0, 1.9)], 11.899);

        $invoice = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice'];

        self::assertSame(9.999, $invoice['lines'][0]['unitPrice']);
        self::assertSame(9.999, $invoice['lines'][0]['lineTotal']);
        self::assertSame(9.999, $invoice['totalNetAmount']);
        self::assertArrayNotHasKey('roundingAmount', $invoice);
    }

    public function testZeroRateUsesConfiguredCategoryWithNoTax(): void
    {
        $order = $this->order([new SourceLine('Zero-rated', 1.0, 500.0, 0.0)], [], 500.0, ['zeroRateCategory' => 'Z']);

        $invoice = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice'];

        self::assertSame('Z', $invoice['lines'][0]['vatCategoryCode']);
        self::assertSame('Z', $invoice['taxSummary'][0]['vatCategoryCode']);
        self::assertSame(0.0, $invoice['taxSummary'][0]['taxAmount']);
        self::assertSame(500.0, $invoice['totalGrossAmount']);
    }

    public function testExplicitLineCategoryWins(): void
    {
        $order = $this->order([new SourceLine('Reverse charge', 1.0, 500.0, 0.0, 'C62', 'AE')], [], 500.0);

        $invoice = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice'];

        self::assertSame('AE', $invoice['lines'][0]['vatCategoryCode']);
        self::assertSame('AE', $invoice['taxSummary'][0]['vatCategoryCode']);
    }

    public function testALineRateWithNoTaxOfTheShopIsRefused(): void
    {
        $order = $this->order([new SourceLine('A', 1.0, 100.0, 19.0)], [new RateTax(7.0, 7.0)], 107.0);

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('has lines at 19 % VAT and no tax of the shop at that rate');

        $this->mapper->toGenerateBody($order, 'xrechnung');
    }

    public function testATaxOfTheShopAtARateNoLineCarriesIsRefused(): void
    {
        $order = $this->order([new SourceLine('A', 1.0, 100.0, 19.0)], [new RateTax(19.0, 19.0), new RateTax(7.0, 0.5)], 119.5);

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('holds tax at 7 % VAT, which none of its lines carries');

        $this->mapper->toGenerateBody($order, 'xrechnung');
    }

    public function testOptionalFieldsIncludedWhenSet(): void
    {
        $order = $this->order(
            [new SourceLine('Item', 1.0, 100.0, 19.0)],
            null,
            null,
            [
                'dueDate' => '2026-02-14',
                'buyerReference' => 'BUYER-01',
                'orderReference' => 'ORDER-01',
                'note' => 'Thank you',
                'paymentTerms' => 'Net 30',
                'paymentMeans' => new PaymentMeans('58', 'DE89370400440532013000'),
            ],
        );

        $invoice = $this->mapper->toGenerateBody($order, 'xrechnung')['invoice'];

        self::assertSame('2026-02-14', $invoice['dueDate']);
        self::assertSame('BUYER-01', $invoice['buyerReference']);
        self::assertSame('ORDER-01', $invoice['orderReference']);
        self::assertSame('Thank you', $invoice['note']);
        self::assertSame('Net 30', $invoice['paymentTerms']);
        self::assertSame('58', $invoice['paymentMeans']['typeCode']);
        self::assertSame('DE89370400440532013000', $invoice['paymentMeans']['iban']);
    }

    public function testOptionalFieldsOmittedWhenAbsent(): void
    {
        $invoice = $this->mapper->toGenerateBody(
            $this->order([new SourceLine('Item', 1.0, 100.0, 19.0)]),
            'xrechnung',
        )['invoice'];

        self::assertArrayNotHasKey('dueDate', $invoice);
        self::assertArrayNotHasKey('buyerReference', $invoice);
        self::assertArrayNotHasKey('orderReference', $invoice);
        self::assertArrayNotHasKey('note', $invoice);
        self::assertArrayNotHasKey('paymentMeans', $invoice);
        self::assertArrayNotHasKey('paymentTerms', $invoice);
    }

    public function testProfilePassedThroughWhenGiven(): void
    {
        $body = $this->mapper->toGenerateBody(
            $this->order([new SourceLine('Item', 1.0, 100.0, 19.0)]),
            'xrechnung',
            'xml',
            'en16931',
        );

        self::assertSame('en16931', $body['profile']);
    }

    public function testEmptyLinesThrows(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->mapper->toGenerateBody($this->order([], [], 0.0), 'xrechnung');
    }

    /**
     * @param list<SourceLine> $lines
     * @param list<RateTax>|null $rateTaxes null: 19.0 at 19 %, for the 100.0 lines of tests about other fields
     * @param array<string, mixed> $overrides
     */
    private function order(array $lines, ?array $rateTaxes = null, ?float $orderTotal = null, array $overrides = []): SourceOrder
    {
        $seller = new Party('Seller GmbH', new Address('Berlin', '10115', 'DE', 'Hauptstrasse 1'), 'DE123456789');
        $buyer = new Party(
            'Buyer SARL',
            new Address('Paris', '75002', 'FR', 'Rue de la Paix 2'),
            $overrides['buyerVatId'] ?? null,
        );

        return new SourceOrder(
            number: 'INV-2026-001',
            issueDate: '2026-01-15',
            currencyCode: 'EUR',
            seller: $seller,
            buyer: $buyer,
            lines: $lines,
            rateTaxes: $rateTaxes ?? [new RateTax(19.0, 19.0)],
            orderTotal: $orderTotal ?? 119.0,
            priceDecimals: 2,
            dueDate: $overrides['dueDate'] ?? null,
            paymentMeans: $overrides['paymentMeans'] ?? null,
            paymentTerms: $overrides['paymentTerms'] ?? null,
            buyerReference: $overrides['buyerReference'] ?? null,
            orderReference: $overrides['orderReference'] ?? null,
            note: $overrides['note'] ?? null,
            zeroRateCategory: $overrides['zeroRateCategory'] ?? 'Z',
        );
    }
}
