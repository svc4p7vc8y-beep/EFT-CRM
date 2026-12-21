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

const CRM_PUSH_CHANNELS = [
    'email'=>'Почта', 'telegram'=>'Telegram', 'max'=>'MAX', 'avito'=>'Авито', 'whatsapp'=>'WhatsApp',
];

function crm_push_incoming_title(string $label, array $event): string {
    $clean = static fn($value) => is_scalar($value) ? trim(preg_replace('/\s+/u', ' ', (string)$value) ?? '') : '';
    $client = $clean($event['client_name'] ?? '');
    $site = $clean($event['site_name'] ?? '');
    $sender = $ad = '';
    foreach ((array)json_decode((string)($event['attachments_json'] ?? ''), true) as $entry) {
        if (!is_array($entry)) continue;
        if (($entry['kind'] ?? '') === 'sender') $sender = $clean($entry['name'] ?? '');
        if (($entry['kind'] ?? '') === 'avito_ad') $ad = $clean($entry['title'] ?? '');
    }
    $defaults = ['', $label, 'Клиент', 'Клиент '.$label, 'Собеседник '.$label];
    if (in_array($client, $defaults, true)) $client = in_array($sender, $defaults, true) ? 'Клиент' : $sender;
    $brief = json_decode((string)($event['building_brief_json'] ?? ''), true);
    $type = $clean($brief['buildingType'] ?? '');
    $area = $clean($brief['approxArea'] ?? '');
    if (!preg_match('/^[0-9]{1,6}(?:[.,][0-9]{1,2})?$/D', $area) || (float)str_replace(',', '.', $area) <= 0) $area = '';
    if (in_array($site, ['', $label, 'Обращение из '.$label, $ad], true)) {
        // A new conversation often has only a generic listing title. Use
        // an explicit house size, never an arbitrary number from the message.
        if ($area === '' && $type === '' && preg_match('/\bдом\s+(?:площадью\s+)?([1-9]\d{0,4}(?:[.,]\d{1,2})?)\s*(?:м²|м2|кв\.?\s*м)(?![\p{L}\d])/iu', (string)($event['body'] ?? ''), $match)) {
            $type = 'Дом';
            $area = $match[1];
        }
        $site = $type;
        if ($site === '' && $area === '') $site = $ad ?: ($event['channel'] === 'email' ? $clean($event['subject'] ?? '') : '');
    }
    if ($area !== '' && !preg_match('/м\s*(?:²|2)|кв\.?\s*м/iu', $site)) {
        $site = trim($site.' '.str_replace('.', ',', $area).' м²');
    }
    $short = static fn(string $text, int $max) => mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max-1)).'…' : $text;
    return implode(' · ', array_unique(array_filter([$label, $short($client, 42), $short($site, 70)])));
}

