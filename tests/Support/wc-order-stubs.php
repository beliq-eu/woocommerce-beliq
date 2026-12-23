<?php declare(strict_types=1);

/**
 * The slice of WooCommerce's order classes that WcOrderData reads. WooCommerce
 * is not loaded in the offline suite, so these stand in for it with the same
 * class and method names, holding fixed values. Where a method of WooCommerce
 * computes a figure, such as WC_Order::get_line_total() rounding a line's net,
 * the stand-in returns the figure a real store answered, so a test holds what
 * WooCommerce gave and not a model of it.
 */

class WC_Product
{
    public function __construct(private readonly string $sku)
    {
    }

    public function get_sku(): string
    {
        return $this->sku;
    }
}

class WC_Order_Item
{
    public function __construct(private readonly string $name)
    {
    }

    public function get_name(): string
    {
        return $this->name;
    }
}

class WC_Order_Item_Product extends WC_Order_Item
{
    /**
     * @param WC_Product|false|null $product what get_product() returns, as wc_get_product() may
     * @param array<int, string> $taxes the line's `_line_tax_data` total, by tax rate id
     * @param float|null $roundedTotal what WC_Order::get_line_total($item, false, true) answered for the line
     */
    public function __construct(
        string $name,
        private readonly int $quantity,
        private readonly string $total,
        private readonly string $totalTax,
        private readonly WC_Product|false|null $product,
        private readonly array $taxes = [],
        public readonly ?float $roundedTotal = null,
    ) {
        parent::__construct($name);
    }

    public function get_quantity(): int
    {
        return $this->quantity;
    }

    public function get_total(): string
    {
        return $this->total;
    }

    public function get_total_tax(): string
    {
        return $this->totalTax;
    }

    /** @return array{total: array<int, string>} */
    public function get_taxes(): array
    {
        return ['total' => $this->taxes];
    }

    public function get_product(): WC_Product|false|null
    {
        return $this->product;
    }
}

class WC_Order_Item_Tax extends WC_Order_Item
{
    public function __construct(
        private readonly int $rateId,
        private readonly string $rateCode,
        private readonly float $ratePercent,
        private readonly string $taxTotal,
        private readonly string $shippingTaxTotal = '0',
    ) {
        parent::__construct($rateCode);
    }

    public function get_rate_id(): int
    {
        return $this->rateId;
    }

    public function get_rate_code(): string
    {
        return $this->rateCode;
    }

    public function get_rate_percent(): float
    {
        return $this->ratePercent;
    }

    public function get_tax_total(): string
    {
        return $this->taxTotal;
    }

    public function get_shipping_tax_total(): string
    {
        return $this->shippingTaxTotal;
    }
}

class WC_Order
{
    /**
     * @param array<string, list<WC_Order_Item>> $itemsByType
     * @param array<string, string> $billing billing fields by the name after `get_billing_`
     * @param array<string, string> $meta order meta by key
     */
    public function __construct(
        private readonly array $itemsByType,
        private readonly string $total = '0',
        private readonly string $totalTax = '0',
        private readonly array $billing = [],
        private readonly array $meta = [],
        private readonly string $orderNumber = '1',
        private readonly int $customerId = 0,
    ) {
    }

    /** @return list<WC_Order_Item> */
    public function get_items(string $type = 'line_item'): array
    {
        return $this->itemsByType[$type] ?? [];
    }

    public function get_line_total(WC_Order_Item $item, bool $incTax = false, bool $round = true): float
    {
        if ($incTax || !$round || !$item instanceof WC_Order_Item_Product || $item->roundedTotal === null) {
            throw new LogicException('The stand-in holds only the rounded net a store answered.');
        }

        return $item->roundedTotal;
    }

    /**
     * As WooCommerce builds it (abstract-wc-order.php, get_tax_totals): the tax
     * items summed by rate code, the line tax and the shipping tax, unrounded.
     *
     * @return array<string, stdClass>
     */
    public function get_tax_totals(): array
    {
        $totals = [];
        foreach ($this->get_items('tax') as $tax) {
            if (!$tax instanceof WC_Order_Item_Tax) {
                continue;
            }
            $code = $tax->get_rate_code();
            $totals[$code] ??= (object) ['amount' => 0.0];
            $totals[$code]->rate_id = $tax->get_rate_id();
            $totals[$code]->amount += (float) $tax->get_tax_total() + (float) $tax->get_shipping_tax_total();
        }

        return $totals;
    }

    public function get_total(): string
    {
        return $this->total;
    }

    public function get_total_tax(): string
    {
        return $this->totalTax;
    }

    public function get_order_number(): string
    {
        return $this->orderNumber;
    }

    public function get_date_created(): ?object
    {
        return null;
    }

    public function get_currency(): string
    {
        return 'EUR';
    }

    public function get_customer_id(): int
    {
        return $this->customerId;
    }

    public function get_meta(string $key): string
    {
        return $this->meta[$key] ?? '';
    }

    /** @param list<mixed> $arguments */
    public function __call(string $method, array $arguments): string
    {
        if (!str_starts_with($method, 'get_billing_')) {
            throw new BadMethodCallException($method);
        }

        return $this->billing[substr($method, strlen('get_billing_'))] ?? '';
    }
}

if (!function_exists('wc_round_tax_total')) {
    /**
     * WooCommerce's wc_round_tax_total() for a store at 2 decimals. WooCommerce
     * rounds half down there when prices are entered with tax
     * (wc_get_tax_rounding_mode()); no figure of these tests ends on a half.
     */
    function wc_round_tax_total(float|string $value, ?int $precision = null): float
    {
        return round((float) $value, $precision ?? 2, PHP_ROUND_HALF_UP);
    }
}
