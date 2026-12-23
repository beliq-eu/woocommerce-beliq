<?php declare(strict_types=1);

namespace Beliq\Core\Service;

use Beliq\Core\Exception\MissingOrderDataException;
use Beliq\Core\Invoice\Decimal;
use Beliq\Core\Invoice\SourceLine;
use Beliq\Core\Invoice\SourceOrder;

/**
 * Turns a normalized SourceOrder into a beliq generate body. Every amount it
 * writes is a figure the shop holds, as the shop rounds it, or an exact sum or
 * difference of such figures (Decimal). It computes no tax and rounds nothing.
 *
 * Each VAT breakdown (BG-23) takes the shop's own tax at its rate as its tax
 * amount (BT-117), and the sum of its lines' nets as its taxable amount (BT-116,
 * BR-S-08). The document totals are the sums of the breakdowns (BR-CO-10,
 * BR-CO-14, BR-CO-15). Where the shop's order total differs from that gross,
 * because the shop rounded its tax over the order and not per line, the
 * difference is the rounding amount (BT-114), which EN 16931 adds to the gross
 * to make the amount due (BR-CO-16). A difference larger than rounding makes is
 * no rounding, and the order is refused.
 */
final class InvoiceMapper
{
    private const DEFAULT_STANDARD_CATEGORY = 'S';

    /**
     * @return array<string, mixed> the JSON body for POST /v1/generate
     */
    public function toGenerateBody(
        SourceOrder $order,
        string $standard,
        string $output = 'xml',
        ?string $profile = null,
    ): array {
        if ($order->lines === []) {
            throw new \InvalidArgumentException('Cannot build an invoice with no lines.');
        }

        $lines = [];
        foreach ($order->lines as $line) {
            // The shop holds no unit price, only the line's net for its whole
            // quantity. So the price (BT-146) is that net, and the price base
            // quantity (BT-149) the line's quantity, the number of units the price
            // applies to: BT-131 = BT-129 x BT-146 / BT-149 holds exactly
            // (PEPPOL-EN16931-R120) with no unit price divided out.
            $lines[] = [
                'description' => $line->description,
                'quantity' => $line->quantity,
                'unitCode' => $line->unitCode,
                'unitPrice' => $line->lineNetTotal,
                'priceBaseQuantity' => $line->quantity,
                'lineTotal' => $line->lineNetTotal,
                'vatRate' => $line->vatRate,
                'vatCategoryCode' => $this->deriveCategory($line, $order),
                ...($line->itemId !== null ? ['itemId' => $line->itemId] : []),
            ];
        }

        $taxSummary = $this->buildTaxSummary($order);

        $totalNet = Decimal::sum(...array_column($taxSummary, 'taxableAmount'));
        $totalTax = Decimal::sum(...array_column($taxSummary, 'taxAmount'));
        $totalGross = Decimal::sum($totalNet, $totalTax);
        $rounding = Decimal::sum($order->orderTotal, -$totalGross);
        $this->refuseAGapNoRoundingMakes($order, $totalGross, $rounding, $taxSummary);

        $invoice = [
            'number' => $order->number,
            'issueDate' => $order->issueDate,
            'currencyCode' => $order->currencyCode,
            'seller' => $order->seller->toArray(),
            'buyer' => $order->buyer->toArray(),
            'lines' => $lines,
            'taxSummary' => $taxSummary,
            'totalNetAmount' => $totalNet,
            'totalTaxAmount' => $totalTax,
            'totalGrossAmount' => $totalGross,
        ];

        if ($rounding !== 0.0) {
            $invoice['roundingAmount'] = $rounding;
        }

        if ($order->dueDate !== null) {
            $invoice['dueDate'] = $order->dueDate;
        }
        if ($order->buyerReference !== null && $order->buyerReference !== '') {
            $invoice['buyerReference'] = $order->buyerReference;
        }
        if ($order->orderReference !== null && $order->orderReference !== '') {
            $invoice['orderReference'] = $order->orderReference;
        }
        if ($order->note !== null && $order->note !== '') {
            $invoice['note'] = $order->note;
        }
        if ($order->paymentMeans !== null) {
            $invoice['paymentMeans'] = $order->paymentMeans->toArray();
        }
        if ($order->paymentTerms !== null && $order->paymentTerms !== '') {
            $invoice['paymentTerms'] = $order->paymentTerms;
        }

        $body = [
            'standard' => $standard,
            'output' => $output,
            'invoice' => $invoice,
        ];
        if ($profile !== null) {
            $body['profile'] = $profile;
        }

        return $body;
    }

