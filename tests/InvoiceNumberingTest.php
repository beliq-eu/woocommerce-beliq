<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Tests;

use Beliq\Core\Invoice\Address;
use Beliq\Core\Invoice\Party;
use Beliq\Core\Invoice\PaymentMeans;
use Beliq\Core\Service\InvoiceMapper;
use Beliq\WooCommerce\Config\PluginConfig;
use Beliq\WooCommerce\Invoice\InvoiceHistory;
use Beliq\WooCommerce\Invoice\InvoiceNumbering;
use Beliq\WooCommerce\Invoice\IssuedInvoice;
use Beliq\WooCommerce\Order\WooOrderAdapter;
use Beliq\WooCommerce\Tests\Support\StubLineData;
use Beliq\WooCommerce\Tests\Support\StubOrderData;
use PHPUnit\Framework\TestCase;

/**
 * The generate body of an order's later documents, built as InvoiceGenerator
 * builds it: the adapter, the mapper, then the number, issue date and preceding
 * invoice the order's history calls for.
 */
final class InvoiceNumberingTest extends TestCase
{
    private const ORDER_NUMBER = '1001';
    private const ORDER_CREATED = '2026-07-01';
    private const DAY = '2026-12-08';

    public function testAfterADownloadOfADocumentFrom024TheNextIsANewInvoiceThatNamesIt(): void
    {
        $invoice = $this->invoice(new InvoiceHistory(holdsDocument: true, downloadRecorded: false, issued: []));

        self::assertSame('1001-2', $invoice['number']);
        self::assertSame(self::DAY, $invoice['issueDate']);
        self::assertSame(['id' => '1001'], $invoice['precedingInvoiceReference'] ?? null);
    }

    public function testAThirdDocumentNamesTheSecondWithTheDayItCarried(): void
    {
        $invoice = $this->invoice(new InvoiceHistory(
            holdsDocument: true,
            downloadRecorded: true,
            issued: [new IssuedInvoice('1001-2', '2026-12-01')],
        ));

        self::assertSame('1001-3', $invoice['number']);
        self::assertSame(self::DAY, $invoice['issueDate']);
        self::assertSame(['id' => '1001-2', 'issueDate' => '2026-12-01'], $invoice['precedingInvoiceReference'] ?? null);
    }

    public function testBeforeADownloadTheDocumentKeepsItsNumberAndTakesTheDay(): void
    {
        $invoice = $this->invoice(new InvoiceHistory(
            holdsDocument: true,
            downloadRecorded: false,
            issued: [new IssuedInvoice('1001', '2026-12-01')],
        ));

        self::assertSame('1001', $invoice['number']);
        self::assertSame(self::DAY, $invoice['issueDate']);
        self::assertArrayNotHasKey('precedingInvoiceReference', $invoice);
    }

    /** @return array<string, mixed> */
    private function invoice(InvoiceHistory $history): array
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Widget', 1.0, 100.0, 19.0, taxRatePercent: 19.0, sku: 'WID-1')],
            orderNumber: self::ORDER_NUMBER,
            issueDateYmd: self::ORDER_CREATED,
            billingCompany: 'Kaeufer AG',
            buyerVatId: 'DE987654321',
        );
        $config = $this->config();
        $source = (new WooOrderAdapter())->toSourceOrder($order, $config);
        $body = (new InvoiceMapper())->toGenerateBody($source, $config->standard, $config->effectiveOutput(), $config->effectiveProfile());

        $body = (new InvoiceNumbering())->issue($source->number, $history, self::DAY)->applyTo($body);
        self::assertIsArray($body['invoice']);

        return $body['invoice'];
    }

    private function config(): PluginConfig
    {
        return new PluginConfig(
            enabled: true,
            apiKey: 'test-key',
            baseUrl: 'https://api.beliq.eu',
            standard: 'xrechnung',
            profile: 'en16931',
            output: 'xml',
            businessOnly: true,
            triggerEvent: 'processing',
            zeroRateCategory: 'Z',
            seller: new Party('Seller GmbH', new Address('Berlin', '10115', 'DE'), vatId: 'DE999999999'),
            paymentMeans: new PaymentMeans('58', 'DE89370400440532013000', 'COBADEFFXXX', 'Commerzbank'),
        );
    }
}
