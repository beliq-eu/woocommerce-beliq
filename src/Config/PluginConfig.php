<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Config;

use Beliq\Core\Invoice\Address;
use Beliq\Core\Invoice\Party;
use Beliq\Core\Invoice\PaymentMeans;

/**
 * The merchant's plugin settings as a typed value object. The seller is
 * pre-assembled into a Party from the seller-legal fields (name, address,
 * VAT/tax ids, and the BG-6 contact); the seller's bank details become the
 * paymentMeans template. profile is null when the merchant leaves it blank,
 * letting the engine pick its default. triggerEvent holds the WooCommerce order
 * status that generation runs on. buyerVatMetaKey and buyerReferenceMetaKey name
 * the order meta fields the WC_Order wrapper reads the buyer VAT id and buyer
 * reference from; both are empty when the merchant has not mapped them.
 */
final readonly class PluginConfig
{
    /**
     * Standards whose profile is fixed by the standard itself. Sending a profile
     * for these is a hard 422 from the API, so it must be omitted.
     */
    private const PROFILE_FIXED_STANDARDS = ['xrechnung', 'peppol-bis'];

    /**
     * Standards with no hybrid PDF. The API refuses PDF output for these unless
     * the request names a visual to render, and that visual carries no embedded
     * XML: it is a rendering of the invoice, not the invoice. The document this
     * plugin stores against an order has to be the legal one, so PDF output is
     * resolved back to XML for them rather than requesting a picture of it.
     *
     * Same two members as PROFILE_FIXED_STANDARDS today, for a different reason:
     * one is about which profile the standard pins, this one is about whether a
     * hybrid PDF exists at all.
     */
    private const XML_ONLY_STANDARDS = ['xrechnung', 'peppol-bis'];

    private const DEFAULT_BASE_URL = 'https://api.beliq.eu';
    private const DEFAULT_STANDARD = 'zugferd';
    private const DEFAULT_PROFILE = 'en16931';
    private const DEFAULT_OUTPUT = 'pdf';
    private const DEFAULT_ZERO_RATE_CATEGORY = 'Z';

    /** WooCommerce order statuses generation can run on. */
    private const TRIGGER_PROCESSING = 'processing';
    private const TRIGGER_COMPLETED = 'completed';

    /** UNTDID 4461 credit-transfer payment means. 58 is SEPA credit transfer. */
    private const PAYMENT_MEANS_CODES = ['58', '30'];
    private const DEFAULT_PAYMENT_MEANS_CODE = '58';

    public function __construct(
        public bool $enabled,
        public string $apiKey,
        public string $baseUrl,
        public string $standard,
        public ?string $profile,
        public string $output,
        public bool $businessOnly,
        public string $triggerEvent,
        public string $zeroRateCategory,
        public Party $seller,
        public ?PaymentMeans $paymentMeans = null,
        public string $buyerVatMetaKey = '',
        public string $buyerReferenceMetaKey = '',
    ) {
    }

    /**
     * Map raw setting values (short keys) to a typed PluginConfig, applying
     * defaults and coercion. Static and free of instance state, so it maps a
     * plain array of settings without a WordPress runtime and can be asserted
     * directly.
     *
     * @param array<string, mixed> $values
     */
    public static function fromValues(array $values): self
    {
        $str = static function (string $key, string $default = '') use ($values): string {
            $value = $values[$key] ?? null;

            return is_string($value) && trim($value) !== '' ? trim($value) : $default;
        };
        $nullable = static function (string $key) use ($str): ?string {
            $value = $str($key);

            return $value === '' ? null : $value;
        };
        $bool = static function (string $key, bool $default) use ($values): bool {
            return array_key_exists($key, $values) && $values[$key] !== null
                ? (bool) $values[$key]
                : $default;
        };

        $output = $str('output', self::DEFAULT_OUTPUT);
        $output = $output === 'xml' ? 'xml' : self::DEFAULT_OUTPUT;

        $trigger = $str('triggerEvent', self::TRIGGER_PROCESSING);
        if (!in_array($trigger, [self::TRIGGER_PROCESSING, self::TRIGGER_COMPLETED], true)) {
            $trigger = self::TRIGGER_PROCESSING;
        }

        $seller = new Party(
            name: $str('sellerName'),
            address: new Address(
                city: $str('sellerCity'),
                postalCode: $str('sellerPostalCode'),
                countryCode: strtoupper($str('sellerCountryCode')),
                street: $nullable('sellerStreet'),
            ),
            vatId: $nullable('sellerVatId'),
            taxId: $nullable('sellerTaxId'),
            registrationId: $nullable('sellerRegistrationId'),
            email: $nullable('sellerEmail'),
            phone: $nullable('sellerPhone'),
            contactName: $nullable('sellerContactName'),
        );

        // The payment means (BG-16) needs an account to be payable: without an
        // IBAN there is nothing to emit, and XRechnung's BR-DE-23-a rejects a
        // credit transfer (code 58) that carries no IBAN. So it is assembled only
        // when the merchant has configured a bank account.
        $iban = $nullable('sellerIban');
        $paymentMeansCode = $str('paymentMeansCode', self::DEFAULT_PAYMENT_MEANS_CODE);
        if (!in_array($paymentMeansCode, self::PAYMENT_MEANS_CODES, true)) {
            $paymentMeansCode = self::DEFAULT_PAYMENT_MEANS_CODE;
        }
        $paymentMeans = $iban === null ? null : new PaymentMeans(
            typeCode: $paymentMeansCode,
            iban: $iban,
            bic: $nullable('sellerBic'),
            bankName: $nullable('sellerBankName'),
        );

        return new self(
            enabled: $bool('enabled', false),
            apiKey: $str('apiKey'),
            baseUrl: $str('baseUrl', self::DEFAULT_BASE_URL),
            standard: $str('standard', self::DEFAULT_STANDARD),
            profile: $nullable('profile') ?? self::DEFAULT_PROFILE,
            output: $output,
            businessOnly: $bool('businessOnly', true),
            triggerEvent: $trigger,
            zeroRateCategory: $str('zeroRateCategory', self::DEFAULT_ZERO_RATE_CATEGORY),
            seller: $seller,
            paymentMeans: $paymentMeans,
            buyerVatMetaKey: $str('buyerVatMetaKey'),
            buyerReferenceMetaKey: $str('buyerReferenceMetaKey'),
        );
    }

    /**
     * Whether the plugin should generate for an order whose buyer does or does
     * not look like a business. With the business-only scope (the default) a
     * private-consumer order is skipped: checkout data for a consumer is often
     * too thin to form a clean invoice.
     */
    public function allowsBuyer(bool $buyerIsBusiness): bool
    {
        return !$this->businessOnly || $buyerIsBusiness;
    }

    /**
     * The profile to send for the configured standard. XRechnung and Peppol BIS
     * pin their own profile, so it is omitted (null) for those; the profile option
     * only applies to the ZUGFeRD / Factur-X family.
     */
    public function effectiveProfile(): ?string
    {
        return in_array($this->standard, self::PROFILE_FIXED_STANDARDS, true)
            ? null
            : $this->profile;
    }

    /**
     * The `output` to send for the configured standard. XRechnung and Peppol BIS
     * have no hybrid PDF, so the Output setting ("PDF (hybrid, where the format
     * supports it)") resolves to XML for them; the ZUGFeRD / Factur-X family
     * follows the setting as chosen.
     */
    public function effectiveOutput(): string
    {
        if (in_array($this->standard, self::XML_ONLY_STANDARDS, true)) {
            return 'xml';
        }

        return $this->output === 'xml' ? 'xml' : 'pdf';
    }

    /**
     * The file extension the generated document will carry. Follows the output
     * actually sent, so the stored file and the request can never disagree.
     */
    public function expectedFileType(): string
    {
        return $this->effectiveOutput();
    }
}
