<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Tests;

use Beliq\Core\Exception\MissingOrderDataException;
use Beliq\Core\Invoice\RateTax;
use Beliq\WooCommerce\Config\PluginConfig;
use Beliq\WooCommerce\Order\WcLineData;
use Beliq\WooCommerce\Order\WcOrderData;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use WC_Order;
use WC_Order_Item_Product;
use WC_Order_Item_Tax;
use WC_Product;

/**
 * WcOrderData's reads, from stand-ins for WooCommerce's order classes. A line's
 * SKU comes from its product, and wc_get_product() is documented to return
 * WC_Product|null|false. A line's net is the one WooCommerce rounds, its rate
 * the one the order's tax item records, and the tax the one the order holds.
 */
final class WcOrderDataTest extends TestCase
{
    protected function setUp(): void
    {
        require_once __DIR__ . '/Support/wc-order-stubs.php';
    }

    public function testAProductLineCarriesItsProductsSku(): void
    {
        $line = $this->onlyProductLine(new WC_Product('SKU-1'));

        self::assertSame('SKU-1', $line->getSku());
    }

    #[DataProvider('productsThatDidNotLoad')]
    public function testALineWhoseProductDidNotLoadKeepsItsAmountsWithoutASku(WC_Product|false|null $product): void
    {
        $line = $this->onlyProductLine($product);

        self::assertNull($line->getSku());
        self::assertSame('Widget', $line->getName());
        self::assertSame(2.0, $line->getQuantity());
        self::assertSame(100.0, $line->getNetTotal());
        self::assertSame(19.0, $line->getTaxRatePercent());
    }

    /** @return array<string, array{false|null}> */
    public static function productsThatDidNotLoad(): array
    {
        return ['false' => [false], 'null' => [null]];
    }

    public function testALinesNetIsTheRoundedOneAndItsRateTheTaxItems(): void
    {
        $order = new WC_Order([
            'line_item' => [new WC_Order_Item_Product('Item', 3, '8.394958', '1.6', null, [7 => '1.6'], 8.39)],
            'tax' => [new WC_Order_Item_Tax(7, 'DE-MWST-1', 19.0, '1.6')],
        ]);

        $line = $this->lines($order)[0];

        self::assertSame(8.39, $line->getNetTotal());
        self::assertSame(19.0, $line->getTaxRatePercent());
    }

    public function testALineWithNoTaxCarriesRateZero(): void
    {
        $order = new WC_Order(['line_item' => [new WC_Order_Item_Product('Export', 1, '10', '0', null, [7 => '0'], 10.0)]]);

        self::assertSame(0.0, $this->lines($order)[0]->getTaxRatePercent());
    }

    public function testALineTaxedAtMoreThanOneRateIsRefused(): void
    {
        $order = new WC_Order([
            'line_item' => [new WC_Order_Item_Product('Item', 1, '10', '1.5', null, [7 => '0.5', 8 => '1.0'], 10.0)],
            'tax' => [new WC_Order_Item_Tax(7, 'A', 5.0, '0.5'), new WC_Order_Item_Tax(8, 'B', 10.0, '1.0')],
        ], orderNumber: '1047');

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Order 1047, line "Item" carries tax at more than one rate');

        $this->lines($order);
    }

    public function testALineTaxedUnderARateIdTheOrderHasNoTaxItemForIsRefused(): void
    {
        $order = new WC_Order(['line_item' => [new WC_Order_Item_Product('Item', 1, '10', '1.9', null, [7 => '1.9'], 10.0)]], orderNumber: '1047');

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('carries tax under rate id 7, for which the order has no tax item');

        $this->lines($order);
    }

    public function testAnOrderWithOneRateSendsItsStoredTotalTax(): void
    {
        // Round at subtotal on: the tax item holds the tax unrounded, and the
        // order its total tax rounded.
        $order = new WC_Order(['tax' => [new WC_Order_Item_Tax(7, 'DE-MWST-1', 19.0, '11.868613')]], total: '74.34', totalTax: '11.87');
        $data = new WcOrderData($order, PluginConfig::fromValues([]));

        self::assertEquals([new RateTax(19.0, 11.87)], $data->getRateTaxes());
        self::assertSame(74.34, $data->getOrderTotal());
    }

