<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Order;

use Beliq\Core\Exception\MissingOrderDataException;
use Beliq\Core\Invoice\Address;
use Beliq\Core\Invoice\Party;
use Beliq\Core\Invoice\SourceLine;
use Beliq\Core\Invoice\SourceOrder;
use Beliq\WooCommerce\Config\PluginConfig;

/**
 * Builds a normalized SourceOrder from a WooCommerce order. This is the
 * WooCommerce-specific half of the plugin; everything downstream (the mapper,
 * the client) is platform-agnostic.
 *
 * The order is read through the OrderData / LineData seam rather than WC_Order
 * directly, so this mapping runs and is tested without booting WordPress. The
 * lines, the tax and the total are the store's own figures. The seller comes
 * from plugin config, the buyer from the order's billing fields. A value the
 * invoice needs and the order does not hold stops the invoice, naming it.
 */
final class WooOrderAdapter
{
    /** The label of the buyer reference setting in the plugin's settings, named in a refusal. */
    private const BUYER_REFERENCE_SETTING = 'Buyer reference meta key';

    /**
     * Standards that refuse an invoice without a buyer reference (BT-10):
     * XRechnung by BR-DE-15, Peppol BIS by PEPPOL-EN16931-R003, which accepts an
     * order reference (BT-13) instead; the plugin sends none.
     */
    private const BUYER_REFERENCE_STANDARDS = ['xrechnung', 'peppol-bis'];

    /**
     * The profile up to 0.2.5 offered and no longer does. Factur-X's Extended
     * rules apply BR-CO-25, which needs a due date (BT-9) or payment terms
     * (BT-20) when an amount is due, and the plugin sends neither, so no
     * Extended invoice from it passed. A shop that chose it still holds the
     * value, and its orders are refused, naming it. The settings page then
     * shows the first option, EN 16931, selected, so the refusal says to save.
     */
    private const RETIRED_PROFILE = 'extended';

    /**
     * Whether the buyer looks like a business: a billing company or a buyer VAT
     * ID. The business-only setting decides on this before any invoice value is
     * read, so an order it skips is never refused for a value only its invoice
     * would need.
     */
    public function buyerIsBusiness(OrderData $order): bool
    {
        return $this->emptyToNull($order->getBillingCompany()) !== null
            || $this->emptyToNull($order->getBuyerVatId()) !== null;
    }

    public function toSourceOrder(OrderData $order, PluginConfig $config): SourceOrder
    {
        $number = $order->getOrderNumber();
        if ($config->effectiveProfile() === self::RETIRED_PROFILE) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the order shows the message through wp_kses_post() in its note and esc_html() in the beliq box, and it is logged.
            throw new MissingOrderDataException(sprintf('Order %s is under the profile Extended, which the plugin no longer offers: an Extended invoice needs a due date (BT-9) or payment terms (BT-20) (BR-CO-25), and the plugin sends neither. Choose EN 16931 or Basic WL under "Profile" and save.', $number));
        }

        $lines = [];
        foreach ($order->getProductLines() as $line) {
            $lines[] = $this->toSourceLine($line, $number);
        }
        foreach ($order->getShippingLines() as $line) {
            $lines[] = $this->toSourceLine($line, $number);
        }
        foreach ($order->getFeeLines() as $line) {
            $lines[] = $this->toSourceLine($line, $number);
        }

        $company = $this->emptyToNull($order->getBillingCompany());
        $vatId = $this->emptyToNull($order->getBuyerVatId());

        return new SourceOrder(
            number: $number,
            issueDate: $order->getIssueDateYmd(),
            currencyCode: $order->getCurrency(),
            seller: $config->seller,
            buyer: $this->buildBuyer($order, $company, $vatId),
            lines: $lines,
            rateTaxes: $order->getRateTaxes(),
            orderTotal: $order->getOrderTotal(),
            priceDecimals: $order->getPriceDecimals(),
            paymentMeans: $config->paymentMeans?->withReference($number),
            buyerReference: $this->buyerReference($order, $number, $config->standard),
            zeroRateCategory: $config->zeroRateCategory,
        );
    }

    /**
     * A line's price is its net (InvoiceMapper), and the item net price (BT-146)
     * shall not be negative (BR-27). So a line below zero, such as a fee booked
     * as a discount, cannot be stated as an invoice line, and the order is
     * refused, naming it.
     */
    private function toSourceLine(LineData $line, string $orderNumber): SourceLine
    {
        if ($line->getNetTotal() < 0.0) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the order shows the message through wp_kses_post() in its note and esc_html() in the beliq box, and it is logged.
            throw new MissingOrderDataException(sprintf('Order %s, line "%s" has a net below zero, and an invoice line cannot carry a negative price (EN 16931 BR-27).', $orderNumber, $line->getName()));
        }

        return new SourceLine(
            description: $line->getName(),
            quantity: $line->getQuantity(),
            lineNetTotal: $line->getNetTotal(),
            vatRate: $line->getTaxRatePercent(),
            itemId: $this->emptyToNull($line->getSku()),
        );
    }

    private function buildBuyer(OrderData $order, ?string $company, ?string $vatId): Party
    {
        $personName = trim(($order->getBillingFirstName() ?? '') . ' ' . ($order->getBillingLastName() ?? ''));
        // The buyer name (BT-44) is required (BR-07), and no specification gives
        // one for a buyer the order does not name.
        $name = $company ?? ($personName !== '' ? $personName : null)
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the order shows the message through wp_kses_post() in its note and esc_html() in the beliq box, and it is logged.
            ?? throw new MissingOrderDataException(sprintf('Order %s has no buyer name: it holds no billing company and no billing first or last name.', $order->getOrderNumber()));

        $address = new Address(
            city: $order->getBillingCity(),
            postalCode: $order->getBillingPostcode(),
            countryCode: $order->getBillingCountry(),
            street: $this->emptyToNull($order->getBillingStreet()),
            additionalStreet: $this->emptyToNull($order->getBillingStreet2()),
            state: $this->emptyToNull($order->getBillingState()),
        );

        return new Party(
            name: $name,
            address: $address,
            vatId: $vatId,
            email: $this->emptyToNull($order->getBillingEmail()),
            contactName: $company !== null && $personName !== '' ? $personName : null,
        );
    }

    /**
     * The buyer reference (BT-10), only as the order holds it in the meta field
     * the merchant mapped: it is a reference the buyer assigned, such as a
     * Leitweg-ID, and nothing else the order holds is one. Without it, a standard
     * that needs one gets no invoice.
     */
    private function buyerReference(OrderData $order, string $orderNumber, string $standard): ?string
    {
        $reference = $this->firstNonEmpty([$order->getBuyerReferenceRaw()]);
        if ($reference === null && in_array($standard, self::BUYER_REFERENCE_STANDARDS, true)) {
            // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the order shows the message through wp_kses_post() in its note and esc_html() in the beliq box, and it is logged.
            throw new MissingOrderDataException(sprintf(
                'Order %s has no buyer reference (BT-10), which %s needs: map the order field that holds it in the setting "%s".',
                $orderNumber,
                $standard === 'xrechnung' ? 'XRechnung' : 'Peppol BIS',
                self::BUYER_REFERENCE_SETTING,
            ));
            // phpcs:enable WordPress.Security.EscapeOutput.ExceptionNotEscaped
        }

        return $reference;
    }

    /**
     * @param array<int, string|null> $values
     */
    private function firstNonEmpty(array $values): ?string
    {
        foreach ($values as $value) {
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return null;
    }

    private function emptyToNull(?string $value): ?string
    {
        return $value !== null && trim($value) !== '' ? $value : null;
    }
}
