<?php
// Heading
$_['heading_title'] = 'Payment system PaynetEasy';

// Text
$_['text_extension'] = 'Extensions';
$_['text_success'] = 'Success: You have modified "Payment system PaynetEasy" payment module!';
$_['text_edit'] = 'Edit "Payment system PaynetEasy"';
$_['text_payneteasy']		 = '<img src="/extension/payneteasy/admin/view/image/payment/payneteasy.png" alt="Платёжная система PaynetEasy" title="Платёжная система PaynetEasy" style="border: 1px solid #EEEEEE; max-height: 30px;" />';

// Entry
$_['entry_live_url'] = 'Gateway url (LIVE)';
$_['text_live_url'] = 'https://gate.payneteasy.com/ etc.';
$_['entry_sandbox_url'] = 'Gateway url (SANDBOX)';
$_['text_sandbox_url'] = 'https://sandbox.payneteasy.com/ etc.';
$_['entry_three_d_secure'] = '3D Secure';
$_['text_three_d_secure'] = '3D Secure or Non 3D Secure (WORK ONLY WITH DIRECT INTEGRATION METHOD)';
$_['entry_endpoint_id'] = 'Endpoint ID';
$_['text_endpoint_id'] = 'Merchant client ID is required to call the API';
$_['entry_control_key'] = 'Control key';
$_['text_control_key'] = 'Merchant secret key is required to call the API';
$_['entry_login'] = 'Login';
$_['text_login'] = 'Request header used by the merchant resource for additional authentication when accessing the payment gateway.';
$_['entry_test_mode'] = 'Sandbox mode';
$_['text_test_mode'] = 'In this mode, the payment for the goods is not charged.';
$_['entry_logging'] = 'Enable logging';
$_['text_logging'] = 'Logging is used to debug plugin performance by storing API request data.';
$_['entry_transaction_end_status'] = 'Successful transaction order status';
$_['text_transaction_end_status'] = 'Select the order status to be displayed after successful payment.';
$_['entry_status'] = 'Status';
$_['entry_sort_order'] = 'Sort Order';
$_['entry_desc'] = 'Customer Message';
$_['entry_payment_method'] = 'Integration method';
$_['text_payment_method'] = 'Select integration method (Direct or Form)';
$_['entry_cancel_status'] = 'Cancel order state for refund';
$_['text_cancel_status'] = 'Select the order status to be displayed after cancel order.';
// Default
$_['default_value_desc'] = 'Credit Card Payment';

// Error
$_['error_permission'] = 'Warning: You do not have permission to modify "Payment system PaynetEasy" payment module!';
$_['error_endpoint_id'] = 'Endpoint ID is required!';
$_['error_control_key'] = 'Control key is required!';
$_['error_login'] = 'Login is required!';

// Button
$_['button_save'] = 'Save';

// Breadcrumbs
$_['text_home'] = 'Home';
$_['text_extension'] = 'Extensions';
$_['text_control_key_saved'] = 'A key is saved: leave the field empty to keep it.';
$_['error_url'] = 'Only an https address of the gateway; the address of the selected mode is required.';
$_['error_transaction_end_status'] = 'Select a status that differs from the status of a new order (it is given to orders waiting for the payment).';