function crm_push_details(string $title, string $targetPath, string $eventKey): array {
    static $contexts = [];
    $path = explode('?', $targetPath, 2)[0];
    // Incoming titles already contain their client and site. Keep the same
    // snapshot in Web Push and the notification list, including after a rename.
    $incomingTitle = preg_match('/^(?:lead-message|message|max):/', $eventKey)
        && in_array(explode(' · ', $title, 2)[0], CRM_PUSH_CHANNELS, true);
    $contextKey = $path === '#communications' ? $path . ':' . $eventKey : $path;
    if (!$incomingTitle && !array_key_exists($contextKey, $contexts)) {
        $row = null;
        if (preg_match('~^#client/([A-Za-z0-9%_-]+)$~', $path, $match)) {
            $query = crm_db()->prepare('SELECT c.display_name AS client_name, s.name AS site_name FROM crm_leads l JOIN crm_sites s ON s.id=l.site_id JOIN crm_clients c ON c.id=s.client_id WHERE l.id=?');
            $query->execute([rawurldecode($match[1])]); $row = $query->fetch();
        } elseif (preg_match('~^#task/([A-Za-z0-9_-]{1,36})$~', $path, $match)) {
            $query = crm_db()->prepare('SELECT t.title AS task_name, c.display_name AS client_name, s.name AS site_name FROM crm_tasks t LEFT JOIN crm_sites s ON s.id=t.site_id LEFT JOIN crm_clients c ON c.id=s.client_id WHERE t.id=?');
            $query->execute([$match[1]]); $row = $query->fetch();
        } elseif ($path === '#communications' && preg_match('/^(?:message|max|reply):([A-Za-z0-9_-]{1,36})$/', $eventKey, $match)) {
            $query = crm_db()->prepare('SELECT c.display_name AS client_name, s.name AS site_name, a.subject AS task_name FROM crm_communications a LEFT JOIN crm_sites s ON s.id=a.site_id LEFT JOIN crm_clients c ON c.id=s.client_id WHERE a.id=?');
            $query->execute([$match[1]]); $row = $query->fetch();
        } elseif (preg_match('~^#chat/([A-Za-z0-9_-]{1,36})$~', $path, $match)) {
            $query = crm_db()->prepare("SELECT c.display_name AS client_name, s.name AS site_name FROM crm_chat_threads h JOIN crm_tasks t ON h.thread_type='task' AND h.context_id=t.id LEFT JOIN crm_sites s ON s.id=t.site_id LEFT JOIN crm_clients c ON c.id=s.client_id WHERE h.id=?");
            $query->execute([$match[1]]); $row = $query->fetch();
        }
        $parts = array_filter([(string)($row['client_name'] ?? ''), (string)($row['site_name'] ?? '')]);
        $contexts[$contextKey] = $parts ? implode(' · ', $parts) : ($path === '#communications' && $row ? 'Без клиента' : (string)($row['task_name'] ?? ''));
    }
    $context = $incomingTitle ? '' : $contexts[$contextKey];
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

function crm_push_preview(string $body, string $subject = '', string $attachments = '[]'): string {
    $text = trim(preg_replace('/\s+/u', ' ', $body) ?? '');
    if ($text === '') {
        foreach ((array)json_decode($attachments, true) as $item) {
            if (is_array($item) && !empty($item['name']) && !empty($item['key'])) {
                $text = 'Файл · ' . $item['name'];
                break;
            }
        }
        if ($text === '') $text = trim($subject) ?: 'Новое вложение';
    }
    return mb_strlen($text) > 200 ? rtrim(mb_substr($text, 0, 199)) . '…' : $text;
}

function crm_push_emit(int $userId, string $kind, string $title, string $body, string $targetPath, string $eventKey): bool {
    if (!in_array($kind, ['task', 'message', 'reminder'], true) || !preg_match('~^#(?:tasks|task/[A-Za-z0-9_-]{1,36}|communications|client/[A-Za-z0-9%_-]+|chat/[A-Za-z0-9_-]{1,36})(?:\?(?:event|message)=[A-Za-z0-9_-]{1,64})?$~', $targetPath)) return false;
    [$title, $targetPath] = crm_push_details($title, $targetPath, $eventKey);
    $statement = crm_db()->prepare('INSERT IGNORE INTO crm_notifications (user_id, kind, title, body, target_path, event_key) VALUES (?, ?, ?, ?, ?, ?)');
    $statement->execute([$userId, $kind, mb_substr($title, 0, 180), $kind === 'message' ? crm_push_preview($body) : mb_substr($body, 0, 300), $targetPath, mb_substr($eventKey, 0, 190)]);
    return $statement->rowCount() === 1;
}

function crm_push_emit_for_employee(string $employeeId, string $kind, string $title, string $body, string $targetPath, string $eventKey): void {
    if ($employeeId === '') return;
    $statement = crm_db()->prepare('SELECT id FROM crm_users WHERE employee_id=? AND active=1');
    $statement->execute([$employeeId]);
    foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $userId) crm_push_emit((int)$userId, $kind, $title, $body, $targetPath, $eventKey);
}

function crm_push_sent_message(array $event): bool {
    return !empty($event['author_id']) && (
        ($event['direction'] === 'outgoing' && in_array($event['delivery_status'], ['sent','delivered'], true)) ||
        ($event['direction'] === 'internal' && $event['delivery_status'] === 'internal')
    );
}

