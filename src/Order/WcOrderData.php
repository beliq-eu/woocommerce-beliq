<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Order;

use Beliq\Core\Exception\MissingOrderDataException;
use Beliq\Core\Invoice\Decimal;
use Beliq\Core\Invoice\RateTax;
use Beliq\WooCommerce\Config\PluginConfig;
use WC_Order;
use WC_Order_Item;
use WC_Order_Item_Product;
use WC_Order_Item_Tax;
use WC_Product;

/**
 * The OrderData seam implemented over a live WC_Order. It reads billing fields,
 * line collections, the order's tax and total, and the two configured meta keys
 * (buyer VAT id, buyer reference) through the order CRUD API, so it works the
 * same under HPOS and the legacy posts store. All EN 16931 mapping decisions
 * stay in WooOrderAdapter; this class only exposes what the order holds.
 *
 * Every amount is one WooCommerce holds: a line's net as
 * WC_Order::get_line_total() rounds it under the store's decimals, the tax and
 * the total as the order stores them. A line's rate is the one the order's own
 * tax item records, which stays as it was when the rate is later changed or
 * deleted in the tax settings.
 */
final class WcOrderData implements OrderData
{
    /** The label of WooCommerce's tax setting, named in a refusal. */
    private const ROUND_AT_SUBTOTAL_SETTING = 'Rounding: Round tax at subtotal level, instead of rounding per line';

    public function __construct(
        private readonly WC_Order $order,
        private readonly PluginConfig $config,
    ) {
    }

    public function getOrderNumber(): string
    {
        return (string) $this->order->get_order_number();
    }

    public function getIssueDateYmd(): string
    {
        $created = $this->order->get_date_created();

        return $created !== null ? $created->date('Y-m-d') : gmdate('Y-m-d');
    }

    public function getCurrency(): string
    {
        return (string) $this->order->get_currency();
    }

    public function getBillingCompany(): ?string
    {
        return $this->emptyToNull($this->order->get_billing_company());
    }

    public function getBillingFirstName(): ?string
    {
        return $this->emptyToNull($this->order->get_billing_first_name());
    }

    public function getBillingLastName(): ?string
    {
        return $this->emptyToNull($this->order->get_billing_last_name());
    }

    public function getBillingEmail(): ?string
    {
        return $this->emptyToNull($this->order->get_billing_email());
    }

    public function getBillingCity(): string
    {
        return (string) $this->order->get_billing_city();
    }

    public function getBillingPostcode(): string
    {
        return (string) $this->order->get_billing_postcode();
    }

    public function getBillingCountry(): string
    {
        return (string) $this->order->get_billing_country();
    }

    public function getBillingStreet(): ?string
    {
        return $this->emptyToNull($this->order->get_billing_address_1());
    }

    public function getBillingStreet2(): ?string
    {
        return $this->emptyToNull($this->order->get_billing_address_2());
    }

    public function getBillingState(): ?string
    {
        return $this->emptyToNull($this->order->get_billing_state());
    }

    public function getBuyerVatId(): ?string
    {
        return $this->metaOrNull($this->config->buyerVatMetaKey);
    }

    public function getBuyerReferenceRaw(): ?string
    {
        return $this->metaOrNull($this->config->buyerReferenceMetaKey);
    }

    /** @return iterable<WcLineData> */
    public function getProductLines(): iterable
    {
        foreach ($this->order->get_items('line_item') as $item) {
            $sku = null;
            if ($item instanceof WC_Order_Item_Product) {
                $product = $item->get_product();
                $sku = $product instanceof WC_Product ? $this->emptyToNull($product->get_sku()) : null;
            }

            yield $this->line($item, (float) $item->get_quantity(), $sku);
        }
    }

    /** @return iterable<WcLineData> */
    public function getShippingLines(): iterable
    {
        foreach ($this->order->get_items('shipping') as $item) {
            yield $this->line($item, 1.0, null);
        }
    }

    /** @return iterable<WcLineData> */
    public function getFeeLines(): iterable
    {
        foreach ($this->order->get_items('fee') as $item) {
            yield $this->line($item, 1.0, null);
        }
    }

