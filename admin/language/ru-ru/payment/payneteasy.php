<?php
// Heading
$_['heading_title'] = 'Платёжная система PaynetEasy';

// Text
$_['text_extension'] = 'Расширения';
$_['text_success'] = 'Успешно: Вы изменили модуль оплаты "Платёжная система Paynet"!';
$_['text_edit'] = 'Редактировать "Платёжная система PaynetEasy"';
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
$_['entry_logging'] = 'Включить логирование';
$_['text_logging'] = 'Logging is used to debug plugin performance by storing API request data.';
$_['entry_transaction_end_status'] = 'Статус заказа успешной транзакции';
$_['text_transaction_end_status'] = 'Select the order status to be displayed after successful payment.';
$_['entry_status'] = 'Статус';
$_['entry_sort_order'] = 'Порядок сортировки';
$_['entry_desc'] = 'Сообщение клиенту';
$_['entry_payment_method'] = 'Integration method';
$_['text_payment_method'] = 'Select integration method (Direct or Form)';
$_['entry_cancel_status'] = 'Cancel order state for refund';
$_['text_cancel_status'] = 'Select the order status to be displayed after cancel order.';
// Default
$_['default_value_desc'] = 'Credit Card Payment';

// Error
$_['error_permission'] = 'Предупреждение: У Вас нет разрешения на изменение модуля оплаты "Платёжная система PaynetEasy"!';
$_['error_endpoint_id'] = 'Требуется указать Endpoint ID!';
$_['error_control_key'] = 'Требуется указать Control key!';
$_['error_login'] = 'Требуется указать Login!';

// Button
$_['button_save'] = 'Сохранить';

// Breadcrumbs
$_['text_home'] = 'Главная';
$_['text_extension'] = 'Расширения';
$_['text_control_key_saved'] = 'Ключ сохранён: оставьте поле пустым, чтобы его не менять.';
$_['error_url'] = 'Только https-адрес шлюза; адрес выбранного режима обязателен.';
$_['error_transaction_end_status'] = 'Выберите статус, отличный от статуса нового заказа (его получают заказы, ожидающие оплату).';
