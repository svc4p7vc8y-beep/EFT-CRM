<?php
declare(strict_types=1);
require __DIR__ . '/../server/beget-api/max_alerts.php';
require __DIR__ . '/../server/beget-api/mail.php';

// In-memory fixture only. No CRM credentials or mail server are used.
function crm_db(): PDO {
    static $db;
    if (!$db) {
        $db = new class('sqlite::memory:') extends PDO {
            public function prepare(string $query, array $options = []): PDOStatement|false {
                return parent::prepare(str_replace('INSERT IGNORE', 'INSERT OR IGNORE', $query), $options);
            }
        };
        $db->exec('CREATE TABLE crm_settings (setting_key TEXT PRIMARY KEY, setting_value TEXT NOT NULL)');
    }
    return $db;
}

function check_alert(bool $ok): void {
    if (!$ok) throw new RuntimeException('Unexpected MAX mail behavior at line ' . debug_backtrace()[0]['line']);
}

$outbox = [];
$mode = 'sent';
function crm_dispatch_message($channel, $site, $address, $phone, $subject, $body): array {
    global $outbox, $mode;
    check_alert($channel === 'email' && $address === 'info@eftsip.ru');
    if ($mode === 'error') throw new RuntimeException('Simulated SMTP outage');
    if ($mode === 'sent') {
        $outbox[] = [$subject, $body];
        $mime = crm_mail_message('sender@example.test', 'ЭФТ', $address, $subject, $body, []);
        check_alert(str_contains($mime, 'To: <info@eftsip.ru>'));
        check_alert(base64_decode(explode("\r\n\r\n", $mime)[1]) === $body);
    }
    return ['status' => $mode];
}

function next_interval(): void {
    crm_db()->exec("UPDATE crm_settings SET setting_value='0' WHERE setting_key LIKE '%_after'");
}
check_alert(!crm_max_queue_alert('hover'));
check_alert(crm_max_queue_alert('click'));
crm_max_flush_alert('click');
check_alert(count($outbox) === 1 && str_contains($outbox[0][0], 'нажали'));
crm_max_queue_alert('click');
crm_max_queue_alert('click');
crm_max_flush_alert('click');
check_alert(count($outbox) === 1);
crm_max_queue_alert('message');
crm_max_flush_alert('message');
check_alert(count($outbox) === 2 && str_contains($outbox[1][0], 'входящие'));
next_interval();
crm_max_flush_alert('click');
check_alert(count($outbox) === 3 && str_contains($outbox[2][1], ': 2.'));
crm_max_queue_alert('message');
foreach (['saved', 'error'] as $mode) {
    next_interval();
    crm_max_flush_alert('message');
    check_alert(count($outbox) === 3);
}
$mode = 'sent';
next_interval();
crm_max_flush_alert('message');
next_interval();
crm_max_flush_alert('message');
check_alert(count($outbox) === 4 && str_contains($outbox[3][1], ': 1.'));
echo "MAX mail: recipient, MIME, throttling, recovery and no duplicates passed\n";
