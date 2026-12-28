<?php
/**
 * Retry smoke, run inside the wpcli container via `wp eval-file` by
 * `./run.sh retry`. The store calls a stub beliq API on the host (stub-router.php)
 * that answers from a script, so each case sets what beliq answers and then reads
 * what the store did: the order meta, the order notes, the Action Scheduler queue,
 * and the stub's own request log with the generate bodies it received.
 *
 * The regenerate and lock cases go through the admin paths a merchant uses, as
 * HTTP requests to the web container logged in as the admin.
 *
 * Time is not waited out: a case brings the next attempt forward (the order's
 * retry state and its queued action both say "due now") and then runs the queue,
 * the way a later minute would. The schedule's real times are covered by the
 * unit tests.
 */

use Beliq\Core\Retry\RetrySchedule;
use Beliq\WooCommerce\Config\WooPluginConfigProvider;
use Beliq\WooCommerce\Retry\ActionSchedulerRetries;
use Beliq\WooCommerce\Retry\OrderNotesRecorder;

// wp eval-file includes this file inside a method scope; see smoke.php.
$GLOBALS['SMOKE_FAILURES'] = [];
$GLOBALS['SMOKE_PASSES'] = 0;

function check(bool $cond, string $label): void
{
    if ($cond) {
        $GLOBALS['SMOKE_PASSES']++;
        WP_CLI::log('  PASS  ' . $label);
    } else {
        $GLOBALS['SMOKE_FAILURES'][] = $label;
        WP_CLI::log('  FAIL  ' . $label);
    }
}

$GLOBALS['STUB'] = getenv('BELIQ_BASE_URL') ?: '';
if ($GLOBALS['STUB'] === '') {
    WP_CLI::error('BELIQ_BASE_URL (the stub) is not set in the wpcli environment.');
}

const DB_DOWN = ['status' => 503, 'headers' => ['Content-Type' => 'application/json', 'Retry-After' => '30'], 'body' => '{"success":false,"error":{"code":"DATABASE_UNAVAILABLE","message":"The database is unavailable."}}'];
const INVALID = ['status' => 422, 'headers' => ['Content-Type' => 'application/json'], 'body' => '{"success":false,"error":{"code":"INVALID_INVOICE","message":"Generated invoice failed validation","details":{"validationResult":{"valid":false,"errors":[{"ruleId":"BR-CO-25","severity":"fatal","message":"x"}],"warnings":[]}}}}'];
const INVOICE = ['status' => 200, 'headers' => ['Content-Type' => 'application/xml'], 'body' => '<?xml version="1.0" encoding="UTF-8"?><rsm:CrossIndustryInvoice xmlns:rsm="urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100"/>'];

function stub_script(array $responses): void
{
    $res = wp_remote_post($GLOBALS['STUB'] . '/__stub/script', ['body' => wp_json_encode($responses), 'timeout' => 5]);
    if (is_wp_error($res) || wp_remote_retrieve_body($res) !== 'ok') {
        WP_CLI::error('Could not script the stub.');
    }
}

/** @return list<array{n: int, path: string, body: mixed}> */
function stub_generate_calls(): array
{
    $res = wp_remote_get($GLOBALS['STUB'] . '/__stub/requests', ['timeout' => 5]);
    $all = is_wp_error($res) ? [] : (json_decode(wp_remote_retrieve_body($res), true) ?: []);

    return array_values(array_filter($all, static fn (array $r): bool => str_starts_with($r['path'], '/v1/generate')));
}

function retry_state(int $orderId): ?array
{
    $order = wc_get_order($orderId);
    $state = json_decode((string) $order->get_meta('_beliq_retry_state'), true);

    return is_array($state) ? $state : null;
}