    /**
     * Each figure the shop rounded, each line's net and each rate's tax, is at
     * most half a minor unit off, so the rounding amount is at most that many
     * half units. A larger gap between the order's total and its lines and VAT
     * is something else, such as a total not recalculated after the order was
     * edited, and the invoice would show it as a rounding.
     *
     * @param list<array{vatCategoryCode: string, vatRate: float, taxableAmount: float, taxAmount: float}> $taxSummary
     */
    private function refuseAGapNoRoundingMakes(SourceOrder $order, float $gross, float $rounding, array $taxSummary): void
    {
        $taxedRates = count(array_filter($taxSummary, static fn (array $group): bool => $group['vatRate'] > 0.0));
        $bound = Decimal::sum(...array_fill(0, count($order->lines) + $taxedRates, 0.5 * 10 ** -$order->priceDecimals));
        if (abs($rounding) <= $bound) {
            return;
        }

        // phpcs:disable WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the order shows the message through wp_kses_post() in its note and esc_html() in the beliq box, and it is logged.
        throw new MissingOrderDataException(sprintf(
            'Order %s totals %s, and its lines and VAT add up to %s. The difference, %s, is more than rounding makes (at most %s for this order), so the total does not match the order\'s items, as after an edit saved without "Recalculate". Recalculate the order, then generate the invoice again.',
            $order->number,
            Decimal::shortest($order->orderTotal),
            Decimal::shortest($gross),
            Decimal::shortest($rounding),
            Decimal::shortest($bound),
        ));
        // phpcs:enable
    }

    /**
     * A line taxed above 0% is standard rated: S is the UNCL 5305 code for the
     * standard rate, and BR-S-05 asks a rate above 0 for it. A 0% line takes the
     * order's configured zero-rate category. An explicit per-line category
     * always wins.
     */
    public function deriveCategory(SourceLine $line, SourceOrder $order): string
    {
        if ($line->vatCategoryCode !== null && $line->vatCategoryCode !== '') {
            return $line->vatCategoryCode;
        }

        return $line->vatRate > 0.0
            ? self::DEFAULT_STANDARD_CATEGORY
            : $order->zeroRateCategory;
    }

    /**
     * One breakdown per category and rate, sorted by category then rate. A rate
     * above 0 takes the shop's tax at that rate; a rate the lines carry with no
     * tax of the shop's, or a tax of the shop's at a rate no line carries, is an
     * order the invoice cannot state, and it is refused.
     *
     * @return list<array{vatCategoryCode: string, vatRate: float, taxableAmount: float, taxAmount: float}>
     */
    private function buildTaxSummary(SourceOrder $order): array
    {
        $shopTax = [];
        foreach ($order->rateTaxes as $rateTax) {
            $shopTax[Decimal::shortest($rateTax->vatRate)] = $rateTax->amount;
        }

        /** @var array<string, array{vatCategoryCode: string, vatRate: float, nets: list<float>}> $groups */
        $groups = [];
        foreach ($order->lines as $line) {
            $category = $this->deriveCategory($line, $order);
            $key = $category . '@' . Decimal::shortest($line->vatRate);
            $groups[$key] ??= ['vatCategoryCode' => $category, 'vatRate' => $line->vatRate, 'nets' => []];
            $groups[$key]['nets'][] = $line->lineNetTotal;
        }

        uasort($groups, static function (array $a, array $b): int {
            return [$a['vatCategoryCode'], $a['vatRate']] <=> [$b['vatCategoryCode'], $b['vatRate']];
        });

        $summary = [];
        foreach ($groups as $group) {
            $rate = Decimal::shortest($group['vatRate']);
            if ($group['vatRate'] > 0.0 && !array_key_exists($rate, $shopTax)) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the order shows the message through wp_kses_post() in its note and esc_html() in the beliq box, and it is logged.
                throw new MissingOrderDataException(sprintf('Order %s has lines at %s %% VAT and no tax of the shop at that rate.', $order->number, $rate));
            }
            $summary[] = [
                'vatCategoryCode' => $group['vatCategoryCode'],
                'vatRate' => $group['vatRate'],
                'taxableAmount' => Decimal::sum(...$group['nets']),
                'taxAmount' => $group['vatRate'] > 0.0 ? $shopTax[$rate] : 0.0,
            ];
            unset($shopTax[$rate]);
        }

        foreach ($shopTax as $rate => $amount) {
            if ($amount !== 0.0) {
                // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- the order shows the message through wp_kses_post() in its note and esc_html() in the beliq box, and it is logged.
                throw new MissingOrderDataException(sprintf('Order %s holds tax at %s %% VAT, which none of its lines carries.', $order->number, $rate));
            }
        }

        return $summary;
    }
}
