<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Tests;

use Beliq\Core\Service\InvoiceMapper;
use Beliq\WooCommerce\Config\PluginConfig;
use Beliq\WooCommerce\Order\WcOrderData;
use Beliq\WooCommerce\Order\WooOrderAdapter;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Item_Tax;

/**
 * The generate body built from orders a WooCommerce 11.4.1 store created through
 * its cart on 2026-12-23: 3 x 3.33, 7 x 9.99 and 1 x 2.675 at 19 %, prices
 * entered with tax, 2 decimals. Each item holds what the store stored and what
 * its API answered for it. Every figure the body carries is one of those, an
 * exact sum or difference of them, or the order is refused naming what it lacks.
 */
final class ShopFiguresTest extends TestCase
{
    private const RATE_ID = 1;

    protected function setUp(): void
    {
        require_once __DIR__ . '/Support/wc-order-stubs.php';
    }

    public function testRoundAtSubtotalOffSendsTheShopsLineNetsAndTaxAsTheyStand(): void
    {
        $order = $this->order(
            lines: [
                ['Item 3.33', 3, '8.394958', '1.6', 8.39],
                ['Item 9.99', 7, '58.764706', '11.17', 58.76],
                ['Item 2.675', 1, '2.247899', '0.43', 2.25],
            ],
            taxItemTotal: '13.2',
            total: '82.60',
            totalTax: '13.2',
        );

        $invoice = $this->body($order)['invoice'];

        self::assertSame([
            $this->line('Item 3.33', 3.0, 8.39),
            $this->line('Item 9.99', 7.0, 58.76),
            $this->line('Item 2.675', 1.0, 2.25),
        ], $invoice['lines']);
        self::assertSame([[
            'vatCategoryCode' => 'S',
            'vatRate' => 19.0,
            'taxableAmount' => 69.4,
            'taxAmount' => 13.2,
        ]], $invoice['taxSummary']);
        self::assertSame(69.4, $invoice['totalNetAmount']);
        self::assertSame(13.2, $invoice['totalTaxAmount']);
        self::assertSame(82.6, $invoice['totalGrossAmount']);
        self::assertArrayNotHasKey('roundingAmount', $invoice);
        self::assertArrayNotHasKey('buyerReference', $invoice);
    }

    public function testRoundAtSubtotalOnWithACouponCarriesTheShopsCentInTheRoundingAmount(): void
    {
        // The coupon takes 10 % off every line; WooCommerce folds it into each
        // line's net. With round at subtotal on, the tax item holds the tax
        // unrounded, and the store's order total is 74.34.
        $order = $this->order(
            lines: [
                ['Item 3.33', 3, '7.563025', '1.436975', 7.56],
                ['Item 9.99', 7, '52.87395', '10.04605', 52.87],
                ['Item 2.675', 1, '2.029412', '0.385588', 2.03],
            ],
            taxItemTotal: '11.868613',
            total: '74.34',
            totalTax: '11.87',
        );

        $invoice = $this->body($order)['invoice'];

        self::assertSame([
            $this->line('Item 3.33', 3.0, 7.56),
            $this->line('Item 9.99', 7.0, 52.87),
            $this->line('Item 2.675', 1.0, 2.03),
        ], $invoice['lines']);
        self::assertSame(62.46, $invoice['taxSummary'][0]['taxableAmount']);
        self::assertSame(11.87, $invoice['taxSummary'][0]['taxAmount']);
        self::assertSame(62.46, $invoice['totalNetAmount']);
        self::assertSame(11.87, $invoice['totalTaxAmount']);
        self::assertSame(74.33, $invoice['totalGrossAmount']);
        self::assertSame(0.01, $invoice['roundingAmount']);
    }