/** @return list<int> the scheduled times of the order's pending actions */
function pending_actions(int $orderId): array
{
    $ids = as_get_scheduled_actions([
        'hook' => ActionSchedulerRetries::HOOK,
        'args' => ['order_id' => $orderId],
        'group' => ActionSchedulerRetries::GROUP,
        'status' => ActionScheduler_Store::STATUS_PENDING,
    ], 'ids');
    $store = ActionScheduler::store();

    return array_map(static fn ($id): int => $store->fetch_action($id)->get_schedule()->get_date()->getTimestamp(), $ids);
}

/** The next attempt is due now: in the order's retry state and in its queued action. */
function bring_forward(int $orderId): void
{
    $order = wc_get_order($orderId);
    $state = retry_state($orderId);
    $state['nextAttemptAt'] = time() - 1;
    $order->update_meta_data('_beliq_retry_state', wp_json_encode($state));
    $order->save();
    as_unschedule_all_actions(ActionSchedulerRetries::HOOK, ['order_id' => $orderId], ActionSchedulerRetries::GROUP);
    as_schedule_single_action(time() - 1, ActionSchedulerRetries::HOOK, ['order_id' => $orderId], ActionSchedulerRetries::GROUP);
}

/** A separate PHP process, as a cron run is. Returns its exit code. */
function wp_process(string $args, string $prefix = ''): int
{
    exec($prefix . 'wp --path=/var/www/html ' . $args . ' >/dev/null 2>&1', $out, $code);

    return $code;
}

function run_queue_cli(bool $force = false): int
{
    return wp_process('action-scheduler run --hooks=' . ActionSchedulerRetries::HOOK . ($force ? ' --force' : ''));
}

/** The page-load runner: WP-Cron's spawn, called the way a visitor's request triggers it. */
function run_queue_wp_cron(): void
{
    // Action Scheduler's own WP-Cron event, made due now, as it is once a minute.
    wp_clear_scheduled_hook('action_scheduler_run_queue', ['WP Cron']);
    wp_schedule_event(time() - 1, 'every_minute', 'action_scheduler_run_queue', ['WP Cron']);
    // What spawn_cron() does on a page load: take the cron lock, then call
    // wp-cron.php with it. The site URL (localhost:8091) does not resolve inside
    // the containers, so the call goes to the web container by its own name.
    $lock = sprintf('%.22F', microtime(true));
    set_transient('doing_cron', $lock);
    wp_remote_get('http://wordpress/wp-cron.php?doing_wp_cron=' . $lock, ['timeout' => 30, 'blocking' => true]);
}

function invoice_files(int $orderId): array
{
    $uploads = wp_upload_dir();

    return glob(untrailingslashit($uploads['basedir']) . '/beliq-invoices/beliq-invoice-' . $orderId . '-*') ?: [];
}

function beliq_notes(int $orderId): array
{
    wp_cache_flush();

    return array_values(array_filter(
        array_map(static fn ($n) => $n->content, wc_get_order_notes(['order_id' => $orderId])),
        static fn (string $c): bool => str_starts_with($c, 'beliq e-invoice failed'),
    ));
}

/** The order as the database holds it, after another process changed it. */
function fresh(int $orderId): WC_Order
{
    wp_cache_flush();

    return wc_get_order($orderId);
}

WP_CLI::log(sprintf('WordPress %s, WooCommerce %s', get_bloginfo('version'), WC()->version));