    public function testAnOrderWithSeveralRatesSendsEachAsItsTaxItemsHoldIt(): void
    {
        // Two rate codes at 19 % make one entry; the shipping tax counts in.
        $order = new WC_Order(['tax' => [
            new WC_Order_Item_Tax(7, 'DE-MWST-1', 19.0, '13.7'),
            new WC_Order_Item_Tax(9, 'DE-MWST-2', 19.0, '1.0', '0.95'),
            new WC_Order_Item_Tax(8, 'DE-MWST-ERM-1', 7.0, '0.41'),
        ]], totalTax: '16.06');
        $data = new WcOrderData($order, PluginConfig::fromValues([]));

        self::assertEquals([new RateTax(19.0, 15.65), new RateTax(7.0, 0.41)], $data->getRateTaxes());
    }

    /**
     * WooCommerce's get_tax_totals() keys its entries by rate code, which holds
     * the country, the name and the priority and not the rate: a shop that names
     * its 19 % and 7 % rates alike gets one entry for both.
     */
    public function testRatesThatShareARateCodeKeepTheirOwnTax(): void
    {
        $order = new WC_Order(['tax' => [
            new WC_Order_Item_Tax(7, 'DE-MWST.-1', 19.0, '13.7'),
            new WC_Order_Item_Tax(8, 'DE-MWST.-1', 7.0, '0.41'),
        ]], totalTax: '14.11');
        $data = new WcOrderData($order, PluginConfig::fromValues([]));

        self::assertEquals([new RateTax(19.0, 13.7), new RateTax(7.0, 0.41)], $data->getRateTaxes());
    }

    /** A tax item from before WooCommerce 3.7 records no rate percent. */
    public function testATaxItemWithNoRatePercentIsRefused(): void
    {
        $order = new WC_Order([
            'line_item' => [new WC_Order_Item_Product('Widget', 1, '100.00', '19.00', null, [7 => '19.00'], 100.0)],
            'tax' => [new WC_Order_Item_Tax(7, 'DE-MWST-1', null, '19.00')],
        ], orderNumber: '1048');

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Order 1048 has a tax item for rate id 7 that records no rate.');

        $this->lines($order);
    }

    public function testATaxItemWithNoRatePercentIsRefusedForTheTaxToo(): void
    {
        $order = new WC_Order(['tax' => [new WC_Order_Item_Tax(7, 'DE-MWST-1', null, '19.00')]], totalTax: '19.00', orderNumber: '1048');

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Order 1048 has a tax item for rate id 7 that records no rate.');

        (new WcOrderData($order, PluginConfig::fromValues([])))->getRateTaxes();
    }

    public function testAnOrderWithSeveralRatesHeldUnroundedIsRefused(): void
    {
        $order = new WC_Order(['tax' => [
            new WC_Order_Item_Tax(7, 'DE-MWST-1', 19.0, '16.1158'),
            new WC_Order_Item_Tax(8, 'DE-MWST-ERM-1', 7.0, '0.42875'),
        ]], totalTax: '16.54', orderNumber: '1047');

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Order 1047 holds its tax at more than one rate unrounded');

        (new WcOrderData($order, PluginConfig::fromValues([])))->getRateTaxes();
    }

    /** @return list<WcLineData> */
    private function lines(WC_Order $order): array
    {
        return iterator_to_array((new WcOrderData($order, PluginConfig::fromValues([])))->getProductLines(), false);
    }

    private function onlyProductLine(WC_Product|false|null $product): WcLineData
    {
        $order = new WC_Order([
            'line_item' => [new WC_Order_Item_Product('Widget', 2, '100.00', '19.00', $product, [1 => '19.00'], 100.0)],
            'tax' => [new WC_Order_Item_Tax(1, 'DE-MWST-1', 19.0, '19.00')],
        ]);

        $lines = iterator_to_array((new WcOrderData($order, PluginConfig::fromValues([])))->getProductLines(), false);
        self::assertCount(1, $lines);

        return $lines[0];
    }
}
