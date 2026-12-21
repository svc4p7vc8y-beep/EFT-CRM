<?php
declare(strict_types=1);

function crm_push_library(): void {
    $autoload = __DIR__ . '/vendor/autoload.php';
    if (!is_file($autoload)) throw new RuntimeException('Web Push library is unavailable.');
    require_once $autoload;
}

function crm_push_keys(): array {
    crm_schema_ensure_v30();
    $db = crm_db();
    $row = $db->query('SELECT public_key, private_key FROM crm_push_keys WHERE id=1')->fetch();
    if ($row) return $row;
    crm_push_library();
    $pair = \Minishlink\WebPush\VAPID::createVapidKeys();
    $insert = $db->prepare('INSERT IGNORE INTO crm_push_keys (id, public_key, private_key) VALUES (1, ?, ?)');
    $insert->execute([$pair['publicKey'], $pair['privateKey']]);
    $row = $db->query('SELECT public_key, private_key FROM crm_push_keys WHERE id=1')->fetch();
    if (!$row) throw new RuntimeException('Could not initialize Web Push keys.');
    return $row;
}

function crm_push_endpoint_allowed(string $endpoint): bool {
    if (strlen($endpoint) > 2048 || strlen($endpoint) < 40) return false;
    $parts = parse_url($endpoint);
    if (!is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) return false;
    if (isset($parts['port']) && $parts['port'] !== 443) return false;
    $host = strtolower((string)($parts['host'] ?? ''));
    return $host === 'fcm.googleapis.com' || $host === 'fcm-xm.googleapis.com'
        || $host === 'updates.push.services.mozilla.com'
        || $host === 'web.push.apple.com' || str_ends_with($host, '.push.apple.com')
        || str_ends_with($host, '.notify.windows.com');
}

function crm_push_key_valid(string $key, int $bytes): bool {
    if (!preg_match('/^[A-Za-z0-9_-]+$/', $key)) return false;
    $decoded = base64_decode(strtr($key, '-_', '+/'), true);
    return is_string($decoded) && strlen($decoded) === $bytes;
}

function crm_push_preferences(int $userId): array {
    $statement = crm_db()->prepare('SELECT task_enabled, message_enabled, reminder_enabled, all_lead_messages_enabled, all_events_enabled FROM crm_notification_preferences WHERE user_id=?');
    $statement->execute([$userId]);
    $row = $statement->fetch() ?: ['task_enabled' => 1, 'message_enabled' => 1, 'reminder_enabled' => 1, 'all_lead_messages_enabled' => 0, 'all_events_enabled' => 0];
    return ['task' => (bool)$row['task_enabled'], 'message' => (bool)$row['message_enabled'], 'reminder' => (bool)$row['reminder_enabled'], 'allLeadMessages' => (bool)$row['all_lead_messages_enabled'], 'allEvents' => (bool)$row['all_events_enabled']];
}

function crm_push_emit_all(string $kind, string $title, string $body, string $targetPath, string $eventKey, int $authorUserId = 0): void {
    // Private chat notifications are intentionally never broadcast.
    if (str_starts_with($targetPath, '#chat/') || str_starts_with($eventKey, 'test:')) return;
    $capability = str_starts_with($targetPath, '#task/') || $targetPath === '#tasks' ? 'tasks.view' : 'clients.view';
    $users = crm_db()->query('SELECT u.id, u.role FROM crm_users u JOIN crm_notification_preferences p ON p.user_id=u.id WHERE u.active=1 AND p.all_events_enabled=1');
    foreach ($users->fetchAll() as $recipient) {
        if ((int)$recipient['id'] === $authorUserId) continue;
        if (!crm_can($recipient, $capability) && !crm_can($recipient, $capability === 'tasks.view' ? 'tasks.manage' : 'clients.manage')) continue;
        crm_push_emit((int)$recipient['id'], $kind, $title, $body, $targetPath, $eventKey);
    }
}

