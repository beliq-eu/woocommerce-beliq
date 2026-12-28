<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Tests;

use Beliq\Core\Exception\MissingOrderDataException;
use Beliq\Core\Invoice\Address;
use Beliq\Core\Invoice\Party;
use Beliq\Core\Invoice\PaymentMeans;
use Beliq\Core\Invoice\RateTax;
use Beliq\WooCommerce\Config\PluginConfig;
use Beliq\WooCommerce\Order\WooOrderAdapter;
use Beliq\WooCommerce\Tests\Support\StubLineData;
use Beliq\WooCommerce\Tests\Support\StubOrderData;
use PHPUnit\Framework\TestCase;

final class WooOrderAdapterTest extends TestCase
{
    private WooOrderAdapter $adapter;

    protected function setUp(): void
    {
        $this->adapter = new WooOrderAdapter();
    }

    public function testScalarsLinesTaxAndTotalPassThroughAsTheStoreHoldsThem(): void
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Widget', 2.0, 200.0, 19.0, sku: 'WID-1')],
            orderNumber: 'WC-2001',
            issueDateYmd: '2026-07-02',
            currency: 'EUR',
            billingCompany: 'ACME GmbH',
            billingFirstName: 'Ada',
            billingLastName: 'Byte',
            billingEmail: 'buyer@acme.test',
            billingCity: 'Berlin',
            billingPostcode: '10115',
            billingCountry: 'DE',
            billingStreet: 'Hauptstrasse 1',
            buyerVatId: 'DE123456789',
            rateTaxes: [new RateTax(19.0, 38.0)],
            orderTotal: 238.0,
            priceDecimals: 2,
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertSame('WC-2001', $source->number);
        self::assertSame('2026-07-02', $source->issueDate);
        self::assertSame('EUR', $source->currencyCode);
        self::assertSame('Z', $source->zeroRateCategory);

        self::assertSame('ACME GmbH', $source->buyer->name);
        self::assertSame('DE123456789', $source->buyer->vatId);
        self::assertSame('buyer@acme.test', $source->buyer->email);
        self::assertSame('Ada Byte', $source->buyer->contactName);
        self::assertSame('Berlin', $source->buyer->address->city);
        self::assertSame('10115', $source->buyer->address->postalCode);
        self::assertSame('DE', $source->buyer->address->countryCode);
        self::assertSame('Hauptstrasse 1', $source->buyer->address->street);
        self::assertTrue($this->adapter->buyerIsBusiness($order));

