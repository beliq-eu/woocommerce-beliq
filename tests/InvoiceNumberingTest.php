<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Tests;

use Beliq\Core\Invoice\Address;
use Beliq\Core\Invoice\Party;
use Beliq\Core\Invoice\PaymentMeans;
use Beliq\Core\Invoice\RateTax;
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

    public function testTheFirstDocumentCarriesTheOrderNumberAndTheDayItIsMade(): void
    {
        $invoice = $this->invoice(new InvoiceHistory(holdsDocument: false, downloadRecorded: false, issued: []));

        self::assertSame('1001', $invoice['number']);
        self::assertSame(self::DAY, $invoice['issueDate']);
        self::assertArrayNotHasKey('precedingInvoiceReference', $invoice);
    }

    public function testAfterADownloadTheNextNamesTheFirstWithTheDayItCarried(): void
    {
        $invoice = $this->invoice(new InvoiceHistory(
            holdsDocument: true,
            downloadRecorded: true,
            issued: [new IssuedInvoice('1001', '2026-12-01')],
        ));

        self::assertSame('1001-2', $invoice['number']);
        self::assertSame(['id' => '1001', 'issueDate' => '2026-12-01'], $invoice['precedingInvoiceReference'] ?? null);
    }

    public function testALaterDocumentMadeAgainBeforeADownloadKeepsItsNumberAndTheInvoiceItReplaces(): void
    {
        $issued = [new IssuedInvoice('1001', '2026-12-01'), new IssuedInvoice('1001-2', '2026-12-03'), new IssuedInvoice('1001-3', '2026-12-05')];

        $invoice = $this->invoice(new InvoiceHistory(holdsDocument: true, downloadRecorded: false, issued: $issued));

        self::assertSame('1001-3', $invoice['number']);
        self::assertSame(self::DAY, $invoice['issueDate']);
        self::assertSame(['id' => '1001-2', 'issueDate' => '2026-12-03'], $invoice['precedingInvoiceReference'] ?? null);
    }

    public function testASecondDocumentAfterOneFrom024KeepsNamingItBeforeItsOwnDownload(): void
    {
        $invoice = $this->invoice(new InvoiceHistory(
            holdsDocument: true,
            downloadRecorded: false,
            issued: [new IssuedInvoice('1001-2', '2026-12-03')],
        ));

        self::assertSame('1001-2', $invoice['number']);
        self::assertSame(['id' => '1001'], $invoice['precedingInvoiceReference'] ?? null);
    }

    public function testTheOrderNumberStaysThePaymentReferenceAndTheBuyerReferenceStaysTheMappedOne(): void
    {
        $invoice = $this->invoice(new InvoiceHistory(holdsDocument: true, downloadRecorded: false, issued: []));

        self::assertSame('1001-2', $invoice['number']);
        self::assertIsArray($invoice['paymentMeans']);
        self::assertSame('1001', $invoice['paymentMeans']['paymentReference']);
        self::assertSame('04011000-12345-67', $invoice['buyerReference']);
    }

    public function testSuffixesMatchWithoutRegardToCaseAndANumberOfAnotherFormDoesNotCount(): void
    {
        $issue = (new InvoiceNumbering())->issue('A-7', new InvoiceHistory(
            holdsDocument: true,
            downloadRecorded: true,
            issued: [new IssuedInvoice('A-70', '2026-11-30'), new IssuedInvoice('B-9-12', '2026-12-01'), new IssuedInvoice('a-7-4', '2026-12-02')],
        ), self::DAY);

        self::assertSame('A-7-5', $issue->number);
        self::assertSame('a-7-4', $issue->preceding?->number);
    }

    public function testTheInvoiceReplacedIsTheLastIssuedNotTheHighestSuffix(): void
    {
        $issue = (new InvoiceNumbering())->issue('1001', new InvoiceHistory(
            holdsDocument: true,
            downloadRecorded: true,
            issued: [new IssuedInvoice('1001-2', '2026-12-01'), new IssuedInvoice('X-1001', '2026-12-03')],
        ), self::DAY);

        self::assertSame('1001-3', $issue->number);
        self::assertSame('X-1001', $issue->preceding?->number);
    }

    public function testAfterTheOrderWasRenumberedTheNextNamesTheInvoiceItReallyReplaces(): void
    {
        $issue = (new InvoiceNumbering())->issue('2026-7', new InvoiceHistory(
            holdsDocument: true,
            downloadRecorded: true,
            issued: [new IssuedInvoice('A-7', '2026-12-01')],
        ), self::DAY);

        self::assertSame('2026-7', $issue->number);
        self::assertTrue($issue->newNumber);
        self::assertSame('A-7', $issue->preceding?->number);
        self::assertSame('2026-12-01', $issue->preceding?->issueDate);
    }

    public function testARenumberedOrdersDocumentMadeAgainBeforeADownloadKeepsItsNumber(): void
    {
        $issue = (new InvoiceNumbering())->issue('2026-7', new InvoiceHistory(
            holdsDocument: true,
            downloadRecorded: false,
            issued: [new IssuedInvoice('A-7', '2026-12-01')],
        ), self::DAY);

        self::assertSame('A-7', $issue->number);
        self::assertNull($issue->preceding);
    }

    public function testOnlyANewNumberReplacesAnInvoice(): void
    {
        $numbering = new InvoiceNumbering();
        $issued = [new IssuedInvoice('1001', '2026-12-01')];

        $kept = $numbering->issue('1001', new InvoiceHistory(true, false, $issued), self::DAY);
        $new = $numbering->issue('1001', new InvoiceHistory(true, true, $issued), self::DAY);

        self::assertNull($kept->replaces());
        self::assertSame('1001', $new->replaces()?->number);
    }

    /** @return array<string, mixed> */
    private function invoice(InvoiceHistory $history): array
    {
        $order = new StubOrderData(
            productLines: [new StubLineData('Widget', 1.0, 100.0, 19.0, sku: 'WID-1')],
            orderNumber: self::ORDER_NUMBER,
            issueDateYmd: self::ORDER_CREATED,
            billingCompany: 'Kaeufer AG',
            buyerVatId: 'DE987654321',
            buyerReferenceRaw: '04011000-12345-67',
            rateTaxes: [new RateTax(19.0, 19.0)],
            orderTotal: 119.0,
            priceDecimals: 2,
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
