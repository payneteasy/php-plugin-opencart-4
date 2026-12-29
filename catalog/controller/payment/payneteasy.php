<?php
namespace Opencart\Catalog\Controller\Extension\Payneteasy\Payment;

require __DIR__ . '/vendor/autoload.php';

use \Payneteasy\Classes\PaynetApi,
    \Payneteasy\Classes\RequestNotSentException,
    \Opencart\System\Engine\Registry,
    \Opencart\System\Engine\Controller;

class Payneteasy extends Controller {
    /**
     * Name (already escaped) of the lock taken by acquireCallbackSlot()
     */
    private string $slot_lock = '';

    /**
     * Cache key of the slot taken by acquireCallbackSlot()
     */
    private string $slot_key = '';

    // True once a payment may exist for this confirm (a status request of an existing attempt
    // failed, or a card sale was sent): an error then is not "the payment could not be started"
    private bool $result_may_exist = false;

    /**
     * How long a started payment is opened again instead of a new sale
     */
    private const OPEN_ATTEMPT_SECONDS = 900;

    /**
     * Seconds a card sale without an answer (the mark with the gateway id 0) blocks a new sale
     * of the order; after that the order can be paid again and the merchant gets a note.
     */
    private const MARKER_EXPIRY_SECONDS = 1800;

    /**
     * redirect_url of a mark (gateway id 0) for which the gateway has a sale with the order number
     * that does not match the order (lost-sale lookup rule 3): such a mark does not expire
     */
    private const UNMATCHED_MARK = 'unmatched';

    /**
     * Final statuses of one attempt: a signed notification of an attempt with such a status is answered with 200
     */
    private const FINAL_STATUSES = ['approved', 'declined', 'filtered', 'error', 'reversed'];

    /**
     * How many times the waiting page asks again (every 5 seconds) while the status request of the
     * only open attempt fails; then the customer sees "result not known" and the merchant a note
     */
    private const WAIT_ROUNDS = 24;

    /**
     * Seconds all status requests of one lookup may take together; one request gets at least
     * MIN_REQUEST_SECONDS, an attempt left when less time remains is not asked (unreadable)
     */
    private const LOOKUP_SECONDS = 20;
    private const MIN_REQUEST_SECONDS = 2;


    private $logger;


    /**
     * PaynetEasy constructor
     *
     * Set up the logging functionality for the PaynetEasy transactions.
     *
     * @param object $registry The registry of the OpenCart system
     */
    public function __construct(Registry $registry) {
        parent::__construct($registry);
        $this->logger = new \Opencart\System\Library\Log('payneteasy.log');
    }
    
    
    /**
     * Get Paynet API instance
     *
     * Returns an instance of the Paynet API using configuration values.
     *
     * @return PaynetApi An instance of the PaynetApi
     */
    private function getPaynetApi(): PaynetApi {
        return new PaynetApi(
            $this->config->get('payment_payneteasy_login'),
            $this->config->get('payment_payneteasy_control_key'),
            $this->config->get('payment_payneteasy_endpoint_id'),
            $this->config->get('payment_payneteasy_payment_method'),
            $this->config->get('payment_payneteasy_test_mode')
        );
    }


    /**
     * Index function
     *
     * Prepares data for the checkout view, and returns the rendered HTML.
     *
     * @return string Rendered HTML of the checkout view
     */
    public function index(): string {
        $this->load->language('extension/payneteasy/payment/payneteasy');
        $data['button_confirm'] = $this->language->get('button_confirm');
        $data['action'] = $this->url->link('extension/payneteasy/payment/payneteasy.confirm', '', true);
        $data['logo'] = '/extension/payneteasy/catalog/view/image/payment/payneteasy.png';
        $data['css'] = '/extension/payneteasy/catalog/view/stylesheet/payment/payneteasy.css';
        $data['desc'] = $this->config->get('payment_payneteasy_desc');
        $data['sandbox'] = $this->config->get('payment_payneteasy_test_mode');
        $data['payment_method'] = $this->config->get('payment_payneteasy_payment_method');
        // The confirm accepts only a POST with this token of the session (a page of another site
        // cannot start a payment in the customer's name)
        $data['payneteasy_token'] = $this->formToken();
        // Card fields only on a secure connection and only when they are posted to an https address:
        // the card data must not travel unencrypted
        $data['secure'] = stripos(html_entity_decode((string)$data['action'], ENT_QUOTES, 'UTF-8'), 'https://') === 0
            && $this->isSecureRequest();
        $data['text_secure_required'] = $this->secureRequiredText();
        foreach (['card_number', 'printed_name', 'expire_month', 'expire_year', 'cvv2'] as $label) {
            $data[$label] = $this->language->get($label);
        }
        return $this->load->view('extension/payneteasy/payment/payneteasy', $data);
    }


    /**
     * Confirm function
     *
     * Initiates a payment transaction with Paynet Pay and redirects the user to the Paynet Pay payment page.
     * Logs all Paynet Pay transactions.
     *
     * @return void
     */
    public function confirm(): void {
        try {
            // Only the form of the shop starts a payment: a POST with the token of the session.
            // A GET or a wrong token starts no sale; the customer gets the "could not start" text.
            if (!$this->isFormTokenValid()) {
                throw new \Exception('confirm: the request is not a POST with the form token of the session, no payment was started');
            }

            $order_id = $this->session->data['order_id'] ?? null;
            if (!$order_id) {
                throw new \Exception($this->language->get('error_no_order_id'));
            }

            $this->load->model('checkout/order');
            $this->load->language('extension/payneteasy/payment/payneteasy');

            $order_info = $this->model_checkout_order->getOrder($this->session->data['order_id']);

            if (!$order_info) {
                throw new \Exception($this->language->get('error_order_not_found'));
            }

            // Only orders paid with this method
            $payment_code = $order_info['payment_method']['code'] ?? ($order_info['payment_code'] ?? '');
            if (strpos((string)$payment_code, 'payneteasy') !== 0) {
                throw new \Exception($this->language->get('error_order_not_found'));
            }

            // An order that does not wait for payment any more (cancelled or processed by the
            // merchant) gets no new sale: the customer would pay for an order that stays unpaid
            if (!$this->isAwaitingPayment($order_info)) {
                throw new \Exception($this->language->get('error_order_not_found'));
            }

            // The card data of the direct mode is sent to the gateway only from a secure connection
            if ($this->config->get('payment_payneteasy_payment_method') == 'direct' && !$this->isSecureRequest()) {
                $this->logger->write('confirm: the card payment of order ' . (int)$order_id . ' was not sent: the request is not made over https');
                $this->showSuccess([
                    'heading_title' => $this->language->get('heading_title_fail'),
                    'text_message' => $this->secureRequiredText(),
                ]);
                return;
            }

            // An earlier order of this session was placed with a payment result that is not known
            // (rememberPlacedOrder), and OpenCart may have started this new order for the next checkout: no new
            // sale while the earlier one is not settled, the customer gets the "result not known" page
            if ($this->placedOrderPending((int)$order_id)) {
                $this->logger->write('confirm: the payment of order ' . (int)$order_id . ' was not started: an earlier order of the session with a payment result that is not known is not settled yet');
                $this->showSuccess([
                    'heading_title' => $this->language->get('heading_title_processing'),
                    'text_message' => $this->language->get('text_unknown'),
                ]);
                return;
            }

            // A double click or a repeated confirm must not start a second sale the
            // customer could pay as well: the order is locked while it is checked and sent
            $sale_lock = $this->db->escape($this->orderLockName((int)$order_id));
            $locked = $this->db->query("SELECT GET_LOCK('" . $sale_lock . "', 0) AS `locked`");
            if ((int)($locked->row['locked'] ?? 0) !== 1) {
                // Another request of this order is sending the sale (a double click): the customer
                // gets a waiting page that asks for the result in a few seconds, not a result
                $this->showWaiting((int)$order_id);
                return;
            }
            // The lock is released before the redirect: redirect() ends the script
            try {
                // A card sale without an answer: the gateway is asked for it by the order number.
                // A sale found by the number that does not match the order keeps the order blocked.
                $unmatched = $this->resolveLostSale((int)$order_id, $order_info);

                try {
                    $open = $unmatched
                        ? $this->resultUrl((int)$order_id)
                        : $this->getOpenAttempt((int)$order_id);
                } catch (\Throwable $status_error) {
                    // The state of the earlier attempt could not be read: it may be a payment
                    $this->result_may_exist = true;
                    throw $status_error;
                }
                $target = $open ?? $this->startSale($order_id, $order_info);
            } finally {
                $this->db->query("SELECT RELEASE_LOCK('" . $sale_lock . "')");
            }
            $this->response->redirect($target);
        } catch (\Throwable $e) {
            $this->logger->write($e->getMessage());
            // The order has a payment attempt whose state could not be read now, or the sale was
            // sent and its record failed: the result may be a payment, the customer waits for it
            // on the result page instead of being told that the payment failed
            if (!empty($order_id) && $this->result_may_exist && $this->hasAttempt((int)$order_id)) {
                $this->showWaiting((int)$order_id);
                return;
            }
            // The customer sees a neutral message: the details (gateway or network errors) go to the log only
            $this->load->language('extension/payneteasy/payment/payneteasy');
            $text = $this->language->get('text_not_started');
            // The failure page of OpenCart does not show this text: the module shows its own page
            $this->showSuccess([
                'heading_title' => $this->language->get('heading_title_fail'),
                'text_message' => $text !== 'text_not_started' ? $text : 'The payment could not be started. Please try again later or choose another payment method.',
            ]);
        }
    }

