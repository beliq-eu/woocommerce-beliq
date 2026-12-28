<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Order;

/**
 * One order line (a product, a shipping row, or a fee) as the adapter reads it.
 * The net total is the line's net as WooCommerce rounds it under the store's
 * decimals; the rate is the one the order's own tax item holds for the line.
 */
interface LineData
{
    public function getName(): string;

    public function getQuantity(): float;

    /** The line's net for its whole quantity, as the store rounds it. */
    public function getNetTotal(): float;

    /** The VAT rate as a percentage; 0 for a line that carries no tax. */
    public function getTaxRatePercent(): float;

    public function getSku(): ?string;
}
