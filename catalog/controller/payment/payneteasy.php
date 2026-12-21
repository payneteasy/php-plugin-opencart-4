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
                // A card sale without an answer: the gateway is asked for it by the order number
                $this->resolveLostSale((int)$order_id, $order_info);

                try {
                    $open = $this->getOpenAttempt((int)$order_id);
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
    private function showWaiting(int $order_id): void {
        $this->load->language('extension/payneteasy/payment/payneteasy');

        $text = $this->language->get('text_processing');
        if ($text === 'text_processing') {
            $text = 'The bank has not confirmed the payment yet. This page will refresh in a few seconds; please do not pay again.';
        }

        $url = htmlspecialchars(str_replace('&amp;', '&', $this->url->link('extension/payneteasy/payment/payneteasy.callback')) . '&orderId=' . $order_id, ENT_QUOTES, 'UTF-8');
        $this->response->addHeader('Cache-Control: no-store');
        $this->response->setOutput('<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta http-equiv="refresh" content="5;url=' . $url . '"><title>' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</title></head><body><p>'
            . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</p></body></html>');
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
     * Where a repeated confirm goes instead of a new sale: the result page when the order
     * has an approved payment, or the payment started less than OPEN_ATTEMPT_SECONDS ago
     * (its form for the payment form). Null: a new sale may be started.
     */
    private function getOpenAttempt(int $order_id): ?string {
        $this->ensurePaymentsTable();
        $result_page = $this->url->link('extension/payneteasy/payment/payneteasy.callback') . '&orderId=' . $order_id;

        $row = $this->db->query("SELECT paynet_order_id, redirect_url, created, amount, currency FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . $order_id . "' ORDER BY id DESC LIMIT 1")->row;
        if (!$row) {
            return null;
        }
        // A card sale without an answer: it may have been made, no new sale for the order.
        // After MARKER_EXPIRY_SECONDS the order can be paid again; the merchant is told once.
        if ((string)$row['paynet_order_id'] === '0') {
            if (time() - self::markTime($row['created'] ?? 0) <= self::MARKER_EXPIRY_SECONDS) {
                return $result_page;
            }
            $order_info = $this->model_checkout_order->getOrder($order_id);
            if ($order_info) {
                $this->addOrderNote($order_id, (int)$order_info['order_status_id'], 'PaynetEasy: the result of an earlier card payment attempt was not received within 30 minutes; the order can be paid again. Check the payment in the PaynetEasy merchant interface.');
            }
            return null;
        }

        $action_url = $this->config->get('payment_payneteasy_test_mode') == true
            ? $this->config->get('payment_payneteasy_sandbox_url')
            : $this->config->get('payment_payneteasy_live_url');
        $payment_status = $this->getPaymentStatus($order_id, $this->getPaynetApi(), (string)$action_url);
        $status = trim((string)($payment_status['status'] ?? ''));
        if ($status === 'approved') {
            return $result_page;
        }
        // The gateway did not tell the status of the newest attempt: its result is not known, an older decline
        // does not decide. No new sale for MARKER_EXPIRY_SECONDS, as for a card sale without an answer; then
        // the order can be paid again and the merchant is told.
        if (!empty($payment_status['_unreadable'])) {
            if (time() - self::markTime($row['created'] ?? 0) <= self::MARKER_EXPIRY_SECONDS) {
                return $result_page;
            }
            $order_info = $this->model_checkout_order->getOrder($order_id);
            if ($order_info) {
                $this->addOrderNote($order_id, (int)$order_info['order_status_id'], 'PaynetEasy: the gateway did not report the status of the payment ' . (string)($row['paynet_order_id'] ?? '') . '; the order can be paid again. Check the payment in the PaynetEasy merchant interface.');
            }
            return null;
        }
        // A status that is not known (the gateway answered about something else, or not at all)
        // is not a decline: no new sale while the attempt is young
        if ($status === '' && time() - self::markTime($row['created'] ?? 0) <= self::MARKER_EXPIRY_SECONDS) {
            return $result_page;
        }
        // A card sale in progress (also one found by the order number after its answer was lost)
        // stops a new sale as long as a mark would; an unpaid payment form for a shorter time
        $open_for = $this->config->get('payment_payneteasy_payment_method') != 'form' ? self::MARKER_EXPIRY_SECONDS : self::OPEN_ATTEMPT_SECONDS;
        if ($status !== 'processing' || time() - self::markTime($row['created'] ?? 0) > $open_for) {
            return null;
        }

        if ($this->config->get('payment_payneteasy_payment_method') != 'form') {
            return $result_page;
        }

        // The old form only for the current order: after the order has changed it would
        // charge the old amount, and that payment could not pay the order
        $form = (string)($row['redirect_url'] ?? '');
        $order_info = $this->model_checkout_order->getOrder($order_id);
        if (strpos($form, 'https://') !== 0 || !$order_info
            || (string)($row['amount'] ?? '') !== $this->saleAmount($order_info)
            || strtoupper((string)($row['currency'] ?? '')) !== strtoupper((string)$this->config->get('config_currency'))) {
            return null;
        }

        return $form;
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
                'redirect_success_url'      => $this->url->link('extension/payneteasy/payment/payneteasy.callback'). '&orderId=' . $order_id, // $this->url->link('checkout/success', 'language=' . $this->config->get('config_language'), true)
                'redirect_fail_url'      => $this->url->link('extension/payneteasy/payment/payneteasy.callback'). '&orderId=' . $order_id, // $this->url->link('checkout/failure', 'language=' . $this->config->get('config_language'), true)
                'redirect_url' => $this->url->link('extension/payneteasy/payment/payneteasy.callback'). '&orderId=' . $order_id,
                // The notification of the gateway is told apart from the customer return by this flag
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
                    } catch (\Throwable $note_error) {
                        // The mark is the record; the note is for the merchant
                    }
                    return $this->url->link('extension/payneteasy/payment/payneteasy.callback') . '&orderId=' . $order_id;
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
                return $this->url->link('extension/payneteasy/payment/payneteasy.callback'). '&orderId=' . $order_id;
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
        $has_slot = false;
        $has_order_lock = false;
        $redirect = '';
        $data = [];

        try {
            $session_order_id = (int)($this->session->data['order_id'] ?? 0);
            $order_id = $session_order_id;
            if (isset($this->request->get['orderId']) && is_scalar($this->request->get['orderId'])) {
                $order_id = (int)$this->request->get['orderId'];
            }

            if ($order_id <= 0) {
                $order_id = 0;
                throw new \Exception($this->language->get('error_no_order_id_in_session'));
            }

            // The payment result is shown only to the customer whose session holds this
            // order. Any other request (gateway notification, a return without the session
            // cookie, a copied link) updates the order and gets a neutral page.
            $is_owner = $session_order_id === $order_id;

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

            // Requests without the customer's session ask the gateway once,
            // and not more often than once in a few seconds per order
            // A notification signed with the key of the shop is not limited: an outsider must not
            // use up the slot of the order and push the notification of the gateway out
            if (!$is_owner) {
                // A notification signed with the key of the shop has a slot of its own (by its
                // signature): an outsider cannot use it up, and a replay of the same signed
                // request is limited as any other
                $has_slot = $this->acquireCallbackSlot((int)$order_id, $this->isSignedNotification((int)$order_id) ? 'sig_' . substr(preg_replace('/[^0-9a-f]/', '', strtolower((string)($this->request->get['control'] ?? $this->request->post['control'] ?? ''))), 0, 16) : '');
                if (!$has_slot) {
                    $this->showNeutral((int)$order_id, true);
                    return;
                }
            }

            // A signed notification may bring the gateway id of a card sale whose answer was lost;
            // for the customer the gateway is asked for such a sale by the order number
            if ($this->isSignedNotification((int)$order_id)) {
                $this->adoptCallbackAttempt((int)$order_id, $payneteasy, (string)$action_url);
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

            $response = $this->getPaymentStatus((int)$order_id, $payneteasy, $action_url);

            // The customer is waiting: if the bank has not answered yet and there is no
            // 3-D Secure page to show, ask again a few times before showing the result
            for ($attempt = 0; $is_owner && $attempt < 5 && trim((string)($response['status'] ?? '')) === 'processing' && empty($response['html']); $attempt++) {
                sleep(1);
                $response = $this->getPaymentStatus((int)$order_id, $payneteasy, $action_url);
            }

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

            if($this->config->get('payment_payneteasy_logging')) $this->logger->write('callback: ' . json_encode($this->logFields($response)));

            if ($is_owner && $this->config->get('payment_payneteasy_three_d_secure') == true) {
                if (isset($response['html']))
                    echo $response['html'];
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
                    // A final answer: the notification is not repeated, the customer sees the failure page
                    $data = null;
                } else {
                    $this->model_checkout_order->addHistory($order_id, $end_status);
                }
                if ($data !== null) {
                    $data['text_message'] = $this->language->get('text_success');
                    $data['heading_title'] = $this->language->get('heading_title_success');
                    // Only the cart of the customer who placed this order
                    if ((int)($this->session->data['order_id'] ?? 0) === (int)$order_id) {
                        $this->cart->clear();
                        unset($this->session->data['order_id']);
                    }
                }
            } elseif (trim((string)($response['status'] ?? '')) == 'processing'
                || (($response['status'] ?? '') === 'unknown' && empty($response['_unreadable']))) {
                // Payment in progress, or a card sale without an answer. Only the customer's
                // own return places the order (pending status, stock, e-mails): a request
                // without the session must not place unpaid orders.
                if ($is_owner && !(int)$order_info['order_status_id']) {
                    $this->model_checkout_order->addHistory($order_id, (int)$this->config->get('config_order_status_id'));
                }
                $data['heading_title'] = $this->language->get('heading_title_processing');
                $data['text_message'] = $this->language->get(($response['status'] ?? '') === 'unknown' ? 'text_unknown' : 'text_processing');
                // The page asks again in a while
                if ($is_owner) {
                    $this->response->addHeader('Refresh: 10; url=' . str_replace('&amp;', '&', $this->url->link('extension/payneteasy/payment/payneteasy.callback')) . '&orderId=' . (int)$order_id);
                }
            } elseif (!in_array(trim((string)($response['status'] ?? '')), ['declined', 'filtered', 'error'], true)) {
                // No usable status (the gateway answered about something else, or an old mark of a
                // card sale without an answer) or an approved refund: not a decline. The customer
                // is not told the payment was declined; the order is not changed.
                $unknown = trim((string)($response['status'] ?? '')) !== 'reversed';
                $data['heading_title'] = $this->language->get($unknown ? 'heading_title_processing' : 'heading_title_neutral');
                $data['text_message'] = $this->language->get($unknown ? 'text_unknown' : 'text_neutral');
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
            
            if ($is_owner && $data === null) {
                $redirect = $this->url->link('checkout/failure');
            } elseif ($is_owner) {
                $this->showSuccess($data);
            } else {
                // The gateway stops sending a notification only after HTTP 200: a signed one
                // whose payment has no final status here yet is answered so that it comes again
                $flag = $this->request->get['callback'] ?? '';
                if (is_scalar($flag) && (string)$flag === '1'
                    && in_array(trim((string)($response['status'] ?? '')), ['processing', 'unknown', ''], true)
                    && $this->isSignedNotification((int)$order_id)) {
                    $this->response->addHeader(($this->request->server['SERVER_PROTOCOL'] ?? 'HTTP/1.1') . ' 503 Service Unavailable');
                    $this->response->addHeader('Retry-After: 60');
                }
                $this->showNeutral((int)$order_id);
            }
        } catch (\Throwable $e) {
            $this->log->write("Paynet Pay Error: " . $e->getMessage());
            if ($is_owner && $this->hasAttempt((int)$order_id)) {
                // The order has a payment attempt (a sale being sent, or a status that is not
                // readable now): the customer is told to wait, not that the payment failed
                $this->showWaiting((int)$order_id);
            } elseif ($is_owner) {
                $redirect = $this->url->link('checkout/failure');
            } else {
                // The result is not recorded (no answer from the gateway, the order is busy):
                // the gateway repeats the notification
                $this->response->addHeader(($this->request->server['SERVER_PROTOCOL'] ?? 'HTTP/1.1') . ' 503 Service Unavailable');
                $this->response->addHeader('Retry-After: 30');
                $this->showNeutral((int)$order_id);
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
     * - Any other answer (several sales with this number, no answer) changes nothing: the mark
     *   expires after MARKER_EXPIRY_SECONDS as before.
     * The merchant gets a note in the order history.
     */
    private function resolveLostSale(int $order_id, array $order_info): void {
        // The note is written with the status the order has now (OpenCart writes the status with it)
        $note = function (string $text) use ($order_id): void {
            $current = $this->model_checkout_order->getOrder($order_id);
            if ($current) {
                $this->addOrderNote($order_id, (int)$current['order_status_id'], $text);
            }
        };
        try {
            $this->ensurePaymentsTable();
            $mark = $this->db->query("SELECT id, created FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . $order_id . "' AND paynet_order_id = 0 ORDER BY id DESC LIMIT 1")->row;
            if (!$mark) {
                return;
            }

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
                return;
            }

            $field = function (string $name) use ($response): string {
                return isset($response[$name]) && is_scalar($response[$name]) ? trim((string)$response[$name]) : '';
            };
            if ($field('merchant-order-id') !== (string)$order_id) {
                return;
            }

            $paynet_id = $field('paynet-order-id');
            $known = preg_match('/^[1-9][0-9]{0,18}$/', $paynet_id)
                && $this->db->query("SELECT id FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . $order_id . "' AND paynet_order_id = '" . $this->db->escape($paynet_id) . "' LIMIT 1")->num_rows;

            if (preg_match('/^[1-9][0-9]{0,18}$/', $paynet_id) && !$known) {
                // The same order number may belong to another shop on the endpoint or to an old
                // database: only the sale of the amount and currency of this order, created around
                // the time of its mark, is taken (the gateway gives the time with its zone)
                $created = strtotime($field('transaction-date'));
                if ($legacy || strtolower($field('transaction-type')) !== 'sale' || !$this->isPaidInFull($order_info, (array)$response)
                    || !$created || $created < $since - 600 || $created > $since + 3600) {
                    $note('PaynetEasy: the payment ' . $paynet_id . ' with the number of this order was found in the gateway, but it is not the sale of the request of this order (operation, amount, currency or time). It was not attached: check the payments in the PaynetEasy merchant interface.');
                    return;
                }

                $this->db->query("UPDATE " . DB_PREFIX . "payneteasy_payments SET paynet_order_id = '" . $this->db->escape($paynet_id) . "' WHERE id = '" . (int)$mark['id'] . "' AND paynet_order_id = 0");
                if ($this->db->countAffected() > 0) {
                    $note('PaynetEasy: the card payment ' . $paynet_id . ' of this order, whose request got no answer, was found in the gateway and attached to the order.');
                }
                return;
            }

            // The only sale of this number is an attempt the order knows (several sales are
            // answered without an id), or the gateway has no sale of the order
            $none = $known || ($field('status') === 'error' && $field('error-message') === 'ORDER_NOT_FOUND');
            if (!$none) {
                $this->logger->write('PaynetEasy: the sale of order ' . $order_id . ' was not found by its number: '
                    . preg_replace('/[^A-Za-z0-9_ .:-]/', '', substr($field('status') . ' ' . $field('error-message'), 0, 120)));
                return;
            }
            if (time() - $since < 1800) {
                return;
            }

            // The checked mark and older ones: a mark written meanwhile stays
            $this->db->query("DELETE FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . $order_id . "' AND paynet_order_id = 0 AND id <= '" . (int)$mark['id'] . "'");
            $note('PaynetEasy: the card payment request of this order got no answer, and the gateway has no payment of it. The order can be paid again.');
        } catch (\Throwable $e) {
            $this->logger->write('PaynetEasy: the lookup of the sale of order ' . $order_id . ' failed (' . get_class($e) . ')');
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
     * Takes the gateway id from a signed gateway notification for a card sale of the
     * order whose answer was lost, after a status request confirms it belongs to the order.
     */
    private function adoptCallbackAttempt(int $order_id, PaynetApi $payneteasy, string $action_url): void {
        $field = function (string $name): string {
            $value = $this->request->get[$name] ?? $this->request->post[$name] ?? '';
            return is_scalar($value) ? trim((string)$value) : '';
        };
        $paynet_order_id = $field('orderid');
        $key = trim((string)$this->config->get('payment_payneteasy_control_key'));
        if (!$this->isSignedNotification($order_id)) {
            return;
        }

        $this->ensurePaymentsTable();
        $marker = $this->db->query("SELECT id FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . $order_id . "' AND paynet_order_id = 0 ORDER BY id DESC LIMIT 1")->row;
        $known = $this->db->query("SELECT id FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . $order_id . "' AND paynet_order_id = '" . $this->db->escape($paynet_order_id) . "' LIMIT 1")->row;
        if (!$marker || $known) {
            return;
        }

        $data = ['login' => $this->config->get('payment_payneteasy_login'), 'client_orderid' => (string)$order_id, 'orderid' => $paynet_order_id];
        $data['control'] = $this->signStatusRequest($data, $this->config->get('payment_payneteasy_login'), $key);
        $response = $payneteasy->status($data, $this->config->get('payment_payneteasy_payment_method'), $this->config->get('payment_payneteasy_test_mode'), $action_url, $this->config->get('payment_payneteasy_endpoint_id'));
        if (trim((string)($response['merchant-order-id'] ?? '')) === (string)$order_id
            && trim((string)($response['paynet-order-id'] ?? '')) === $paynet_order_id) {
            // Only a mark still without an id: a sale found by the order number meanwhile keeps its id
            $this->db->query("UPDATE " . DB_PREFIX . "payneteasy_payments SET paynet_order_id = '" . $this->db->escape($paynet_order_id) . "' WHERE id = '" . (int)$marker['id'] . "' AND paynet_order_id = 0");
        }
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
     * Limits the gateway requests caused by requests without the customer's session:
     * one request per order at a time and not more often than once in 3 seconds.
     *
     * @param int $order_id Order id.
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

        return true;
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
     * @param int  $order_id  Order id, 0 if unknown.
     * @param bool $throttled True, if the gateway was not asked because of the limit.
     * @return void
     */
    private function showNeutral(int $order_id, bool $throttled = false): void {
        $this->load->language('extension/payneteasy/payment/payneteasy');

        if ($throttled) {
            $this->response->addHeader(($this->request->server['SERVER_PROTOCOL'] ?? 'HTTP/1.1') . ' 429 Too Many Requests');
            $this->response->addHeader('Retry-After: 5');
        }

        if ($order_id > 0 && empty($this->request->get['shown'])) {
            $url = htmlspecialchars(str_replace('&amp;', '&', $this->url->link('extension/payneteasy/payment/payneteasy.callback')) . '&orderId=' . $order_id . '&shown=1', ENT_QUOTES, 'UTF-8');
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
     * Status of the order payment: all attempts of the order are checked, newest first
     * (the customer may pay in an older tab). An approved attempt wins (with the ids of
     * all approved attempts in _approved_ids), otherwise the latest attempt. A card sale
     * without an answer gives the status "unknown".
     */
    private function getPaymentStatus(int $order_id, PaynetApi $payneteasy, string $action_url): array
    {
        $attempts = $this->db->query("SELECT paynet_order_id, created FROM " . DB_PREFIX . "payneteasy_payments WHERE merchant_order_id = '" . $order_id . "' ORDER BY id DESC LIMIT 5")->rows;
        // Without a stored attempt there is nothing to ask the gateway about
        if (!$attempts) {
            return [];
        }

        $latest = null;
        $approved = null;
        $approved_ids = [];

        foreach ($attempts as $row) {
            if ((string)$row['paynet_order_id'] === '0') {
                // A card sale without an answer: there is no gateway id to ask about. After
                // the expiry it is not "unknown" any more (a late approval is still adopted).
                if ($latest === null && time() - self::markTime($row['created'] ?? 0) <= self::MARKER_EXPIRY_SECONDS) {
                    $latest = ['status' => 'unknown'];
                }
                continue;
            }

            $data = [
                'login' => $this->config->get('payment_payneteasy_login'),
                'client_orderid' => (string)$order_id,
                'orderid' => (string)$row['paynet_order_id'],
            ];
            $data['control'] = $this->signStatusRequest($data, $this->config->get('payment_payneteasy_login'), $this->config->get('payment_payneteasy_control_key'));

            $response = $payneteasy->status($data, $this->config->get('payment_payneteasy_payment_method'), $this->config->get('payment_payneteasy_test_mode'), $action_url, $this->config->get('payment_payneteasy_endpoint_id'));

            // The gateway answers for any transaction id: use only answers that name
            // this order and this attempt
            if (trim((string)($response['merchant-order-id'] ?? '')) !== (string)$order_id
                || trim((string)($response['paynet-order-id'] ?? '')) !== (string)$row['paynet_order_id']) {
                // An answer that does not tell the status of this attempt: its result is not known. An older
                // attempt does not decide for it (its decline would allow a new sale)
                if ($latest === null) {
                    $latest = ['status' => 'unknown', '_unreadable' => true];
                }
                continue;
            }

            $status = trim((string)($response['status'] ?? ''));
            // Without a request serial number the gateway answers with the last operation of the
            // payment: an approved refund is not an approved sale
            $type = strtolower(trim((string)($response['transaction-type'] ?? '')));
            if ($status === 'approved' && $type !== '' && $type !== 'sale') {
                $status = 'reversed';
                $response['status'] = 'reversed';
            }
            if ($status === 'approved') {
                $approved_ids[] = (string)$row['paynet_order_id'];
                if ($approved === null) {
                    $approved = $response;
                }
            }
            // The newest attempt decides: an older abandoned attempt does not hide a newer decline
            if ($latest === null) {
                $latest = $response;
            }
        }

        if ($approved !== null) {
            $approved['_approved_ids'] = $approved_ids;
            return $approved;
        }

        return $latest ?? [];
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
