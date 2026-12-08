<?php

namespace App\Services;

use PHPMailer\PHPMailer\PHPMailer;

class EmailService
{
    private const SMTP_HOST = 'smtp.gmail.com';
    private const SMTP_USERNAME = 'fishnship.fish@gmail.com';
    private const SENDER_EMAIL = 'fishnship.fish@gmail.com';
    private const SENDER_NAME = "Fish 'n Ship";

    public function sendOrderShipped(
        string $email,
        string $customerName,
        string $orderNumber,
        string $language = 'en'
    ): bool {
        $language = $this->normalizeLanguage($language);
        $safeName = $this->escape($customerName);
        $safeOrderNumber = $this->escape($orderNumber);

        $subjects = [
            'en' => "Your Fish 'n Ship order has shipped!",
            'nl' => "Je bestelling van Fish 'n Ship is verzonden!",
            'da' => "Din bestilling fra Fish 'n Ship er afsendt!",
        ];
        $altBodies = [
            'en' => "Good news, {$customerName}!\n\nYour order has been shipped with DHL.\n\nOrder number: {$orderNumber}\n\nThank you for choosing Fish 'n Ship!",
            'nl' => "Goed nieuws, {$customerName}!\n\nJe bestelling is verzonden met DHL.\n\nBestelnummer: {$orderNumber}\n\nBedankt dat je voor Fish 'n Ship hebt gekozen!",
            'da' => "Gode nyheder, {$customerName}!\n\nDin bestilling er afsendt med PostNord.\n\nOrdrenummer: {$orderNumber}\n\nTak, fordi du valgte Fish 'n Ship!",
        ];

        return $this->sendTemplate(
            $email,
            $customerName,
            'orderShippedMail',
            $language,
            $subjects[$language],
            [
                '{{customer_name}}' => $safeName,
                '{{order_number}}' => $safeOrderNumber,
            ],
            $altBodies[$language]
        );
    }

    public function sendOrderPlaced(
        string $email,
        string $customerName,
        string $orderNumber,
        string $orderDate,
        string $itemsRows,
        string $orderTotal,
        string $language = 'en'
    ): bool {
        $language = $this->normalizeLanguage($language);
        $safeName = $this->escape($customerName);
        $safeOrderNumber = $this->escape($orderNumber);
        $safeOrderDate = $this->escape($orderDate);
        $safeOrderTotal = $this->escape($orderTotal);

        $subjects = [
            'en' => "Your Fish 'n Ship order confirmation",
            "nl" => "Bevestiging van je bestelling bij Fish 'n Ship",
            "da" => "Bekræftelse af din bestilling hos Fish 'n Ship",
        ];
        $altBodies = [
            'en' => "Thank you for your order, {$customerName}.\nOrder number: {$orderNumber}\nTotal: {$orderTotal}",
            'nl' => "Bedankt voor je bestelling, {$customerName}.\nBestelnummer: {$orderNumber}\nTotaal: {$orderTotal}",
            'da' => "Tak for din bestilling, {$customerName}.\nOrdrenummer: {$orderNumber}\nI alt: {$orderTotal}",
        ];

        return $this->sendTemplate(
            $email,
            $customerName,
            'orderPlacedMail',
            $language,
            $subjects[$language],
            [
                '{{customer_name}}' => $safeName,
                '{{order_number}}' => $safeOrderNumber,
                '{{order_date}}' => $safeOrderDate,
                '{{items_rows}}' => $itemsRows,
                '{{order_total}}' => $safeOrderTotal,
            ],
            $altBodies[$language]
        );
    }

    private function sendTemplate(
        string $email,
        string $customerName,
        string $templateName,
        string $language,
        string $subject,
        array $replacements,
        string $altBody
    ): bool {
        $templatePath = dirname(__DIR__, 2) . '/public/mails/'
            . $templateName . '_' . $language . '.html';
        $template = file_get_contents($templatePath);

        if ($template === false) {
            throw new \RuntimeException('Could not load email template: ' . $templatePath);
        }

        $mail = new PHPMailer(true);
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->isSMTP();
        $mail->Host = self::SMTP_HOST;
        $mail->SMTPAuth = true;
        $mail->Username = self::SMTP_USERNAME;
        $mail->Password = $_ENV['FISHNSHIP_GMAIL_APP_PASSWORD'] ?? '';
        $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        $mail->Port = 587;
        $mail->setFrom(self::SENDER_EMAIL, self::SENDER_NAME);
        $mail->addAddress($email, $customerName);
        $mail->isHTML(true);
        $mail->Subject = $subject;
        $mail->Body = strtr($template, $replacements);
        $mail->AltBody = $altBody;

        return $mail->send();
    }

    private function normalizeLanguage(string $language): string
    {
        $language = strtolower(substr($language, 0, 2));

        return in_array($language, ['en', 'nl', 'da'], true) ? $language : 'en';
    }

    private function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}