    public function testABuyerWithNoNameIsRefusedNamingTheField(): void
    {
        $order = $this->order(
            lines: [['Item 3.33', 3, '8.394958', '1.6', 8.39]],
            taxItemTotal: '1.6',
            total: '9.99',
            totalTax: '1.6',
            billing: ['country' => 'DE', 'city' => 'Berlin', 'postcode' => '10115'],
            meta: ['_billing_vat' => 'DE123456789'],
        );

        $this->expectExceptionMessage('buyer name');

        $this->body($order, ['buyerVatMetaKey' => '_billing_vat']);
    }

    /** @return iterable<string, array{string}> */
    public static function standardsThatNeedABuyerReference(): iterable
    {
        yield 'xrechnung' => ['xrechnung'];
        yield 'peppol-bis' => ['peppol-bis'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('standardsThatNeedABuyerReference')]
    public function testNoMappedBuyerReferenceIsRefusedWhereTheStandardNeedsOne(string $standard): void
    {
        $order = $this->order(
            lines: [['Item 3.33', 3, '8.394958', '1.6', 8.39]],
            taxItemTotal: '1.6',
            total: '9.99',
            totalTax: '1.6',
            customerId: 42,
        );

        $this->expectExceptionMessage('Buyer reference meta key');

        $this->body($order, ['standard' => $standard]);
    }

    public function testAMappedBuyerReferenceIsSentAsTheStoreHoldsIt(): void
    {
        $order = $this->order(
            lines: [['Item 3.33', 3, '8.394958', '1.6', 8.39]],
            taxItemTotal: '1.6',
            total: '9.99',
            totalTax: '1.6',
            meta: ['_leitweg' => '991-12345-67'],
        );

        $invoice = $this->body($order, ['standard' => 'xrechnung', 'buyerReferenceMetaKey' => '_leitweg'])['invoice'];

        self::assertSame('991-12345-67', $invoice['buyerReference']);
    }

    /**
     * @param list<array{string, int, string, string, float}> $lines name, quantity, stored net, stored tax, rounded net
     * @param array<string, string> $billing
     * @param array<string, string> $meta
     */
    private function order(
        array $lines,
        string $taxItemTotal,
        string $total,
        string $totalTax,
        array $billing = ['company' => 'ACME GmbH', 'country' => 'DE', 'city' => 'Berlin', 'postcode' => '10115'],
        array $meta = [],
        int $customerId = 0,
    ): WC_Order {
        $items = [];
        foreach ($lines as [$name, $quantity, $net, $tax, $rounded]) {
            $items[] = new WC_Order_Item_Product($name, $quantity, $net, $tax, null, [self::RATE_ID => $tax], $rounded);
        }

        return new WC_Order(
            ['line_item' => $items, 'tax' => [new WC_Order_Item_Tax(self::RATE_ID, 'DE-MWST-1', 19.0, $taxItemTotal)]],
            total: $total,
            totalTax: $totalTax,
            billing: $billing,
            meta: $meta,
            orderNumber: '1047',
            customerId: $customerId,
        );
    }

    /**
     * @param array<string, string> $settings
     * @return array<string, mixed>
     */
    private function body(WC_Order $order, array $settings = []): array
    {
        $config = PluginConfig::fromValues($settings + [
            'standard' => 'zugferd',
            'sellerName' => 'Seller GmbH',
            'sellerCity' => 'Berlin',
            'sellerPostalCode' => '10115',
            'sellerCountryCode' => 'DE',
        ]);
        $source = (new WooOrderAdapter())->toSourceOrder(new WcOrderData($order, $config), $config);

        return (new InvoiceMapper())->toGenerateBody($source, $config->standard, 'xml', $config->effectiveProfile());
    }

    /** @return array<string, mixed> */
    private function line(string $name, float $quantity, float $net): array
    {
        return [
            'description' => $name,
            'quantity' => $quantity,
            'unitCode' => 'C62',
            'unitPrice' => $net,
            'priceBaseQuantity' => $quantity,
            'lineTotal' => $net,
            'vatRate' => 19.0,
            'vatCategoryCode' => 'S',
        ];
    }
}
