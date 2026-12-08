<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Admin;

use Beliq\WooCommerce\Config\WooPluginConfigProvider;
use Beliq\WooCommerce\Invoice\DocumentStore;
use Beliq\WooCommerce\Invoice\InvoiceGenerator;
use Beliq\WooCommerce\Retry\OrderLock;
use Throwable;
use WC_Order;

/**
 * The admin entry points for a stored invoice: the capability-checked download,
 * a manual (re)generate posted from the order metabox, and the native
 * WooCommerce "Order actions" dropdown entry. Every request is nonce-checked and
 * gated on the shop-order edit capability. Manual generation forces a rebuild
 * (overwriting an existing document); its outcome is surfaced as an admin notice.
 *
 * A generate and a download hold the order's lock, as an automatic attempt
 * does, so a number is picked and stored, or a download recorded, by one
 * process at a time. A request that finds the order busy does nothing and says
 * so.
 */
final class OrderActions
{
    public const NONCE_DOWNLOAD = 'beliq_download_invoice';
    public const NONCE_GENERATE = 'beliq_generate_invoice';

    private const CAPABILITY = 'edit_shop_orders';
    private const NOTICE_TRANSIENT_PREFIX = 'beliq_notice_';

    public function __construct(
        private readonly WooPluginConfigProvider $configProvider,
        private readonly InvoiceGenerator $generator,
        private readonly DocumentStore $store,
        private readonly OrderLock $lock,
    ) {
    }

    public function register(): void
    {
        add_filter('woocommerce_order_actions', [$this, 'addOrderAction']);
        add_action('woocommerce_order_action_beliq_generate_invoice', [$this, 'handleOrderAction']);
        add_action('admin_post_beliq_download_invoice', [$this, 'handleDownload']);
        add_action('admin_post_beliq_generate_invoice', [$this, 'handleGenerate']);
        add_action('admin_notices', [$this, 'renderNotice']);
    }

    /**
     * @param array<string, string> $actions
     * @return array<string, string>
     */
    public function addOrderAction(array $actions): array
    {
        $actions['beliq_generate_invoice'] = __('Generate beliq e-invoice', 'beliq-e-invoicing');

        return $actions;
    }

    /**
     * The native WooCommerce order-action dropdown. WooCommerce verifies its own
     * nonce and capability before dispatching, and redirects with its own notice,
     * so this only does the work, logs a failure, and says when the order was
     * busy.
     */
    public function handleOrderAction(WC_Order $order): void
    {
        if ($this->generateHoldingTheLock($order->get_id()) === 'busy') {
            $this->setNotice('busy');
        }
    }

    public function handleDownload(): void
    {
        check_admin_referer(self::NONCE_DOWNLOAD);
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You are not allowed to download this document.', 'beliq-e-invoicing'), '', ['response' => 403]);
        }

        $orderId = isset($_GET['order_id']) ? absint(wp_unslash($_GET['order_id'])) : 0;
        $order = $orderId > 0 ? wc_get_order($orderId) : false;
        if (!$order instanceof WC_Order) {
            wp_die(esc_html__('Order not found.', 'beliq-e-invoicing'), '', ['response' => 404]);
        }

        if (!$this->lock->acquire($orderId)) {
            wp_die(esc_html__("Another request is working on this order's e-invoice. Try again in a minute.", 'beliq-e-invoicing'), '', ['response' => 409]);
        }
        // The file is opened under the lock, so a regenerate that deletes it
        // afterwards cannot take away the document this download recorded.
        $file = false;
        try {
            $order->read_meta_data(true);
            $path = $this->store->resolvePath($order);
            if ($path !== null) {
                // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- WP_Filesystem has no streaming read; get_contents() would load the whole document into memory and then need escaping it cannot survive.
                $file = fopen($path, 'rb');
            }
            if ($file !== false) {
                $this->store->recordDownload($order);
            }
        } finally {
            $this->lock->release($orderId);
        }
        if ($file === false) {
            wp_die(esc_html__('No document is stored for this order.', 'beliq-e-invoicing'), '', ['response' => 404]);
        }

        nocache_headers();
        header('Content-Type: ' . $this->store->contentType($order));
        header('Content-Disposition: attachment; filename="' . sanitize_file_name($this->store->downloadName($order)) . '"');
        $stat = fstat($file);
        if ($stat !== false) {
            header('Content-Length: ' . (string) $stat['size']);
        }
        fpassthru($file);
        exit;
    }

    public function handleGenerate(): void
    {
        check_admin_referer(self::NONCE_GENERATE);
        if (!current_user_can(self::CAPABILITY)) {
            wp_die(esc_html__('You are not allowed to generate this document.', 'beliq-e-invoicing'), '', ['response' => 403]);
        }

        $orderId = isset($_POST['order_id']) ? absint(wp_unslash($_POST['order_id'])) : 0;
        if ($orderId === 0 || !wc_get_order($orderId) instanceof WC_Order) {
            wp_die(esc_html__('Order not found.', 'beliq-e-invoicing'), '', ['response' => 404]);
        }

        $this->setNotice($this->generateHoldingTheLock($orderId));

        $referer = wp_get_referer();
        wp_safe_redirect($referer !== false ? $referer : admin_url('admin.php?page=wc-orders'));
        exit;
    }

    public function renderNotice(): void
    {
        $key = self::NOTICE_TRANSIENT_PREFIX . get_current_user_id();
        $notice = get_transient($key);
        if ($notice === false) {
            return;
        }
        delete_transient($key);

        [$class, $message] = match ($notice) {
            'success' => ['notice-success', __('beliq e-invoice generated.', 'beliq-e-invoicing')],
            'skipped' => ['notice-warning', __('No beliq e-invoice was generated: this order is outside the configured scope.', 'beliq-e-invoicing')],
            'busy' => ['notice-warning', __("No beliq e-invoice was generated: another request is working on this order's e-invoice. Try again in a minute.", 'beliq-e-invoicing')],
            default => ['notice-error', __('beliq e-invoice generation failed. See WooCommerce > Status > Logs (source: beliq).', 'beliq-e-invoicing')],
        };

        printf(
            '<div class="notice %s is-dismissible"><p>%s</p></div>',
            esc_attr($class),
            esc_html($message),
        );
    }

    /**
     * The order is loaded again once the lock is held, so the generate sees
     * every number another process issued before it.
     *
     * @return 'success'|'skipped'|'busy'|'error'
     */
    private function generateHoldingTheLock(int $orderId): string
    {
        if (!$this->lock->acquire($orderId)) {
            return 'busy';
        }
        try {
            $order = wc_get_order($orderId);
            if (!$order instanceof WC_Order) {
                return 'error';
            }

            return $this->generator->generate($order, $this->configProvider->get(), force: true) === null ? 'skipped' : 'success';
        } catch (Throwable $exception) {
            $this->log($exception, $orderId);

            return 'error';
        } finally {
            $this->lock->release($orderId);
        }
    }

    private function setNotice(string $notice): void
    {
        set_transient(self::NOTICE_TRANSIENT_PREFIX . get_current_user_id(), $notice, 60);
    }

    private function log(Throwable $exception, int $orderId): void
    {
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error(
                'beliq invoice generation failed: ' . $exception->getMessage(),
                ['source' => 'beliq', 'order_id' => $orderId],
            );
        }
    }
}
