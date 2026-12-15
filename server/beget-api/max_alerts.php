<?php
declare(strict_types=1);

// Two bounded counters. Never accept addresses, content or CRM IDs from the public site.
const CRM_MAX_ALERT_INTERVALS = ['click' => 300, 'message' => 60];

function crm_max_queue_alert(string $kind): bool {
    if (!isset(CRM_MAX_ALERT_INTERVALS[$kind])) return false;
    try {
        $key = 'max_alert_' . $kind;
        $db = crm_db();
        $db->prepare("INSERT IGNORE INTO crm_settings (setting_key,setting_value) VALUES (?,'0'),(?,'0')")
            ->execute([$key, $key . '_after']);
        $db->prepare('UPDATE crm_settings SET setting_value=setting_value+1 WHERE setting_key=?')->execute([$key]);
        // Respond to MAX before doing SMTP work. Cron also retries failed or grouped alerts.
        crm_max_defer_flush([$kind]);
        return true;
    } catch (Throwable $error) {
        error_log('EFT CRM: failed to queue MAX ' . $kind . ' alert');
        return false;
    }
}

function crm_max_defer_flush(array $kinds): void {
    register_shutdown_function(static function () use ($kinds): void {
        if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        foreach ($kinds as $kind) crm_max_flush_alert($kind);
    });
}

function crm_max_flush_alert(string $kind): void {
    if (!isset(CRM_MAX_ALERT_INTERVALS[$kind])) return;
    try {
        $db = crm_db();
        $key = 'max_alert_' . $kind;
        $pending = $db->prepare('SELECT setting_value FROM crm_settings WHERE setting_key=?');
        $pending->execute([$key]);
        if ((int)$pending->fetchColumn() < 1) return;

        // Only one request or cron worker can claim the next send interval.
        $now = time();
        $claim = $db->prepare('UPDATE crm_settings SET setting_value=? WHERE setting_key=? AND CAST(setting_value AS SIGNED)<=?');
        $claim->execute([$now + CRM_MAX_ALERT_INTERVALS[$kind], $key . '_after', $now]);
        if ($claim->rowCount() !== 1) return;
        $pending->execute([$key]);
        $count = (int)$pending->fetchColumn();
        if ($count < 1) return;

        if ($kind === 'click') {
            $subject = 'ЭФТ — на сайте нажали «Напишите в MAX»';
            $body = "Нажатий на плашку на eftsip.ru: $count.\nЧеловек мог открыть MAX и пока ничего не написать.";
        } else {
            $subject = 'ЭФТ — входящие сообщения в MAX';
            $body = "Новых сообщений боту ЭФТ в MAX: $count.\nОткройте переписку в CRM: https://crm.eftsip.ru/";
        }
        $result = crm_dispatch_message('email', '', 'info@eftsip.ru', '', $subject, $body);
        if (($result['status'] ?? '') !== 'sent') throw new RuntimeException('Mail disabled');

        // Preserve any events that arrived while the SMTP server was responding.
        $db->prepare('UPDATE crm_settings SET setting_value=setting_value-? WHERE setting_key=?')
            ->execute([$count, $key]);
    } catch (Throwable $error) {
        error_log('EFT CRM: pending MAX ' . $kind . ' alert, check mail configuration and scheduler');
    }
}
