<?php
namespace Opencart\Admin\Controller\Extension\Payneteasy\Payment;

class PaynetEasy extends \Opencart\System\Engine\Controller {
	
	
	/**
   * Index function
   *
   * This method handles the loading of the PaynetEasy Pay extension page in the OpenCart admin.
   * It sets up the necessary data for the view, including breadcrumbs, save and back URLs,
   * and PaynetEasy Pay specific configuration values.
   *
   * @return void
   */
	public function index(): void {
		
		$this->load->language('extension/payneteasy/payment/payneteasy');
		$this->document->setTitle($this->language->get('heading_title'));
		$this->load->model('localisation/order_status');

        $fields = [
            'desc',
            'live_url',
            'sandbox_url',
            'three_d_secure',
            'endpoint_id',
            'control_key',
            'login',
            'transaction_end_status',
            'test_mode',
            'logging',
            'status',
            'sort_order',
            'payment_method'
        ];
    
		foreach ($fields as $field) {
			$data['payment_payneteasy_' . $field] = $this->config->get('payment_payneteasy_' . $field);
		}
		
		if(empty($data['payment_payneteasy_desc']))
		{
				$data['payment_payneteasy_desc'] = $this->language->get('default_value_desc');
		}

		$data['order_statuses'] = $this->model_localisation_order_status->getOrderStatuses();

		// Defaults of a new installation: the payment form (card data is entered on the
		// gateway page) and the first "complete" status of the shop for paid orders
		if (empty($data['payment_payneteasy_payment_method'])) {
			$data['payment_payneteasy_payment_method'] = 'form';
		}
		if (empty($data['payment_payneteasy_transaction_end_status'])) {
			$complete = (array)$this->config->get('config_complete_status');
			$data['payment_payneteasy_transaction_end_status'] = (int)reset($complete) ?: (int)$this->config->get('config_processing_status');
		}

		// The saved key is not shown: an empty field keeps it
		$data['payment_payneteasy_control_key_saved'] = (string)$data['payment_payneteasy_control_key'] !== '';
		$data['payment_payneteasy_control_key'] = '';

        $data['payment_methods'] = [
            [
                'value' => 'direct',
                'name' => 'DIRECT',
            ],
            [
                'value' => 'form',
                'name' => 'FORM',
            ],
        ];


		$this->showPaymentSettingsPage($data);
	}

    public function install(): void {
        if ($this->user->hasPermission('modify', 'extension/payment')) {
            $this->load->model('extension/payneteasy/payment/payneteasy');
            $this->model_extension_payneteasy_payment_payneteasy->install();
            $this->removeLegacyEvent();
        }
    }

    public function uninstall(): void {
        if ($this->user->hasPermission('modify', 'extension/payment')) {
            $this->load->model('extension/payneteasy/payment/payneteasy');
            $this->removeLegacyEvent();
            $this->model_extension_payneteasy_payment_payneteasy->uninstall();
        }
    }

    /**
     * Removes the debug event registered by earlier versions. Only this
     * module's event is removed, not other events with the code "refund".
     */
    private function removeLegacyEvent(): void {
        $this->db->query("DELETE FROM `" . DB_PREFIX . "event` WHERE `code` = 'refund' AND `action` = 'extension/payneteasy/refund/addHistory'");
    }
	
	
	/**
	 * showPaymentSettingsPage method
	 *
	 * This method prepares the breadcrumbs and other necessary data for the view,
	 * and then it renders the payment settings page.
	 *
	 * @param array $data The data array that will be passed to the view.
	 * @return void
	 */
	private function showPaymentSettingsPage(array $data): void {
			$data['breadcrumbs'] = [];

			$data['breadcrumbs'][] = [
				'text' => $this->language->get('text_home'),
				'href' => $this->url->link('common/dashboard', 'user_token=' . $this->session->data['user_token'])
			];

			$data['breadcrumbs'][] = [
				'text' => $this->language->get('text_extension'),
				'href' => $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment')
			];

			$data['breadcrumbs'][] = [
				'text' => $this->language->get('heading_title'),
				'href' => $this->url->link('extension/payneteasy/payment/payneteasy', 'user_token=' . $this->session->data['user_token'])
			];

			$data['save'] = $this->url->link('extension/payneteasy/payment/payneteasy.save', 'user_token=' . $this->session->data['user_token']);
			$data['back'] = $this->url->link('marketplace/extension', 'user_token=' . $this->session->data['user_token'] . '&type=payment');

			$data['header'] = $this->load->controller('common/header');
			$data['column_left'] = $this->load->controller('common/column_left');
			$data['footer'] = $this->load->controller('common/footer');

			$this->response->setOutput($this->load->view('extension/payneteasy/payment/payneteasy', $data));
	}


	/**
   * Save function
   *
   * This method handles the submission of the PaynetEasy Pay configuration form in the OpenCart admin.
   * It checks for the necessary permissions, validates required fields, and if everything is correct,
   * saves the provided data using the setting model. It then returns a JSON response indicating success
   * or any errors encountered.
   *
   * @return void
   */
	public function save(): void {
		$this->load->language('extension/payneteasy/payment/payneteasy');

		$json = [];

		if (!$this->user->hasPermission('modify', 'extension/payneteasy/payment/payneteasy')) {
			$json['error']['warning'] = $this->language->get('error_permission');
		}

		// An empty key field keeps the saved key
		if (trim((string)($this->request->post['payment_payneteasy_control_key'] ?? '')) === '') {
			$this->request->post['payment_payneteasy_control_key'] = (string)$this->config->get('payment_payneteasy_control_key');
		}
		// The setting is not used: it is not kept any more
		unset($this->request->post['payment_payneteasy_cancel_status']);

		$fields = [
      'endpoint_id',
      'control_key',
      'login'
    ];
    
		foreach ($fields as $field) {
			if (empty($this->request->post['payment_payneteasy_' . $field])) {
				$json['error'][$field] = $this->language->get('error_' . $field);
			}
		}

		// The gateway addresses: https only
		foreach (['live_url', 'sandbox_url'] as $field) {
			$url = trim((string)($this->request->post['payment_payneteasy_' . $field] ?? ''));
			if ($url !== '' && stripos($url, 'https://') !== 0) {
				$json['error'][$field] = $this->language->get('error_url');
			}
		}
		$test_mode = !empty($this->request->post['payment_payneteasy_test_mode']);
		if (trim((string)($this->request->post['payment_payneteasy_' . ($test_mode ? 'sandbox_url' : 'live_url')] ?? '')) === '') {
			$json['error'][$test_mode ? 'sandbox_url' : 'live_url'] = $this->language->get('error_url');
		}

		// The status of a paid order must differ from the status of an order waiting for
		// the payment, or an unpaid order would look paid
		$end_status = (int)($this->request->post['payment_payneteasy_transaction_end_status'] ?? 0);
		if ($end_status <= 0 || $end_status === (int)$this->config->get('config_order_status_id')) {
			$json['error']['transaction_end_status'] = $this->language->get('error_transaction_end_status');
		}

		if (!$json) {
			$this->load->model('setting/setting');
			$this->model_setting_setting->editSetting('payment_payneteasy', $this->request->post);
			$json['success'] = $this->language->get('text_success');
		}

		$this->response->addHeader('Content-Type: application/json');
		$this->response->setOutput(json_encode($json));
	}
}
