<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Invoice;

use Beliq\Core\Service\BeliqClient;
use Beliq\Core\Service\HttpClient;
use Beliq\Core\Service\InvoiceMapper;
use Beliq\WooCommerce\Config\PluginConfig;
use Beliq\WooCommerce\Http\WpHttpClient;
use Beliq\WooCommerce\Order\WcOrderData;
use Beliq\WooCommerce\Order\WooOrderAdapter;
use WC_Order;

/**
 * Turns a WooCommerce order into a stored, validated document. It is the single
 * place the runtime calls to produce an invoice: it maps the order, applies the
 * business-only gate, calls the beliq API, and hands the bytes to the
 * DocumentStore. It does not send, file, or transmit anything.
 *
 * generate() returns the stored file name, or null when the order was skipped
 * (an existing document with force off, or the business-only gate). A beliq API
 * failure surfaces as a BeliqApiException for the caller to log; the caller (the
 * status trigger) is the one that must not let it break checkout.
 *
 * The caller holds the order's lock, so the number InvoiceNumbering picks is
 * stored before another process can pick one for the order.
 */
final class InvoiceGenerator
{
    /** @var \Closure(): string */
    private readonly \Closure $today;

    /** @param (\Closure(): string)|null $today the site time zone's day, YYYY-MM-DD */
    public function __construct(
        private readonly DocumentStore $store,
        private readonly ?HttpClient $http = null,
        ?\Closure $today = null,
    ) {
        $this->today = $today ?? static fn (): string => current_datetime()->format('Y-m-d');
    }

    public function generate(WC_Order $order, PluginConfig $config, bool $force): ?string
    {
        $history = $this->store->history($order);
        // The automatic trigger never overwrites an existing document; only an
        // explicit regenerate (force) does.
        if (!$force && $this->store->has($order)) {
            return null;
        }

        $data = new WcOrderData($order, $config);
        $adapter = new WooOrderAdapter();

        // Skipping a non-business order under the business-only scope is a
        // deliberate no-op, not an error, and it is decided before any value
        // only the invoice would need is read.
        if (!$config->allowsBuyer($adapter->buyerIsBusiness($data))) {
            return null;
        }

        $source = $adapter->toSourceOrder($data, $config);

        $issue = (new InvoiceNumbering())->issue($source->number, $history, ($this->today)());
        $body = $issue->applyTo((new InvoiceMapper())->toGenerateBody(
            $source,
            $config->standard,
            $config->effectiveOutput(),
            $config->effectiveProfile(),
        ));

        $client = new BeliqClient($config->apiKey, $config->baseUrl, $this->http ?? new WpHttpClient());
        $generated = $client->generate($body);

        $extension = str_contains($generated['contentType'], 'pdf') ? 'pdf' : 'xml';

        return $this->store->store(
            $order,
            $generated['bytes'],
            $generated['contentType'],
            $extension,
            $generated['meta'],
            $issue,
        );
    }
}