// Store setup, as smoke.php: taxes on, a German seller, XRechnung as XML.
update_option('woocommerce_calc_taxes', 'yes');
update_option('woocommerce_prices_include_tax', 'no');
update_option('woocommerce_tax_based_on', 'billing');
update_option('woocommerce_default_country', 'DE:BE');
WC_Tax::_insert_tax_rate([
    'tax_rate_country' => 'DE', 'tax_rate_state' => '', 'tax_rate' => '19.0000', 'tax_rate_name' => 'VAT-DE',
    'tax_rate_priority' => 1, 'tax_rate_compound' => 0, 'tax_rate_shipping' => 1, 'tax_rate_order' => 1, 'tax_rate_class' => '',
]);
update_option(WooPluginConfigProvider::OPTION, [
    'enabled' => 'yes',
    'apiKey' => 'blq_stub',
    'baseUrl' => $GLOBALS['STUB'],
    'standard' => 'xrechnung',
    'profile' => 'en16931',
    'output' => 'xml',
    'businessOnly' => 'yes',
    'triggerEvent' => 'processing',
    'zeroRateCategory' => 'Z',
    'paymentMeansCode' => '58',
    'buyerVatMetaKey' => '_billing_vat',
    'buyerReferenceMetaKey' => '_buyer_reference',
    'sellerName' => 'Muster Handel GmbH',
    'sellerVatId' => 'DE123456789',
    'sellerEmail' => 'buchhaltung@muster-handel.de',
    'sellerPhone' => '+49 30 1234567',
    'sellerContactName' => 'Erika Mustermann',
    'sellerStreet' => 'Hauptstrasse 1',
    'sellerPostalCode' => '10115',
    'sellerCity' => 'Berlin',
    'sellerCountryCode' => 'DE',
    'sellerIban' => 'DE89370400440532013000',
    'sellerBic' => 'COBADEFFXXX',
    'sellerBankName' => 'Commerzbank',
]);
$product = new WC_Product_Simple();
$product->set_name('Retry widget');
$product->set_regular_price('100.00');
$product->set_tax_status('taxable');
$product->save();

/** A B2B order, paid: moving it to processing fires the trigger in this process. */
function paid_order(WC_Product $product): int
{
    $order = b2b_order($product);
    $order->update_status('processing');

    return $order->get_id();
}

function b2b_order(WC_Product $product): WC_Order
{
    $order = wc_create_order();
    $order->set_billing_first_name('Max');
    $order->set_billing_last_name('Beispiel');
    $order->set_billing_company('Kaeufer AG');
    $order->set_billing_address_1('Teststrasse 1');
    $order->set_billing_city('Hamburg');
    $order->set_billing_postcode('20095');
    $order->set_billing_country('DE');
    $order->set_billing_email('einkauf@example.de');
    $order->update_meta_data('_buyer_reference', '04011000-12345-67');
    $order->update_meta_data('_billing_vat', 'DE987654321');
    $order->add_product($product, 1);
    $order->calculate_totals(true);
    $order->save();

    return $order;
}

WP_CLI::log('== An outage at payment, then beliq answers ==');
stub_script([DB_DOWN, DB_DOWN, DB_DOWN, INVOICE]);
$id = paid_order($product);
check(count(stub_generate_calls()) === 1, 'the status change made one attempt');
check(invoice_files($id) === [], 'no invoice yet');
check(fresh($id)->get_meta(OrderNotesRecorder::META_FAILURE) === 'DATABASE_UNAVAILABLE (HTTP 503): The database is unavailable', 'the failure is on the order');
check(fresh($id)->get_meta(OrderNotesRecorder::META_NEXT_ATTEMPT_AT) !== '', 'with its next attempt');
check(count(beliq_notes($id)) === 1, 'and as an order note');
$pending = pending_actions($id);
$state = retry_state($id);
check(count($pending) === 1 && $state !== null && $pending[0] === $state['nextAttemptAt'], 'one queued action, due when the retry state says');
check($state !== null && $state['nextAttemptAt'] - $state['firstAttemptAt'] === RetrySchedule::LATER_ATTEMPT_OFFSETS[0], 'the first later attempt is due about 2 minutes on');

WP_CLI::log('-- the queue runs before the attempt is due: nothing happens --');
run_queue_cli();
check(count(stub_generate_calls()) === 1, 'no call before the slot');

WP_CLI::log('-- no queue runner: the order waits --');
bring_forward($id);
check(count(stub_generate_calls()) === 1 && invoice_files($id) === [], 'a due attempt does nothing until a runner runs');