    /**
     * Page that asks for the payment result again in a few seconds, for a customer whose
     * order is being sent to the gateway by another request
     */
    private function showWaiting(int $order_id, int $round = 0): void {
        $this->load->language('extension/payneteasy/payment/payneteasy');

        $text = $this->language->get('text_processing');
        if ($text === 'text_processing') {
            $text = 'The bank has not confirmed the payment yet. This page will refresh in a few seconds; please do not pay again.';
        }

        $url = htmlspecialchars(str_replace('&amp;', '&', $this->resultUrl($order_id, $round > 0 ? '&wait=' . $round : '')), ENT_QUOTES, 'UTF-8');
        $this->response->addHeader('Cache-Control: no-store');
        $this->response->setOutput('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta http-equiv="refresh" content="5;url=' . $url . '"><title>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</title></head><body><p>'
            . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p></body></html>');
    }

    /**
     * True if the request came over https.
     * - The web server itself says so: REQUEST_SCHEME https or port 443.
     * - HTTPS is set and no X-Forwarded-Proto / X-Forwarded-SSL header came. The OpenCart startup
     *   turns those headers into HTTPS, and any client can send them, so HTTPS does not count when
     *   they are present.
     * Behind a TLS proxy the web server must pass HTTPS=on to PHP itself for the direct mode.
     */
    private function isSecureRequest(): bool {
        $server = is_array($this->request->server ?? null) ? $this->request->server : [];
        $value = function (string $name) use ($server): string {
            $field = $server[$name] ?? ($_SERVER[$name] ?? '');
            if (is_bool($field)) {
                return $field ? '1' : '';
            }

            return is_scalar($field) ? strtolower(trim((string)$field)) : '';
        };

        if ($value('REQUEST_SCHEME') === 'https' || $value('SERVER_PORT') === '443') {
            return true;
        }
        if ($value('HTTP_X_FORWARDED_PROTO') !== '' || $value('HTTP_X_FORWARDED_SSL') !== '') {
            return false;
        }
        $https = $value('HTTPS');

        return $https !== '' && $https !== 'off' && $https !== '0';
    }

    /**
     * Fixed text for a card payment that needs a secure connection
     */
    private function secureRequiredText(): string {
        $this->load->language('extension/payneteasy/payment/payneteasy');
        $text = $this->language->get('text_secure_required');

        return $text !== 'text_secure_required' ? $text : 'A card payment needs a secure connection (https). Please contact the store or choose another payment method.';
    }

    /**
     * True if the row is a mark (gateway id 0) whose found sale did not match the order
     */
    private static function isUnmatchedMark(array $row): bool {
        return (string)($row['paynet_order_id'] ?? '') === '0' && (string)($row['redirect_url'] ?? '') === self::UNMATCHED_MARK;
    }

    /**
     * Writes one merchant note per attempt with an approved refund, chargeback or cancellation
     * (it is never a payment; the order is not changed and not paid again automatically)
     */
    private function noteReversedAttempts(int $order_id, array $payment_status): void {
        if (empty($payment_status['_reversed']) || !is_array($payment_status['_reversed'])) {
            return;
        }
        $order_info = $this->model_checkout_order->getOrder($order_id);
        if (!$order_info) {
            return;
        }
        foreach ($payment_status['_reversed'] as $reversed) {
            $paynet_id = preg_replace('/[^0-9]/', '', (string)($reversed['id'] ?? ''));
            $type = preg_replace('/[^a-z_-]/', '', strtolower((string)($reversed['type'] ?? '')));
            $status = preg_replace('/[^a-z_-]/', '', strtolower((string)($reversed['status'] ?? '')));
            // The note keeps the status the order has. An order that is not placed yet (status 0) is
            // not listed in the admin panel: the customer's own request places it afterwards
            // (placeForMerchant), a request of the gateway alone does not, so the note also goes to
            // the module log.
            if (!(int)$order_info['order_status_id']) {
                $this->logger->write('PaynetEasy: order ' . $order_id . ', payment ' . $paynet_id . ' has the operation "' . $type . '" with the status "' . $status . '"; the order was not changed');
            }
            $this->addOrderNote($order_id, (int)$order_info['order_status_id'], 'PaynetEasy: payment '
                . $paynet_id . ' has the operation "' . $type . '" with the status "' . $status . '" (a refund, chargeback or cancellation, or a change after an approval). The order was not changed and no new payment is started for it: check the payment in the PaynetEasy merchant interface.');
        }
    }

    /**
     * One merchant note about an attempt whose status the gateway did not report. The note keeps the
     * status the order has. An order that is not placed yet (status 0) is not listed in the admin
     * panel: the customer's own request places it afterwards (placeForMerchant), a request of the
     * gateway alone does not, so the note also goes to the module log.
     */
    private function noteUnreadableAttempt(int $order_id, int $order_status_id, string $paynet_order_id): void {
        $paynet_id = preg_replace('/[^0-9]/', '', $paynet_order_id);
        if (!$order_status_id) {
            $this->logger->write('PaynetEasy: order ' . $order_id . ', the gateway did not report the status of the payment ' . $paynet_id . '; no new payment is started for the order');
        }
        $this->addOrderNote($order_id, $order_status_id, 'PaynetEasy: the gateway did not report the status of the payment ' . $paynet_id . '; no new payment is started for the order. Check the payment in the PaynetEasy merchant interface.');
    }

    /**
     * Lists an order whose payment result is not known while an attempt may be paid: an order that
     * is not placed yet (status 0) gets the default order status of the shop, with a merchant note.
     * Orders with status 0 are not listed in the admin panel, while the customer is told that the
     * store will check the payment. OpenCart places the order (the customer gets the order e-mail,
     * stock may be subtracted). It is not a payment: the order is not marked as paid. An order that
     * has a status is not changed. Called under the order lock, for the customer's own requests.
     */
    private function placeForMerchant(int $order_id): void {
        $default_status = (int)$this->config->get('config_order_status_id');
        // The order as it is now: notes written before may have changed it
        $current = $this->model_checkout_order->getOrder($order_id);
        if (!$default_status || !$current || (int)$current['order_status_id']) {
            return;
        }
        // Only orders still paid with this method (as in callback)
        $payment_code = $current['payment_method']['code'] ?? ($current['payment_code'] ?? '');
        if (strpos((string)$payment_code, 'payneteasy') !== 0) {
            return;
        }
        // The note goes with the history entry that places the order (a fixed text: once per order)
        $this->addOrderNote($order_id, $default_status, 'PaynetEasy: the payment result of this order is not known, and the payment may have been made. The order got the default status so that it is listed; it is not marked as paid. Check the payment in the PaynetEasy merchant interface before any action with the order.');
        // The note was there already (the order went back to status 0 since): placed without it
        $current = $this->model_checkout_order->getOrder($order_id);
        if ($current && !(int)$current['order_status_id']) {
            $this->model_checkout_order->addHistory($order_id, $default_status);
            $current = $this->model_checkout_order->getOrder($order_id);
        }
        $this->rememberPlacedOrder($order_id);
    }

    /**
     * Remembers in the customer's own session (not a return known only by the token) an order that
     * was placed with the default status while its payment may have been made: a sale without an
     * answer, a payment in progress, a result that is not known. OpenCart does not edit a placed
     * order, and depending on the core version the next checkout of the same cart may get a new
     * order without attempts (4.1.0.4 keeps the placed order in the session). The confirm keeps such
     * a new order from a new sale while this one is not settled (see placedOrderPending).
     */
    private function rememberPlacedOrder(int $order_id): void {
        $default_status = (int)$this->config->get('config_order_status_id');
        if (!$default_status || (int)($this->session->data['order_id'] ?? 0) !== $order_id) {
            return;
        }
        $current = $this->model_checkout_order->getOrder($order_id);
        if ($current && (int)$current['order_status_id'] === $default_status) {
            // The 30 minutes run from the first time the order was remembered, not from every refresh
            $placed = $this->session->data['payneteasy_placed'] ?? null;
            $since = is_array($placed) && (int)($placed['order_id'] ?? 0) === $order_id ? (int)($placed['time'] ?? 0) : 0;
            $this->session->data['payneteasy_placed'] = ['order_id' => $order_id, 'time' => $since > 0 ? $since : time()];
        }
    }

    /**
     * The order is paid: the session no longer keeps a new order from a sale because of it (also
     * when the end status of the shop equals its default status)
     */
    private function forgetPlacedOrder(int $order_id): void {
        $placed = $this->session->data['payneteasy_placed'] ?? null;
        if (is_array($placed) && (int)($placed['order_id'] ?? 0) === $order_id) {
            unset($this->session->data['payneteasy_placed']);
        }
    }

    /**
     * True if this session has another order placed as possibly paid (see rememberPlacedOrder) that is not settled yet:
     * it still has the default order status (not paid, not back to 0 after a decline, not changed
     * by the merchant) and was placed less than MARKER_EXPIRY_SECONDS (30 minutes) ago. A new
     * order of the same session then gets no new sale: the earlier payment may have been made.
     * The placed order itself is not blocked. An entry that no longer applies is removed.
     */
    private function placedOrderPending(int $order_id): bool {
        $placed = $this->session->data['payneteasy_placed'] ?? null;
        if (!is_array($placed)) {
            return false;
        }
        $placed_id = (int)($placed['order_id'] ?? 0);
        if ($placed_id === $order_id) {
            // The placed order itself may be paid; the entry stays for a later order of the session.
            // An entry of an order that is no longer placed as possibly paid (declined back to "not
            // placed", paid) is removed: a new placement starts its own 30 minutes.
            $own = $this->model_checkout_order->getOrder($order_id);
            if (!$own || (int)$own['order_status_id'] !== (int)$this->config->get('config_order_status_id')) {
                unset($this->session->data['payneteasy_placed']);
            }
            return false;
        }
        $placed_info = $placed_id > 0 && time() - (int)($placed['time'] ?? 0) < self::MARKER_EXPIRY_SECONDS
            ? $this->model_checkout_order->getOrder($placed_id)
            : null;
        if (!$placed_info || (int)$placed_info['order_status_id'] !== (int)$this->config->get('config_order_status_id')) {
            unset($this->session->data['payneteasy_placed']);
            return false;
        }

        return true;
    }

    /**
     * The final "result not known" page after the waiting page could not check the result (for
     * example the order stayed busy or the database failed): one merchant note (a fixed text: once
     * per order, not per refresh), and an order that is not placed yet is listed (placeForMerchant):
     * the order has an attempt whose result may be a payment. The order is changed only under its
     * lock (a request that holds it may be applying a payment); when the lock is not free within a
     * few seconds, only the module log gets the note. Errors go to the log only.
     */
    private function noteUncheckedResult(int $order_id, bool $has_order_lock): void {
        $lock = $this->db->escape($this->orderLockName($order_id));
        $own_lock = false;
        try {
            if (!$has_order_lock) {
                $own_lock = (int)($this->db->query("SELECT GET_LOCK('" . $lock . "', 5) AS `locked`")->row['locked'] ?? 0) === 1;
                if (!$own_lock) {
                    $this->logger->write('PaynetEasy: order ' . $order_id . ', the payment result could not be checked and the order is busy; no note was written. Check the payment in the PaynetEasy merchant interface.');
                    return;
                }
            }
            $this->load->model('checkout/order');
            $order_info = $this->model_checkout_order->getOrder($order_id);
            // Only orders paid with this method (as in callback)
            $payment_code = $order_info ? ($order_info['payment_method']['code'] ?? ($order_info['payment_code'] ?? '')) : '';
            if (strpos((string)$payment_code, 'payneteasy') !== 0) {
                return;
            }
            // The note keeps the status the order has; placeForMerchant places an order that is not
            // placed yet, with its own note
            $this->addOrderNote($order_id, (int)$order_info['order_status_id'], 'PaynetEasy: the payment result of this order could not be checked. The payment may have been made: check it in the PaynetEasy merchant interface before any action with the order.');
            $this->placeForMerchant($order_id);
        } catch (\Throwable $e) {
            $this->logger->write('PaynetEasy: order ' . $order_id . ', the note about the payment result that could not be checked was not written (' . get_class($e) . ')');
        } finally {
            if ($own_lock) {
                $this->db->query("SELECT RELEASE_LOCK('" . $lock . "')");
            }
        }
    }

    /**
     * True if the order has a payment attempt (also a mark of a sale without an answer)
     */
    private function hasAttempt(int $order_id): bool {
        try {
            $this->ensurePaymentsTable();

            return (bool)$this->db->query("SELECT id FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . $order_id . "' LIMIT 1")->num_rows;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * Where a repeated confirm goes instead of a new sale. Null: a new sale may be started.
     * A new sale only when the attempts of the order are confirmed declines of the sale (or only
     * expired marks are left). Any attempt that may be paid, is open, carries an approved refund
     * or cannot be checked keeps the customer on the result page ("result not known"). Only a mark
     * without a gateway id expires after MARKER_EXPIRY_SECONDS (not a mark whose found sale did not
     * match the order). Form mode: an unpaid form still processing is opened again while it is
     * younger than OPEN_ATTEMPT_SECONDS and may then be replaced by a new form.
     */
    private function getOpenAttempt(int $order_id): ?string {
        $this->ensurePaymentsTable();
        $result_page = $this->resultUrl($order_id);

        $row = $this->db->query("SELECT paynet_order_id, redirect_url, created, amount, currency FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . $order_id . "' ORDER BY id DESC LIMIT 1")->row;
        if (!$row) {
            return null;
        }
        // A card sale without an answer: it may have been made, no new sale for the order
        $expired_mark = false;
        if ((string)$row['paynet_order_id'] === '0') {
            if (self::isUnmatchedMark($row) || time() - self::markTime($row['created'] ?? 0) <= self::MARKER_EXPIRY_SECONDS) {
                return $result_page;
            }
            // Expired: the other attempts of the order decide
            $expired_mark = true;
        }

        $action_url = $this->config->get('payment_payneteasy_test_mode') == true
            ? $this->config->get('payment_payneteasy_sandbox_url')
            : $this->config->get('payment_payneteasy_live_url');
        $order_info = $this->model_checkout_order->getOrder($order_id);
        $payment_status = $this->getPaymentStatus($order_id, $this->getPaynetApi(), (string)$action_url, $order_info ?: null);
        $status = trim((string)($payment_status['status'] ?? ''));
        $this->noteReversedAttempts($order_id, $payment_status);

        $is_form = $this->config->get('payment_payneteasy_payment_method') == 'form';
        $can_pay_again = !$payment_status || in_array($status, ['declined', 'filtered', 'error'], true);
        if (!$can_pay_again && $is_form && $status === 'processing' && empty($payment_status['_unreadable_ids'])) {
            // The form of the newest attempt is opened again only for the current order: after the
            // order has changed it would charge the old amount, and that payment could not pay the order
            $form = (string)($row['redirect_url'] ?? '');
            if (!$expired_mark && $order_info
                && trim((string)($payment_status['paynet-order-id'] ?? '')) === (string)$row['paynet_order_id']
                && time() - self::markTime($row['created'] ?? 0) <= self::OPEN_ATTEMPT_SECONDS
                && strpos($form, 'https://') === 0
                && (string)($row['amount'] ?? '') === $this->saleAmount($order_info)
                && strtoupper((string)($row['currency'] ?? '')) === strtoupper((string)$this->config->get('config_currency'))) {
                return $form;
            }
            // An abandoned form is a normal retry: a new form replaces it
            $can_pay_again = true;
        }

        if ($can_pay_again) {
            if ($expired_mark && $order_info) {
                $this->addOrderNote($order_id, (int)$order_info['order_status_id'], 'PaynetEasy: the result of an earlier card payment attempt was not received within 30 minutes; the order can be paid again. Check the payment in the PaynetEasy merchant interface.');
            }
            return null;
        }

        // Approved, refunded, a card sale in progress, a status that could not be read: no new sale.
        // The merchant is told once about every attempt whose status the gateway did not report;
        // not about a status request of the only open attempt that failed just now (_transient):
        // the customer waits on the result page, which asks again.
        if ($order_info && empty($payment_status['_transient'])) {
            foreach ((array)($payment_status['_unreadable_ids'] ?? []) as $unreadable_id) {
                $this->noteUnreadableAttempt($order_id, (int)$order_info['order_status_id'], (string)$unreadable_id);
            }
            // An attempt that may be paid and no approval to apply: the order is listed for the
            // merchant as on the result page (callback). The confirm runs under the order lock.
            if ($status !== 'approved'
                && (!empty($payment_status['_unreadable_ids']) || !empty($payment_status['_unreadable']) || $status === 'reversed')) {
                $this->placeForMerchant($order_id);
            }
        }

        return $result_page;
    }

    /**
     * Sends the sale of the order and sends the customer to the payment form or the result page.
     */
    private function startSale($order_id, array $order_info): string {
            $keys = [
                'card_number',
                'printed_name',
                'expire_month',
                'expire_year',
                'cvv2'
            ];

            foreach ($keys as $key) {
                if (!isset($this->request->post[$key])) {
                    $this->request->post[$key] = '';
                }
            }

            $card_data = [
                'credit_card_number' => $this->request->post['card_number']?:'',
                // OpenCart escapes the request data for HTML: the gateway gets the name as typed
                'card_printed_name' => html_entity_decode((string)$this->request->post['printed_name'], ENT_QUOTES, 'UTF-8')?:'',
                'expire_month' => $this->request->post['expire_month']?:'',
                'expire_year' => $this->request->post['expire_year']?:'',
                'cvv2' => $this->request->post['cvv2']?:'',
            ];

            // Stores may skip the payment and shipping address at checkout:
            // fall back to the store country, which the gateway requires.
            $country = $order_info['payment_iso_code_2'] ?: $order_info['shipping_iso_code_2'];
            if (!$country) {
                $this->load->model('localisation/country');
                $store_country = $this->model_localisation_country->getCountry((int)$this->config->get('config_country_id'));
                $country = $store_country['iso_code_2'] ?? '';
            }

            $data = [
                'client_orderid' => (string)$order_id,
                'order_desc' => 'Order # ' . $order_id,
                'amount' => $this->saleAmount($order_info),
                'currency' => $this->config->get('config_currency')?:'',
                'address1' => $order_info['payment_address_1']?:$order_info['shipping_address_1'],
                'city' => $order_info['payment_city']?:$order_info['shipping_city'],
                'zip_code' => $order_info['payment_postcode']?:$order_info['shipping_postcode'],
                'country' => $country,
                'phone'      => $order_info['telephone'],
                'email'      => $order_info['email'],
                'ipaddress' => $_SERVER['REMOTE_ADDR'],
                'cvv2' => $card_data['cvv2'],
                'credit_card_number' => $card_data['credit_card_number'],
                'card_printed_name' => $card_data['card_printed_name'],
                'expire_month' => $card_data['expire_month'],
                'expire_year' => $card_data['expire_year'],
                'first_name' => $order_info['firstname']?:$order_info['shipping_firstname'],
                'last_name'  => $order_info['lastname']?:$order_info['shipping_lastname'],
                // The customer returns with the return token of the order (rt): the result is shown
                // only to the holder of the token or of the session of the order
                'redirect_success_url'      => $this->resultUrl((int)$order_id),
                'redirect_fail_url'      => $this->resultUrl((int)$order_id),
                'redirect_url' => $this->resultUrl((int)$order_id),
                // The notification of the gateway is told apart from the customer return by this flag.
                // It has no return token: it is accepted only with a valid signature
                'server_callback_url' => $this->url->link('extension/payneteasy/payment/payneteasy.callback'). '&orderId=' . $order_id . '&callback=1',
            ];

            $data['control'] = $this->signPaymentRequest($data, $this->config->get('payment_payneteasy_endpoint_id'), $this->config->get('payment_payneteasy_control_key'));
            
            // The order status is set from the gateway answer in callback(). Setting it
            // here would stop OpenCart from updating the order (address, totals) when
            // the customer corrects the details and tries again after a failed payment.
            
            $payneteasy = $this->getPaynetApi();

            $action_url = $this->config->get('payment_payneteasy_live_url');

            if ($this->config->get('payment_payneteasy_test_mode') == true)
                $action_url = $this->config->get('payment_payneteasy_sandbox_url');

            $marker_id = 0;
            $response = [];

            if ($this->config->get('payment_payneteasy_payment_method') == 'form') {
                $response = $payneteasy->saleForm(
                    $data,
                    $this->config->get('payment_payneteasy_payment_method'),
                    $this->config->get('payment_payneteasy_test_mode'),
                    $action_url,
                    $this->config->get('payment_payneteasy_endpoint_id')
                );
            } elseif ($this->config->get('payment_payneteasy_payment_method') == 'direct') {
                // The sale is marked before its request leaves: if the answer is lost, the order
                // is not paid again, and a signed gateway notification can still bring the id
                $this->ensurePaymentsTable();
                $this->db->query("INSERT INTO " . DB_PREFIX . "payneteasy_payments SET paynet_order_id = 0, merchant_order_id = '" . (int)$order_id . "', created = '" . time() . "'"
                    . ", amount = '" . $this->db->escape($data['amount']) . "', currency = '" . $this->db->escape(substr((string)$data['currency'], 0, 3)) . "'");
                $marker_id = (int)$this->db->getLastId();
                if ($marker_id <= 0) {
                    // No mark, no sale: the answer could not be tied to the order
                    $this->db->query("DELETE FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . (int)$order_id . "' AND paynet_order_id = 0 ORDER BY id DESC LIMIT 1");
                    throw new \Exception('The mark of the sale was not stored');
                }

                // From here on the card may be charged
                $this->result_may_exist = true;
                try {
                    $response = $payneteasy->saleDirect(
                        $data,
                        $this->config->get('payment_payneteasy_payment_method'),
                        $this->config->get('payment_payneteasy_test_mode'),
                        $action_url,
                        $this->config->get('payment_payneteasy_endpoint_id')
                    );
                } catch (RequestNotSentException $e) {
                    // The request never left: there is no payment, the order can be paid again
                    $this->result_may_exist = false;
                    try {
                        $this->db->query("DELETE FROM " . DB_PREFIX . "payneteasy_payments WHERE id = '" . $marker_id . "' AND paynet_order_id = 0");
                    } catch (\Throwable $delete_error) {
                        // The mark expires by itself; the original error is the one to report
                        $this->logger->write('confirm: the mark of the sale was not removed: ' . $delete_error->getMessage());
                    }
                    throw $e;
                } catch (\Throwable $e) {
                    // No answer to the card sale: the card may have been charged. The mark stays,
                    // so no new sale is sent; a signed gateway notification can still bring the id.
                    // The customer sees the result page; the merchant gets a note.
                    $this->logger->write('confirm: no answer to the card sale of order ' . (int)$order_id . ', the result is not known: ' . $e->getMessage());
                    try {
                        $this->addOrderNote((int)$order_id, (int)$order_info['order_status_id'] ?: (int)$this->config->get('config_order_status_id'), 'PaynetEasy: no answer to the card payment request. The payment may have been made: check it in the PaynetEasy merchant interface before any action with the order.');
                        // The order is placed now: a new order of the session gets no new sale meanwhile
                        $this->rememberPlacedOrder((int)$order_id);
                    } catch (\Throwable $note_error) {
                        // The mark is the record; the note is for the merchant
                    }
                    return $this->resultUrl((int)$order_id);
                }
            }
            
            if($this->config->get('payment_payneteasy_logging')) $this->logger->write('confirm: ' . json_encode($this->logFields($response ?? [])));

            // Every attempt is kept: the customer may pay in an older tab
            $paynet_id = preg_replace('/\D+/', '', (string)($response['paynet-order-id'] ?? ''));
            $has_id = $paynet_id !== '' && ltrim($paynet_id, '0') !== '' && ($marker_id || isset($response['merchant-order-id']));
            if ($has_id) {
                $this->ensurePaymentsTable();
                $form = (string)($response['redirect-url'] ?? '');
                if ($marker_id) {
                    // The mark of the sale gets its gateway id
                    $this->db->query("UPDATE " . DB_PREFIX . "payneteasy_payments SET paynet_order_id = '" . $this->db->escape($paynet_id) . "'"
                        . ", redirect_url = '" . $this->db->escape(strpos($form, 'https://') === 0 ? substr($form, 0, 1024) : '') . "', created = '" . time() . "'"
                        . " WHERE id = '" . $marker_id . "' AND paynet_order_id = 0");
                } else {
                    $this->db->query("INSERT INTO " . DB_PREFIX . "payneteasy_payments SET paynet_order_id = '" . $this->db->escape($paynet_id) . "', merchant_order_id = '" . (int)$response['merchant-order-id'] . "'"
                        . ", redirect_url = '" . $this->db->escape(strpos($form, 'https://') === 0 ? substr($form, 0, 1024) : '') . "', created = '" . time() . "'"
                        . ", amount = '" . $this->db->escape($data['amount']) . "', currency = '" . $this->db->escape(substr((string)$data['currency'], 0, 3)) . "'");
                }
            } elseif ($marker_id && in_array(trim((string)($response['type'] ?? '')), ['validation-error', 'error'], true)) {
                // The gateway answered with an error of its own and no payment: nothing was sold.
                // Any other answer without a payment id keeps the mark: the sale may exist.
                $this->db->query("DELETE FROM " . DB_PREFIX . "payneteasy_payments WHERE id = '" . $marker_id . "' AND paynet_order_id = 0");
                // The customer is told that the payment could not be started, not to wait for it
                $this->result_may_exist = false;
                throw new \Exception('The gateway refused the card sale: ' . trim((string)($response['error-message'] ?? '')));
            }

            if (!empty($response['redirect-url']) && $this->config->get('payment_payneteasy_payment_method') == 'form') {
                return (string)$response['redirect-url'];
            } elseif ($this->config->get('payment_payneteasy_payment_method') == 'direct') {
                return $this->resultUrl((int)$order_id);
            }

            throw new \Exception("Paynet Pay URL not available");
    }

    
    /**
     * Callback function
     *
     * Processes the callback from Paynet Pay, updates the order status based on the callback data,
     * and prepares and displays a success or failure message to the user.
     *
     * @return void
     */
    public function callback(): void {
        $order_id = 0;
        $is_owner = false;
        $is_signed = false;
        $is_callback = false;
        $has_slot = false;
        $has_order_lock = false;
        $redirect = '';
        $data = [];
        // The last result of the gateway lookup of this request, also for the catch below
        $last_lookup = null;
        // Round of the waiting page (see showWaiting)
        $wait = $this->request->get['wait'] ?? 0;
        $wait = is_scalar($wait) ? max(0, min(1000, (int)$wait)) : 0;

        try {
            $session_order_id = (int)($this->session->data['order_id'] ?? 0);
            $order_id = $session_order_id;
            if (isset($this->request->get['orderId']) && is_scalar($this->request->get['orderId'])) {
                $order_id = (int)$this->request->get['orderId'];
            }

            // A gateway notification (callback=1) without a valid signature of the shop is not
            // the gateway: 400 before any lookup. A customer return has no callback=1.
            $callback_flag = $this->request->get['callback'] ?? '';
            $is_callback = is_scalar($callback_flag) && (string)$callback_flag === '1';
            if ($is_callback && ($order_id <= 0 || !$this->isSignedNotification((int)$order_id))) {
                $this->response->addHeader(($this->request->server['SERVER_PROTOCOL'] ?? 'HTTP/1.1') . ' 400 Bad Request');
                $this->response->addHeader('Cache-Control: no-store');
                $this->response->setOutput('Bad Request');
                return;
            }

            // The kind of the request is found before the order is read (rule 1 of 23.12):
            // - signed by the gateway with the key of the shop: processed;
            // - the customer of the order: the return token of the order in the address, or the
            //   session holds this order (orders started before the token). The payment result is
            //   shown only to the customer;
            // - anyone else: the same answer for any order number (the home page), without a lock,
            //   a gateway request or a database write.
            $is_signed = $order_id > 0 && $this->isSignedNotification((int)$order_id);
            $is_owner = !$is_callback && $order_id > 0
                && ($session_order_id === $order_id || $this->isReturnTokenValid((int)$order_id));
            if (!$is_signed && !$is_owner) {
                $this->answerOutsider(max(0, (int)$order_id));
                return;
            }

            $this->load->model('checkout/order');
            $this->load->language('extension/payneteasy/payment/payneteasy');

            $order_info = $this->model_checkout_order->getOrder($order_id);

            if (!$order_info) {
                throw new \Exception($this->language->get('error_order_not_found'));
            }

            // Only orders paid with this method
            $payment_code = $order_info['payment_method']['code'] ?? ($order_info['payment_code'] ?? '');
            if (strpos((string)$payment_code, 'payneteasy') !== 0) {
                throw new \Exception($this->language->get('error_order_not_found'));
            }

            $action_url = $this->config->get('payment_payneteasy_live_url');

            if ($this->config->get('payment_payneteasy_test_mode') == true)
                $action_url = $this->config->get('payment_payneteasy_sandbox_url');

            $payneteasy = $this->getPaynetApi();

            // Gateway requests per order (rule 3 of 23.12):
            // - a signed request has a slot of its own, by its signature: the same signed request at
            //   most once in 3 seconds (a repeat gets 503 with Retry-After), and nobody else can use
            //   it up;
            // - the customer's requests ask the gateway at most once in 3 seconds per order; within
            //   that time the customer sees the waiting page without a gateway request.
            // The signed customer return and the server notification carry the same signature: each
            // has a slot of its own, so that a return waiting for the bank does not push the
            // notification to 503.
            // The repeated request of a return (shown=1, see showNeutral) comes right after the
            // first one asked the gateway: it waits for the 3 seconds once instead of showing the
            // waiting page, and still asks the gateway at most once in 3 seconds.
            if ($is_signed) {
                $has_slot = $this->acquireCallbackSlot((int)$order_id, 'sig_' . ($is_callback ? 'n' : 'r') . '_' . substr(preg_replace('/[^0-9a-f]/', '', strtolower($this->requestField('control'))), 0, 16));
            } else {
                $has_slot = $this->acquireCallbackSlot((int)$order_id, 'owner');
                if (!$has_slot && !empty($this->request->get['shown'])) {
                    sleep(3);
                    $has_slot = $this->acquireCallbackSlot((int)$order_id, 'owner');
                }
            }
            if (!$has_slot) {
                if ($is_owner) {
                    $this->showWaiting((int)$order_id, $wait);
                } else {
                    $this->showNeutral((int)$order_id, true, !$is_callback);
                }
                return;
            }

            // A signed notification may bring the gateway id of a card sale whose answer was lost;
            // for the customer the gateway is asked for such a sale by the order number.
            // A signed notification: its own attempt is asked about as well, also when it is
            // older than the attempts checked for the order
            $notified_id = '';
            $notified_resolution = '';
            $is_notification = false;
            $waiting = false;
            if ($is_signed) {
                $notified_id = $this->requestField('orderid');
                $is_notification = $is_callback;
                // A failed status request throws: the notification is answered with 503 (catch below)
                $notified_resolution = $this->adoptCallbackAttempt((int)$order_id, $payneteasy, (string)$action_url);
                if ($is_notification && in_array($notified_resolution, ['foreign', 'unclear'], true)) {
                    // Not an attempt of this order (400), or the gateway answer does not tell (503):
                    // the order is not changed for this notification
                    $this->logger->write('callback: the payment of the notification of order ' . (int)$order_id . ' is ' . ($notified_resolution === 'foreign' ? 'not a sale of the order' : 'not resolved'));
                    if ($notified_resolution === 'foreign') {
                        $this->response->addHeader(($this->request->server['SERVER_PROTOCOL'] ?? 'HTTP/1.1') . ' 400 Bad Request');
                    } else {
                        $this->response->addHeader(($this->request->server['SERVER_PROTOCOL'] ?? 'HTTP/1.1') . ' 503 Service Unavailable');
                        $this->response->addHeader('Retry-After: 60');
                    }
                    $this->showNeutral((int)$order_id, false, !$is_callback);
                    return;
                }
            } elseif ($is_owner) {
                $lost_lock = $this->db->escape($this->orderLockName((int)$order_id));
                if ((int)($this->db->query("SELECT GET_LOCK('" . $lost_lock . "', 30) AS `locked`")->row['locked'] ?? 0) === 1) {
                    try {
                        $this->resolveLostSale((int)$order_id, $order_info);
                    } finally {
                        $this->db->query("SELECT RELEASE_LOCK('" . $lost_lock . "')");
                    }
                }
            }

            // The gateway is asked before the order lock is taken: the attempts of the order are
            // compared under the lock, so that a decline read before a parallel change (a new
            // attempt) is not applied
            $fingerprint = $this->paymentsFingerprint((int)$order_id);

            $response = $this->getPaymentStatus((int)$order_id, $payneteasy, $action_url, $order_info, $notified_id);
            $last_lookup = $response;

            // The customer is waiting: if the bank has not answered yet and there is no
            // 3-D Secure page to show, ask again a few times before showing the result,
            // not more often than once in 3 seconds (rule 3 of 23.12)
            for ($attempt = 0; $is_owner && $attempt < 2 && trim((string)($response['status'] ?? '')) === 'processing' && empty($response['html']); $attempt++) {
                sleep(3);
                $this->renewCallbackSlot();
                $response = $this->getPaymentStatus((int)$order_id, $payneteasy, $action_url, $order_info, $notified_id);
                $last_lookup = $response;
            }
            // The 3 seconds of the slot run from the end of the last gateway request
            $this->renewCallbackSlot();

            // The customer return and the gateway notification come together: the order
            // is read and changed by one request at a time
            $order_lock = $this->db->escape($this->orderLockName((int)$order_id));
            $locked = $this->db->query("SELECT GET_LOCK('" . $order_lock . "', 30) AS `locked`");
            if ((int)($locked->row['locked'] ?? 0) !== 1) {
                throw new \Exception('The order is being changed by another request');
            }
            $has_order_lock = true;

            // The gateway was asked for a while: check the order as it is now,
            // not as it was before the wait
            $order_info = $this->model_checkout_order->getOrder($order_id);
            if (!$order_info) {
                throw new \Exception($this->language->get('error_order_not_found'));
            }

            // A decline read before another request changed the attempts of the order (a new
            // attempt, a gateway id attached to a mark) may be about an older attempt: it is not
            // applied, so that the order does not go back to "not placed" while the new attempt may
            // be paid. The customer waits (the waiting page asks again), a notification gets 503
            // and comes again (catch below). Other results are checked against the order as it is
            // now (below).
            if (in_array(trim((string)($response['status'] ?? '')), ['declined', 'filtered', 'error'], true)
                && $this->paymentsFingerprint((int)$order_id) !== $fingerprint) {
                throw new \Exception('The payments of the order changed while the gateway was asked');
            }

            // The payment of a signed notification was not applied to the order: one merchant note,
            // with the status the order has now
            if ($notified_resolution === 'unattached') {
                $this->addOrderNote((int)$order_id, (int)$order_info['order_status_id'], 'PaynetEasy: the gateway reported the payment ' . $notified_id . ' of this order, but the order has no record of it. It was not applied to the order: check the payment in the PaynetEasy merchant interface.');
            } elseif ($notified_resolution === 'unreconciled') {
                $this->addOrderNote((int)$order_id, (int)$order_info['order_status_id'], 'PaynetEasy: the gateway reported the payment ' . $notified_id . ' with the number of this order, but it is not the sale of the card payment request of this order that got no answer (operation, amount, currency or time). It was not attached, and no new payment is started for the order: check the payments in the PaynetEasy merchant interface.');
            }

            if($this->config->get('payment_payneteasy_logging')) $this->logger->write('callback: ' . json_encode($this->logFields($response)));

            // An approved refund, chargeback or cancellation of an attempt: one note for the merchant
            $this->noteReversedAttempts((int)$order_id, $response);

            // The 3-D Secure page only for an order that still waits for this payment: checked again
            // under the lock against the order as it is now (paid meanwhile, or its total changed).
            // Otherwise no page, and the customer is told that the result is not known.
            if (isset($response['html']) && trim((string)($response['status'] ?? '')) === 'processing') {
                $end_status = (int)$this->config->get('payment_payneteasy_transaction_end_status');
                $attempt_row = ['amount' => $response['_attempt_amount'] ?? null, 'currency' => $response['_attempt_currency'] ?? null];
                if (!$this->isAwaitingPayment($order_info)
                    || ((int)$order_info['order_status_id'] === $end_status && $end_status !== (int)$this->config->get('config_order_status_id'))
                    || !$this->attemptMatchesOrder($order_info, $response, $attempt_row)) {
                    $response = ['status' => 'unknown', '_unreadable' => true] + array_intersect_key($response, array_flip(['_reversed', '_unreadable_ids', '_notified_status', '_approved_ids']));
                }
            }
            $three_d_shown = false;
            if ($is_owner && $this->config->get('payment_payneteasy_three_d_secure') == true) {
                if (isset($response['html'])) {
                    echo $response['html'];
                    $three_d_shown = true;
                }
            }

            if (trim((string)($response['status'] ?? '')) == 'approved') {
                $end_status = (int)$this->config->get('payment_payneteasy_transaction_end_status');

                // A second approved payment of the order (paid in two tabs): the merchant returns it
                if (count($response['_approved_ids'] ?? []) > 1) {
                    $this->addOrderNote((int)$order_id, (int)$order_info['order_status_id'] ?: (int)$this->config->get('config_order_status_id'), 'PaynetEasy: the order has more than one approved payment (' . implode(', ', $response['_approved_ids']) . '). Check the payments and refund the extra one.');
                }

                // Already paid: repeated returns change nothing. The end status counts as paid
                // only when it is not the status an order gets while it waits for the payment.
                if ((int)$order_info['order_status_id'] === $end_status && $end_status !== (int)$this->config->get('config_order_status_id')) {
                    // Already paid
                } elseif (!$this->isAwaitingPayment($order_info)) {
                    // The order has been processed further (cancelled, shipped...): keep it
                    $this->logger->write('callback: order ' . (int)$order_id . ' is not awaiting payment, status not changed');
                    $this->addOrderNote((int)$order_id, (int)$order_info['order_status_id'], 'PaynetEasy: payment ' . $this->paymentLabel($response) . ' was approved, but the order had already been processed. The order status was not changed, check the payment.');
                } elseif (!$this->isPaidInFull($order_info, $response)) {
                    // The order was changed after the payment was started
                    $this->logger->write('callback: order ' . (int)$order_id . ' amount does not match the payment, status not changed');
                    // An order that is not placed yet is not listed in the admin panel:
                    // it gets the pending status, so the merchant sees the note
                    $this->addOrderNote((int)$order_id, (int)$order_info['order_status_id'] ?: (int)$this->config->get('config_order_status_id'), 'PaynetEasy: payment ' . $this->paymentLabel($response) . ' was approved, but it does not match the order total. The order was not marked as paid, check the payment.');
                    // The order is placed and the money was taken: a new order of the session gets no
                    // new sale meanwhile
                    if ($is_owner) {
                        $this->rememberPlacedOrder((int)$order_id);
                    }
                    // A final answer: the notification is not repeated. The customer is not told
                    // that the payment failed: the store checks it (no new payment is started)
                    $data = [
                        'heading_title' => $this->language->get('heading_title_processing'),
                        'text_message' => $this->language->get('text_unknown'),
                    ];
                } else {
                    $this->model_checkout_order->addHistory($order_id, $end_status);
                }
                if (!$data) {
                    $data['text_message'] = $this->language->get('text_success');
                    $data['heading_title'] = $this->language->get('heading_title_success');
                    // Only the cart of the customer who placed this order
                    if ((int)($this->session->data['order_id'] ?? 0) === (int)$order_id) {
                        $this->cart->clear();
                        unset($this->session->data['order_id']);
                        $this->forgetPlacedOrder((int)$order_id);
                    }
                }
            } elseif (trim((string)($response['status'] ?? '')) !== 'reversed'
                && (int)$order_info['order_status_id'] === (int)$this->config->get('payment_payneteasy_transaction_end_status')
                && (int)$order_info['order_status_id'] !== (int)$this->config->get('config_order_status_id')) {
                // The order is paid (its status is the end status), by an attempt this lookup does not
                // see: a processing, unknown or declined result of another attempt does not tell the
                // customer otherwise. A refund, chargeback or cancellation is checked by the merchant:
                // that customer sees "not known" (below), and the cart stays.
                $data['heading_title'] = $this->language->get('heading_title_success');
                $data['text_message'] = $this->language->get('text_success');
                // Only the cart of the customer who placed this order
                if ((int)($this->session->data['order_id'] ?? 0) === (int)$order_id) {
                    $this->cart->clear();
                    unset($this->session->data['order_id']);
                    $this->forgetPlacedOrder((int)$order_id);
                }
            } elseif ($is_owner && !empty($response['_transient']) && $wait < self::WAIT_ROUNDS) {
                // The status request of the only open attempt failed just now: the customer waits on
                // the page that asks again in a few seconds, a limited number of times. The order is
                // not changed.
                $waiting = true;
            } elseif (trim((string)($response['status'] ?? '')) == 'processing'
                || (($response['status'] ?? '') === 'unknown' && empty($response['_unreadable']))) {
                // Payment in progress, or a card sale without an answer. Only the customer's
                // own return places the order (pending status, stock, e-mails): a request
                // without the session must not place unpaid orders.
                if ($is_owner && !(int)$order_info['order_status_id']) {
                    $this->model_checkout_order->addHistory($order_id, (int)$this->config->get('config_order_status_id'));
                }
                // A placed order whose payment may still be made: a new order of the session gets no
                // new sale meanwhile (also when it was placed by an earlier request)
                if ($is_owner) {
                    $this->rememberPlacedOrder((int)$order_id);
                }
                $data['heading_title'] = $this->language->get('heading_title_processing');
                $data['text_message'] = $this->language->get(($response['status'] ?? '') === 'unknown' ? 'text_unknown' : 'text_processing');
                // The page asks again in a while
                if ($is_owner) {
                    $this->response->addHeader('Refresh: 10; url=' . str_replace('&amp;', '&', $this->resultUrl((int)$order_id)));
                }
            } elseif (!in_array(trim((string)($response['status'] ?? '')), ['declined', 'filtered', 'error'], true)) {
                // No usable status (the gateway answered about something else, a mark whose found
                // sale did not match the order) or an approved refund, chargeback or cancellation:
                // not a decline and not a payment. The order is not changed, the merchant checks
                // it; the customer is told that the result is not known and not to pay again.
                // The customer gets the final "not known" page: the merchant is told once about every
                // attempt whose status the gateway did not report (also after the waiting page)
                if ($is_owner) {
                    foreach ((array)($response['_unreadable_ids'] ?? []) as $unreadable_id) {
                        $this->noteUnreadableAttempt((int)$order_id, (int)$order_info['order_status_id'], (string)$unreadable_id);
                    }
                    // An attempt that may be paid (a status the gateway did not report, a mark whose
                    // found sale did not match the order, a card sale that does not match the order, an
                    // approved refund, chargeback or cancellation): the customer is told that the store
                    // will check the payment, so an order that is not placed yet gets the default status
                    // and is listed in the admin panel with the note. A result without such an attempt
                    // (no attempt at all, another answer) does not place the order.
                    if (!empty($response['_unreadable_ids']) || !empty($response['_unreadable'])
                        || trim((string)($response['status'] ?? '')) === 'reversed') {
                        $this->placeForMerchant((int)$order_id);
                    }
                }
                $data['heading_title'] = $this->language->get('heading_title_processing');
                $data['text_message'] = $this->language->get('text_unknown');
            } else {
                // Declined or error: the order stays editable, the customer can try again.
                // An order put to the pending status while the payment was processing
                // (3-D Secure) goes back to "not placed", as a decline without 3-D Secure.
                if ((int)$order_info['order_status_id'] === (int)$this->config->get('config_order_status_id')
                    && in_array(trim((string)($response['status'] ?? '')), ['declined', 'filtered', 'error'], true)) {
                    $this->model_checkout_order->addHistory($order_id, 0, 'PaynetEasy: payment declined');
                }
                $data['heading_title'] = $this->language->get('heading_title_fail');
                $data['text_message'] = $this->language->get('text_fail');
            }
            
            if ($is_owner && $waiting) {
                $this->showWaiting((int)$order_id, $wait + 1);
            } elseif ($is_owner && $session_order_id !== (int)$order_id && empty($this->request->get['shown']) && !$three_d_shown) {
                // The customer is known only by the return token: the gateway returns the customer
                // with a cross-site POST, which carries no session cookie. The order is processed;
                // the page is reloaded once from the shop's own page (with the token and shown=1),
                // which carries the cookie, so that the result page empties the cart of the order.
                $this->showNeutral((int)$order_id, false, true);
            } elseif ($is_owner) {
                $this->showSuccess($data);
            } else {
                // The gateway stops sending a notification only after HTTP 200: a signed one whose own
                // attempt has no final status here yet (or could not be read) is answered so that it
                // comes again. Other attempts of the order that cannot be checked do not decide it.
                // A sale of the order without a record here, or one its held mark does not take, got a
                // merchant note: answered with 200.
                // Without the own status of the notified attempt the answer is 503, never decided by
                // the other attempts.
                if (array_key_exists('_notified_status', $response)) {
                    $retry = !in_array((string)$response['_notified_status'], self::FINAL_STATUSES, true);
                } else {
                    $retry = !in_array($notified_resolution, ['unattached', 'unreconciled'], true);
                }
                if ($is_notification && $retry) {
                    $this->response->addHeader(($this->request->server['SERVER_PROTOCOL'] ?? 'HTTP/1.1') . ' 503 Service Unavailable');
                    $this->response->addHeader('Retry-After: 60');
                }
                $this->showNeutral((int)$order_id, false, !$is_callback);
            }
        } catch (\Throwable $e) {
            $this->log->write("Paynet Pay Error: " . $e->getMessage());
            if ($is_owner && $this->hasAttempt((int)$order_id) && $wait < self::WAIT_ROUNDS) {
                // The order has a payment attempt (a sale being sent, or a status that is not
                // readable now): the customer is told to wait, not that the payment failed. The
                // waiting page asks again a limited number of times.
                $this->showWaiting((int)$order_id, $wait + 1);
            } elseif ($is_owner && $this->hasAttempt((int)$order_id)) {
                // Asked enough times: the fixed "result not known" page. The result of the attempt
                // may be a payment: the merchant gets one note, and an order that is not placed yet
                // is listed (see noteUncheckedResult). Not when the lookup of this request found only
                // confirmed declines (nothing unreadable, approved or held): that is not a payment.
                $confirmed_decline = is_array($last_lookup)
                    && in_array(trim((string)($last_lookup['status'] ?? '')), ['declined', 'filtered', 'error'], true)
                    && empty($last_lookup['_unreadable_ids']) && empty($last_lookup['_reversed']) && empty($last_lookup['_approved_ids']);
                if (!$confirmed_decline) {
                    $this->noteUncheckedResult((int)$order_id, $has_order_lock);
                }
                $this->load->language('extension/payneteasy/payment/payneteasy');
                $this->showSuccess([
                    'heading_title' => $this->language->get('heading_title_processing'),
                    'text_message' => $this->language->get('text_unknown'),
                ]);
            } elseif ($is_owner) {
                $redirect = $this->url->link('checkout/failure');
            } else {
                // The result is not recorded (no answer from the gateway, the order is busy):
                // the gateway repeats the notification
                $this->response->addHeader(($this->request->server['SERVER_PROTOCOL'] ?? 'HTTP/1.1') . ' 503 Service Unavailable');
                $this->response->addHeader('Retry-After: 60');
                $this->showNeutral((int)$order_id, false, $is_signed && !$is_callback);
            }
        } finally {
            if ($has_order_lock) {
                $this->db->query("SELECT RELEASE_LOCK('" . $this->db->escape($this->orderLockName((int)$order_id)) . "')");
            }
            if ($has_slot) {
                $this->db->query("SELECT RELEASE_LOCK('" . ($this->slot_lock !== '' ? $this->slot_lock : $this->db->escape($this->callbackLockName((int)$order_id))) . "')");
            }
        }

        // After the locks are released: redirect() ends the script
        if ($redirect !== '') {
            $this->response->redirect($redirect);
        }
    }

    /**
     * Return token of the order (rule 2 of 23.12): the first 32 hex digits of
     * HMAC-SHA256("return:" + order number) with the control key. Nothing is stored; a new control
     * key makes old tokens invalid. '' without a control key.
     */
    private function returnToken(int $order_id): string {
        $key = trim((string)$this->config->get('payment_payneteasy_control_key'));

        return $key !== '' && $order_id > 0 ? substr(hash_hmac('sha256', 'return:' . $order_id, $key), 0, 32) : '';
    }

    /**
     * True if the address of the request carries the valid return token of the order
     */
    private function isReturnTokenValid(int $order_id): bool {
        $token = $this->request->get['rt'] ?? '';
        if (!is_string($token) || preg_match('/^[0-9a-f]{32}$/', $token) !== 1) {
            return false;
        }
        $expected = $this->returnToken($order_id);

        return $expected !== '' && hash_equals($expected, $token);
    }

    /**
     * Address of the result page of the order for the customer, with its return token
     *
     * @param int    $order_id Order id.
     * @param string $extra    Further query parameters, starting with '&'.
     * @return string
     */
    private function resultUrl(int $order_id, string $extra = ''): string {
        $token = $this->returnToken($order_id);

        return $this->url->link('extension/payneteasy/payment/payneteasy.callback') . '&orderId=' . $order_id
            . ($token !== '' ? '&rt=' . $token : '') . $extra;
    }

    /**
     * Token of the payment form (rule 4 of 23.12): a random value kept in the session, one per
     * session, so that forms in several tabs stay valid
     */
    private function formToken(): string {
        $token = $this->session->data['payneteasy_form_token'] ?? '';
        if (!is_string($token) || preg_match('/^[0-9a-f]{32}$/', $token) !== 1) {
            $token = bin2hex(random_bytes(16));
            $this->session->data['payneteasy_form_token'] = $token;
        }

        return $token;
    }

    /**
     * True if the request is a POST with the form token of the session
     */
    private function isFormTokenValid(): bool {
        $method = $this->request->server['REQUEST_METHOD'] ?? '';
        if (!is_string($method) || strtoupper($method) !== 'POST') {
            return false;
        }
        $expected = $this->session->data['payneteasy_form_token'] ?? '';
        $sent = $this->request->post['payneteasy_token'] ?? '';

        return is_string($expected) && preg_match('/^[0-9a-f]{32}$/', $expected) === 1
            && is_string($sent) && hash_equals($expected, $sent);
    }

    /**
     * The answer to a result request that is neither signed by the gateway nor made by the customer
     * of the order (no valid return token, not the order of the session): the same for any order
     * number, given before the order is read. The browser goes to the home page; no lock, no
     * gateway request, no database write.
     */
    private function answerOutsider(int $order_id): void {
        if ($this->config->get('payment_payneteasy_logging')) {
            $this->logger->write('callback: a request of order ' . $order_id . ' without a signature or a return token was sent to the home page');
        }
        $this->response->redirect($this->url->link('common/home', 'language=' . $this->config->get('config_language')));
    }

    /**
     * A scalar field of the request (query or form), trimmed; '' if absent
     */
    private function requestField(string $name): string {
        $value = $this->request->get[$name] ?? $this->request->post[$name] ?? '';

        return is_scalar($value) ? trim((string)$value) : '';
    }

    /**
     * True if the request is a gateway notification of this order signed with the key of the shop
     */
    private function isSignedNotification(int $order_id): bool {
        $field = function (string $name): string {
            $value = $this->request->get[$name] ?? $this->request->post[$name] ?? '';
            return is_scalar($value) ? trim((string)$value) : '';
        };
        $paynet_order_id = $field('orderid');
        $key = trim((string)$this->config->get('payment_payneteasy_control_key'));

        return preg_match('/^[1-9][0-9]{0,18}$/', $paynet_order_id) === 1 && $key !== '' && $field('status') !== ''
            && $field('client_orderid') === (string)$order_id
            && hash_equals(sha1($field('status') . $paynet_order_id . $field('client_orderid') . $key), strtolower($field('control')));
    }

    /**
     * A card sale of the order without an answer (a mark without a gateway id): the gateway is
     * asked for the sale by the order number (a status request without the gateway id). Called
     * under the lock of the order, for the customer; a signed gateway notification brings the id
     * of its sale itself.
     * - A sale of this order that the order does not know yet, of the order amount and currency,
     *   a sale operation created around the time of the mark, gets the mark; its result is applied
     *   as usual.
     * - When the gateway has no other sale of the order and the mark is at least 30 minutes old,
     *   the marks are removed: the order may be paid again.
     * - A sale with the order number that does not match the order (operation, amount, currency,
     *   time) is not attached: the mark gets the UNMATCHED_MARK flag and no longer expires, the
     *   order is not paid again until the merchant checks it.
     * - Any other answer (several sales with this number, no answer) changes nothing: the mark
     *   expires after MARKER_EXPIRY_SECONDS as before.
     * The merchant gets a note in the order history.
     *
     * @return bool True if the newest mark of the order has a found sale that does not match the order
     */
    private function resolveLostSale(int $order_id, array $order_info): bool {
        // The note is written with the status the order has now (OpenCart writes the status with it)
        $note = function (string $text) use ($order_id): void {
            $current = $this->model_checkout_order->getOrder($order_id);
            if ($current) {
                $this->addOrderNote($order_id, (int)$current['order_status_id'], $text);
            }
        };
        try {
            $this->ensurePaymentsTable();
            $mark = $this->db->query("SELECT id, paynet_order_id, created, redirect_url FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . $order_id . "' AND paynet_order_id = 0 ORDER BY id DESC LIMIT 1")->row;
            if (!$mark) {
                return false;
            }
            $unmatched = self::isUnmatchedMark($mark);

            // A mark of an earlier version has no time (0). At its first lookup it gets the time of
            // that lookup, stored minus 10^9 seconds so that it stays known as an old mark: the time
            // of its lost request is not known, so no sale is attached to it, and the 30 minutes run
            // from the first lookup. A real time is always above 10^9 (2001).
            $since = (int)$mark['created'];
            $legacy = $since < 1000000000;
            if ($since <= 0) {
                $since = time();
                $this->db->query("UPDATE " . DB_PREFIX . "payneteasy_payments SET created = '" . ($since - 1000000000) . "' WHERE id = '" . (int)$mark['id'] . "'");
            } elseif ($legacy) {
                $since += 1000000000;
            }

            $login = (string)$this->config->get('payment_payneteasy_login');
            $data = ['login' => $login, 'client_orderid' => (string)$order_id];
            $data['control'] = $this->signString($login . $order_id, $this->config->get('payment_payneteasy_control_key'));
            $action_url = $this->config->get('payment_payneteasy_test_mode') == true
                ? $this->config->get('payment_payneteasy_sandbox_url')
                : $this->config->get('payment_payneteasy_live_url');
            try {
                $response = $this->getPaynetApi()->status($data, $this->config->get('payment_payneteasy_payment_method'), $this->config->get('payment_payneteasy_test_mode'), (string)$action_url, $this->config->get('payment_payneteasy_endpoint_id'));
            } catch (\Throwable $e) {
                $this->logger->write('PaynetEasy: the sale of order ' . $order_id . ' was not looked up (' . get_class($e) . ')');
                return $unmatched;
            }

            $field = function (string $name) use ($response): string {
                return isset($response[$name]) && is_scalar($response[$name]) ? trim((string)$response[$name]) : '';
            };
            if ($field('merchant-order-id') !== (string)$order_id) {
                return $unmatched;
            }

            $paynet_id = $field('paynet-order-id');
            $known = preg_match('/^[1-9][0-9]{0,18}$/', $paynet_id)
                && $this->db->query("SELECT id FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . $order_id . "' AND paynet_order_id = '" . $this->db->escape($paynet_id) . "' LIMIT 1")->num_rows;

            if (preg_match('/^[1-9][0-9]{0,18}$/', $paynet_id) && !$known) {
                // The same order number may belong to another shop on the endpoint or to an old
                // database: only the sale of the amount and currency of this order, created around
                // the time of its mark, is taken (the gateway gives the time with its zone)
                if ($legacy || !$this->isSaleOfMark($since, $order_info, (array)$response)) {
                    // The mark stays and no longer expires: the order is not paid again automatically.
                    // Known before it is written: if the write fails, this request still starts no sale.
                    $unmatched = true;
                    $this->db->query("UPDATE " . DB_PREFIX . "payneteasy_payments SET redirect_url = '" . $this->db->escape(self::UNMATCHED_MARK) . "' WHERE id = '" . (int)$mark['id'] . "' AND paynet_order_id = 0");
                    $this->logger->write('PaynetEasy: the sale found by the number of order ' . $order_id . ' does not match the order, it was not attached');
                    $note('PaynetEasy: the payment ' . $paynet_id . ' with the number of this order was found in the gateway, but it is not the sale of the request of this order (operation, amount, currency or time). It was not attached, and no new payment is started for the order: check the payments in the PaynetEasy merchant interface.');
                    return true;
                }

                $this->db->query("UPDATE " . DB_PREFIX . "payneteasy_payments SET paynet_order_id = '" . $this->db->escape($paynet_id) . "', redirect_url = NULL WHERE id = '" . (int)$mark['id'] . "' AND paynet_order_id = 0");
                if ($this->db->countAffected() > 0) {
                    $note('PaynetEasy: the card payment ' . $paynet_id . ' of this order, whose request got no answer, was found in the gateway and attached to the order.');
                    return false;
                }
                return $unmatched;
            }

            // The only sale of this number is an attempt the order knows (several sales are
            // answered without an id), or the gateway has no sale of the order
            $none = $known || ($field('status') === 'error' && $field('error-message') === 'ORDER_NOT_FOUND');
            if (!$none) {
                $this->logger->write('PaynetEasy: the sale of order ' . $order_id . ' was not found by its number: '
                    . preg_replace('/[^A-Za-z0-9_ .:-]/', '', substr($field('status') . ' ' . $field('error-message'), 0, 120)));
                return $unmatched;
            }
            // A mark whose found sale did not match the order is left to the merchant
            if ($unmatched || time() - $since < 1800) {
                return $unmatched;
            }

            // The checked mark and older ones: a mark written meanwhile stays, and so does a mark
            // whose found sale did not match the order
            $this->db->query("DELETE FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . $order_id . "' AND paynet_order_id = 0 AND id <= '" . (int)$mark['id'] . "'"
                . " AND (redirect_url IS NULL OR redirect_url <> '" . $this->db->escape(self::UNMATCHED_MARK) . "')");
            $note('PaynetEasy: the card payment request of this order got no answer, and the gateway has no payment of it. The order can be paid again.');
            return false;
        } catch (\Throwable $e) {
            $this->logger->write('PaynetEasy: the lookup of the sale of order ' . $order_id . ' failed (' . get_class($e) . ')');
            // The flag is kept in the database: a failed lookup does not release such a mark
            return isset($unmatched) && $unmatched;
        }
    }

    /**
     * The time of a mark or an attempt: a value below 10^9 is an old mark whose first lookup time
     * was stored minus 10^9 seconds (see resolveLostSale)
     */
    private static function markTime($created): int {
        $created = (int)$created;

        return $created > 0 && $created < 1000000000 ? $created + 1000000000 : $created;
    }

    /**
     * Resolves the payment of a signed gateway notification of the order:
     * - 'known': a stored attempt of the order, also a card sale whose answer was lost, whose mark
     *   gets the gateway id after a status request confirms it belongs to the order;
     * - 'foreign': the gateway names another order for this payment id, or answers with an error
     *   for it: not a sale of this order;
     * - 'unattached': a sale of this order with no record here and no mark to take it; it is not
     *   applied to the order;
     * - 'unreconciled': the newest mark has a found sale that did not match the order (UNMATCHED_MARK)
     *   and this payment does not pass the checks of resolveLostSale() either (operation, amount,
     *   currency, time): the mark and its hold stay;
     * - 'unclear': the answer of the gateway does not tell.
     * For 'unattached' and 'unreconciled' callback() writes the merchant note under the order lock.
     * A failed status request throws.
     */
    private function adoptCallbackAttempt(int $order_id, PaynetApi $payneteasy, string $action_url): string {
        $paynet_order_id = $this->requestField('orderid');
        $key = trim((string)$this->config->get('payment_payneteasy_control_key'));
        if (!$this->isSignedNotification($order_id)) {
            return 'unclear';
        }

        $this->ensurePaymentsTable();
        $known_sql = "SELECT id FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . $order_id . "' AND paynet_order_id = '" . $this->db->escape($paynet_order_id) . "' LIMIT 1";
        if ($this->db->query($known_sql)->num_rows) {
            return 'known';
        }
        $data = ['login' => $this->config->get('payment_payneteasy_login'), 'client_orderid' => (string)$order_id, 'orderid' => $paynet_order_id];
        $data['control'] = $this->signStatusRequest($data, $this->config->get('payment_payneteasy_login'), $key);
        $response = $payneteasy->status($data, $this->config->get('payment_payneteasy_payment_method'), $this->config->get('payment_payneteasy_test_mode'), $action_url, $this->config->get('payment_payneteasy_endpoint_id'));
        $answer_order = is_scalar($response['merchant-order-id'] ?? null) ? trim((string)$response['merchant-order-id']) : '';
        $answer_id = is_scalar($response['paynet-order-id'] ?? null) ? trim((string)$response['paynet-order-id']) : '';
        $answer_error = is_scalar($response['error-message'] ?? null) ? trim((string)$response['error-message']) : '';

        if ($answer_id === $paynet_order_id && $answer_order !== '' && $answer_order !== (string)$order_id) {
            return 'foreign';
        }
        if ($answer_id !== $paynet_order_id || $answer_order !== (string)$order_id) {
            // An error of the gateway about this payment and order, naming neither: not a sale of the order
            return $answer_id === '' && $answer_order === '' && $answer_error !== '' ? 'foreign' : 'unclear';
        }

        // The mark is read and changed under the order lock: the lookup by the order number may
        // flag or fill it meanwhile
        $lock = $this->db->escape($this->orderLockName($order_id));
        if ((int)($this->db->query("SELECT GET_LOCK('" . $lock . "', 30) AS `locked`")->row['locked'] ?? 0) !== 1) {
            throw new \Exception('The order is being changed by another request');
        }
        try {
            // Stored by another request meanwhile
            if ($this->db->query($known_sql)->num_rows) {
                return 'known';
            }
            $marker = $this->db->query("SELECT id, paynet_order_id, created, redirect_url FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . $order_id . "' AND paynet_order_id = 0 ORDER BY id DESC LIMIT 1")->row;
            if ($marker && self::isUnmatchedMark($marker)) {
                // A mark held because a sale found by the order number did not match the order: it takes
                // only the sale of its own request, by the same checks as the lookup by the order number
                $order_info = $this->model_checkout_order->getOrder($order_id);
                if (!$order_info || !$this->isSaleOfMark((int)$marker['created'], $order_info, (array)$response)) {
                    $this->logger->write('callback: the payment of the notification of order ' . $order_id . ' does not match its held card payment request, it was not attached');
                    return 'unreconciled';
                }
            }
            if ($marker) {
                // Only a mark still without an id
                $this->db->query("UPDATE " . DB_PREFIX . "payneteasy_payments SET paynet_order_id = '" . $this->db->escape($paynet_order_id) . "', redirect_url = NULL WHERE id = '" . (int)$marker['id'] . "' AND paynet_order_id = 0");
            }
            // Attached now
            if ($this->db->query($known_sql)->num_rows) {
                return 'known';
            }

            return 'unattached';
        } finally {
            $this->db->query("SELECT RELEASE_LOCK('" . $lock . "')");
        }
    }

    /**
     * True if a gateway answer is the sale of the card payment request whose mark was written at
     * $created: a sale operation of the order amount and currency, created between 10 minutes before
     * and 1 hour after the mark (the gateway gives the time with its zone). A mark of an earlier
     * version (time below 10^9, see resolveLostSale) never matches: the time of its request is not known.
     */
    private function isSaleOfMark(int $created, array $order_info, array $response): bool {
        if ($created < 1000000000) {
            return false;
        }
        $type = isset($response['transaction-type']) && is_scalar($response['transaction-type']) ? strtolower(trim((string)$response['transaction-type'])) : '';
        $date = isset($response['transaction-date']) && is_scalar($response['transaction-date']) ? trim((string)$response['transaction-date']) : '';
        $sale_time = $date !== '' ? strtotime($date) : false;

        return $type === 'sale' && $this->isPaidInFull($order_info, $response)
            && $sale_time && $sale_time >= $created - 600 && $sale_time <= $created + 3600;
    }

    /**
     * Fields of a gateway answer that go to the log: no personal data, card data or HTML
     */
    private function logFields(array $response): array {
        return array_intersect_key($response, array_flip(['type', 'status', 'paynet-order-id', 'merchant-order-id', 'serial-number', 'amount', 'currency', 'error-message', 'error-code', 'transaction-type']));
    }


    /**
     * Name of the database lock under which the order is checked and changed
     */
    private function orderLockName(int $order_id): string {
        return 'pne_' . substr(sha1(DB_DATABASE . '.' . DB_PREFIX), 0, 16) . '_order_' . $order_id;
    }

    /**
     * Name of the database lock of the order callback
     */
    private function callbackLockName(int $order_id): string {
        return 'pne_' . substr(sha1(DB_DATABASE . '.' . DB_PREFIX), 0, 16) . '_cb_' . $order_id;
    }

    /**
     * Limits the gateway requests of one kind per order (the customer's requests, or one signed
     * request by its signature): one request at a time and not more often than once in 3 seconds.
     *
     * @param int    $order_id Order id.
     * @param string $kind     'owner', or 'sig_' and the start of the signature.
     * @return bool False, if the request must not ask the gateway now.
     */
    private function acquireCallbackSlot(int $order_id, string $kind = ''): bool {
        $name = $this->db->escape($this->callbackLockName($order_id) . ($kind !== '' ? '_' . $kind : ''));
        $this->slot_lock = $name;

        $lock = $this->db->query("SELECT GET_LOCK('" . $name . "', 0) AS `locked`");
        if ((int)($lock->row['locked'] ?? 0) !== 1) {
            return false;
        }

        $key = 'payneteasy.cb.' . $order_id . ($kind !== '' ? '.' . $kind : '');
        $last = $this->cache->get($key);
        if (is_scalar($last) && time() - (int)$last < 3) {
            $this->db->query("SELECT RELEASE_LOCK('" . $name . "')");
            return false;
        }
        $this->cache->set($key, (string)time(), 60);
        $this->slot_key = $key;

        return true;
    }

    /**
     * The slot taken by acquireCallbackSlot() asks the gateway again now: its 3 seconds start anew
     */
    private function renewCallbackSlot(): void {
        if ($this->slot_key !== '') {
            $this->cache->set($this->slot_key, (string)time(), 60);
        }
    }

    /**
     * Gateway payment id, amount and currency for an order note
     */
    private function paymentLabel(array $response): string {
        $label = preg_replace('/[^0-9]/', '', (string)($response['paynet-order-id'] ?? ''));
        $amount = preg_replace('/[^0-9.]/', '', (string)($response['amount'] ?? ''));
        $currency = preg_replace('/[^A-Za-z]/', '', (string)($response['currency'] ?? ''));

        return trim($label . ($amount !== '' ? ' (' . trim($amount . ' ' . $currency) . ')' : ''));
    }

    /**
     * Adds a note to the order history once: repeated requests do not repeat it
     *
     * @param int    $order_id        Order id.
     * @param int    $order_status_id Status kept with the note.
     * @param string $comment         Note text.
     * @return void
     */
    private function addOrderNote(int $order_id, int $order_status_id, string $comment): void {
        $exists = $this->db->query("SELECT order_history_id FROM `" . DB_PREFIX . "order_history` WHERE order_id = '" . $order_id . "' AND comment = '" . $this->db->escape($comment) . "' LIMIT 1");
        if ($exists->num_rows) {
            return;
        }

        $this->model_checkout_order->addHistory($order_id, $order_status_id, $comment, false);
    }

    /**
     * Page for a request that is not made from the session of the order's customer:
     * it tells nothing about the order. The first answer sends the browser to the same
     * address once more: a return from the payment page comes without the session
     * cookie, the repeated request from the shop's own page carries it.
     *
     * A return signed by the gateway (not the server notification) comes from the customer's browser:
     * the repeated request gets the return token of the order, so that a customer whose session
     * cookie did not come (orders started before the token) sees the result.
     *
     * @param int  $order_id   Order id, 0 if unknown.
     * @param bool $throttled  True, if the gateway was not asked because the same signed request came
     *                         less than 3 seconds ago (503 with Retry-After).
     * @param bool $with_token True for a signed customer return: the repeated request carries the
     *                         return token.
     * @return void
     */
    private function showNeutral(int $order_id, bool $throttled = false, bool $with_token = false): void {
        $this->load->language('extension/payneteasy/payment/payneteasy');

        if ($throttled) {
            $this->response->addHeader(($this->request->server['SERVER_PROTOCOL'] ?? 'HTTP/1.1') . ' 503 Service Unavailable');
            $this->response->addHeader('Retry-After: 5');
        }

        if ($order_id > 0 && empty($this->request->get['shown'])) {
            $repeat = $with_token
                ? $this->resultUrl($order_id, '&shown=1')
                : $this->url->link('extension/payneteasy/payment/payneteasy.callback') . '&orderId=' . $order_id . '&shown=1';
            $url = htmlspecialchars(str_replace('&amp;', '&', $repeat), ENT_QUOTES, 'UTF-8');
            $text = htmlspecialchars($this->language->get('text_neutral'), ENT_QUOTES, 'UTF-8');
            $this->response->addHeader('Cache-Control: no-store');
            $this->response->setOutput('<!DOCTYPE html><html><head><meta charset="utf-8"><meta http-equiv="refresh" content="0;url=' . $url . '"><title></title></head><body><p>' . $text . '</p><p><a href="' . $url . '">' . htmlspecialchars($this->language->get('button_continue'), ENT_QUOTES, 'UTF-8') . '</a></p></body></html>');
            return;
        }

        $data['heading_title'] = $this->language->get('heading_title_neutral');
        $data['text_message'] = $this->language->get('text_neutral');

        $this->showSuccess($data);
    }
    
    
    /**
     * True, if the order has not got a payment result yet
     *
     * @param array $order_info Order data.
     * @return bool
     */
    protected function isAwaitingPayment(array $order_info): bool {
        $status_id = (int)$order_info['order_status_id'];

        // 0: checkout not finished; config_order_status_id: set while the payment is processing
        return $status_id === 0 || $status_id === (int)$this->config->get('config_order_status_id');
    }

    /**
     * True, if the gateway amount and currency match the order total
     *
     * @param array $order_info Order data.
     * @param array $response   Gateway status response.
     * @return bool
     */
    protected function isPaidInFull(array $order_info, array $response): bool {
        $amount   = trim((string)($response['amount'] ?? ''));
        $currency = trim((string)($response['currency'] ?? ''));

        if (!preg_match('/^\d+(\.\d{1,2})?$/', $amount)) {
            return false;
        }

        // confirm() sends the order total in the default currency
        return strcasecmp($currency, (string)$this->config->get('config_currency')) === 0
            && (int)round((float)$amount * 100) === (int)round((float)$this->saleAmount($order_info) * 100);
    }

    /**
     * Show Success function
     *
     * Prepares and displays a success page to the user.
     *
     * @param array $data Array of data for the success page view.
     * @return void
     */
    private function showSuccess(array $data): void {
      
    		$this->document->setTitle($data['heading_title']);

    		$data['breadcrumbs'] = [];

    		$data['breadcrumbs'][] = [
    			'text' => $this->language->get('text_home'),
    			'href' => $this->url->link('common/home', 'language=' . $this->config->get('config_language'))
    		];

        $data['breadcrumbs'][] = [
          'text' => $this->language->get('text_basket'),
          'href' => $this->url->link('checkout/cart', 'language=' . $this->config->get('config_language'))
        ];

    		$data['breadcrumbs'][] = [
    			'text' => $data['heading_title'],
    			'href' => $this->url->link('account/success', 'language=' . $this->config->get('config_language') . (isset($this->session->data['customer_token']) ? '&customer_token=' . $this->session->data['customer_token'] : ''))
    		];
        
        $data['column_left'] = $this->load->controller('common/column_left');
        $data['column_right'] = $this->load->controller('common/column_right');
        $data['content_top'] = $this->load->controller('common/content_top');
        $data['content_bottom'] = $this->load->controller('common/content_bottom');
        $data['footer'] = $this->load->controller('common/footer');
        $data['header'] = $this->load->controller('common/header');
        $data['continue'] = $this->url->link('checkout/cart');
        $this->response->setOutput($this->load->view('common/success', $data));
    }

    /**
     * Status of the order payment: the 5 newest attempts of the order are checked, newest first
     * (the customer may pay in an older tab), and the attempt of a signed notification also when
     * it is older. The result, in this order:
     * - an approved sale: the first one that covers the order amount and currency (when the order
     *   is given), else the first one; the ids of all approved attempts in _approved_ids;
     * - an approved refund, chargeback or cancellation of an attempt (status "reversed"): it is
     *   never a payment, the merchant checks the order;
     * - the newest attempt, when it is processing (it may carry the 3-D Secure page);
     * - "unknown" when an attempt could not be read or a card sale without an answer (a mark) is
     *   younger than MARKER_EXPIRY_SECONDS or has a found sale that did not match the order
     *   (_unreadable is set for the first two of these, which do not expire);
     * - a card sale (not a payment form) still processing;
     * - otherwise the newest attempt (a decline).
     * Always added: _reversed (id and operation of every reversed attempt), _unreadable_ids, and
     * _notified_status: the own status of the notified attempt ('' if unreadable), when it is one.
     */
    private function getPaymentStatus(int $order_id, PaynetApi $payneteasy, string $action_url, ?array $order_info = null, string $notified_id = ''): array
    {
        $this->ensurePaymentsTable();
        $columns = "SELECT id, paynet_order_id, created, redirect_url, amount, currency, hold FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . $order_id . "'";
        $attempts = $this->db->query($columns . " ORDER BY id DESC LIMIT 5")->rows;
        // Attempts once seen approved or with an approved refund, chargeback or cancellation are
        // always asked about, also when they are older than these: they keep the order from a new
        // sale and are reconciled by the merchant
        $seen = array_map('strval', array_column($attempts, 'id'));
        foreach ($this->db->query($columns . " AND hold = 1 ORDER BY id DESC LIMIT 20")->rows as $held_row) {
            if (!in_array((string)$held_row['id'], $seen, true)) {
                $attempts[] = $held_row;
                $seen[] = (string)$held_row['id'];
            }
        }
        // The attempt of a signed notification is asked about also when it is older than these
        if (preg_match('/^[1-9][0-9]{0,18}$/', $notified_id) && !in_array($notified_id, array_map('strval', array_column($attempts, 'paynet_order_id')), true)) {
            $notified_row = $this->db->query($columns . " AND paynet_order_id = '" . $this->db->escape($notified_id) . "' LIMIT 1")->row;
            if ($notified_row) {
                $attempts[] = $notified_row;
            }
        }
        // Without a stored attempt there is nothing to ask the gateway about
        if (!$attempts) {
            return [];
        }

        // The status requests, the notified attempt first, within LOOKUP_SECONDS in all. A failed
        // request makes its attempt unreadable, not the whole lookup; an attempt left when the time
        // is up is not asked and is unreadable too.
        $ask = array_values(array_filter($attempts, function ($row) { return (string)$row['paynet_order_id'] !== '0'; }));
        usort($ask, function ($a, $b) use ($notified_id) {
            return ((string)$b['paynet_order_id'] === $notified_id) <=> ((string)$a['paynet_order_id'] === $notified_id);
        });
        $deadline = microtime(true) + self::LOOKUP_SECONDS;
        $answers = [];
        $failed_ids = [];
        foreach ($ask as $row) {
            $paynet_order_id = (string)$row['paynet_order_id'];
            if (array_key_exists($paynet_order_id, $answers)) {
                continue;
            }
            $remaining = (int)floor($deadline - microtime(true));
            if ($remaining < self::MIN_REQUEST_SECONDS) {
                $this->logger->write('PaynetEasy: the status of payment ' . $paynet_order_id . ' of order ' . $order_id . ' was not asked: the lookup took too long');
                $answers[$paynet_order_id] = [];
                continue;
            }
            $data = [
                'login' => $this->config->get('payment_payneteasy_login'),
                'client_orderid' => (string)$order_id,
                'orderid' => $paynet_order_id,
            ];
            $data['control'] = $this->signStatusRequest($data, $this->config->get('payment_payneteasy_login'), $this->config->get('payment_payneteasy_control_key'));
            try {
                $payneteasy->setTimeout($remaining);
                $answer = $payneteasy->status($data, $this->config->get('payment_payneteasy_payment_method'), $this->config->get('payment_payneteasy_test_mode'), $action_url, $this->config->get('payment_payneteasy_endpoint_id'));
                $answers[$paynet_order_id] = is_array($answer) ? $answer : [];
            } catch (\Throwable $status_error) {
                $this->logger->write('PaynetEasy: the status of payment ' . $paynet_order_id . ' of order ' . $order_id . ' was not received (' . get_class($status_error) . ')');
                $failed_ids[] = $paynet_order_id;
                $answers[$paynet_order_id] = [];
            }
        }
        $payneteasy->setTimeout(0);

        $latest = null;
        $approved = null;
        $covering = null;
        $approved_ids = [];
        $reversed = null;
        $reversed_list = [];
        $unreadable_ids = [];
        // The newest attempt with a gateway id, and whether another attempt is anything but a
        // confirmed decline ($failed_ids above: attempts whose status request failed)
        $rows_by_id = [];
        $newest_id = null;
        $newest_created = 0;
        $other_open = false;
        $processing = null;
        $young_mark = false;
        $unmatched_mark = false;
        $notified_status = null;

        foreach ($attempts as $row) {
            $paynet_order_id = (string)$row['paynet_order_id'];
            if ($paynet_order_id !== '0' && $newest_id === null) {
                $newest_id = $paynet_order_id;
                $newest_created = self::markTime($row['created'] ?? 0);
            }
            if ($paynet_order_id === '0') {
                // A card sale without an answer: there is no gateway id to ask about. After the expiry
                // it is not "unknown" any more (a late approval is still adopted), unless the sale
                // found by the order number did not match the order.
                if (self::isUnmatchedMark($row)) {
                    $unmatched_mark = true;
                } elseif (time() - self::markTime($row['created'] ?? 0) <= self::MARKER_EXPIRY_SECONDS) {
                    $young_mark = true;
                } else {
                    continue;
                }
                if ($latest === null) {
                    $latest = ['status' => 'unknown'];
                }
                continue;
            }

            $response = $answers[$paynet_order_id] ?? [];

            // The gateway answers for any transaction id: use only answers that name
            // this order and this attempt
            if (trim((string)($response['merchant-order-id'] ?? '')) !== (string)$order_id
                || trim((string)($response['paynet-order-id'] ?? '')) !== $paynet_order_id
                || !is_scalar($response['status'] ?? null) || trim((string)$response['status']) === '') {
                // An answer that does not tell the status of this attempt (other ids, no status): its result
                // is not known. An older attempt does not decide for it (its decline would allow a new sale)
                $unreadable_ids[] = $paynet_order_id;
                if ($paynet_order_id === $notified_id) {
                    $notified_status = '';
                }
                if ($latest === null) {
                    $latest = ['status' => 'unknown', '_unreadable' => true];
                }
                continue;
            }

            $status = trim((string)($response['status'] ?? ''));
            $response_status = $status;
            // Without a request serial number the gateway answers with the last operation of the
            // payment: an approved refund, chargeback or cancellation is not an approved sale
            $type = strtolower(trim((string)($response['transaction-type'] ?? '')));
            // Any operation other than the sale (a refund, chargeback or cancellation, approved, declined
            // or in progress), and a decline of an attempt held earlier (once approved or refunded): not a
            // decline of the sale. Such an attempt is checked by the merchant and keeps blocking a new sale.
            if (($type !== '' && $type !== 'sale')
                || (!empty($row['hold']) && $status !== 'approved')) {
                $status = 'reversed';
                $response['status'] = 'reversed';
            }
            if ($paynet_order_id === $notified_id) {
                $notified_status = $status;
            }
            if ($paynet_order_id !== $newest_id && !in_array($status, ['declined', 'filtered', 'error'], true)) {
                $other_open = true;
            }
            // An approved sale or an approved refund, chargeback or cancellation: the attempt is held
            // (always asked about, see above), whatever its place among the attempts
            if (($status === 'approved' || $status === 'reversed') && empty($row['hold'])) {
                $this->db->query("UPDATE " . DB_PREFIX . "payneteasy_payments SET hold = 1 WHERE id = '" . (int)$row['id'] . "'");
            }
            $rows_by_id[$paynet_order_id] = $row;
            if ($status === 'approved') {
                $approved_ids[] = $paynet_order_id;
                if ($approved === null) {
                    $approved = $response;
                }
                if ($covering === null && $order_info && $this->isPaidInFull($order_info, $response)) {
                    $covering = $response;
                }
            } elseif ($status === 'reversed') {
                $reversed_list[] = ['id' => $paynet_order_id, 'type' => $type !== '' ? $type : 'sale', 'status' => $response_status];
                if ($reversed === null) {
                    $reversed = $response;
                }
            } elseif ($status === 'processing' && $processing === null) {
                $processing = $response;
            }
            // The newest attempt decides: an older abandoned attempt does not hide a newer decline
            if ($latest === null) {
                $latest = $response;
            }
        }

        if ($approved !== null) {
            $result = $covering ?? $approved;
            $result['_approved_ids'] = $approved_ids;
        } elseif ($reversed !== null) {
            $result = $reversed;
        } elseif ($latest !== null && trim((string)($latest['status'] ?? '')) === 'processing') {
            // A card sale (not a payment form) shows its 3-D Secure page only when it is a sale of the
            // current amount and currency; otherwise the result is "not known" (it still stops a new sale)
            $result = $this->config->get('payment_payneteasy_payment_method') == 'form'
                || $this->attemptMatchesOrder($order_info, $latest, $rows_by_id[trim((string)($latest['paynet-order-id'] ?? ''))] ?? [])
                ? $latest
                : ['status' => 'unknown', '_unreadable' => true];
        } elseif ($unreadable_ids || $unmatched_mark) {
            // Not known and not expiring: the merchant checks the order
            $result = ['status' => 'unknown', '_unreadable' => true];
            // One open attempt as before: the status request of the newest attempt failed just now
            // (it is younger than MARKER_EXPIRY_SECONDS), and the other attempts are confirmed
            // declines. The customer waits on the page that asks again; no note yet.
            if ($newest_id !== null && $unreadable_ids === [$newest_id] && $failed_ids === [$newest_id]
                && !$other_open && !$unmatched_mark && !$young_mark
                && time() - $newest_created <= self::MARKER_EXPIRY_SECONDS) {
                $result['_transient'] = true;
            }
        } elseif ($young_mark) {
            $result = ['status' => 'unknown'];
        } elseif ($processing !== null && $this->config->get('payment_payneteasy_payment_method') != 'form') {
            // A card sale in progress may still be paid: an older one is not hidden by a newer decline.
            // Its 3-D Secure page is shown only when it is a sale of the current amount and currency;
            // otherwise the result is "not known" (it still stops a new sale).
            $result = $this->attemptMatchesOrder($order_info, $processing, $rows_by_id[trim((string)($processing['paynet-order-id'] ?? ''))] ?? [])
                ? $processing
                : ['status' => 'unknown', '_unreadable' => true];
        } else {
            $result = $latest ?? [];
        }
        if (!$result) {
            return [];
        }

        // The stored amount and currency of the attempt of the result: its 3-D Secure page is checked
        // against the order again under the lock
        $result_row = $rows_by_id[trim((string)($result['paynet-order-id'] ?? ''))] ?? null;
        if ($result_row) {
            $result['_attempt_amount'] = $result_row['amount'] ?? null;
            $result['_attempt_currency'] = $result_row['currency'] ?? null;
        }
        $result['_reversed'] = $reversed_list;
        $result['_unreadable_ids'] = $unreadable_ids;
        if ($notified_status !== null) {
            $result['_notified_status'] = $notified_status;
        }

        return $result;
    }


    /**
     * Fingerprint of the payment attempts of the order (without the hold flag, which the status
     * lookup of this request writes itself). A change of the order status alone is not counted:
     * a paid order is not set back by a decline (see the end status check), and two declines
     * of the same attempt change nothing.
     */
    private function paymentsFingerprint(int $order_id): string {
        $this->ensurePaymentsTable();
        $rows = $this->db->query("SELECT id, paynet_order_id, created, redirect_url, amount, currency FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . $order_id . "' ORDER BY id")->rows;

        return sha1(serialize($rows));
    }

    /**
     * True if an attempt is for the current amount and currency of the order: by the amount of the
     * gateway answer, or, when the answer has none, by the amount stored with the attempt
     */
    private function attemptMatchesOrder(?array $order_info, array $response, array $row): bool {
        if (!$order_info) {
            return false;
        }
        if (isset($response['amount']) && is_scalar($response['amount']) && trim((string)$response['amount']) !== '') {
            return $this->isPaidInFull($order_info, $response);
        }

        return isset($row['amount']) && (string)$row['amount'] === $this->saleAmount($order_info)
            && strcasecmp((string)($row['currency'] ?? ''), (string)$this->config->get('config_currency')) === 0;
    }

    /**
     * The order total sent to the gateway, with two decimals (OpenCart keeps four)
     */
    private function saleAmount(array $order_info): string {
        return number_format((float)$order_info['total'], 2, '.', '');
    }

    private function ensurePaymentsTable(): void
    {
        static $checked = false;
        if ($checked) {
            return;
        }
        $checked = true;

        $column = $this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "payneteasy_payments` LIKE 'paynet_order_id'");
        if ($column->num_rows && stripos($column->row['Type'], 'bigint') !== 0) {
            $this->db->query("ALTER TABLE `" . DB_PREFIX . "payneteasy_payments` MODIFY `paynet_order_id` bigint(20) unsigned NOT NULL");
        }
        // The payment form of an attempt and its start time: a repeated confirm opens it
        if (!$this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "payneteasy_payments` LIKE 'redirect_url'")->num_rows) {
            $this->db->query("ALTER TABLE `" . DB_PREFIX . "payneteasy_payments` ADD `redirect_url` varchar(1024) DEFAULT NULL");
        }
        if (!$this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "payneteasy_payments` LIKE 'created'")->num_rows) {
            $this->db->query("ALTER TABLE `" . DB_PREFIX . "payneteasy_payments` ADD `created` int(10) unsigned DEFAULT NULL");
        }
        // The amount and currency of an attempt: its form is opened again only for them
        if (!$this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "payneteasy_payments` LIKE 'amount'")->num_rows) {
            $this->db->query("ALTER TABLE `" . DB_PREFIX . "payneteasy_payments` ADD `amount` varchar(32) DEFAULT NULL, ADD `currency` char(3) DEFAULT NULL");
        }
        // Attempts that are always asked about (approved, or with an approved refund)
        if (!$this->db->query("SHOW COLUMNS FROM `" . DB_PREFIX . "payneteasy_payments` LIKE 'hold'")->num_rows) {
            $this->db->query("ALTER TABLE `" . DB_PREFIX . "payneteasy_payments` ADD `hold` tinyint(1) NOT NULL DEFAULT 0");
        }
        // The attempts are looked up by the order
        if (!$this->db->query("SHOW INDEX FROM `" . DB_PREFIX . "payneteasy_payments` WHERE Column_name = 'merchant_order_id'")->num_rows) {
            $this->db->query("ALTER TABLE `" . DB_PREFIX . "payneteasy_payments` ADD KEY `merchant_order_id` (`merchant_order_id`)");
        }
    }

    private function signPaymentRequest($data, $endpointId, $merchantControl)
    {
        $base = '';
        $base .= $endpointId;
        $base .= $data['client_orderid'];
        // An integer: a float product like 19.99 * 100 may print as 1998.9999999999998
        $base .= (int)round((float)$data['amount'] * 100);
        $base .= $data['email'];

        return $this->signString($base, $merchantControl);
    }

    private function signStatusRequest($requestFields, $login, $merchantControl)
    {
        $base = '';
        $base .= $login;
        $base .= $requestFields['client_orderid'];
        $base .= $requestFields['orderid'];

        return $this->signString($base, $merchantControl);
    }

    private function signString($s, $merchantControl)
    {
        return sha1($s . $merchantControl);
    }
}
