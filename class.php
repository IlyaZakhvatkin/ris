<?php
namespace Gorobmen\Payment\Services;

use Bitrix\Main\Config\Option;
use Bitrix\Main\Diag\Debug;
use Bitrix\Main\Sms\Event as SmsEvent;
use Bitrix\Main\Mail\Event as MailEvent;
use Bitrix\Main\Loader;
use Gorobmen\Smsbilain\SmsActionPostSms;
use Gorobmen\Smsbilain\SmsClient;
use Bitrix\Main\Application;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;
use Throwable;

class OrderApprove
{
    public static function activate(array $arData): array
    {
        Loader::includeModule('iblock');

        $orderId = (int)$arData['orderId'];
        if ((int)$arData['orderPrice'] > 0) {
            $order = new \CIBlockElement();
            $result = $order->Update($orderId, ['ACTIVE' => 'Y'], false);
            if (!$result) {
                return [
                    'status' => 'error',
                    'message' => $order->LAST_ERROR
                        ?: 'Элемент с ID ' . $orderId . ' не найден или не удалось обновить.'
                ];
            }

            // записываем в лог
            RisLogs::paymentLog('', 'Одобрен заказ ' . $orderId, 'orders');

            // отправляем смс и емайл
            $sms_res = [];
            $send_email = Option::get('gorobmen.payment', 'payment_send_email', '');
            $send_sms = Option::get('gorobmen.payment', 'payment_send_sms', '');

            $mail_error = '';
            if (!empty($send_email) && !empty($arData['rsbEmail'])) {
                $arFields = [
                    'REALTOR_EMAIL' => $arData['rsbEmail'],
                    'ORDER_ID' => $orderId,
                ];
                if (!empty($arData['rsbType']) && $arData['rsbType'] == 'kandidat') {
                    $mess_id = 79;
                } else {
                    $mess_id = 76;
                }

                // Перехватываем любые ошибки при отправке
                try {
                    MailEvent::send([
                        "EVENT_NAME" => $event,
                        'MESSAGE_ID' => $mess_id,
                        "DUBLICATE" => 'N',
                        "LID" => "s1",
                        "C_FIELDS" => $arFields,
                        "LANGUAGE_ID" => "ru"
                    ]);
                } catch (Throwable $e) {
                    $mail_error = $e->getMessage();
                }
            }

            if (!empty($send_sms) && !empty($arData['rsbPhone'])) {
                if (Loader::includeModule('gorobmen.smsbilain') &&
                    Option::get('gorobmen.smsbilain', 'smsbilain-active') == 'Y') {
                    $sms_mes = Option::get('gorobmen.smsbilain', 'smsbilain-mes-order');

                    $smsClient = new SmsClient();
                    $action = new SmsActionPostSms();
                    $sms_params = $action->setParams([
                        'message' => str_replace('#ORDER_ID#', $orderId, $sms_mes),
                        'target' => preg_replace("/[^0-9]/", '', $arData['rsbPhone']), // список телефонов
                        'sender' => Option::get('gorobmen.smsbilain', 'smsbilain-sender'),
                    ]);
                    if (isset($sms_params) && $sms_params !== TRUE) {
                        $sms_res["error"] = $sms_params;
                    }
                    if ($sms_params === TRUE) {
                        $smsClient->setAction($action);
                        $smsClient->sendRequest();
                        if (!empty($smsClient->getResponseError())) {
                            $sms_res["error"] = $smsClient->getResponseError();
                        }
                    }
                } else {
                    $arSmsFields = [
                        'REALTOR_PHONE' => preg_replace("/[^0-9]/", '', $arData['rsbPhone']),
                        'ORDER_ID' => $orderId,
                    ];

                    $sms = new SmsEvent('REALTOR_ORDER_SMS', $arSmsFields);
                    $sms->setSite('s1');
                    $sms->setLanguage('ru');
                    $smsResult = $sms->send();
                    if (!$smsResult->isSuccess()) {
                        $smsResult->getErrorMessages();
                    }
                }
            }

            return ['status' => 'ok', 'orderId' => $orderId, 'mailError' => $mail_error];
        } else {
            \CIBlockElement::SetPropertyValuesEx($orderId, false, ['ORDER_STATUS' => 749]);

            return ['status' => 'ok', 'orderId' => $orderId];
        }
    }

    /** Подготовка шаблона и отправка письма по ID почтового шаблона */
    private static function sendOrderEmail(int $messageId, array $arFields): bool
    {
        $email = $arFields['REALTOR_EMAIL'] ?? '';
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new \InvalidArgumentException('Некорректный email получателя: ' . $email);
        }

        $connection = Application::getConnection('default');
        $template = $connection->query(
            "SELECT SUBJECT, MESSAGE FROM b_event_message WHERE ACTIVE = 'Y' AND ID = " . $messageId
        )->fetch();

        if (!$template || empty($template['MESSAGE'])) {
            throw new \RuntimeException('Активный почтовый шаблон с ID ' . $messageId . ' не найден');
        }

        $mask = $template['MESSAGE'];
        $subject = $template['SUBJECT'];

        // Подставляем переданные поля
        foreach ($arFields as $key => $value) {
            if (!is_array($value) && strpos((string)$key, '~') === false) {
                $mask = str_replace('#' . $key . '#', (string)$value, $mask);
                $subject = str_replace('#' . $key . '#', (string)$value, $subject);
            }
        }

        // Подставляем системные макросы (при желании можно заменить на Option::get('main', ...))
        $systemMacros = [
            '#SITE_NAME#' => 'Название сайта',
            '#SERVER_NAME#' => 'Домен сайта',
            '#DEFAULT_EMAIL_FROM#' => 'dog@risrf.ru',
        ];

        $mask = strtr($mask, $systemMacros);
        $subject = strtr($subject, $systemMacros);

        return self::sendViaSmtp($email, $subject, $mask);
    }

    /** Прямая отправка через PHPMailer (SMTP Яндекс) */
    private static function sendViaSmtp(string $to, string $subject, string $message): bool
    {
        $phpMailerDir = $_SERVER['DOCUMENT_ROOT'] . '/local/php_interface/lib/PHPMailer/src/';
        require_once $phpMailerDir . 'Exception.php';
        require_once $phpMailerDir . 'PHPMailer.php';
        require_once $phpMailerDir . 'SMTP.php';

        $mailFrom = 'dog@risrf.ru';
        $smtpPassw = 'Ujh45Qdf1';

        $mail = new PHPMailer(true);

        try {
            $mail->SMTPDebug = SMTP::DEBUG_OFF;
            $mail->isSMTP();
            $mail->Host = 'smtp.yandex.ru';
            $mail->SMTPAuth = true;
            $mail->Username = $mailFrom;
            $mail->Password = $smtpPassw;
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
            $mail->Port = 587;

            $mail->setFrom($mailFrom, 'ГорОбмен');
            $mail->addAddress($to);

            $mail->CharSet = 'UTF-8';
            $mail->isHTML(true);
            $mail->Subject = $subject;
            $mail->Body = $message;

            return $mail->send();
        } catch (PHPMailerException $e) {
            throw new \RuntimeException('Ошибка PHPMailer: ' . $mail->ErrorInfo, 0, $e);
        }
    }
}