WP_CLI::log('-- the CLI runner, then the page-load runner, then the CLI runner --');
run_queue_cli();
check(count(stub_generate_calls()) === 2, 'the CLI runner made the second attempt');
check(count(pending_actions($id)) === 1, 'still one queued action');
bring_forward($id);
run_queue_wp_cron();
check(count(stub_generate_calls()) === 3, 'WP-Cron made the third attempt');
bring_forward($id);
run_queue_cli();
$calls = stub_generate_calls();
check(count($calls) === 4, 'the fourth attempt met beliq answering');
check(count(invoice_files($id)) === 1, 'one invoice is stored');
$order = fresh($id);
check($order->get_meta('_beliq_invoice_download_name') === 'invoice-' . $order->get_order_number() . '.xml', 'named by the plain order number');
check($order->get_meta(OrderNotesRecorder::META_FAILURE) === '', 'the failure is cleared');
check(retry_state($id) === null && pending_actions($id) === [], 'no retry state and nothing queued');
run_queue_cli();
check(count(stub_generate_calls()) === 4, 'nothing more is sent');

WP_CLI::log('== beliq rejects the invoice ==');
stub_script([INVALID]);
$id = paid_order($product);
check(count(stub_generate_calls()) === 1, 'one attempt');
check(fresh($id)->get_meta(OrderNotesRecorder::META_FAILURE) === 'INVALID_INVOICE (HTTP 422): Generated invoice failed validation (BR-CO-25)', 'the rejection is on the order');
check(fresh($id)->get_meta(OrderNotesRecorder::META_NEXT_ATTEMPT_AT) === '', 'with no next attempt');
check(retry_state($id) === null && pending_actions($id) === [], 'nothing queued');
run_queue_cli();
check(count(stub_generate_calls()) === 1, 'and nothing retried');

WP_CLI::log('== a runner killed mid-call ==');
stub_script([DB_DOWN, INVOICE + ['sleep' => 20], INVOICE]);
$id = paid_order($product);
bring_forward($id);
wp_process('action-scheduler run --hooks=' . ActionSchedulerRetries::HOOK, 'timeout -s KILL 5 ');
check(count(stub_generate_calls()) === 2, 'the killed runner had sent the second attempt');
check(invoice_files($id) === [], 'and stored nothing');
$state = retry_state($id);
$pending = pending_actions($id);
check($state !== null && $state['laterAttempts'] === 1, 'the retry state counts the attempt it was making');
check(count($pending) === 1 && $pending[0] === $state['nextAttemptAt'] && $state['nextAttemptAt'] >= time() + 60, 'and the next attempt was queued before the call');
bring_forward($id);
// Action Scheduler itself holds new batches while the dead runner's claim is
// open, until its own timeout releases it (5 minutes by default). That wait is
// Action Scheduler's; the plugin's part is that the next attempt is queued.
check(run_queue_cli() !== 0, "Action Scheduler holds the queue while the dead runner's claim is open");
check(count(stub_generate_calls()) === 2, 'so nothing is sent yet');
run_queue_cli(force: true);
check(count(invoice_files($id)) === 1, 'the next runner stored the invoice');
check(count(stub_generate_calls()) === 3, 'with one more call');