function crm_push_after_send(string $siteId, string $id, array $author): void {
    try {
        $key = crm_push_notify_site($siteId, $id, $author);
        if ($key !== null) crm_push_dispatch(50, $key);
    } catch (Throwable $error) { error_log('EFT CRM outgoing notification failed: '.$error->getMessage()); }
}

// The same visibility rules as crm_workspace_for_user. A successful CRM reply
// is visible to the sender as well as colleagues, regardless of lead assignment.
function crm_push_can_see_reply(array $user, string $siteId, string $channel): bool {
    return $siteId !== ''
        ? crm_can($user, 'clients.view') || crm_can($user, 'clients.manage')
        : crm_can_handle_unassigned($user, $channel);
}

function crm_push_reply_recipients(string $siteId, string $channel): array {
    $users = crm_db()->query("SELECT u.id,u.role FROM crm_users u
        LEFT JOIN crm_notification_preferences p ON p.user_id=u.id
        WHERE u.active=1 AND (COALESCE(p.message_enabled,1)=1 OR p.all_events_enabled=1)");
    $ids = [];
    foreach ($users->fetchAll() as $user) {
        if (crm_push_can_see_reply($user, $siteId, $channel)) $ids[] = (int)$user['id'];
    }
    return $ids;
}

function crm_push_notify_lead_activity(string $siteId, string $eventId, string $title, string $body, array $recipientIds = [], int $authorUserId = 0): void {
    if ($siteId === '') return;
    $lead = crm_db()->prepare('SELECT id, owner_employee_id, owner_employee_ids_json FROM crm_leads WHERE site_id=? ORDER BY created_at DESC LIMIT 1');
    $lead->execute([$siteId]);
    $row = $lead->fetch();
    if (!$row) return;
    $target = '#client/' . rawurlencode((string)$row['id']);
    $eventKey = 'lead-message:' . $eventId;
    $site = crm_db()->prepare('SELECT manager_employee_id FROM crm_sites WHERE id=?');
    $site->execute([$siteId]);
    $owners = json_decode((string)($row['owner_employee_ids_json'] ?? '[]'), true);
    $employeeIds = array_filter([...$recipientIds, ...(is_array($owners) ? $owners : []), $row['owner_employee_id'], $site->fetchColumn()]);
    $users = crm_db()->prepare("SELECT u.id,u.employee_id,u.role,p.all_lead_messages_enabled,p.all_events_enabled,m.user_id AS thread_member_id
        FROM crm_users u LEFT JOIN crm_notification_preferences p ON p.user_id=u.id
        LEFT JOIN crm_chat_threads t ON t.thread_type='lead' AND t.context_id=?
        LEFT JOIN crm_chat_members m ON m.thread_id=t.id AND m.user_id=u.id WHERE u.active=1");
    $users->execute([$row['id']]);
    $participants = $subscribers = $admins = [];
    foreach ($users->fetchAll() as $user) {
        if (!crm_can($user,'clients.view') && !crm_can($user,'clients.manage')) continue;
        $id = (int)$user['id'];
        if ($user['thread_member_id'] || in_array($user['employee_id'], $employeeIds, true)) $participants[] = $id;
        if ($user['all_lead_messages_enabled'] || $user['all_events_enabled']) $subscribers[] = $id;
        if (in_array($user['role'], ['owner','admin'], true)) $admins[] = $id;
    }
    foreach (array_unique(array_merge($participants ?: $admins, $subscribers)) as $id) {
        if ($id !== $authorUserId) crm_push_emit($id,'message',$title,$body,$target,$eventKey);
    }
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

// Connector imports never pass an author. Only a successful CRM send may
// generate an outbound alert, even when a provider replays the same message.
function crm_push_notify_site(string $siteId, string $eventId, ?array $author = null): ?string {
    $db=crm_db();
    $siteId=crm_resolve_site($siteId);
    $q=$db->prepare('SELECT a.channel,a.direction,a.is_ignored,a.body,a.subject,a.attachments_json,a.occurred_at,a.author_id,a.delivery_status,
        c.display_name AS client_name,s.name AS site_name,s.building_brief_json
        FROM crm_communications a LEFT JOIN crm_sites s ON s.id=? LEFT JOIN crm_clients c ON c.id=s.client_id WHERE a.id=?');
    $q->execute([$siteId,$eventId]);
    $event=$q->fetch();
    if (!$event || $event['is_ignored'] || !crm_push_message_ttl($event['occurred_at'])) return null;
    $authorId = (int)($author['id'] ?? 0);
    if ($author === null) {
        if ($event['direction'] !== 'incoming') return null;
    } elseif (!$authorId || (int)$event['author_id'] !== $authorId ||
              !crm_push_sent_message($event)) return null;
    $channel=(string)$event['channel'];
    $label=CRM_PUSH_CHANNELS[$channel] ?? ['note'=>'Заметка','call'=>'Звонок'][$channel] ?? $channel;
    $title=$authorId ? ($author['displayName'] ?? 'Сотрудник').' · '.$label : crm_push_incoming_title($label, $event);
    $body=crm_push_preview((string)$event['body'], (string)$event['subject'], (string)$event['attachments_json']);
    $target='#communications?message='.$eventId;
    if ($event['direction'] === 'outgoing') {
        // Only the authenticated send path above reaches this branch. Connector
        // imports, internal notes and private chats retain their own audiences.
        $key = 'reply:'.$eventId;
        if ($siteId !== '') {
            $lead = $db->prepare('SELECT id FROM crm_leads WHERE site_id=? ORDER BY created_at DESC LIMIT 1');
            $lead->execute([$siteId]);
            $leadId = $lead->fetchColumn();
            if ($leadId) $target = '#client/'.rawurlencode((string)$leadId).'?event='.$eventId;
        }
        foreach (crm_push_reply_recipients($siteId, $channel) as $recipient) {
            crm_push_emit($recipient, 'message', 'Ответ · '.$title, $body, $target, $key);
        }
        return $key;
    }
    $key='message:'.$eventId;
    if ($siteId!=='') {
        $db->prepare("UPDATE crm_client_visibility v JOIN crm_sites s ON s.client_id=v.client_id JOIN crm_communications c ON c.id=? SET v.hidden_at=NULL WHERE s.id=? AND c.direction='incoming' AND c.occurred_at>=v.hidden_at")->execute([$eventId,$siteId]);
        $q=$db->prepare('SELECT id FROM crm_leads WHERE site_id=? ORDER BY created_at DESC LIMIT 1');$q->execute([$siteId]);$lead=$q->fetchColumn();
        if ($lead) {
            $target='#client/'.rawurlencode((string)$lead);$key='lead-message:'.$eventId;
            crm_push_notify_lead_activity($siteId,$eventId,$title,$body,[],$authorId);
        } else {
            $q=$db->prepare('SELECT manager_employee_id FROM crm_sites WHERE id=?');$q->execute([$siteId]);$manager=(string)($q->fetchColumn() ?: '');
            $q=$db->prepare('SELECT id,role FROM crm_users WHERE employee_id=? AND active=1');$q->execute([$manager]);
            $recipients=array_filter($q->fetchAll(), static fn($u)=>crm_can($u,'clients.view') || crm_can($u,'clients.manage'));
            if (!$recipients) $recipients=$db->query("SELECT id FROM crm_users WHERE active=1 AND role IN ('owner','admin')")->fetchAll();
            foreach ($recipients as $u) if ((int)$u['id'] !== $authorId) crm_push_emit((int)$u['id'],'message',$title,$body,$target,$key);
            crm_push_emit_all('message',$title,$body,$target,$key,$authorId);
        }
    } else {
        $users=$db->query("SELECT u.id,u.role,p.all_lead_messages_enabled,p.all_events_enabled FROM crm_users u LEFT JOIN crm_notification_preferences p ON p.user_id=u.id WHERE u.active=1")->fetchAll();
        foreach ($users as $user) if ((int)$user['id'] !== $authorId && crm_can_handle_unassigned($user,$channel) && (in_array($user['role'],['owner','admin'],true) || $user['all_lead_messages_enabled'] || $user['all_events_enabled'])) crm_push_emit((int)$user['id'],'message',$title,$body,$target,$key);
    }
    if ($channel==='max') {
        $config=crm_integration_config('max');$ids=array_map('intval',(array)($config['notification_user_ids'] ?? []));
        foreach ($db->query('SELECT id,role FROM crm_users WHERE active=1')->fetchAll() as $user) if ((int)$user['id'] !== $authorId && in_array((int)$user['id'],$ids,true) && crm_can($user,'clients.manage')) crm_push_emit((int)$user['id'],'message',$title,$body,$target,$key);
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

function crm_push_pending_filter(bool $immediateReply = false): string {
    // An open lead auto-marks new notifications as read. Finish the initial
    // fan-out for that specific reply only, never bypass read state on retries.
    $readFilter = $immediateReply ? '(read_at IS NULL OR push_attempts=0)' : 'read_at IS NULL';
    return "push_sent_at IS NULL AND $readFilter
            AND (kind <> 'message' OR created_at > DATE_SUB(NOW(), INTERVAL ".CRM_MESSAGE_LIFETIME." SECOND)
                 OR (target_path NOT LIKE '#client/%' AND target_path NOT LIKE '#communications%'))";
}

function crm_push_deliver(int $limit, ?string $eventKey, callable $send): int {
    $db = crm_db();
    $claimed = [];
    $immediateReply = str_starts_with($eventKey ?? '', 'reply:');
    $db->beginTransaction();
    try {
        $sql = "SELECT id, user_id, kind, title, body, target_path, event_key, push_attempts, push_pending_devices,
                       created_at, TIMESTAMPDIFF(SECOND,created_at,NOW()) AS age_seconds
                FROM crm_notifications WHERE ".crm_push_pending_filter($immediateReply)."
                AND push_attempts < 3 AND next_attempt_at <= NOW()";
        if ($eventKey !== null) $sql .= ' AND event_key=?';
        // A specific message goes to its entire audience. Keep cron batches bounded.
        $sql .= ' ORDER BY id' . ($eventKey === null ? ' LIMIT ' . max(1, min(50, $limit)) : '') . ' FOR UPDATE';
        $query = $db->prepare($sql);
        $query->execute($eventKey === null ? [] : [$eventKey]);
        $claimed = $query->fetchAll();
        $mark = $db->prepare('UPDATE crm_notifications SET push_attempts=push_attempts+1, next_attempt_at=DATE_ADD(NOW(), INTERVAL 10 MINUTE) WHERE id=?');
        foreach ($claimed as $row) $mark->execute([(int)$row['id']]);
        $db->commit();
    } catch (Throwable $error) { if ($db->inTransaction()) $db->rollBack(); throw $error; }
    if (!$claimed) return 0;
    $subscriptions = $db->prepare('SELECT id, endpoint, p256dh, auth_key FROM crm_push_subscriptions WHERE user_id=? AND active=1 AND created_at<=? ORDER BY updated_at DESC, id DESC');
    $source = $db->prepare('SELECT occurred_at, direction, is_ignored, is_read, author_id, delivery_status, site_id, channel FROM crm_communications WHERE id=?');
    $recipient = $db->prepare('SELECT id,role FROM crm_users WHERE id=? AND active=1');
    $pending = $db->prepare('UPDATE crm_notifications SET push_pending_devices=? WHERE id=?');
    $unread = $db->prepare('SELECT 1 FROM crm_notifications WHERE id=? AND (read_at IS NULL OR ?) AND push_sent_at IS NULL');
    $deactivate = $db->prepare('UPDATE crm_push_subscriptions SET active=0 WHERE id=?');
    $complete = $db->prepare('UPDATE crm_notifications SET push_sent_at=NOW(), push_pending_devices=NULL WHERE id=?');
    $sent = 0;
    foreach ($claimed as $row) {
        $prefs = crm_push_preferences((int)$row['user_id']);
        if (!$prefs[$row['kind']] && !$prefs['allEvents']) { $complete->execute([(int)$row['id']]); continue; }
        $ttl = $row['kind'] === 'message' ? 86400 : 3600;
        if (preg_match('/^(?:lead-message|message|max|reply):(.+)$/D', $row['event_key'], $match)) {
            $ttl = CRM_MESSAGE_LIFETIME - max(0,(int)$row['age_seconds']);
            $source->execute([$match[1]]);
            $event = $source->fetch();
            if (str_starts_with($row['event_key'], 'reply:')) {
                // A user could lose access, or the message could be removed or
                // reassigned between an initial attempt and a provider retry.
                $recipient->execute([$row['user_id']]);
                $user = $recipient->fetch();
                if (!$event || !$user || $event['direction'] !== 'outgoing' ||
                    !crm_push_can_see_reply($user, (string)$event['site_id'], $event['channel'])) $ttl = 0;
            }
            if ($event && $event['direction'] !== 'internal') {
                $incoming = $event['direction'] === 'incoming' && !$event['is_read'];
                $ttl = !$event['is_ignored'] && ($incoming || crm_push_sent_message($event))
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
        $payload = json_encode(['title' => $row['title'], 'body' => crm_push_display_body($row), 'url' => $row['target_path'], 'tag' => 'eft-' . $row['id']], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $remaining = array_map('intval', array_column($devices,'id'));
        $pending->execute([json_encode($remaining), $row['id']]);
        $expires = time()+$ttl;
        foreach ($devices as $device) {
            $unread->execute([$row['id'], (int)($immediateReply && (int)$row['push_attempts'] === 0)]);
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

function crm_push_display_body(array $row): string {
    if (!preg_match('/^Откройте заявку для ответа[.!]?$/u', trim($row['body'])) ||
        !preg_match('/^(?:lead-message|reply):([a-zA-Z0-9_-]{1,36})$/D', $row['event_key'], $event) ||
        !preg_match('~^#client/([a-zA-Z0-9_-]{1,36})(?:\?|$)~', $row['target_path'], $lead)) return $row['body'];
    // Read through old templates only for the original lead. Never re-enqueue them.
    $q = crm_db()->prepare('SELECT c.body,c.subject,c.attachments_json FROM crm_communications c JOIN crm_leads l ON l.site_id=c.site_id WHERE c.id=? AND l.id=? AND c.is_ignored=0');
    $q->execute([$event[1],$lead[1]]);
    $source = $q->fetch();
    return $source ? crm_push_preview($source['body'], (string)$source['subject'], (string)$source['attachments_json']) : 'Сообщение по заявке';
}

function crm_push_list(int $userId): array {
    crm_schema_ensure_v30();
    $prefs = crm_push_preferences($userId);
    $showMessages = $prefs['message'] || $prefs['allEvents'];
    $statement = crm_db()->prepare('SELECT id, kind, title, body, target_path, event_key, created_at, read_at, TIMESTAMPDIFF(SECOND,created_at,NOW()) AS age_seconds FROM crm_notifications WHERE user_id=? ORDER BY id DESC LIMIT 60');
    $statement->execute([$userId]);
    $rows = array_map(static function(array $row) use ($showMessages): array {
        [$title, $target] = crm_push_details((string)$row['title'], (string)$row['target_path'], (string)$row['event_key']);
        return ['id' => (int)$row['id'], 'kind' => $row['kind'], 'title' => mb_substr($title, 0, 180), 'body' => crm_push_display_body($row), 'target' => $target,
            'popup' => $showMessages && $row['kind'] === 'message' && $row['read_at'] === null && (int)$row['age_seconds'] < 120,
            'createdAt' => $row['created_at'], 'read' => $row['read_at'] !== null];
    }, $statement->fetchAll());
    $unread = crm_db()->prepare('SELECT COUNT(*) FROM crm_notifications WHERE user_id=? AND read_at IS NULL');
    $unread->execute([$userId]);
    $leadUnread = crm_db()->prepare("SELECT COUNT(*) FROM crm_notifications WHERE user_id=? AND kind='message' AND target_path LIKE '#client/%' AND read_at IS NULL");
    $leadUnread->execute([$userId]);
    return ['items' => $rows, 'unread' => (int)$unread->fetchColumn(), 'leadUnread' => (int)$leadUnread->fetchColumn()];
}
