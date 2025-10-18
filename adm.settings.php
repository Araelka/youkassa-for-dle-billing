<?php
/**
 * DLE Billing
 *
 * @link          https://github.com/evgeny-tc/dle-billing-module/      
 * @author        dle-billing.ru <evgeny.tc@gmail.com>
 * @copyright     Copyright (c) 2012-2023, mr_Evgen
 */

namespace Billing;

Class YooKassa implements IPayment
{
	var $doc = '';
    private $api_url = 'https://api.yookassa.ru/v3';

	public function Settings( array $config ) : array
	{
		$Form = array();

        $Form[] = array(
            "Shop ID:",
            "Идентификатор магазина в YooKassa",
            "<input name=\"save_con[shop_id]\" class=\"form-control\" type=\"text\" value=\"" . $config['shop_id'] ."\" style=\"width: 100%\">"
        );

        $Form[] = array(
            "Секретный ключ:",
            "<a href='https://yookassa.ru/my/settings/api' target='_blank'>Секретный ключ</a> для аутентификации API-запросов.",
            "<input name=\"save_con[secret_key]\" class=\"form-control\" type=\"password\" value=\"" . $config['secret_key'] ."\" style=\"width: 100%\">"
        );

        return $Form;
	}

	public function Form( int $id, array $payment_config, array $invoice, string $currency, string $desc ) : string
	{
		global $config;

		// Генерация платежа через API
		$payment_data = $this->createPayment($id, $payment_config, $invoice, $desc);
		
		if (!$payment_data || !isset($payment_data['confirmation']['confirmation_url'])) {
			return '<p style="color: red;">Ошибка создания платежа. Пожалуйста, попробуйте позже.</p>';
		}

		// Перенаправление на страницу оплаты YooKassa
		return '<script>window.location.href = "'.$payment_data['confirmation']['confirmation_url'].'";</script>
			<noscript><a href="'.$payment_data['confirmation']['confirmation_url'].'">Оплатить через YooKassa</a></noscript>';
	}

	private function createPayment($id, $payment_config, $invoice, $desc) {
        global $config;
        
        $url = $this->api_url . '/payments';
        

        $postData = [
            'amount' => [
                'value' => number_format($invoice['invoice_pay'], 2, '.', ''),
                'currency' => 'RUB'
            ],
            'description' => $desc,
            'confirmation' => [
                'type' => 'redirect',
                'return_url' => $config['http_home_url'] . 'billing.html/pay/ok/'
            ],
            'metadata' => [
                'invoice_id' => $id
            ],
            'capture' => true,
            'receipt' => [
                'customer' => [
                    'email' => 'email@example.com'
                ],
                'items' => [
                    [
                        'description' => substr($desc, 0, 128),
                        'quantity' => '1',
                        'amount' => [
                            'value' => number_format($invoice['invoice_pay'], 2, '.', ''),
                            'currency' => 'RUB'
                        ],
                        'vat_code' => '1',
                        'payment_subject' => 'payment',
                        'payment_mode' => 'full_payment' 
                    ]
                ]
            ]
        ];
        
        $auth = base64_encode($payment_config['shop_id'] . ':' . $payment_config['secret_key']);

        $auth = base64_encode($payment_config['shop_id'] . ':' . $payment_config['secret_key']);

        $ch = curl_init();
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'Content-Type: application/json',
            'Idempotence-Key: ' . uniqid(),
            'Authorization: Basic ' . $auth
        ]);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($postData));
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, 30);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);

        $response = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);
        curl_close($ch);

        if ($httpCode !== 200) {
            return false;
        }

        $result = json_decode($response, true);
    
        if (json_last_error() !== JSON_ERROR_NONE) {
            return false;
        }

        return $result;
    }

	public function check_payer_requisites( array $data ) : string
	{
		return isset($data['object']['payment_method']['type']) ? 'YooKassa: ' . $data['object']['payment_method']['type'] : 'YooKassa Payer';
	}

	public function check_id( array $data ) : int
	{
		// Если данные пустые, пробуем получить из сырых POST-данных
		if (empty($data)) {
			$rawInput = file_get_contents('php://input');
			if (!empty($rawInput)) {
				$data = json_decode($rawInput, true);
			}
		}
		
		// Получаем ID счета из метаданных webhook
		if (isset($data['object']['metadata']['invoice_id'])) {
			return (int)$data['object']['metadata']['invoice_id'];
		}
		
		return 0;
	}

	public function check_ok( array $data ) : string
	{
		http_response_code(200);
		echo "OK";
		return "OK";
	}

	public function check_out( array $data, array $config, array $invoice ) : string|bool
{
    // Если данные пустые, пробуем получить из raw input
    if (empty($data)) {
        $rawInput = file_get_contents('php://input');
        if (!empty($rawInput)) {
            $data = json_decode($rawInput, true);
        }
    }
    
    if (empty($data)) {
        return "No data received";
    }

    // Обрабатываем только успешные платежи
    if (!isset($data['event']) || $data['event'] !== 'payment.succeeded') {
        return 200;
    }

    // Проверка статуса платежа
    if (!isset($data['object']['status']) || $data['object']['status'] !== 'succeeded') {
        return "Payment not succeeded";
    }

    // Проверка суммы
    $amount = $data['object']['amount']['value'];
    if (floatval($amount) != floatval($invoice['invoice_pay'])) {
        return "Error sum";
    }

    // Проверка валюты
    if ($data['object']['amount']['currency'] !== 'RUB') {
        return "Invalid currency";
    }

    // Проверка ID счета
    $invoice_id_from_webhook = 0;
    if (isset($data['object']['metadata']['invoice_id'])) {
        $invoice_id_from_webhook = (int)$data['object']['metadata']['invoice_id'];
    }
    
    $expected_invoice_id = (int)($invoice['invoice_id'] ?? 0);
    
    if ($invoice_id_from_webhook != $expected_invoice_id) {
        return "Invoice ID mismatch";
    }

    // ================================
    // Загружаем общие настройки DLE-Billing
    // ================================
    $billing_config = [];
    $config_file_path = ROOT_DIR . '/engine/data/billing/config.php';
    
    if (file_exists($config_file_path)) {
        $billing_config = include $config_file_path;
    }

    // ================================
    // Обрабатываем оплату счета
    // ================================
    global $db;
    
    $time = time();
    
    // Проверяем, не оплачен ли счет уже
    $check_invoice = $db->super_query("SELECT invoice_date_pay FROM " . PREFIX . "_billing_invoice WHERE invoice_id = '$invoice_id_from_webhook'");
    
    if ($check_invoice && $check_invoice['invoice_date_pay'] > 0) {
        return 200;
    }
    
    // Обновляем статус счета как оплаченного
    $db->query("UPDATE " . PREFIX . "_billing_invoice SET 
        invoice_date_pay = '$time',
        invoice_payer_info = 'YooKassa payment succeeded',
        invoice_payer_requisites = 'YooKassa',
        invoice_handler = '',
        invoice_paysys = 'yookassa'
        WHERE invoice_id = '$invoice_id_from_webhook'");
    
    // ПОПОЛНЯЕМ БАЛАНС ПОЛЬЗОВАТЕЛЯ
    $user_name = $db->safesql($invoice['invoice_user_name']);
    $amount_to_add = number_format(floatval($invoice['invoice_get']), 2, '.', '');
    
    // Определяем имя поля для баланса из общих настроек DLE-Billing
    $balance_field = 'user_balance'; // значение по умолчанию
    if (isset($billing_config['fname']) && !empty($billing_config['fname'])) {
        $balance_field = $billing_config['fname'];
    }
    
    // Получаем настройки валюты из общих настроек DLE-Billing
    $currency_declension = 'рубль,рубля,рублей'; // значение по умолчанию
    if (isset($billing_config['currency']) && !empty($billing_config['currency'])) {
        $currency_declension = $billing_config['currency'];
    }
    
    // Получаем правильное склонение валюты
    $currency_form = $this->getCurrencyForm(floatval($amount_to_add), $currency_declension);
    
    // Обновляем баланс в основной таблице пользователей
    $db->query("UPDATE " . USERPREFIX . "_users 
        SET `{$balance_field}` = `{$balance_field}` + $amount_to_add 
        WHERE name = '$user_name'");
    
    // Обновляем таблицу billing_balance если она существует
    $balance_table_exists = false;
    try {
        $table_check = $db->super_query("SHOW TABLES LIKE '" . PREFIX . "_billing_balance'");
        $balance_table_exists = !empty($table_check);
    } catch (Exception $e) {
        // Игнорируем ошибки проверки существования таблицы
    }
    
    if ($balance_table_exists) {
        $balance_exists = $db->super_query("SELECT COUNT(*) as cnt FROM " . PREFIX . "_billing_balance WHERE user_name = '$user_name'");
        
        if ($balance_exists && $balance_exists['cnt'] > 0) {
            $db->query("UPDATE " . PREFIX . "_billing_balance SET 
                balance = balance + $amount_to_add,
                date_update = '$time'
                WHERE user_name = '$user_name'");
        } else {
            $db->query("INSERT INTO " . PREFIX . "_billing_balance 
                (user_name, balance, date_create, date_update) 
                VALUES 
                ('$user_name', '$amount_to_add', '$time', '$time')");
        }
    }
    
    // Добавляем запись в историю операций если таблица существует
    $history_table_exists = false;
    try {
        $table_check = $db->super_query("SHOW TABLES LIKE '" . PREFIX . "_billing_history'");
        $history_table_exists = !empty($table_check);
    } catch (Exception $e) {
        // Игнорируем ошибки проверки существования таблицы
    }
    
    if ($history_table_exists) {
        // Получаем ID платежа из webhook для лучшей идентификации
        $payment_id = '';
        if (isset($data['object']['id'])) {
            $payment_id = $data['object']['id'];
        }
        
        // Формируем текст для истории с правильным склонением
        $history_text = $db->safesql("Пополнение баланса через YooKassa на сумму {$amount_to_add} {$currency_form}.");
        
        // Вставляем запись в историю
        $db->query("INSERT INTO " . PREFIX . "_billing_history 
            (history_plugin, history_plugin_id, history_user_name, history_plus, history_minus, history_balance, history_currency, history_text, history_date) 
            VALUES 
            ('yookassa', '$payment_id', '$user_name', '$amount_to_add', '0.00', '0.00', '$currency_form', '$history_text', '$time')");
            
        // Получаем текущий баланс пользователя для корректного отображения в истории
        $current_user = $db->super_query("SELECT `{$balance_field}` FROM " . USERPREFIX . "_users WHERE name = '$user_name'");
        if ($current_user) {
            $current_balance = number_format(floatval($current_user[$balance_field]), 2, '.', '');
            // Обновляем запись с текущим балансом
            $db->query("UPDATE " . PREFIX . "_billing_history 
                SET history_balance = '$current_balance' 
                WHERE history_user_name = '$user_name' AND history_date = '$time' AND history_plugin = 'yookassa'");
        }
    }
    
    return 200;
}

/**
 * Получение правильной формы склонения валюты
 * @param float $amount Сумма
 * @param string $currency_declension Строка склонений (например, "тень,тени,теней")
 * @return string Правильная форма валюты
 */
private function getCurrencyForm(float $amount, string $currency_declension): string
{
    // Разбираем строку склонений
    $forms = explode(',', $currency_declension);
    
    // Если нет нужного формата, возвращаем первое значение
    if (count($forms) < 3) {
        return $forms[0] ?? 'руб.';
    }
    
    // Алгоритм склонения чисел
    $amount = abs($amount);
    $amount = fmod($amount, 100);
    
    if ($amount > 10 && $amount < 20) {
        return $forms[2]; // теней
    }
    
    $amount = fmod($amount, 10);
    
    if ($amount == 1) {
        return $forms[0]; // тень
    }
    
    if ($amount > 1 && $amount < 5) {
        return $forms[1]; // тени
    }
    
    return $forms[2]; // теней
}
}

$Paysys = new YooKassa;
?>