WP_CLI::log('== two runs at once for one order ==');
stub_script([DB_DOWN, INVOICE + ['sleep' => 4]]);
$id = paid_order($product);
bring_forward($id);
$command = 'wp --path=/var/www/html eval ' . escapeshellarg('do_action("' . ActionSchedulerRetries::HOOK . '", ' . $id . ');');
$a = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
$b = proc_open($command, [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
proc_close($a);
proc_close($b);
check(count(stub_generate_calls()) === 2, 'one of the two called beliq');
check(count(invoice_files($id)) === 1, 'one invoice is stored');

WP_CLI::log('== a regenerate through the admin path ==');
// Kiritimati is 14 hours ahead of UTC, so its day differs from UTC's for most
// of the day, and BT-2 shows which zone it was taken in.
update_option('timezone_string', 'Pacific/Kiritimati');
add_filter('pre_wp_mail', '__return_false');
$admin = get_user_by('login', 'admin');
if (!$admin instanceof WP_User) {
    WP_CLI::error('the smoke admin user is missing');
}
$expiration = time() + HOUR_IN_SECONDS;
$token = WP_Session_Tokens::get_instance($admin->ID)->create($expiration);
$GLOBALS['ADMIN_COOKIES'] = [
    AUTH_COOKIE => wp_generate_auth_cookie($admin->ID, $expiration, 'auth', $token),
    LOGGED_IN_COOKIE => wp_generate_auth_cookie($admin->ID, $expiration, 'logged_in', $token),
];

/**
 * A request to the web container, logged in as the admin. The site URL
 * (localhost:8091) does not resolve inside the containers.
 *
 * @return array{code: int, body: string, location: string}
 */
function admin_request(string $method, string $path, array $body = []): array
{
    $response = wp_remote_request('http://wordpress/wp-admin/' . $path, [
        'method' => $method,
        'cookies' => $GLOBALS['ADMIN_COOKIES'],
        'body' => $body,
        'redirection' => 0,
        'timeout' => 60,
    ]);
    if (is_wp_error($response)) {
        WP_CLI::error('admin request failed: ' . $response->get_error_message());
    }

    return [
        'code' => (int) wp_remote_retrieve_response_code($response),
        'body' => (string) wp_remote_retrieve_body($response),
        'location' => (string) wp_remote_retrieve_header($response, 'location'),
    ];
}

function order_page(int $orderId): string
{
    return admin_request('GET', 'admin.php?page=wc-orders&action=edit&id=' . $orderId)['body'];
}

/** "Regenerate" in the beliq box. */
function admin_generate(int $orderId): int
{
    $form = strstr(order_page($orderId), 'value="beliq_generate_invoice"') ?: '';
    preg_match('/name="_wpnonce" value="([^"]+)"/', $form, $nonce);

    return admin_request('POST', 'admin-post.php', [
        'action' => 'beliq_generate_invoice',
        'order_id' => (string) $orderId,
        '_wpnonce' => $nonce[1] ?? '',
        '_wp_http_referer' => '/wp-admin/admin.php?page=wc-orders&action=edit&id=' . $orderId,
    ])['code'];
}

/** "Download" in the beliq box. @return array{code: int, body: string} */
function admin_download(int $orderId): array
{
    preg_match('/href="[^"]*\/wp-admin\/(admin-post\.php\?action=beliq_download_invoice[^"]*)"/', order_page($orderId), $link);
    $response = admin_request('GET', html_entity_decode($link[1] ?? 'admin-post.php'));

    return ['code' => $response['code'], 'body' => $response['body']];
}

/** @return array<string, mixed> the invoice of the last generate call */
function last_invoice(): array
{
    $calls = stub_generate_calls();
    $last = end($calls);

    return is_array($last) && is_array($last['body']['invoice'] ?? null) ? $last['body']['invoice'] : [];
}

function replace_notes(int $orderId): array
{
    wp_cache_flush();

    return array_values(array_filter(
        array_map(static fn ($n) => $n->content, wc_get_order_notes(['order_id' => $orderId])),
        static fn (string $c): bool => str_contains($c, ' replaces invoice '),
    ));
}

/** Another process holding the order, as a second database connection. */
function hold_order(int $orderId): wpdb
{
    global $wpdb;
    $other = new wpdb(DB_USER, DB_PASSWORD, DB_NAME, DB_HOST);
    $taken = $other->get_var($other->prepare('SELECT GET_LOCK(%s, 0)', $wpdb->prefix . 'beliq_invoice_' . $orderId));
    if ($taken !== '1') {
        WP_CLI::error('could not hold the order lock');
    }

    return $other;
}

function stored_bytes(int $orderId): string
{
    $files = invoice_files($orderId);

    return count($files) === 1 ? (string) file_get_contents($files[0]) : '';
}

stub_script([INVOICE]);
$order = b2b_order($product);
$order->set_date_created(time() - 10 * DAY_IN_SECONDS);
$order->save();
$order->update_status('processing');
$id = $order->get_id();
$number = fresh($id)->get_order_number();
$created = fresh($id)->get_date_created()->date('Y-m-d');
$today = current_datetime()->format('Y-m-d');
WP_CLI::log("   order $number, created $created, site day $today, UTC day " . gmdate('Y-m-d'));

$invoice = last_invoice();
check(count(stub_generate_calls()) === 1, 'the status change made the first document');
check(($invoice['number'] ?? null) === $number, 'BT-1 is the order number');
check(($invoice['issueDate'] ?? null) === $today && $today !== $created, "BT-2 is the site's day of the call, not the order's");
check(!isset($invoice['precedingInvoiceReference']), 'no BG-3');

WP_CLI::log('-- regenerated before a download --');
check(admin_generate($id) === 302, '"Regenerate" redirects back');
$invoice = last_invoice();
check(count(stub_generate_calls()) === 2, 'the regenerate called beliq');
check(($invoice['number'] ?? null) === $number, 'BT-1 keeps the order number');
check(($invoice['issueDate'] ?? null) === $today, 'BT-2 is the day of the call');
check(!isset($invoice['precedingInvoiceReference']), 'still no BG-3');
check(replace_notes($id) === [], 'and no note of a replaced invoice');

WP_CLI::log('-- downloaded, then regenerated --');
$download = admin_download($id);
check($download['code'] === 200 && $download['body'] === stored_bytes($id), 'the download serves the stored document');
check(fresh($id)->get_meta('_beliq_invoice_downloaded_at') !== '', 'and records it');
check(admin_generate($id) === 302, '"Regenerate" redirects back');
$invoice = last_invoice();
check(($invoice['number'] ?? null) === $number . '-2', 'BT-1 is the next number');
check(($invoice['issueDate'] ?? null) === $today, 'BT-2 is the day of the call');
check(($invoice['precedingInvoiceReference'] ?? null) === ['id' => $number, 'issueDate' => $today], 'BG-3 names the downloaded invoice with its day');
check(($invoice['paymentMeans']['paymentReference'] ?? null) === $number, 'the payment reference stays the order number');
check(fresh($id)->get_meta('_beliq_invoice_download_name') === 'invoice-' . $number . '-2.xml', 'the download is named by the new number');
check(count(invoice_files($id)) === 1, 'the earlier document is overwritten');
check(fresh($id)->get_meta('_beliq_invoice_downloaded_at') === '', 'the new document is not downloaded yet');
check(count(replace_notes($id)) === 1 && str_contains(replace_notes($id)[0], "$number-2 replaces invoice $number, dated $today"), 'a note names the replaced invoice and its day');

WP_CLI::log('-- regenerated again before its download --');
admin_generate($id);
$invoice = last_invoice();
check(($invoice['number'] ?? null) === $number . '-2', 'BT-1 keeps the new number');
check(($invoice['precedingInvoiceReference'] ?? null) === ['id' => $number, 'issueDate' => $today], 'and its BG-3');
check(count(replace_notes($id)) === 1, 'with no second note');

WP_CLI::log('-- downloaded, then regenerated a third time --');
admin_download($id);
admin_generate($id);
$invoice = last_invoice();
check(($invoice['number'] ?? null) === $number . '-3', 'BT-1 is the third number');
check(($invoice['precedingInvoiceReference'] ?? null) === ['id' => $number . '-2', 'issueDate' => $today], 'BG-3 names the second invoice');
check(count(fresh($id)->get_meta('_beliq_invoice_issued', false)) === 3, 'three numbers are recorded for the order');

WP_CLI::log('-- a document made by 0.2.4, which recorded no number and no download --');
$old = b2b_order($product);
$old->update_status('processing');
$oldId = $old->get_id();
$oldNumber = fresh($oldId)->get_order_number();
$upgraded = fresh($oldId);
$upgraded->delete_meta_data('_beliq_invoice_issued');
$upgraded->delete_meta_data('_beliq_invoice_downloaded_at');
$upgraded->save();
admin_generate($oldId);
$invoice = last_invoice();
check(($invoice['number'] ?? null) === $oldNumber . '-2', 'it counts as downloaded: BT-1 is the next number');
check(($invoice['precedingInvoiceReference'] ?? null) === ['id' => $oldNumber], 'BG-3 names it with no issue date');
admin_generate($oldId);
$invoice = last_invoice();
check(($invoice['number'] ?? null) === $oldNumber . '-2' && ($invoice['precedingInvoiceReference'] ?? null) === ['id' => $oldNumber], 'made again before its download, -2 keeps its number and its BG-3');

WP_CLI::log('-- an order renumbered after its first invoice was downloaded --');
$renumbered = b2b_order($product);
$renumbered->update_status('processing');
$renumberedId = $renumbered->get_id();
$renumberedNumber = fresh($renumberedId)->get_order_number();
$row = array_values(fresh($renumberedId)->get_meta('_beliq_invoice_issued', false))[0];
$earlier = fresh($renumberedId);
$earlier->update_meta_data('_beliq_invoice_issued', (string) wp_json_encode(['number' => 'R-' . $renumberedNumber, 'issueDate' => $today]), (int) $row->id);
$earlier->save();
admin_download($renumberedId);
admin_generate($renumberedId);
$invoice = last_invoice();
check(($invoice['number'] ?? null) === $renumberedNumber, 'BT-1 is the order number, which no invoice of the order carried');
check(($invoice['precedingInvoiceReference'] ?? null) === ['id' => 'R-' . $renumberedNumber, 'issueDate' => $today], 'BG-3 names the invoice issued under the earlier number');

WP_CLI::log('-- a regenerate while another process holds the order --');
$calls = count(stub_generate_calls());
$other = hold_order($id);
check(admin_generate($id) === 302, '"Regenerate" redirects back');
check(count(stub_generate_calls()) === $calls, 'and calls nothing');
check(str_contains(order_page($id), 'another request is working on this order'), 'the order screen says the order was busy');
check(admin_download($id)['code'] === 409, 'a download is refused meanwhile');
$other->close();
check(admin_download($id)['code'] === 200, 'and served once the order is free');

WP_CLI::log('== a status change during a manual generate ==');
stub_script([INVOICE]);
$order = b2b_order($product);
$id = $order->get_id();
$other = hold_order($id);
$order->update_status('processing');
check(stub_generate_calls() === [], 'the status change calls nothing while the order is busy');
$first = as_get_scheduled_actions([
    'hook' => ActionSchedulerRetries::FIRST_HOOK,
    'args' => ['order_id' => $id],
    'group' => ActionSchedulerRetries::GROUP,
    'status' => ActionScheduler_Store::STATUS_PENDING,
], 'ids');
check(count($first) === 1, 'it queues its first attempt');
$other->close();
admin_generate($id);
check(count(stub_generate_calls()) === 1 && count(invoice_files($id)) === 1, 'the manual generate stores the invoice');
as_unschedule_all_actions(ActionSchedulerRetries::FIRST_HOOK, ['order_id' => $id], ActionSchedulerRetries::GROUP);
as_schedule_single_action(time() - 1, ActionSchedulerRetries::FIRST_HOOK, ['order_id' => $id], ActionSchedulerRetries::GROUP);
wp_process('action-scheduler run --hooks=' . ActionSchedulerRetries::FIRST_HOOK);
check(count(stub_generate_calls()) === 1, 'the queued attempt finds the invoice and calls nothing');
check(retry_state($id) === null && pending_actions($id) === [], 'and leaves nothing queued');

WP_CLI::log('');
WP_CLI::log(sprintf('%d passed, %d failed', $GLOBALS['SMOKE_PASSES'], count($GLOBALS['SMOKE_FAILURES'])));
if ($GLOBALS['SMOKE_FAILURES'] !== []) {
    WP_CLI::error('Retry smoke failed: ' . implode('; ', $GLOBALS['SMOKE_FAILURES']));
}
WP_CLI::success('Retry smoke passed.');
