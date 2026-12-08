<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Invoice;

use Beliq\WooCommerce\Retry\OrderNotesRecorder;
use RuntimeException;
use WC_Order;

/**
 * Stores a generated invoice next to its order and serves it back for download.
 * The bytes live in a protected subdirectory of the WordPress uploads folder;
 * the stored file name, download name, content type, and generation time are
 * recorded in order meta through the CRUD API (HPOS-safe). Downloads always go
 * through the capability-checked PHP endpoint, and the directory carries a deny
 * rule as defense in depth against direct web access.
 *
 * The order meta also keeps what InvoiceNumbering decides from: one row per
 * invoice number issued for the order, with the issue date its document
 * carried, and the time of the stored document's first download. The rows
 * stay when a later document overwrites the earlier one.
 */
final class DocumentStore
{
    private const SUBDIR = 'beliq-invoices';

    private const META_FILE = '_beliq_invoice_file';
    private const META_DOWNLOAD_NAME = '_beliq_invoice_download_name';
    private const META_CONTENT_TYPE = '_beliq_invoice_content_type';
    private const META_GENERATED_AT = '_beliq_invoice_generated_at';
    private const META_SCHEMATRON = '_beliq_invoice_schematron_version';
    private const META_ISSUED = '_beliq_invoice_issued';
    private const META_DOWNLOADED_AT = '_beliq_invoice_downloaded_at';

    /**
     * Write the document, replacing any earlier one for the order, and record its
     * location and its number in order meta, in one save. Returns the stored file
     * name.
     *
     * @param array<string, string> $meta header metadata from the beliq API
     */
    public function store(WC_Order $order, string $bytes, string $contentType, string $extension, array $meta, InvoiceIssue $issue): string
    {
        $dir = $this->ensureDir();
        $this->deleteStoredFile($order);

        $fileName = sanitize_file_name(sprintf(
            'beliq-invoice-%d-%s.%s',
            $order->get_id(),
            wp_generate_password(8, false),
            $extension === 'pdf' ? 'pdf' : 'xml',
        ));
        $path = $dir . '/' . $fileName;

        if (file_put_contents($path, $bytes) === false) {
            throw new RuntimeException('Could not write the generated invoice to the uploads directory.');
        }

        $order->update_meta_data(self::META_FILE, $fileName);
        $order->update_meta_data(self::META_DOWNLOAD_NAME, 'invoice-' . $this->safeNumber($order, $issue->number) . '.' . ($extension === 'pdf' ? 'pdf' : 'xml'));
        $order->update_meta_data(self::META_CONTENT_TYPE, $contentType === '' ? 'application/octet-stream' : $contentType);
        $order->update_meta_data(self::META_GENERATED_AT, gmdate('c'));
        if (isset($meta['schematronVersion']) && $meta['schematronVersion'] !== '') {
            $order->update_meta_data(self::META_SCHEMATRON, $meta['schematronVersion']);
        }
        $this->recordIssued($order, $issue);
        $order->delete_meta_data(self::META_DOWNLOADED_AT);
        // A stored invoice, automatic or by hand, ends what an earlier failure showed.
        OrderNotesRecorder::clearOn($order);
        $order->save();

        $replaced = $issue->replaces();
        if ($replaced !== null) {
            $order->add_order_note($replaced->issueDate !== null
                ? sprintf(
                    /* translators: 1: the new invoice number, 2: the number of the invoice it replaces, 3: that invoice's issue date, YYYY-MM-DD */
                    __('beliq e-invoice %1$s replaces invoice %2$s, dated %3$s. The plugin does not cancel %2$s.', 'beliq-e-invoicing'),
                    $issue->number,
                    $replaced->number,
                    $replaced->issueDate,
                )
                : sprintf(
                    /* translators: 1: the new invoice number, 2: the number of the invoice it replaces */
                    __('beliq e-invoice %1$s replaces invoice %2$s. The plugin does not cancel %2$s.', 'beliq-e-invoicing'),
                    $issue->number,
                    $replaced->number,
                ));
        }

        return $fileName;
    }

    /**
     * What the order's meta says about its invoices, read again from the
     * database: a number another process issued after this request loaded the
     * order counts. So the order must hold no unsaved meta change.
     */
    public function history(WC_Order $order): InvoiceHistory
    {
        $order->read_meta_data(true);

        $issued = [];
        foreach ($this->issuedRows($order) as $row) {
            $invoice = self::issuedFrom($row->value);
            if ($invoice !== null) {
                $issued[] = $invoice;
            }
        }

        return new InvoiceHistory(
            holdsDocument: (string) $order->get_meta(self::META_FILE) !== '',
            downloadRecorded: (string) $order->get_meta(self::META_DOWNLOADED_AT) !== '',
            issued: $issued,
        );
    }