        self::assertCount(1, $source->lines);
        self::assertSame(200.0, $source->lines[0]->lineNetTotal);
        self::assertSame(19.0, $source->lines[0]->vatRate);
        self::assertSame('WID-1', $source->lines[0]->itemId);
        self::assertSame('Widget', $source->lines[0]->description);
        self::assertEquals([new RateTax(19.0, 38.0)], $source->rateTaxes);
        self::assertSame(238.0, $source->orderTotal);
    }

    public function testZeroTaxLineYieldsZeroRate(): void
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Export good', 3.0, 300.0, sku: 'EX-1')],
            billingCompany: 'Overseas Inc',
            buyerVatId: 'CHE123456789',
            billingCountry: 'CH',
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertSame(300.0, $source->lines[0]->lineNetTotal);
        self::assertSame(0.0, $source->lines[0]->vatRate);
    }

    public function testShippingAndFeeLinesAreIncluded(): void
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Book', 1.0, 20.0, 7.0, sku: 'BK-1')],
            shippingLines: [new StubLineData('Standard shipping', 1.0, 5.0, 19.0)],
            feeLines: [new StubLineData('Gift wrap', 1.0, 2.0, 19.0)],
            billingCompany: 'Kim Trading',
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertCount(3, $source->lines);
        self::assertSame('Book', $source->lines[0]->description);
        self::assertSame('Standard shipping', $source->lines[1]->description);
        self::assertSame(5.0, $source->lines[1]->lineNetTotal);
        self::assertSame(19.0, $source->lines[1]->vatRate);
        self::assertSame('Gift wrap', $source->lines[2]->description);
        self::assertSame(2.0, $source->lines[2]->lineNetTotal);
    }

    public function testAFeeBelowZeroIsRefusedNamingIt(): void
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Book', 1.0, 20.0, 7.0, sku: 'BK-1')],
            feeLines: [new StubLineData('Loyalty discount', 1.0, -2.0, 19.0)],
            orderNumber: 'WC-2001',
            billingCompany: 'Kim Trading',
        );

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Order WC-2001, line "Loyalty discount" has a net below zero');

        $this->adapter->toSourceOrder($order, $this->config());
    }

    public function testFullyDiscountedLineCarriesItsZeroNet(): void
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Freebie', 1.0, 0.0, sku: 'FR-1')],
            billingCompany: 'Co',
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertSame(0.0, $source->lines[0]->lineNetTotal);
        self::assertSame(0.0, $source->lines[0]->vatRate);
    }

    public function testCompanyWithoutVatStillCountsAsBusiness(): void
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Item', 1.0, 100.0, 19.0, sku: 'I-1')],
            billingFirstName: 'Kim',
            billingLastName: 'Lee',
            billingCompany: 'Kim Trading',
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertSame('Kim Trading', $source->buyer->name);
        self::assertNull($source->buyer->vatId);
        self::assertSame('Kim Lee', $source->buyer->contactName);
        self::assertTrue($this->adapter->buyerIsBusiness($order));
    }

    public function testVatWithoutCompanyStillCountsAsBusiness(): void
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Item', 1.0, 100.0, 19.0, sku: 'I-1')],
            billingFirstName: 'Max',
            billingLastName: 'Muster',
            buyerVatId: 'FR12345678901',
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertSame('Max Muster', $source->buyer->name);
        self::assertSame('FR12345678901', $source->buyer->vatId);
        // No company, so no separate contact person is set.
        self::assertNull($source->buyer->contactName);
        self::assertTrue($this->adapter->buyerIsBusiness($order));
    }

    public function testPrivateConsumerIsNotBusiness(): void
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Book', 1.0, 20.0, 7.0, sku: 'BK-1')],
            billingFirstName: 'Jane',
            billingLastName: 'Roe',
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertSame('Jane Roe', $source->buyer->name);
        self::assertNull($source->buyer->vatId);
        self::assertNull($source->buyer->contactName);
        self::assertFalse($this->adapter->buyerIsBusiness($order));
    }

    public function testABuyerWithNoNameIsRefused(): void
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Item', 1.0, 100.0, 19.0, sku: 'I-1')],
            orderNumber: 'WC-2001',
            buyerVatId: 'DE123456789',
        );

        $this->expectException(MissingOrderDataException::class);
        $this->expectExceptionMessage('Order WC-2001 has no buyer name');

        $this->adapter->toSourceOrder($order, $this->config());
    }

    public function testBuyerReferenceIsTheMappedMetaAsTheOrderHoldsIt(): void
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Item', 1.0, 100.0, 19.0, sku: 'I-1')],
            billingCompany: 'Behoerde',
            buyerReferenceRaw: ' 04011000-12345-67 ',
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertSame('04011000-12345-67', $source->buyerReference);
    }

    public function testNoMappedBuyerReferenceSendsNoneWhereTheStandardNeedsNone(): void
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Item', 1.0, 100.0, 19.0, sku: 'I-1')],
            orderNumber: 'WC-2001',
            billingCompany: 'BX',
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertNull($source->buyerReference);
    }

    public function testTheExtendedProfileIsRefusedNamingTheSetting(): void
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Item', 1.0, 100.0, 19.0, sku: 'I-1')],
            orderNumber: 'WC-2001',
            billingCompany: 'BX',
        );

        try {
            $this->adapter->toSourceOrder($order, $this->config(profile: 'extended'));
            self::fail('An order under the profile Extended got an invoice.');
        } catch (MissingOrderDataException $e) {
            self::assertStringStartsWith('Order WC-2001 is under the profile Extended, which the plugin no longer offers', $e->getMessage());
            // The order shows 255 characters, and the end says what to do.
            self::assertStringEndsWith('Choose EN 16931 or Basic WL under "Profile" and save.', $e->getMessage());
            self::assertLessThanOrEqual(255, mb_strlen($e->getMessage()));
        }
    }

    public function testAStoredExtendedProfileIsNoRefusalWhereTheStandardPinsItsOwn(): void
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Item', 1.0, 100.0, 19.0, sku: 'I-1')],
            orderNumber: 'WC-2001',
            billingCompany: 'BX',
            buyerReferenceRaw: '04011000-12345-67',
        );

        $source = $this->adapter->toSourceOrder($order, $this->config(standard: 'xrechnung', profile: 'extended'));

        self::assertSame('WC-2001', $source->number);
    }

    public function testPaymentMeansCarriesTheOrderNumberAsReference(): void
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Item', 1.0, 100.0, 19.0, sku: 'I-1')],
            orderNumber: 'WC-2001',
            billingCompany: 'BX',
        );

        $config = $this->config(new PaymentMeans('58', 'DE89370400440532013000', 'COBADEFFXXX', 'Commerzbank'));
        $source = $this->adapter->toSourceOrder($order, $config);

        self::assertNotNull($source->paymentMeans);
        self::assertSame('58', $source->paymentMeans->typeCode);
        self::assertSame('DE89370400440532013000', $source->paymentMeans->iban);
        // The configured template carries no reference; the adapter injects the order number (BT-83).
        self::assertSame('WC-2001', $source->paymentMeans->paymentReference);
    }

    public function testNoPaymentMeansWhenConfigHasNone(): void
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Item', 1.0, 100.0, 19.0, sku: 'I-1')],
            billingCompany: 'BX',
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertNull($source->paymentMeans);
    }

    public function testDeletedProductWithNoSkuDoesNotCrash(): void
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Deleted product', 1.0, 100.0, 19.0)],
            billingCompany: 'BX',
        );

        $source = $this->adapter->toSourceOrder($order, $this->config());

        self::assertNull($source->lines[0]->itemId);
        self::assertSame(100.0, $source->lines[0]->lineNetTotal);
    }

    private function config(?PaymentMeans $paymentMeans = null, string $standard = 'zugferd', string $profile = 'en16931'): PluginConfig
    {
        return new PluginConfig(
            enabled: true,
            apiKey: 'test-key',
            baseUrl: 'https://api.beliq.eu',
            standard: $standard,
            profile: $profile,
            output: 'pdf',
            businessOnly: true,
            triggerEvent: 'processing',
            zeroRateCategory: 'Z',
            seller: new Party('Seller GmbH', new Address('Berlin', '10115', 'DE'), vatId: 'DE999999999'),
            paymentMeans: $paymentMeans,
        );
    }
}