    /**
     * The tax the order holds per rate, only as it holds it. With "Round tax at
     * subtotal level" off each tax item holds its rate's tax rounded to the
     * store's decimals. With it on the tax items hold the tax unrounded, and the
     * only rounded tax figure is the order's total tax (get_total_tax()). So an
     * order with one rate sends that total, and an order with more than one rate
     * whose tax per rate has more decimals than the store's prices is refused:
     * no figure of the shop states its tax per rate. The order's own figures
     * decide this, not the setting, which can have changed since the order.
     */
    public function getRateTaxes(): array
    {
        // Each tax item, and not get_tax_totals(), which keys its entries by rate
        // code: the code holds the country, the name and the priority, so two
        // rates named alike share one entry.
        $byRate = [];
        foreach ($this->order->get_items('tax') as $tax) {
            if (!$tax instanceof WC_Order_Item_Tax) {
                continue;
            }
            $rate = $this->ratePercent($tax);
            $byRate[Decimal::shortest($rate)][] = [$rate, Decimal::sum((float) $tax->get_tax_total(), (float) $tax->get_shipping_tax_total())];
        }

        if (count($byRate) === 1) {
            return [new RateTax(array_values($byRate)[0][0][0], (float) $this->order->get_total_tax())];
        }

        $decimals = wc_get_price_decimals();
        $rateTaxes = [];
        foreach ($byRate as $entries) {
            $amount = Decimal::sum(...array_column($entries, 1));
            if (Decimal::places($amount) > $decimals) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the order shows the message through wp_kses_post() in its note and esc_html() in the beliq box, and it is logged.
                throw new MissingOrderDataException(sprintf('Order %s holds its tax at more than one rate unrounded, as WooCommerce does with "%s" on, so no figure of the order states the tax at each rate.', $this->getOrderNumber(), self::ROUND_AT_SUBTOTAL_SETTING));
            }
            $rateTaxes[] = new RateTax($entries[0][0], $amount);
        }

        return $rateTaxes;
    }

    public function getOrderTotal(): float
    {
        return (float) $this->order->get_total();
    }

    public function getPriceDecimals(): int
    {
        return wc_get_price_decimals();
    }

    /**
     * For the line_item, shipping and fee types, get_items() returns
     * WC_Order_Item_Product, WC_Order_Item_Shipping and WC_Order_Item_Fee unless a
     * plugin remaps the class through woocommerce_get_order_item_classname, and
     * each of the three defines get_taxes(). The WooCommerce stubs type
     * get_items() as returning the base class, which defines no get_taxes(), so
     * PHPStan's method.notFound is ignored at the call.
     */
    private function line(WC_Order_Item $item, float $quantity, ?string $sku): WcLineData
    {
        return new WcLineData(
            name: (string) $item->get_name(),
            quantity: $quantity,
            netTotal: (float) $this->order->get_line_total($item, false, true),
            taxRatePercent: $this->lineRate($item),
            sku: $sku,
        );
    }

    /**
     * The rate of the one tax rate id the line carries tax under, from the
     * order's tax item for that id. A line with no tax carries rate 0. A line
     * taxed at more than one rate cannot be stated as one invoice line, and a
     * rate id with no tax item on the order names no rate, so both are refused.
     */
    private function lineRate(WC_Order_Item $item): float
    {
        $taxes = $item->get_taxes(); // @phpstan-ignore method.notFound (see line())
        $totals = is_array($taxes['total'] ?? null) ? $taxes['total'] : [];

        $rateIds = [];
        foreach ($totals as $rateId => $amount) {
            if ((float) $amount !== 0.0) {
                $rateIds[] = (int) $rateId;
            }
        }
        if ($rateIds === []) {
            return 0.0;
        }

        $label = sprintf('Order %s, line "%s"', $this->getOrderNumber(), (string) $item->get_name());
        if (count($rateIds) > 1) {
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the order shows the message through wp_kses_post() in its note and esc_html() in the beliq box, and it is logged.
            throw new MissingOrderDataException($label . ' carries tax at more than one rate; an invoice line has one.');
        }

        return $this->taxItemRate($rateIds[0])
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the order shows the message through wp_kses_post() in its note and esc_html() in the beliq box, and it is logged.
            ?? throw new MissingOrderDataException(sprintf('%s carries tax under rate id %d, for which the order has no tax item.', $label, $rateIds[0]));
    }

    private function taxItemRate(int $rateId): ?float
    {
        foreach ($this->order->get_items('tax') as $tax) {
            if ($tax instanceof WC_Order_Item_Tax && (int) $tax->get_rate_id() === $rateId) {
                return $this->ratePercent($tax);
            }
        }

        return null;
    }

    /**
     * A tax item made before WooCommerce 3.7 records no rate percent, and names
     * no rate: WC_Order_Item_Tax's $extra_data defaults rate_percent to null,
     * which its stubs type as float.
     */
    private function ratePercent(WC_Order_Item_Tax $tax): float
    {
        $percent = $tax->get_rate_percent();
        if ($percent === null) { // @phpstan-ignore identical.alwaysFalse (see the docblock)
            // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the order shows the message through wp_kses_post() in its note and esc_html() in the beliq box, and it is logged.
            throw new MissingOrderDataException(sprintf('Order %s has a tax item for rate id %d that records no rate.', $this->getOrderNumber(), (int) $tax->get_rate_id()));
        }

        return (float) $percent;
    }

    private function metaOrNull(string $metaKey): ?string
    {
        if ($metaKey === '') {
            return null;
        }

        $value = $this->order->get_meta($metaKey);

        return is_string($value) ? $this->emptyToNull($value) : null;
    }

    private function emptyToNull(?string $value): ?string
    {
        return $value !== null && trim($value) !== '' ? $value : null;
    }
}