    /** Records the stored document's first download, the one way it leaves the shop. */
    public function recordDownload(WC_Order $order): void
    {
        if ((string) $order->get_meta(self::META_DOWNLOADED_AT) !== '') {
            return;
        }
        $order->update_meta_data(self::META_DOWNLOADED_AT, gmdate('c'));
        $order->save();
    }

    public function has(WC_Order $order): bool
    {
        return $this->resolvePath($order) !== null;
    }

    /**
     * The absolute path of the stored file, validated to sit inside the invoices
     * directory, or null when nothing is stored or the recorded name is unsafe.
     */
    public function resolvePath(WC_Order $order): ?string
    {
        $fileName = (string) $order->get_meta(self::META_FILE);
        if ($fileName === '' || $fileName !== basename($fileName)) {
            return null;
        }

        $base = realpath($this->dir());
        $path = realpath($this->dir() . '/' . $fileName);
        if ($base === false || $path === false) {
            return null;
        }

        return str_starts_with($path, $base . DIRECTORY_SEPARATOR) ? $path : null;
    }

    public function downloadName(WC_Order $order): string
    {
        $name = (string) $order->get_meta(self::META_DOWNLOAD_NAME);

        return $name !== '' ? sanitize_file_name($name) : 'invoice.xml';
    }

    /** A safe content type for the download header (PDF or XML only). */
    public function contentType(WC_Order $order): string
    {
        $stored = (string) $order->get_meta(self::META_CONTENT_TYPE);

        return str_contains($stored, 'pdf') ? 'application/pdf' : 'application/xml';
    }

    public function generatedAt(WC_Order $order): ?string
    {
        $value = (string) $order->get_meta(self::META_GENERATED_AT);

        return $value !== '' ? $value : null;
    }

    /** A kept number takes its row again, with the new issue date. */
    private function recordIssued(WC_Order $order, InvoiceIssue $issue): void
    {
        $row = (string) wp_json_encode(['number' => $issue->number, 'issueDate' => $issue->issueDate]);
        foreach ($this->issuedRows($order) as $existing) {
            $invoice = self::issuedFrom($existing->value);
            if ($invoice !== null && $invoice->number === $issue->number) {
                $order->update_meta_data(self::META_ISSUED, $row, (int) $existing->id);

                return;
            }
        }
        $order->add_meta_data(self::META_ISSUED, $row);
    }

    /**
     * Oldest first: a new number adds a row, and a kept number updates its own.
     *
     * @return list<\WC_Meta_Data>
     */
    private function issuedRows(WC_Order $order): array
    {
        $rows = $order->get_meta(self::META_ISSUED, false);
        $rows = is_array($rows) ? array_values(array_filter($rows, static fn ($row): bool => $row instanceof \WC_Meta_Data)) : [];
        usort($rows, static fn (\WC_Meta_Data $a, \WC_Meta_Data $b): int => (int) $a->id <=> (int) $b->id);

        return $rows;
    }

    private static function issuedFrom(mixed $value): ?IssuedInvoice
    {
        $row = is_string($value) ? json_decode($value, true) : null;
        if (!is_array($row) || !is_string($row['number'] ?? null) || $row['number'] === '') {
            return null;
        }

        return new IssuedInvoice($row['number'], is_string($row['issueDate'] ?? null) ? $row['issueDate'] : null);
    }

    private function deleteStoredFile(WC_Order $order): void
    {
        $path = $this->resolvePath($order);
        if ($path !== null && is_file($path)) {
            wp_delete_file($path);
        }
    }

    private function dir(): string
    {
        $uploads = wp_upload_dir();

        return untrailingslashit($uploads['basedir']) . '/' . self::SUBDIR;
    }

    private function ensureDir(): string
    {
        $uploads = wp_upload_dir();
        if (!empty($uploads['error'])) {
            throw new RuntimeException('WordPress uploads directory is not available for writing the generated invoice.');
        }

        $dir = $this->dir();
        if (!is_dir($dir)) {
            wp_mkdir_p($dir);
        }

        $htaccess = $dir . '/.htaccess';
        if (!file_exists($htaccess)) {
            file_put_contents($htaccess, "Require all denied\nDeny from all\n");
        }
        $index = $dir . '/index.html';
        if (!file_exists($index)) {
            file_put_contents($index, '');
        }

        return $dir;
    }

    private function safeNumber(WC_Order $order, string $invoiceNumber): string
    {
        $number = preg_replace('/[^A-Za-z0-9._-]/', '-', $invoiceNumber);

        return $number !== '' && $number !== null ? $number : (string) $order->get_id();
    }
}