function crm_push_details(string $title, string $targetPath, string $eventKey): array {
    static $contexts = [];
    $path = explode('?', $targetPath, 2)[0];
    $context = '';
    $contextKey = $path === '#communications' ? $path . ':' . $eventKey : $path;
    if (!array_key_exists($contextKey, $contexts)) {
        $row = null;
        if (preg_match('~^#client/([A-Za-z0-9%_-]+)$~', $path, $match)) {
            $query = crm_db()->prepare('SELECT c.display_name AS client_name, s.name AS site_name FROM crm_leads l JOIN crm_sites s ON s.id=l.site_id JOIN crm_clients c ON c.id=s.client_id WHERE l.id=?');
            $query->execute([rawurldecode($match[1])]); $row = $query->fetch();
        } elseif (preg_match('~^#task/([A-Za-z0-9_-]{1,36})$~', $path, $match)) {
            $query = crm_db()->prepare('SELECT t.title AS task_name, c.display_name AS client_name, s.name AS site_name FROM crm_tasks t LEFT JOIN crm_sites s ON s.id=t.site_id LEFT JOIN crm_clients c ON c.id=s.client_id WHERE t.id=?');
            $query->execute([$match[1]]); $row = $query->fetch();
        } elseif ($path === '#communications' && preg_match('/^(?:message|max):([A-Za-z0-9_-]{1,36})$/', $eventKey, $match)) {
            $query = crm_db()->prepare('SELECT c.display_name AS client_name, s.name AS site_name, a.subject AS task_name FROM crm_communications a LEFT JOIN crm_sites s ON s.id=a.site_id LEFT JOIN crm_clients c ON c.id=s.client_id WHERE a.id=?');
            $query->execute([$match[1]]); $row = $query->fetch();
        } elseif (preg_match('~^#chat/([A-Za-z0-9_-]{1,36})$~', $path, $match)) {
            $query = crm_db()->prepare("SELECT c.display_name AS client_name, s.name AS site_name FROM crm_chat_threads h JOIN crm_tasks t ON h.thread_type='task' AND h.context_id=t.id LEFT JOIN crm_sites s ON s.id=t.site_id LEFT JOIN crm_clients c ON c.id=s.client_id WHERE h.id=?");
            $query->execute([$match[1]]); $row = $query->fetch();
        }
        $parts = array_filter([(string)($row['client_name'] ?? ''), (string)($row['site_name'] ?? '')]);
        $contexts[$contextKey] = $parts ? implode(' · ', $parts) : ($path === '#communications' && $row ? 'Без клиента' : (string)($row['task_name'] ?? ''));
    }
    $context = $contexts[$contextKey];
    if ($context !== '' && !str_starts_with($title, $context . ' — ')) $title = $context . ' — ' . $title;
    if (!str_contains($targetPath, '?')) {
        $eventId = '';
        $parameter = 'event';
        if (preg_match('/^(?:lead-message|task-comment|activity:all|task-check):([A-Za-z0-9_-]{1,36})$/', $eventKey, $match)) $eventId = $match[1];
        elseif (preg_match('/^task-complete:([A-Za-z0-9_-]{1,36})$/', $eventKey, $match)) $eventId = $match[1];
        elseif (preg_match('/^answer:([A-Za-z0-9_-]{1,36}):[A-Fa-f0-9]+$/', $eventKey, $match)) $eventId = 'answer-' . $match[1];
        elseif (preg_match('/^(?:message|max|chat):([A-Za-z0-9_-]{1,36})$/', $eventKey, $match)) { $eventId = $match[1]; $parameter = 'message'; }
        if ($eventId !== '') $targetPath .= '?' . $parameter . '=' . $eventId;
    }
    return [$title, $targetPath];
}

function crm_push_emit(int $userId, string $kind, string $title, string $body, string $targetPath, string $eventKey): bool {
    if (!in_array($kind, ['task', 'message', 'reminder'], true) || !preg_match('~^#(?:tasks|task/[A-Za-z0-9_-]{1,36}|communications|client/[A-Za-z0-9%_-]+|chat/[A-Za-z0-9_-]{1,36})(?:\?(?:event|message)=[A-Za-z0-9_-]{1,64})?$~', $targetPath)) return false;
    [$title, $targetPath] = crm_push_details($title, $targetPath, $eventKey);
    $statement = crm_db()->prepare('INSERT IGNORE INTO crm_notifications (user_id, kind, title, body, target_path, event_key) VALUES (?, ?, ?, ?, ?, ?)');
    $statement->execute([$userId, $kind, mb_substr($title, 0, 180), mb_substr($body, 0, 300), $targetPath, mb_substr($eventKey, 0, 190)]);
    return $statement->rowCount() === 1;
}

