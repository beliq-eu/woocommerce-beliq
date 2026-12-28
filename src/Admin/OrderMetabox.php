<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Admin;

use Beliq\WooCommerce\Invoice\DocumentStore;
use Beliq\WooCommerce\Retry\OrderNotesRecorder;
use WC_Order;
use WP_Post;

/**
 * The "beliq e-invoice" box on the order edit screen. It shows whether a document
 * is stored (and when), a capability-checked download button, and a form to
 * generate or regenerate on demand. It is added to whichever order screen is
 * active, so it works under HPOS and the legacy posts store alike. The actual
 * download and generate requests are handled by OrderActions.
 */
final class OrderMetabox
{
    public function __construct(private readonly DocumentStore $store)
    {
    }

    public function register(): void
    {
        add_action('add_meta_boxes', [$this, 'addMetaBox']);
    }

    public function addMetaBox(): void
    {
        $screen = function_exists('wc_get_page_screen_id')
            ? wc_get_page_screen_id('shop-order')
            : 'shop_order';

        add_meta_box(
            'beliq_invoice',
            __('beliq e-invoice', 'beliq-e-invoicing'),
            [$this, 'render'],
            $screen,
            'side',
            'default',
        );
    }

    /** A stored ISO 8601 time in the site's time zone and date format, as the order notes show it; '' when unset. */
    private static function siteTime(string $iso): string
    {
        $time = $iso === '' ? false : strtotime($iso);

        return $time === false ? '' : (string) wp_date((string) get_option('date_format') . ' ' . (string) get_option('time_format'), $time);
    }

    /**
     * @param WP_Post|WC_Order $postOrOrder the argument WordPress passes to a
     *        metabox callback: a WC_Order under HPOS, a WP_Post under the legacy
     *        posts store
     */
    public function render(WP_Post|WC_Order $postOrOrder): void
    {
        $order = $postOrOrder instanceof WC_Order ? $postOrOrder : wc_get_order($postOrOrder->ID);
        if (!$order instanceof WC_Order) {
            return;
        }

        $orderId = $order->get_id();
        $hasDocument = $this->store->has($order);

        if ($hasDocument) {
            $generatedAt = $this->store->generatedAt($order);
            echo '<p>' . esc_html__('A validated e-invoice is stored for this order.', 'beliq-e-invoicing') . '</p>';
            if ($generatedAt !== null) {
                echo '<p><small>' . esc_html(sprintf(
                    /* translators: %s: generation timestamp */
                    __('Generated %s', 'beliq-e-invoicing'),
                    $generatedAt,
                )) . '</small></p>';
            }

            $downloadUrl = wp_nonce_url(
                admin_url('admin-post.php?action=beliq_download_invoice&order_id=' . $orderId),
                OrderActions::NONCE_DOWNLOAD,
            );
            echo '<p><a class="button button-primary" href="' . esc_url($downloadUrl) . '">'
                . esc_html__('Download', 'beliq-e-invoicing') . '</a></p>';
        } else {
            echo '<p>' . esc_html__('No e-invoice has been generated for this order yet.', 'beliq-e-invoicing') . '</p>';
        }

        $failure = (string) $order->get_meta(OrderNotesRecorder::META_FAILURE);
        if (!$hasDocument && $failure !== '') {
            echo '<p><strong>' . esc_html(sprintf(
                /* translators: %s: the beliq error with the API's message, the connection failure, or what the order lacks */
                __('The automatic e-invoice failed: %s', 'beliq-e-invoicing'),
                $failure,
            )) . '</strong></p>';
            $failedAt = self::siteTime((string) $order->get_meta(OrderNotesRecorder::META_FAILED_AT));
            $nextAt = self::siteTime((string) $order->get_meta(OrderNotesRecorder::META_NEXT_ATTEMPT_AT));
            echo '<p><small>' . esc_html(sprintf(
                /* translators: %s: failure timestamp */
                __('Failed %s', 'beliq-e-invoicing'),
                $failedAt,
            )) . '<br />' . esc_html($nextAt !== ''
                ? sprintf(
                    /* translators: %s: timestamp of the next automatic attempt */
                    __('Next automatic attempt %s', 'beliq-e-invoicing'),
                    $nextAt,
                )
                : __('No further automatic attempt.', 'beliq-e-invoicing')) . '</small></p>';
        }

        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="beliq_generate_invoice" />';
        echo '<input type="hidden" name="order_id" value="' . esc_attr((string) $orderId) . '" />';
        wp_nonce_field(OrderActions::NONCE_GENERATE);
        $label = $hasDocument
            ? __('Regenerate', 'beliq-e-invoicing')
            : __('Generate now', 'beliq-e-invoicing');
        echo '<button type="submit" class="button">' . esc_html($label) . '</button>';
        echo '</form>';
    }
}