function crm_push_emit_for_employee(string $employeeId, string $kind, string $title, string $body, string $targetPath, string $eventKey): void {
    if ($employeeId === '') return;
    $statement = crm_db()->prepare('SELECT id FROM crm_users WHERE employee_id=? AND active=1');
    $statement->execute([$employeeId]);
    foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $userId) crm_push_emit((int)$userId, $kind, $title, $body, $targetPath, $eventKey);
}

function crm_push_notify_lead_activity(string $siteId, string $eventId, string $title, string $body, array $recipientIds = [], int $authorUserId = 0): void {
    if ($siteId === '') return;
    $lead = crm_db()->prepare('SELECT id, owner_employee_id, owner_employee_ids_json FROM crm_leads WHERE site_id=? ORDER BY created_at DESC LIMIT 1');
    $lead->execute([$siteId]);
    $row = $lead->fetch();
    if (!$row) return;
    $target = '#client/' . rawurlencode((string)$row['id']);
    $eventKey = 'lead-message:' . $eventId;
    $ownerId = (string)($row['owner_employee_id'] ?? '');
    if ($ownerId === '') {
        $site = crm_db()->prepare('SELECT manager_employee_id FROM crm_sites WHERE id=?');
        $site->execute([$siteId]);
        $ownerId = (string)($site->fetchColumn() ?: '');
    }
    $owners = json_decode((string)($row['owner_employee_ids_json'] ?? '[]'), true);
    $employeeIds = array_values(array_unique(array_filter([...$recipientIds, ...(is_array($owners) ? $owners : []), $ownerId])));
    $activeRecipients=[];
    if ($employeeIds) {
        $placeholders = implode(',', array_fill(0, count($employeeIds), '?'));
        $recipients = crm_db()->prepare("SELECT id FROM crm_users WHERE active=1 AND employee_id IN ($placeholders)");
        $recipients->execute($employeeIds);
        foreach ($activeRecipients=$recipients->fetchAll(PDO::FETCH_COLUMN) as $userId) if ((int)$userId !== $authorUserId) crm_push_emit((int)$userId, 'message', $title, $body, $target, $eventKey);
    }
    if (!$activeRecipients) foreach (crm_db()->query("SELECT id FROM crm_users WHERE active=1 AND role IN ('owner','admin')")->fetchAll(PDO::FETCH_COLUMN) as $userId) crm_push_emit((int)$userId,'message',$title,$body,$target,$eventKey);
    $all = crm_db()->query('SELECT u.id,u.role FROM crm_users u JOIN crm_notification_preferences p ON p.user_id=u.id WHERE u.active=1 AND (p.all_lead_messages_enabled=1 OR p.all_events_enabled=1)');
    foreach ($all->fetchAll() as $recipient) if ((int)$recipient['id'] !== $authorUserId && (crm_can($recipient, 'clients.view') || crm_can($recipient, 'clients.manage'))) crm_push_emit((int)$recipient['id'], 'message', $title, $body, $target, $eventKey);
}

// Allow two scheduled 15-minute polls to recover a missed webhook. The
// provider's message date (not the time the archive was imported) controls TTL.
const CRM_MESSAGE_LIFETIME = 1800;

function crm_push_message_ttl(string $occurredAt): int {
    $stamp = strtotime($occurredAt);
    if (!$stamp || $stamp > time()+300) return 0;
    return max(0, CRM_MESSAGE_LIFETIME - max(0, time()-$stamp));
}

function crm_push_read_lead(int $userId, string $leadId): void {
    $statement = crm_db()->prepare("UPDATE crm_notifications SET read_at=NOW()
        WHERE user_id=? AND kind='message' AND read_at IS NULL AND SUBSTRING_INDEX(target_path,'?',1)=?");
    $statement->execute([$userId, '#client/' . rawurlencode($leadId)]);
}

function crm_push_notify_site(string $siteId, string $eventId): ?string {
    $db=crm_db();
    $q=$db->prepare('SELECT channel,direction,is_ignored,body,subject,occurred_at FROM crm_communications WHERE id=?');$q->execute([$eventId]);$event=$q->fetch();
    if (!$event || $event['direction']!=='incoming' || $event['is_ignored']) return null;
    if (!crm_push_message_ttl($event['occurred_at'])) return null;
    $siteId=crm_resolve_site($siteId);
    $channel=(string)$event['channel'];
    $label=['email'=>'Почта','telegram'=>'Telegram','max'=>'MAX','avito'=>'Авито','whatsapp'=>'WhatsApp'][$channel] ?? $channel;
    $title='Новое сообщение · '.$label;
    $body=trim((string)$event['body']) ?: (trim((string)$event['subject']) ?: 'Новое вложение');
    $target='#communications?message='.$eventId;$key='message:'.$eventId;
    if ($siteId!=='') {
        $db->prepare("UPDATE crm_client_visibility v JOIN crm_sites s ON s.client_id=v.client_id JOIN crm_communications c ON c.id=? SET v.hidden_at=NULL WHERE s.id=? AND c.direction='incoming' AND c.occurred_at>=v.hidden_at")->execute([$eventId,$siteId]);
        $q=$db->prepare('SELECT id FROM crm_leads WHERE site_id=? ORDER BY created_at DESC LIMIT 1');$q->execute([$siteId]);$lead=$q->fetchColumn();
        if ($lead) {
            $target='#client/'.rawurlencode((string)$lead);$key='lead-message:'.$eventId;
            crm_push_notify_lead_activity($siteId,$eventId,$title,$body);
        } else {
            $q=$db->prepare('SELECT manager_employee_id FROM crm_sites WHERE id=?');$q->execute([$siteId]);$manager=(string)($q->fetchColumn() ?: '');
            crm_push_emit_for_employee($manager,'message',$title,$body,$target,$key);
            crm_push_emit_all('message',$title,$body,$target,$key);
            $q=$db->prepare('SELECT 1 FROM crm_users WHERE employee_id=? AND active=1');$q->execute([$manager]);
            if (!$q->fetchColumn()) foreach ($db->query("SELECT id FROM crm_users WHERE active=1 AND role IN ('owner','admin')")->fetchAll(PDO::FETCH_COLUMN) as $id) crm_push_emit((int)$id,'message',$title,$body,$target,$key);
        }
    } else {
        $users=$db->query("SELECT u.id,u.role,p.all_lead_messages_enabled,p.all_events_enabled FROM crm_users u LEFT JOIN crm_notification_preferences p ON p.user_id=u.id WHERE u.active=1")->fetchAll();
        foreach ($users as $user) if (crm_can_handle_unassigned($user,$channel) && (in_array($user['role'],['owner','admin'],true) || $user['all_lead_messages_enabled'] || $user['all_events_enabled'])) crm_push_emit((int)$user['id'],'message',$title,$body,$target,$key);
    }
    if ($channel==='max') {
        $config=crm_integration_config('max');$ids=array_map('intval',(array)($config['notification_user_ids'] ?? []));
        foreach ($db->query('SELECT id,role FROM crm_users WHERE active=1')->fetchAll() as $user) if (in_array((int)$user['id'],$ids,true) && crm_can($user,'clients.manage')) crm_push_emit((int)$user['id'],'message',$title,$body,$target,$key);
    }
    return $key;
}

function crm_push_due_reminders(): int {
    crm_schema_ensure_v30();
    $rows = crm_db()->query("SELECT id, assignee_id, title, due_at FROM crm_tasks WHERE assignee_id IS NOT NULL AND status NOT IN ('done') AND due_at BETWEEN NOW() AND DATE_ADD(NOW(), INTERVAL 1 HOUR) ORDER BY due_at LIMIT 200")->fetchAll();
    foreach ($rows as $row) {
        crm_push_emit_for_employee((string)$row['assignee_id'], 'reminder', 'Скоро срок задачи', (string)$row['title'], '#task/' . $row['id'], 'due:' . $row['id'] . ':' . $row['due_at']);
        crm_push_emit_all('reminder', 'Скоро срок задачи', (string)$row['title'], '#task/' . $row['id'], 'due:' . $row['id'] . ':' . $row['due_at']);
    }
    return count($rows);
}

function crm_push_dispatch(int $limit = 12, ?string $eventKey = null): int {
    crm_schema_ensure_v30();
    try { crm_push_library(); $keys = crm_push_keys(); }
    catch (Throwable $error) { error_log('EFT CRM push setup failed: ' . $error->getMessage()); return 0; }
    $webPush = new \Minishlink\WebPush\WebPush(['VAPID' => [
        'subject' => 'mailto:sale@eftsip.ru', 'publicKey' => $keys['public_key'], 'privateKey' => $keys['private_key'],
    ]], ['TTL' => 3600, 'urgency' => 'normal']);
    return crm_push_deliver($limit, $eventKey, static function(array $device, string $payload, array $options) use ($webPush): string {
        $subscription = \Minishlink\WebPush\Subscription::create(['endpoint' => $device['endpoint'], 'keys' => ['p256dh' => $device['p256dh'], 'auth' => $device['auth_key']]]);
        $report = $webPush->sendOneNotification($subscription, $payload, $options);
        if ($report->isSubscriptionExpired()) return 'expired';
        return $report->isSuccess() ? 'sent' : 'retry';
    });
}

function crm_push_pending_filter(): string {
    return "push_sent_at IS NULL AND read_at IS NULL
            AND (kind <> 'message' OR created_at > DATE_SUB(NOW(), INTERVAL ".CRM_MESSAGE_LIFETIME." SECOND)
                 OR (target_path NOT LIKE '#client/%' AND target_path NOT LIKE '#communications%'))";
}

function crm_push_deliver(int $limit, ?string $eventKey, callable $send): int {
    $db = crm_db();
    $claimed = [];
    $db->beginTransaction();
    try {
        $sql = "SELECT id, user_id, kind, title, body, target_path, event_key, push_attempts, push_pending_devices,
                       created_at, TIMESTAMPDIFF(SECOND,created_at,NOW()) AS age_seconds
                FROM crm_notifications WHERE ".crm_push_pending_filter()."
                AND push_attempts < 3 AND next_attempt_at <= NOW()";
        if ($eventKey !== null) $sql .= ' AND event_key=?';
        $sql .= ' ORDER BY id LIMIT ' . max(1, min(50, $limit)) . ' FOR UPDATE';
        $query = $db->prepare($sql);
        $query->execute($eventKey === null ? [] : [$eventKey]);
        $claimed = $query->fetchAll();
        $mark = $db->prepare('UPDATE crm_notifications SET push_attempts=push_attempts+1, next_attempt_at=DATE_ADD(NOW(), INTERVAL 10 MINUTE) WHERE id=?');
        foreach ($claimed as $row) $mark->execute([(int)$row['id']]);
        $db->commit();
    } catch (Throwable $error) { if ($db->inTransaction()) $db->rollBack(); throw $error; }
    if (!$claimed) return 0;
    $subscriptions = $db->prepare('SELECT id, endpoint, p256dh, auth_key FROM crm_push_subscriptions WHERE user_id=? AND active=1 AND created_at<=? ORDER BY updated_at DESC, id DESC LIMIT 20');
    $source = $db->prepare('SELECT occurred_at, direction, is_ignored, is_read FROM crm_communications WHERE id=?');
    $pending = $db->prepare('UPDATE crm_notifications SET push_pending_devices=? WHERE id=?');
    $unread = $db->prepare('SELECT 1 FROM crm_notifications WHERE id=? AND read_at IS NULL AND push_sent_at IS NULL');
    $deactivate = $db->prepare('UPDATE crm_push_subscriptions SET active=0 WHERE id=?');
    $complete = $db->prepare('UPDATE crm_notifications SET push_sent_at=NOW(), push_pending_devices=NULL WHERE id=?');
    $sent = 0;
    foreach ($claimed as $row) {
        $prefs = crm_push_preferences((int)$row['user_id']);
        if (!$prefs[$row['kind']] && !$prefs['allEvents']) { $complete->execute([(int)$row['id']]); continue; }
        $ttl = $row['kind'] === 'message' ? 86400 : 3600;
        if (preg_match('/^(?:lead-message|message|max):(.+)$/D', $row['event_key'], $match)) {
            $ttl = CRM_MESSAGE_LIFETIME - max(0,(int)$row['age_seconds']);
            $source->execute([$match[1]]);
            $event = $source->fetch();
            if ($event && $event['direction'] !== 'internal') {
                $ttl = $event['direction'] === 'incoming' && !$event['is_ignored'] && !$event['is_read']
                    ? min($ttl, crm_push_message_ttl($event['occurred_at'])) : 0;
            }
        }
        if ($ttl <= 0) { $complete->execute([$row['id']]); continue; }
        $subscriptions->execute([(int)$row['user_id'], $row['created_at']]);
        $devices = $subscriptions->fetchAll();
        if ($row['push_attempts'] > 0 && ($row['push_pending_devices'] !== null || $row['kind'] === 'message')) {
            // Legacy attempts have no device receipts. Never rebroadcast them.
            $retryIds = json_decode($row['push_pending_devices'] ?? '[]', true) ?: [];
            $devices = array_filter($devices, static fn($device) => in_array((int)$device['id'], $retryIds, true));
        }
        if (!$devices) { $complete->execute([(int)$row['id']]); continue; }
        $payload = json_encode(['title' => $row['title'], 'body' => $row['body'], 'url' => $row['target_path'], 'tag' => 'eft-' . $row['id']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $remaining = array_map('intval', array_column($devices,'id'));
        $pending->execute([json_encode($remaining), $row['id']]);
        $expires = time()+$ttl;
        foreach ($devices as $device) {
            $unread->execute([$row['id']]);
            $ttl = $expires-time();
            if (!$unread->fetchColumn() || $ttl <= 0) break;
            try {
                $result = $send($device, $payload, ['TTL'=>$ttl, 'urgency'=>$row['kind']==='message'?'high':'normal']);
                if ($result === 'expired') $deactivate->execute([(int)$device['id']]);
                elseif ($result === 'sent') $sent++;
                else continue;
            } catch (Throwable $error) { error_log('EFT CRM push delivery failed: ' . $error->getMessage()); continue; }
            $remaining = array_values(array_diff($remaining, [(int)$device['id']]));
            $pending->execute([json_encode($remaining), $row['id']]);
        }
        if (!$remaining) $complete->execute([(int)$row['id']]);
    }
    return $sent;
}

function crm_push_list(int $userId): array {
    crm_schema_ensure_v30();
    $statement = crm_db()->prepare('SELECT id, kind, title, body, target_path, event_key, created_at, read_at FROM crm_notifications WHERE user_id=? ORDER BY id DESC LIMIT 60');
    $statement->execute([$userId]);
    $rows = array_map(static function(array $row): array {
        [$title, $target] = crm_push_details((string)$row['title'], (string)$row['target_path'], (string)$row['event_key']);
        return ['id' => (int)$row['id'], 'kind' => $row['kind'], 'title' => mb_substr($title, 0, 180), 'body' => $row['body'], 'target' => $target,
            'createdAt' => $row['created_at'], 'read' => $row['read_at'] !== null];
    }, $statement->fetchAll());
    $unread = crm_db()->prepare('SELECT COUNT(*) FROM crm_notifications WHERE user_id=? AND read_at IS NULL');
    $unread->execute([$userId]);
    $leadUnread = crm_db()->prepare("SELECT COUNT(*) FROM crm_notifications WHERE user_id=? AND kind='message' AND target_path LIKE '#client/%' AND read_at IS NULL");
    $leadUnread->execute([$userId]);
    return ['items' => $rows, 'unread' => (int)$unread->fetchColumn(), 'leadUnread' => (int)$leadUnread->fetchColumn()];
}
