<?php
declare(strict_types=1);

require_once __DIR__ . '/mail.php';
require_once __DIR__ . '/push.php';

set_exception_handler(static function (Throwable $error): void {
    error_log('EFT CRM API error: ' . $error->getMessage());
    crm_json(['ok' => false, 'code' => 'server_error', 'message' => 'Внутренняя ошибка сервера.'], 500);
});

function crm_json(array $payload, int $status = 200): void {
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function crm_config(): array {
    static $config = null;
    if (is_array($config)) return $config;
    $path = __DIR__ . '/config.local.php';
    if (!is_file($path)) crm_json(['ok' => false, 'code' => 'not_configured', 'message' => 'Сервер CRM ещё не настроен.'], 503);
    $config = require $path;
    if (!is_array($config) || strlen((string)($config['app_secret'] ?? '')) < 32) {
        crm_json(['ok' => false, 'code' => 'bad_config', 'message' => 'Ошибка конфигурации CRM.'], 503);
    }
    return $config;
}

function crm_db(): PDO {
    static $pdo = null;
    if ($pdo instanceof PDO) return $pdo;
    $config = crm_config();
    try {
        $pdo = new PDO(
            'mysql:host=' . $config['db_host'] . ';dbname=' . $config['db_name'] . ';charset=utf8mb4',
            $config['db_user'],
            $config['db_password'],
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false]
        );
    } catch (Throwable $error) {
        error_log('EFT CRM database error: ' . $error->getMessage());
        crm_json(['ok' => false, 'code' => 'database_unavailable', 'message' => 'База CRM временно недоступна.'], 503);
    }
    return $pdo;
}

function crm_headers(): void {
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    $publicMax = (string)($_GET['action'] ?? '') === 'connectors.max.public' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET';
    if ($publicMax && in_array($origin, ['https://eftsip.ru', 'https://www.eftsip.ru'], true)) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Vary: Origin');
    }
    if ($origin !== '' && (in_array($origin, crm_config()['allowed_origins'] ?? [], true) || $origin === 'https://calc.eftsip.ru')) {
        header('Access-Control-Allow-Origin: ' . $origin);
        header('Access-Control-Allow-Credentials: true');
        header('Vary: Origin');
    }
    header('Access-Control-Allow-Headers: Content-Type, X-CSRF-Token');
    header('Access-Control-Allow-Methods: GET, POST, PUT, OPTIONS');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'none'");
}

function crm_require_origin(): void {
    $origin = (string)($_SERVER['HTTP_ORIGIN'] ?? '');
    if ($origin !== '' && !in_array($origin, crm_config()['allowed_origins'] ?? [], true) && $origin !== 'https://calc.eftsip.ru') {
        crm_json(['ok' => false, 'code' => 'origin_forbidden', 'message' => 'Источник запроса не разрешён.'], 403);
    }
}

function crm_session_start(): void {
    if (session_status() === PHP_SESSION_ACTIVE) return;
    $config = crm_config();
    session_name('EFTCRMSID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path' => '/',
        'domain' => (string)($config['cookie_domain'] ?? ''),
        'secure' => true,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

function crm_input(int $maxBytes = 1048576): array {
    $length = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
    if ($length > $maxBytes) crm_json(['ok' => false, 'code' => 'payload_too_large', 'message' => 'Слишком большой запрос.'], 413);
    $raw = file_get_contents('php://input');
    $data = json_decode($raw ?: '{}', true);
    if (!is_array($data)) crm_json(['ok' => false, 'code' => 'invalid_json', 'message' => 'Некорректный JSON.'], 400);
    return $data;
}

function crm_uuid(): string {
    $data = random_bytes(16);
    $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
    $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
    return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
}

function crm_text(mixed $value, int $max = 2000): string {
    return mb_substr(trim((string)$value), 0, $max);
}

function crm_required_text(mixed $value, string $label, int $max = 2000): string {
    $text = crm_text($value, $max);
    if ($text === '') crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Заполните: ' . $label], 422);
    return $text;
}

function crm_avatar_key(mixed $value): string {
    $key = (string)$value;
    return preg_match('/^(employee-(0[1-9]|1[0-5])\.jpg|e-[a-f0-9]{24}\.(jpg|png|webp))$/', $key) ? $key : 'employee-01.jpg';
}

function crm_date(mixed $value): string {
    $date = (string)$value;
    $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    if (!$parsed || $parsed->format('Y-m-d') !== $date) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Укажите корректную дату.'], 422);
    return $date;
}

function crm_session_tag(array $row): string {
    return hash_hmac('sha256', $row['password_hash'] . '|' . $row['role'] . '|' . $row['active'], (string)crm_config()['app_secret']);
}

function crm_session_user(): ?array {
    crm_session_start();
    if (empty($_SESSION['user_id']) || empty($_SESSION['auth_tag'])) return null;
    $statement = crm_db()->prepare('SELECT id, username, display_name, password_hash, role, employee_id, active FROM crm_users WHERE id = ? LIMIT 1');
    $statement->execute([(int)$_SESSION['user_id']]);
    $row = $statement->fetch();
    if (!$row || !(int)$row['active'] || !hash_equals(crm_session_tag($row), (string)$_SESSION['auth_tag'])) {
        $_SESSION = [];
        return null;
    }
    return [
        'id' => (int)$row['id'],
        'username' => $row['username'],
        'displayName' => $row['display_name'],
        'role' => $row['role'],
        'employeeId' => $row['employee_id'] ?: null,
    ];
}

function crm_user(): array {
    $user = crm_session_user();
    if (!$user) crm_json(['ok' => false, 'code' => 'authentication_required', 'message' => 'Войдите в CRM.'], 401);
    return $user;
}

function crm_capabilities(string $role): array {
    $matrix = [
        'owner' => ['*'],
        'admin' => ['employees.manage','crews.manage','clients.manage','tasks.manage','attendance.manage','procurement.manage','integrations.manage','notifications.manage','audit.view'],
        'finance' => ['employees.view','attendance.view','finance.view','finance.manage','procurement.view'],
        'manager' => ['employees.view','clients.manage','tasks.manage','attendance.self','procurement.view'],
        'production' => ['employees.view','crews.view','tasks.manage','attendance.manage','procurement.view'],
        'procurement' => ['employees.view','clients.view','tasks.view','procurement.manage'],
        'foreman' => ['employees.view','crews.view','tasks.crew','attendance.self','procurement.view'],
        'employee' => ['tasks.self','attendance.self'],
        'viewer' => ['clients.view','tasks.view'],
    ];
    return $matrix[$role] ?? [];
}

// Keep the legacy short settings row as a fallback until the first successful save.
function crm_communication_texts_table(): void {
    // MySQL DDL implicitly commits even when the table already exists.
    static $ready = false;
    if ($ready) return;
    crm_db()->exec("CREATE TABLE IF NOT EXISTS crm_communication_texts (id TINYINT UNSIGNED PRIMARY KEY, body MEDIUMTEXT NOT NULL, updated_by BIGINT UNSIGNED NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $ready = true;
}

function crm_settings_ensure(): void {
    static $ready = false;
    if ($ready) return;
    crm_db()->exec("CREATE TABLE IF NOT EXISTS crm_settings (setting_key VARCHAR(120) NOT NULL, setting_value VARCHAR(255) NOT NULL, updated_by BIGINT UNSIGNED NULL, updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP, PRIMARY KEY (setting_key)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $exists = crm_db()->prepare('SELECT setting_key FROM crm_settings WHERE setting_key = ?');
    $exists->execute(['attendance_finance_pin_hash']);
    if (!$exists->fetchColumn()) crm_db()->prepare('INSERT INTO crm_settings (setting_key, setting_value) VALUES (?, ?)')->execute(['attendance_finance_pin_hash', password_hash('911', PASSWORD_DEFAULT)]);
    $ready = true;
}

function crm_deletion_configured(): bool {
    crm_settings_ensure();
    $query = crm_db()->prepare('SELECT setting_value FROM crm_settings WHERE setting_key = ?');
    $query->execute(['deletion_password_hash']);
    return (bool)$query->fetchColumn();
}

function crm_deletion_required(): bool { $q=crm_db()->prepare('SELECT setting_value FROM crm_settings WHERE setting_key=?');$q->execute(['deletion_password_required']);return $q->fetchColumn()==='1'; }
function crm_assert_deletion_password(string $password): void {
    if (!crm_deletion_required()) return;
    if ($password === '' && !empty($_SESSION['deletion_unlocked_until']) && (int)$_SESSION['deletion_unlocked_until'] > time() && (int)($_SESSION['deletion_unlocked_user_id'] ?? 0) === (int)($_SESSION['user_id'] ?? 0)) return;
    $attempts = array_values(array_filter((array)($_SESSION['deletion_attempts'] ?? []), static fn($time): bool => is_int($time) && $time > time() - 900));
    if (count($attempts) >= 5) crm_json(['ok'=>false,'code'=>'too_many_attempts','message'=>'Слишком много попыток. Повторите через 15 минут.'], 429);
    $query = crm_db()->prepare('SELECT setting_value FROM crm_settings WHERE setting_key = ?');
    $query->execute(['deletion_password_hash']);
    $hash = (string)$query->fetchColumn();
    if ($hash === '') crm_json(['ok'=>false,'code'=>'deletion_not_configured','message'=>'Сначала задайте пароль удаления в настройках.'], 409);
    if (!password_verify($password, $hash)) {
        $attempts[] = time(); $_SESSION['deletion_attempts'] = $attempts;
        crm_json(['ok'=>false,'code'=>'invalid_deletion_password','message'=>'Неверный пароль удаления.'], 401);
    }
    unset($_SESSION['deletion_attempts']);
    $_SESSION['deletion_unlocked_until'] = time() + 1800;
    $_SESSION['deletion_unlocked_user_id'] = (int)($_SESSION['user_id'] ?? 0);
}

function crm_guard_removed_rows(PDO $db, array $groups, string $password): void {
    $removed = [];
    foreach ($groups as $table => $rows) {
        $submitted = array_fill_keys(array_map(static fn(array $row): string => (string)($row['id'] ?? ''), $rows), true);
        foreach ($db->query("SELECT id FROM {$table}")->fetchAll(PDO::FETCH_COLUMN) as $id) if (!isset($submitted[(string)$id])) $removed[] = $table . ':' . $id;
    }
    if ($removed) {
        crm_assert_deletion_password($password);$snapshot=[];$label='';
        foreach($groups as $table=>$rows) {
            $submitted=array_fill_keys(array_column($rows,'id'),true);
            foreach($db->query("SELECT * FROM {$table}")->fetchAll() as $row) if(!isset($submitted[(string)$row['id']])) {$snapshot[$table][]=$row;if($label==='')$label=(string)($row['display_name'] ?? $row['title'] ?? $row['name'] ?? $row['id']);}
        }
        $bindings=[];
        foreach($snapshot['crm_sites'] ?? [] as $site) {$q=$db->prepare('SELECT id,site_id FROM crm_shared_files WHERE site_id=?');$q->execute([$site['id']]);$bindings=[...$bindings,...$q->fetchAll()];}
        $snapshot['_file_bindings']=$bindings;
        $db->prepare('INSERT INTO crm_recycle_bin (id,domain,label,payload_json,deleted_by) VALUES (?,?,?,?,?)')->execute([crm_uuid(),isset($groups['crm_clients'])?'workspace':'inventory',mb_substr($label,0,250),json_encode($snapshot,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR),(int)($_SESSION['user_id'] ?? 0)]);
    }
}

function crm_column_exists(string $table, string $column): bool {
    $statement = crm_db()->prepare('SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?');
    $statement->execute([$table, $column]);
    return (int)$statement->fetchColumn() > 0;
}

function crm_schema_ensure_v30(): void {
    static $ready = false;
    if ($ready) return;
    crm_settings_ensure();
    $db = crm_db();
    $schema = file_get_contents(__DIR__ . '/schema.sql');
    if ($schema === false) throw new RuntimeException('CRM schema file is unavailable.');
    foreach (preg_split('/;\s*(?:\r?\n|$)/', $schema) ?: [] as $statement) {
        $statement = trim($statement);
        if ($statement !== '') $db->exec($statement);
    }
    $db->exec("CREATE TABLE IF NOT EXISTS crm_orders (
      id CHAR(36) NOT NULL, public_number VARCHAR(32) NOT NULL, site_id CHAR(36) NOT NULL, lead_id CHAR(36) NULL,
      scope TEXT NOT NULL, reference_text VARCHAR(1000) NOT NULL DEFAULT '', approved_by_employee_id CHAR(36) NULL,
      approved_at DATETIME NULL, created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
      updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
      PRIMARY KEY (id), UNIQUE KEY uq_crm_orders_number (public_number), KEY idx_crm_orders_site (site_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $columns = [
        'crm_clients' => ['avito_avatar_url' => "VARCHAR(2048) NOT NULL DEFAULT ''"],
        'crm_leads' => [
            'owner_employee_id' => "CHAR(36) NULL AFTER owner_id",
            'owner_employee_ids_json' => 'JSON NULL AFTER owner_employee_id',
            'source' => "VARCHAR(120) NOT NULL DEFAULT '' AFTER next_action_at",
            'notes' => "TEXT NULL AFTER source",
            'checklist_json' => "JSON NULL AFTER notes",
        ],
        'crm_tasks' => [
            'order_id' => "CHAR(36) NULL AFTER id",
            'construction_stage_id' => "CHAR(36) NULL AFTER crew_id",
            'quantity' => "DECIMAL(12,2) NOT NULL DEFAULT 1 AFTER due_at",
            'completed_quantity' => "DECIMAL(12,2) NOT NULL DEFAULT 0 AFTER quantity",
            'unit_name' => "VARCHAR(80) NOT NULL DEFAULT 'задача' AFTER completed_quantity",
            'block_reason' => "TEXT NULL AFTER unit_name",
            'checklist_json' => "JSON NULL AFTER block_reason",
            'assignee_ids_json' => "JSON NULL AFTER assignee_id",
            'original_due_at' => "DATETIME NULL AFTER checklist_json",
            'reschedule_history_json' => "JSON NULL AFTER original_due_at",
        ],
        'crm_communications' => [
            'task_id' => "CHAR(36) NULL AFTER site_id",
            'activity_type' => "VARCHAR(32) NOT NULL DEFAULT 'note' AFTER task_id",
            'author_employee_id' => "CHAR(36) NULL AFTER author_id",
            'is_read' => "TINYINT(1) NOT NULL DEFAULT 1 AFTER body",
            'is_ignored' => "TINYINT(1) NOT NULL DEFAULT 0 AFTER is_read",
            'attachments_json' => "JSON NULL AFTER is_read",
            'recipient_ids_json' => "JSON NULL AFTER attachments_json",
            'delivery_status' => "ENUM('internal','saved','queued','sent','delivered','error') NOT NULL DEFAULT 'saved' AFTER attachments_json",
            'delivery_error' => "VARCHAR(1000) NOT NULL DEFAULT '' AFTER delivery_status",
        ],
        'crm_sites' => [
            'construction_status' => "ENUM('planning','active','paused','complete') NOT NULL DEFAULT 'planning' AFTER address",
            'manager_employee_id' => "CHAR(36) NULL AFTER construction_status",
            'contract_number' => "VARCHAR(120) NOT NULL DEFAULT '' AFTER manager_employee_id",
            'planned_start' => "DATE NULL AFTER contract_number",
            'planned_finish' => "DATE NULL AFTER planned_start",
            'actual_start' => "DATE NULL AFTER planned_finish",
            'actual_finish' => "DATE NULL AFTER actual_start",
            'construction_notes' => "TEXT NULL AFTER actual_finish",
            'building_brief_json' => "JSON NULL AFTER construction_notes",
        ],
        'crm_chat_members' => [
            'last_delivered_id' => 'BIGINT UNSIGNED NOT NULL DEFAULT 0 AFTER user_id',
        ],
        'crm_notifications' => [
            'push_pending_devices' => 'JSON NULL',
        ],
        'crm_notification_preferences' => [
            'all_lead_messages_enabled' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER message_enabled',
            'all_events_enabled' => 'TINYINT(1) NOT NULL DEFAULT 0 AFTER all_lead_messages_enabled',
        ],
    ];
    $backfillChatDelivery = !crm_column_exists('crm_chat_members', 'last_delivered_id');
    foreach ($columns as $table => $definitions) foreach ($definitions as $column => $definition) {
        if (!crm_column_exists($table, $column)) $db->exec("ALTER TABLE {$table} ADD COLUMN {$column} {$definition}");
    }
    if ($backfillChatDelivery) $db->exec('UPDATE crm_chat_members SET last_delivered_id=last_read_id');
    $channelColumn = $db->query("SELECT COLUMN_TYPE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME='crm_communications' AND COLUMN_NAME='channel'")->fetchColumn();
    if (is_string($channelColumn) && !str_contains($channelColumn, "'avito'")) $db->exec("ALTER TABLE crm_communications MODIFY channel ENUM('note','call','email','telegram','whatsapp','max','avito','system') NOT NULL");
    foreach (['workspace_revision' => '0', 'workspace_initialized' => '0', 'inventory_revision' => '0', 'inventory_initialized' => '0'] as $key => $value) {
        $statement = $db->prepare('INSERT IGNORE INTO crm_settings (setting_key, setting_value) VALUES (?, ?)');
        $statement->execute([$key, $value]);
    }
    $ready = true;
}

function crm_db_datetime(?string $value, bool $withSeconds = false): string {
    if (!$value) return '';
    return str_replace(' ', 'T', substr($value, 0, $withSeconds ? 19 : 16));
}

function crm_public_workspace(): array {
    crm_schema_ensure_v30();
    $db = crm_db();
    $clients = array_map(static fn(array $row): array => [
        'id' => $row['id'], 'name' => $row['display_name'], 'phone' => $row['phone'], 'email' => $row['email'],
        'avitoAvatar' => $row['avito_avatar_url'] ?? '', 'hidden' => !empty($row['hidden_at']), 'source' => $row['source'], 'notes' => $row['notes'], 'createdAt' => crm_db_datetime($row['created_at'], true),
    ], $db->query('SELECT c.id,c.display_name,c.phone,c.email,c.source,c.notes,c.created_at,c.avito_avatar_url,v.hidden_at FROM crm_clients c LEFT JOIN crm_client_visibility v ON v.client_id=c.id ORDER BY c.created_at')->fetchAll());
    $sites = array_map(static fn(array $row): array => [
        'mergedInto' => crm_resolve_site((string)$row['id']) !== (string)$row['id'] ? crm_resolve_site((string)$row['id']) : '', 'id' => $row['id'], 'clientId' => $row['client_id'], 'name' => $row['name'], 'address' => $row['address'],
        'status' => $row['construction_status'], 'managerId' => $row['manager_employee_id'] ?: '', 'contractNumber' => $row['contract_number'],
        'plannedStart' => $row['planned_start'] ?: '', 'plannedFinish' => $row['planned_finish'] ?: '', 'actualStart' => $row['actual_start'] ?: '',
        'actualFinish' => $row['actual_finish'] ?: '', 'notes' => $row['construction_notes'] ?: '',
        'buildingBrief' => json_decode((string)($row['building_brief_json'] ?? '{}'), true) ?: new stdClass(),
    ], $db->query('SELECT id, client_id, name, address, construction_status, manager_employee_id, contract_number, planned_start, planned_finish, actual_start, actual_finish, construction_notes, building_brief_json FROM crm_sites ORDER BY created_at')->fetchAll());
    $constructionStages = array_map(static function (array $row): array {
        $dependencies = json_decode((string)($row['dependency_ids_json'] ?? '[]'), true); $comments = json_decode((string)($row['comments_json'] ?? '[]'), true); $attachments = json_decode((string)($row['attachments_json'] ?? '[]'), true);
        return ['id' => $row['id'], 'siteId' => $row['site_id'], 'title' => $row['title'], 'group' => $row['stage_group'], 'status' => $row['stage_status'], 'progress' => (int)$row['progress'],
          'plannedStart' => $row['planned_start'] ?: '', 'plannedFinish' => $row['planned_finish'] ?: '', 'actualStart' => $row['actual_start'] ?: '', 'actualFinish' => $row['actual_finish'] ?: '',
          'assigneeId' => $row['assignee_id'] ?: '', 'crewId' => $row['crew_id'] ?: '', 'dependencyIds' => is_array($dependencies) ? $dependencies : [], 'notes' => $row['notes'] ?: '',
          'blockReason' => $row['block_reason'] ?: '', 'comments' => is_array($comments) ? $comments : [], 'attachments' => is_array($attachments) ? $attachments : [],
          'createdAt' => crm_db_datetime($row['created_at'], true), 'updatedAt' => crm_db_datetime($row['updated_at'], true)];
    }, $db->query('SELECT * FROM crm_construction_stages ORDER BY planned_start, created_at')->fetchAll());
    $leads = array_map(static fn(array $row): array => [
        'id' => $row['id'], 'siteId' => $row['site_id'], 'status' => $row['status'] === 'in_progress' ? 'working' : $row['status'],
        'ownerId' => $row['owner_employee_id'] ?: '', 'ownerIds' => json_decode((string)($row['owner_employee_ids_json'] ?? '[]'), true) ?: ($row['owner_employee_id'] ? [$row['owner_employee_id']] : []), 'nextAction' => $row['next_action'], 'dueAt' => crm_db_datetime($row['next_action_at']),
        'source' => $row['source'] ?: 'Вручную', 'notes' => $row['notes'] ?: '', 'checklist' => json_decode((string)($row['checklist_json'] ?? '[]'), true) ?: [], 'createdAt' => crm_db_datetime($row['created_at'], true),
    ], $db->query('SELECT id, site_id, status, owner_employee_id, owner_employee_ids_json, next_action, next_action_at, source, notes, checklist_json, created_at FROM crm_leads ORDER BY created_at DESC')->fetchAll());
    $orders = array_map(static fn(array $row): array => [
        'id' => $row['id'], 'number' => $row['public_number'], 'siteId' => $row['site_id'], 'leadId' => $row['lead_id'] ?: '',
        'scope' => $row['scope'], 'reference' => $row['reference_text'], 'approvedBy' => $row['approved_by_employee_id'] ?: '',
        'approvedAt' => crm_db_datetime($row['approved_at'], true), 'createdAt' => crm_db_datetime($row['created_at'], true),
    ], $db->query('SELECT * FROM crm_orders ORDER BY created_at DESC')->fetchAll());
    $questions = [];
    foreach ($db->query('SELECT q.task_id, q.question, q.answer, q.requester_user_id, q.answered_by_user_id, q.asked_at, q.answered_at, requester.display_name AS requester_name, answerer.display_name AS answerer_name FROM crm_task_questions q JOIN crm_users requester ON requester.id=q.requester_user_id LEFT JOIN crm_users answerer ON answerer.id=q.answered_by_user_id')->fetchAll() as $question) $questions[$question['task_id']] = $question;
    $tasks = array_map(static function (array $row) use ($questions): array {
        $checklist = json_decode((string)($row['checklist_json'] ?? '[]'), true);
        $assigneeIds = json_decode((string)($row['assignee_ids_json'] ?? '[]'), true);
        $history = json_decode((string)($row['reschedule_history_json'] ?? '[]'), true);
        $question = $questions[$row['id']] ?? null;
        return [
            'id' => $row['id'], 'orderId' => $row['order_id'] ?: '', 'siteId' => $row['site_id'] ?: '', 'constructionStageId' => $row['construction_stage_id'] ?: '', 'crewId' => $row['crew_id'] ?: '', 'title' => $row['title'], 'description' => $row['description'], 'createdByName' => $row['creator_name'] ?: '',
            'assigneeId' => $row['assignee_id'] ?: '', 'assigneeIds' => is_array($assigneeIds) && $assigneeIds ? $assigneeIds : ($row['assignee_id'] ? [$row['assignee_id']] : []), 'status' => $row['status'], 'priority' => $row['priority'], 'dueAt' => crm_db_datetime($row['due_at']),
            'quantity' => (float)$row['quantity'], 'completedQty' => (float)$row['completed_quantity'], 'unit' => $row['unit_name'],
            'blockReason' => $row['block_reason'] ?: '', 'checklist' => is_array($checklist) ? $checklist : [],
            'createdAt' => crm_db_datetime($row['created_at'], true), 'originalDueAt' => crm_db_datetime($row['original_due_at']),
            'rescheduleHistory' => is_array($history) ? $history : [],
            'question' => $question['question'] ?? '', 'answer' => $question['answer'] ?? '', 'questionAskedAt' => crm_db_datetime($question['asked_at'] ?? null, true),
            'questionRequesterId' => (int)($question['requester_user_id'] ?? 0), 'questionRequesterName' => $question['requester_name'] ?? '',
            'answeredByName' => $question['answerer_name'] ?? '', 'answeredAt' => crm_db_datetime($question['answered_at'] ?? null, true),
        ];
    }, $db->query('SELECT t.*, u.display_name AS creator_name FROM crm_tasks t LEFT JOIN crm_users u ON u.id=t.created_by ORDER BY t.created_at DESC')->fetchAll());
    $logistics = array_map(static fn(array $row): array => [
        'id' => $row['id'], 'number' => $row['public_number'], 'siteId' => $row['site_id'], 'orderId' => $row['order_id'] ?: '',
        'plannedAt' => crm_db_datetime($row['planned_at']), 'deliveryWindow' => $row['delivery_window'], 'vehicle' => $row['vehicle'],
        'driverId' => $row['driver_id'] ?: '', 'status' => $row['status'], 'carrier' => $row['carrier'], 'loadingAddress' => $row['loading_address'],
        'unloadingAddress' => $row['unloading_address'], 'note' => $row['notes'], 'createdAt' => crm_db_datetime($row['created_at'], true), 'updatedAt' => crm_db_datetime($row['updated_at'], true),
    ], $db->query('SELECT * FROM crm_logistics ORDER BY planned_at, created_at')->fetchAll());
    $activities = array_map(static function (array $row): array {
        $attachments = json_decode((string)($row['attachments_json'] ?? '[]'), true);
        $workflow = [];
        foreach (is_array($attachments) ? $attachments : [] as $entry) if (is_array($entry) && ($entry['kind'] ?? '') === 'workflow') $workflow = $entry;
        return ['id' => $row['id'], 'siteId' => $row['site_id'] ? crm_resolve_site((string)$row['site_id']) : '', 'taskId' => $row['task_id'] ?: '', 'type' => $row['activity_type'],
          'channel' => $row['channel'], 'direction' => $row['direction'], 'subject' => $row['subject'] ?: '',
          'externalKey' => $row['external_key'] === $row['id'] ? '' : ($row['external_key'] ?: ''), 'text' => $row['body'],
          'authorId' => $row['author_employee_id'] ?: '', 'authorName' => $row['author_name'] ?: '', 'createdAt' => crm_db_datetime($row['occurred_at'], true),
          'read' => (bool)$row['is_read'], 'ignored' => (bool)($row['is_ignored'] ?? false), 'attachments' => is_array($attachments) ? $attachments : [], 'recipientIds' => json_decode((string)($row['recipient_ids_json'] ?? '[]'), true) ?: [],
          'workflowStatus' => (string)($workflow['status'] ?? ''), 'followUpAt' => (string)($workflow['followUpAt'] ?? ''),
          'deliveryStatus' => $row['delivery_status'] ?? ($row['direction'] === 'internal' ? 'internal' : 'saved'), 'deliveryError' => $row['delivery_error'] ?? ''];
    }, $db->query('SELECT c.*, u.display_name AS author_name FROM crm_communications c LEFT JOIN crm_users u ON u.id=c.author_id ORDER BY c.occurred_at DESC')->fetchAll());
    $settings = $db->query("SELECT setting_key, setting_value FROM crm_settings WHERE setting_key IN ('workspace_revision','workspace_initialized')")->fetchAll(PDO::FETCH_KEY_PAIR);
    return [
        'clients' => $clients, 'sites' => $sites, 'leads' => $leads, 'orders' => $orders, 'tasks' => $tasks, 'activities' => $activities, 'constructionStages' => $constructionStages, 'logistics' => $logistics,
        'workspaceRevision' => (int)($settings['workspace_revision'] ?? 0), 'workspaceInitialized' => ($settings['workspace_initialized'] ?? '0') === '1',
    ];
}

function crm_inventory_lines(mixed $value, array $materialIds): array {
    if (!is_array($value) || !$value || count($value) > 500) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Добавьте позиции документа.'], 422);
    $lines = [];
    $seen = [];
    foreach ($value as $row) {
        if (!is_array($row)) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Проверьте позиции документа.'], 422);
        $itemId = crm_required_text($row['itemId'] ?? '', 'материал', 120);
        if (!isset($materialIds[$itemId]) || isset($seen[$itemId])) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Материал документа не найден или повторяется.'], 422);
        $quantity = (float)($row['quantity'] ?? 0); $price = (float)($row['price'] ?? -1);
        if ($quantity <= 0 || $quantity > 1000000 || $price < 0 || $price > 1000000000) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Проверьте количество и цену.'], 422);
        $seen[$itemId] = true;
        $lines[] = ['itemId' => $itemId, 'name' => crm_required_text($row['name'] ?? '', 'название материала', 300), 'unit' => crm_required_text($row['unit'] ?? '', 'единица', 50), 'quantity' => $quantity, 'price' => round($price, 2)];
    }
    return $lines;
}

function crm_public_inventory(): array {
    crm_schema_ensure_v30();
    $db = crm_db();
    $decode = static function (mixed $value): array { $rows = json_decode((string)$value, true); return is_array($rows) ? $rows : []; };
    $materials = array_map(static fn(array $row): array => [
        'id' => $row['id'], 'name' => $row['name'], 'category' => $row['category'], 'unit' => $row['unit_name'],
        'price' => ((int)$row['price_cents']) / 100, 'tracked' => (bool)$row['tracked'], 'minStock' => (float)$row['min_stock'],
        'source' => $row['source_name'], 'priceNote' => $row['price_note'],
    ], $db->query('SELECT * FROM crm_materials ORDER BY category, name')->fetchAll());
    $suppliers = array_map(static fn(array $row): array => ['id' => $row['id'], 'name' => $row['name'], 'contact' => $row['contact_text'], 'notes' => $row['notes']], $db->query('SELECT * FROM crm_suppliers ORDER BY name')->fetchAll());
    $needs = array_map(static function (array $row) use ($decode): array { return [
        'id' => $row['id'], 'name' => $row['name'], 'kind' => $row['need_kind'], 'destination' => $row['destination'],
        'quantity' => (float)$row['quantity'], 'unit' => $row['unit_name'], 'priority' => $row['priority'], 'status' => $row['need_status'],
        'neededBy' => $row['needed_by'] ?: '', 'requestedBy' => $row['requested_by'], 'links' => $decode($row['links_json']), 'note' => $row['note'],
        'createdAt' => crm_db_datetime($row['created_at'], true), 'updatedAt' => crm_db_datetime($row['updated_at'], true),
    ]; }, $db->query('SELECT * FROM crm_supply_needs ORDER BY created_at DESC')->fetchAll());
    $purchases = array_map(static function (array $row) use ($decode): array { return [
        'id' => $row['id'], 'number' => $row['public_number'], 'date' => $row['purchase_date'], 'dueDate' => $row['due_date'] ?: '',
        'supplierId' => $row['supplier_id'], 'lines' => $decode($row['lines_json']), 'note' => $row['note'], 'createdAt' => crm_db_datetime($row['created_at'], true),
    ]; }, $db->query('SELECT * FROM crm_purchases ORDER BY created_at')->fetchAll());
    $documents = array_map(static function (array $row) use ($decode): array { return [
        'id' => $row['id'], 'number' => $row['public_number'], 'date' => $row['document_date'], 'kind' => $row['document_kind'],
        'target' => $row['target_name'], 'supplierId' => $row['supplier_id'] ?: '', 'purchaseId' => $row['purchase_id'] ?: '', 'orderId' => $row['order_id'] ?: '',
        'reference' => $row['reference_text'], 'note' => $row['note'], 'lines' => $decode($row['lines_json']), 'total' => ((int)$row['total_cents']) / 100,
        'createdAt' => crm_db_datetime($row['created_at'], true),
    ]; }, $db->query('SELECT * FROM crm_stock_documents ORDER BY created_at')->fetchAll());
    $tools = array_map(static fn(array $row): array => [
        'id' => $row['id'], 'name' => $row['name'], 'serial' => $row['inventory_number'], 'home' => $row['home_kind'],
        'price' => ((int)$row['price_cents']) / 100, 'note' => $row['note'], 'holderType' => $row['holder_type'],
        'holderId' => $row['holder_id'] ?: '', 'dueDate' => $row['due_date'] ?: '',
    ], $db->query('SELECT * FROM crm_tools ORDER BY name')->fetchAll());
    $events = array_map(static fn(array $row): array => [
        'id' => $row['id'], 'toolId' => $row['tool_id'], 'toolName' => $row['tool_name'], 'serial' => $row['inventory_number'],
        'kind' => $row['event_kind'], 'holder' => $row['holder_name'], 'date' => $row['event_date'], 'dueDate' => $row['due_date'] ?: '', 'note' => $row['note'],
    ], $db->query('SELECT * FROM crm_tool_events ORDER BY created_at')->fetchAll());
    $settings = $db->query("SELECT setting_key, setting_value FROM crm_settings WHERE setting_key IN ('inventory_revision','inventory_initialized')")->fetchAll(PDO::FETCH_KEY_PAIR);
    return [
        'materials' => $materials, 'suppliers' => $suppliers, 'supplyNeeds' => $needs, 'purchases' => $purchases,
        'stockDocuments' => $documents, 'tools' => $tools, 'toolEvents' => $events,
        'inventoryRevision' => (int)($settings['inventory_revision'] ?? 0), 'inventoryInitialized' => ($settings['inventory_initialized'] ?? '0') === '1',
    ];
}

function crm_inventory_save(array $inventory, array $user, int $baseRevision, string $deletionPassword = ''): array {
    crm_schema_ensure_v30();
    $db = crm_db();
    $materials = crm_workspace_rows($inventory['materials'] ?? null, 'материалы', 20000);
    $suppliers = crm_workspace_rows($inventory['suppliers'] ?? null, 'поставщики', 10000);
    $needs = crm_workspace_rows($inventory['supplyNeeds'] ?? null, 'потребности', 30000);
    $purchases = crm_workspace_rows($inventory['purchases'] ?? null, 'закупки', 30000);
    $documents = crm_workspace_rows($inventory['stockDocuments'] ?? null, 'движения', 50000);
    $tools = crm_workspace_rows($inventory['tools'] ?? null, 'инструмент', 30000);
    $events = crm_workspace_rows($inventory['toolEvents'] ?? null, 'история инструмента', 100000);
    $db->beginTransaction();
    try {
        $lock = $db->prepare("SELECT setting_key, setting_value FROM crm_settings WHERE setting_key IN ('inventory_revision','inventory_initialized') FOR UPDATE");
        $lock->execute(); $settings = $lock->fetchAll(PDO::FETCH_KEY_PAIR); $revision = (int)($settings['inventory_revision'] ?? 0);
        if ($revision !== $baseRevision) { $db->rollBack(); crm_json(['ok' => false, 'code' => 'inventory_conflict', 'message' => 'Склад уже изменил другой сотрудник. Данные обновлены; повторите действие.'], 409); }
        crm_guard_removed_rows($db, ['crm_materials'=>$materials,'crm_suppliers'=>$suppliers,'crm_supply_needs'=>$needs,'crm_purchases'=>$purchases,'crm_stock_documents'=>$documents,'crm_tools'=>$tools,'crm_tool_events'=>$events], $deletionPassword);
        $db->exec('DELETE FROM crm_tool_events'); $db->exec('DELETE FROM crm_tools'); $db->exec('DELETE FROM crm_stock_documents');
        $db->exec('DELETE FROM crm_purchases'); $db->exec('DELETE FROM crm_supply_needs'); $db->exec('DELETE FROM crm_suppliers'); $db->exec('DELETE FROM crm_materials');
        $materialIds = []; $materialTracked = [];
        $insert = $db->prepare('INSERT INTO crm_materials (id,name,category,unit_name,price_cents,tracked,min_stock,source_name,price_note) VALUES (?,?,?,?,?,?,?,?,?)');
        foreach ($materials as $row) {
            $id = crm_required_text($row['id'] ?? '', 'код материала', 120); if (isset($materialIds[$id])) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Код материала повторяется.'], 422);
            $price = (float)($row['price'] ?? -1); $minStock = (float)($row['minStock'] ?? -1); if ($price < 0 || $minStock < 0) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Проверьте цену и минимальный запас.'], 422);
            $materialIds[$id] = true; $materialTracked[$id] = !empty($row['tracked']); $insert->execute([$id, crm_required_text($row['name'] ?? '', 'материал', 300), crm_required_text($row['category'] ?? '', 'категория', 160), crm_required_text($row['unit'] ?? '', 'единица', 50), crm_money_cents($price), $materialTracked[$id] ? 1 : 0, $minStock, crm_text($row['source'] ?? '', 255), crm_text($row['priceNote'] ?? '', 500)]);
        }
        $supplierIds = [];
        $insert = $db->prepare('INSERT INTO crm_suppliers (id,name,contact_text,notes) VALUES (?,?,?,?)');
        foreach ($suppliers as $row) { $id = crm_required_text($row['id'] ?? '', 'идентификатор поставщика', 36); $supplierIds[$id] = true; $insert->execute([$id, crm_required_text($row['name'] ?? '', 'поставщик', 240), crm_text($row['contact'] ?? '', 500), crm_text($row['notes'] ?? '', 10000)]); }
        $insert = $db->prepare('INSERT INTO crm_supply_needs (id,name,need_kind,destination,quantity,unit_name,priority,need_status,needed_by,requested_by,links_json,note,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        foreach ($needs as $row) {
            $kind = in_array($row['kind'] ?? '', ['tool','consumable','equipment','other'], true) ? $row['kind'] : 'other'; $destination = ($row['destination'] ?? '') === 'tp' ? 'tp' : 'production';
            $priority = in_array($row['priority'] ?? '', ['normal','high','urgent'], true) ? $row['priority'] : 'normal'; $status = in_array($row['status'] ?? '', ['requested','approved','ordered','received','rejected','cancelled'], true) ? $row['status'] : 'requested';
            $quantity = (float)($row['quantity'] ?? 0); if ($quantity <= 0 || $quantity > 1000000) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Проверьте количество потребности.'], 422);
            $links = is_array($row['links'] ?? null) ? array_slice(array_values($row['links']), 0, 10) : [];
            foreach ($links as &$link) { $link = crm_text($link, 2000); if (!filter_var($link, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($link, PHP_URL_SCHEME)), ['http','https'], true)) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Проверьте ссылки на товары.'], 422); } unset($link);
            $insert->execute([crm_required_text($row['id'] ?? '', 'идентификатор потребности', 36), crm_required_text($row['name'] ?? '', 'потребность', 300), $kind, $destination, $quantity, crm_required_text($row['unit'] ?? '', 'единица', 50), $priority, $status, empty($row['neededBy']) ? null : crm_date($row['neededBy']), crm_text($row['requestedBy'] ?? '', 200), json_encode($links, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), crm_text($row['note'] ?? '', 10000), crm_sql_datetime($row['createdAt'] ?? '') ?? date('Y-m-d H:i:s')]);
        }
        $purchaseIds = []; $purchaseLines = [];
        $insert = $db->prepare('INSERT INTO crm_purchases (id,public_number,purchase_date,due_date,supplier_id,lines_json,note,created_at) VALUES (?,?,?,?,?,?,?,?)');
        foreach ($purchases as $row) { $id = crm_required_text($row['id'] ?? '', 'идентификатор закупки', 36); $supplierId = crm_required_text($row['supplierId'] ?? '', 'поставщик', 36); if (!isset($supplierIds[$supplierId])) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Поставщик закупки не найден.'], 422); $purchaseIds[$id] = true; $lines = crm_inventory_lines($row['lines'] ?? null, $materialIds); $purchaseLines[$id] = array_column($lines, 'quantity', 'itemId'); $insert->execute([$id, crm_required_text($row['number'] ?? '', 'номер закупки', 40), crm_date($row['date'] ?? ''), empty($row['dueDate']) ? null : crm_date($row['dueDate']), $supplierId, json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), crm_text($row['note'] ?? '', 10000), crm_sql_datetime($row['createdAt'] ?? '') ?? date('Y-m-d H:i:s')]); }
        $insert = $db->prepare('INSERT INTO crm_stock_documents (id,public_number,document_date,document_kind,target_name,supplier_id,purchase_id,order_id,reference_text,note,lines_json,total_cents,created_at) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)');
        $stockLevels = []; $received = [];
        foreach ($documents as $row) {
            $kind = in_array($row['kind'] ?? '', ['receipt','issue','return','writeoff','direct'], true) ? $row['kind'] : ''; if ($kind === '') crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Проверьте вид движения.'], 422);
            $supplierId = crm_text($row['supplierId'] ?? '', 36); $purchaseId = crm_text($row['purchaseId'] ?? '', 36);
            if ($supplierId !== '' && !isset($supplierIds[$supplierId])) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Поставщик движения не найден.'], 422);
            if ($purchaseId !== '' && !isset($purchaseIds[$purchaseId])) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Закупка движения не найдена.'], 422);
            $lines = crm_inventory_lines($row['lines'] ?? null, $materialIds); $total = 0.0;
            foreach ($lines as $line) {
                $itemId = $line['itemId']; $total += $line['quantity'] * $line['price'];
                if ($kind !== 'direct' && empty($materialTracked[$itemId])) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Включите складской учёт для всех позиций движения.'], 422);
                if (in_array($kind, ['receipt','return'], true)) $stockLevels[$itemId] = ($stockLevels[$itemId] ?? 0) + $line['quantity'];
                if (in_array($kind, ['issue','writeoff'], true)) { $stockLevels[$itemId] = ($stockLevels[$itemId] ?? 0) - $line['quantity']; if ($stockLevels[$itemId] < -0.0001) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Расход не может превышать складской остаток.'], 422); }
                if ($purchaseId !== '') { $received[$purchaseId][$itemId] = ($received[$purchaseId][$itemId] ?? 0) + $line['quantity']; if (!isset($purchaseLines[$purchaseId][$itemId]) || $received[$purchaseId][$itemId] > $purchaseLines[$purchaseId][$itemId] + 0.0001) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Поступление превышает количество в закупке.'], 422); }
            }
            $insert->execute([crm_required_text($row['id'] ?? '', 'идентификатор движения', 36), crm_required_text($row['number'] ?? '', 'номер движения', 40), crm_date($row['date'] ?? ''), $kind, crm_required_text($row['target'] ?? '', 'получатель или основание', 500), $supplierId ?: null, $purchaseId ?: null, crm_text($row['orderId'] ?? '', 36) ?: null, crm_text($row['reference'] ?? '', 500), crm_text($row['note'] ?? '', 10000), json_encode($lines, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), crm_money_cents($total), crm_sql_datetime($row['createdAt'] ?? '') ?? date('Y-m-d H:i:s')]);
        }
        $toolIds = [];
        $insert = $db->prepare('INSERT INTO crm_tools (id,name,inventory_number,home_kind,price_cents,note,holder_type,holder_id,due_date) VALUES (?,?,?,?,?,?,?,?,?)');
        foreach ($tools as $row) { $id = crm_required_text($row['id'] ?? '', 'идентификатор инструмента', 36); $toolIds[$id] = true; $holderType = in_array($row['holderType'] ?? '', ['employee','crew'], true) ? $row['holderType'] : ''; $insert->execute([$id, crm_required_text($row['name'] ?? '', 'инструмент', 300), crm_required_text($row['serial'] ?? '', 'инвентарный номер', 120), ($row['home'] ?? '') === 'field' ? 'field' : 'production', crm_money_cents($row['price'] ?? 0), crm_text($row['note'] ?? '', 10000), $holderType, $holderType === '' ? null : crm_text($row['holderId'] ?? '', 36), empty($row['dueDate']) ? null : crm_date($row['dueDate'])]); }
        $insert = $db->prepare('INSERT INTO crm_tool_events (id,tool_id,tool_name,inventory_number,event_kind,holder_name,event_date,due_date,note) VALUES (?,?,?,?,?,?,?,?,?)');
        foreach ($events as $row) { $toolId = crm_required_text($row['toolId'] ?? '', 'инструмент события', 36); if (!isset($toolIds[$toolId])) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Инструмент события не найден.'], 422); $kind = ($row['kind'] ?? '') === 'return' ? 'return' : 'issue'; $insert->execute([crm_required_text($row['id'] ?? '', 'идентификатор события', 36), $toolId, crm_required_text($row['toolName'] ?? '', 'инструмент', 300), crm_required_text($row['serial'] ?? '', 'инвентарный номер', 120), $kind, crm_required_text($row['holder'] ?? '', 'получатель', 240), crm_date($row['date'] ?? ''), empty($row['dueDate']) ? null : crm_date($row['dueDate']), crm_text($row['note'] ?? '', 10000)]); }
        $nextRevision = $revision + 1; $db->prepare("UPDATE crm_settings SET setting_value = ? WHERE setting_key = 'inventory_revision'")->execute([(string)$nextRevision]); $db->prepare("UPDATE crm_settings SET setting_value = '1' WHERE setting_key = 'inventory_initialized'")->execute();
        $db->commit(); crm_audit((int)$user['id'], 'inventory.save', 'inventory', (string)$nextRevision, ['materials' => count($materials), 'documents' => count($documents), 'tools' => count($tools)]); return crm_public_inventory();
    } catch (Throwable $error) { if ($db->inTransaction()) $db->rollBack(); throw $error; }
}

function crm_workspace_for_user(array $user): array {
    $workspace = crm_public_workspace();
    if (crm_can($user, 'integrations.manage')) return array_merge($workspace, ['unassignedMaxAccess' => true]);
    if (crm_can($user, 'clients.view') || crm_can($user, 'clients.manage')) {
        $maxAccess = crm_can_handle_unassigned($user, 'max');
        $taskIds = array_fill_keys(array_column($workspace['tasks'], 'id'), true);
        $workspace['activities'] = array_values(array_filter($workspace['activities'], static fn(array $activity): bool => $activity['siteId'] !== '' || ($activity['taskId'] !== '' && isset($taskIds[$activity['taskId']])) || ($maxAccess && $activity['channel'] === 'max' && $activity['siteId'] === '') || (crm_can_handle_unassigned($user, 'avito') && $activity['channel'] === 'avito' && $activity['siteId'] === '')));
        return array_merge($workspace, ['unassignedMaxAccess' => $maxAccess]);
    }
    $tasks = $workspace['tasks'];
    if (!crm_can($user, 'tasks.manage') && !crm_can($user, 'tasks.view')) {
        $employeeId = (string)($user['employeeId'] ?? '');
        $tasks = array_values(array_filter($tasks, static fn(array $task): bool => $employeeId !== '' && in_array($employeeId, $task['assigneeIds'], true)));
    }
    $taskIds = array_fill_keys(array_column($tasks, 'id'), true);
    $orderIds = array_fill_keys(array_filter(array_column($tasks, 'orderId')), true);
    $orders = array_values(array_filter($workspace['orders'], static fn(array $order): bool => isset($orderIds[$order['id']])));
    $siteIds = array_fill_keys(array_filter(array_column($orders, 'siteId')), true);
    $sites = array_values(array_filter($workspace['sites'], static fn(array $site): bool => isset($siteIds[$site['id']])));
    $clientIds = array_fill_keys(array_column($sites, 'clientId'), true);
    $clients = array_values(array_map(static fn(array $client): array => array_merge($client, ['phone' => '', 'email' => '', 'source' => '', 'notes' => '']), array_filter($workspace['clients'], static fn(array $client): bool => isset($clientIds[$client['id']]))));
    $activities = array_values(array_filter($workspace['activities'], static fn(array $activity): bool => $activity['taskId'] !== '' && isset($taskIds[$activity['taskId']])));
    $constructionStages = array_values(array_filter($workspace['constructionStages'], static fn(array $stage): bool => isset($siteIds[$stage['siteId']])));
    $logistics = array_values(array_filter($workspace['logistics'], static fn(array $route): bool => isset($siteIds[$route['siteId']])));
    return array_merge($workspace, ['clients' => $clients, 'sites' => $sites, 'leads' => [], 'orders' => $orders, 'tasks' => $tasks, 'activities' => $activities, 'constructionStages' => $constructionStages, 'logistics' => $logistics, 'unassignedMaxAccess' => false]);
}

function crm_can_handle_unassigned(array $user, string $channel): bool {
    if (crm_can($user, 'integrations.manage')) return true;
    if ($channel === 'avito') return crm_can($user, 'clients.manage');
    if ($channel !== 'max' || !crm_can($user, 'clients.manage')) return false;
    $config = crm_integration_config('max');
    return in_array((int)$user['id'], array_map('intval', (array)($config['notification_user_ids'] ?? [])), true);
}
function crm_sql_datetime(mixed $value): ?string {
    $text = trim((string)$value);
    if ($text === '') return null;
    try { $date = new DateTimeImmutable($text); }
    catch (Throwable) { crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Проверьте дату и время.'], 422); }
    return $date->format('Y-m-d H:i:s');
}

function crm_workspace_rows(mixed $value, string $label, int $limit = 50000): array {
    if (!is_array($value) || count($value) > $limit) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Некорректный раздел: ' . $label], 422);
    foreach ($value as $row) if (!is_array($row)) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Некорректная запись: ' . $label], 422);
    return $value;
}

function crm_workspace_save(array $workspace, array $user, int $baseRevision, bool $initialize, string $deletionPassword = ''): array {
    crm_schema_ensure_v30();
    $db = crm_db();
    $clients = crm_workspace_rows($workspace['clients'] ?? null, 'клиенты', 20000);
    $sites = crm_workspace_rows($workspace['sites'] ?? null, 'объекты', 30000);
    $leads = crm_workspace_rows($workspace['leads'] ?? null, 'заявки', 30000);
    $orders = crm_workspace_rows($workspace['orders'] ?? null, 'заказы', 30000);
    $tasks = crm_workspace_rows($workspace['tasks'] ?? null, 'задачи', 50000);
    $activities = crm_workspace_rows($workspace['activities'] ?? null, 'история', 100000);
    $constructionStages = crm_workspace_rows($workspace['constructionStages'] ?? [], 'этапы строительства', 50000);
    $logistics = crm_workspace_rows($workspace['logistics'] ?? [], 'логистика', 50000);
    $db->beginTransaction();
    try {
        $lock = $db->prepare("SELECT setting_key, setting_value FROM crm_settings WHERE setting_key IN ('workspace_revision','workspace_initialized') FOR UPDATE");
        $lock->execute();
        $settings = $lock->fetchAll(PDO::FETCH_KEY_PAIR);
        $revision = (int)($settings['workspace_revision'] ?? 0);
        $initialized = ($settings['workspace_initialized'] ?? '0') === '1';
        if ($revision !== $baseRevision) {
            $db->rollBack();
            crm_json(['ok' => false, 'code' => 'workspace_conflict', 'message' => 'Данные уже изменил другой сотрудник. Рабочее пространство обновлено; повторите действие.'], 409);
        }
        if (!crm_can($user, 'integrations.manage')) {
            $privateActivities = array_values(array_filter(crm_public_workspace()['activities'], static fn(array $activity): bool => $activity['siteId'] === ''));
            $activities = array_merge(array_values(array_filter($activities, static fn(array $activity): bool => (string)($activity['siteId'] ?? '') !== '')), $privateActivities);
        }
        crm_guard_removed_rows($db, ['crm_clients'=>$clients,'crm_sites'=>$sites,'crm_leads'=>$leads,'crm_orders'=>$orders,'crm_tasks'=>$tasks,'crm_communications'=>$activities,'crm_construction_stages'=>$constructionStages,'crm_logistics'=>$logistics], $deletionPassword);
        if ($initialize && !$initialized && (int)$db->query('SELECT COUNT(*) FROM crm_employees')->fetchColumn() === 0) {
            $insertEmployee = $db->prepare('INSERT INTO crm_employees (id, full_name, role_name, department, phone, email, avatar_key, attendance_mode, active, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
            foreach (crm_workspace_rows($workspace['employees'] ?? [], 'сотрудники', 5000) as $index => $person) {
                $insertEmployee->execute([
                    crm_required_text($person['id'] ?? '', 'идентификатор сотрудника', 36), crm_required_text($person['name'] ?? '', 'ФИО сотрудника', 200),
                    crm_text($person['role'] ?? '', 120), crm_text($person['department'] ?? '', 120), crm_text($person['phone'] ?? '', 60), crm_text($person['email'] ?? '', 190),
                    crm_avatar_key(basename((string)($person['avatarKey'] ?? $person['avatar'] ?? 'employee-' . str_pad((string)($index % 15 + 1), 2, '0', STR_PAD_LEFT) . '.jpg'))),
                    in_array($person['attendanceMode'] ?? '', ['hours','days'], true) ? $person['attendanceMode'] : 'hours', !array_key_exists('active', $person) || (bool)$person['active'] ? 1 : 0,
                    crm_text($person['notes'] ?? '', 10000),
                ]);
            }
        }
        $employeeIds = array_fill_keys($db->query('SELECT id FROM crm_employees')->fetchAll(PDO::FETCH_COLUMN), true);
        $previousTasks = []; $previousTaskCreators = []; $previousTaskState = [];
        foreach ($db->query('SELECT id, assignee_id, assignee_ids_json, created_by, title, status, due_at FROM crm_tasks')->fetchAll() as $previousTask) {
            $previousIds = json_decode((string)($previousTask['assignee_ids_json'] ?? '[]'), true);
            $previousTasks[$previousTask['id']] = is_array($previousIds) && $previousIds ? $previousIds : ($previousTask['assignee_id'] ? [$previousTask['assignee_id']] : []);
            $previousTaskCreators[$previousTask['id']] = (int)($previousTask['created_by'] ?? 0);
            $previousTaskState[$previousTask['id']] = [$previousTask['title'], $previousTask['status'], $previousTask['due_at']];
        }
        $previousQuestions = []; $previousAnswers = [];
        foreach ($db->query('SELECT task_id, question, answer FROM crm_task_questions')->fetchAll() as $previousQuestion) {
            $previousQuestions[$previousQuestion['task_id']] = (string)$previousQuestion['question'];
            $previousAnswers[$previousQuestion['task_id']] = (string)$previousQuestion['answer'];
        }
        $previousBriefs = $db->query('SELECT id, building_brief_json FROM crm_sites')->fetchAll(PDO::FETCH_KEY_PAIR);
        $submittedSiteIds = array_fill_keys(array_column($sites, 'id'), true);
        $detachFile = $db->prepare('UPDATE crm_shared_files SET site_id=NULL WHERE site_id=?');
        foreach (array_keys($previousBriefs) as $siteId) if (!isset($submittedSiteIds[$siteId])) $detachFile->execute([$siteId]);
        $notificationKeys = [];
        $previousActivityAuthors = $db->query('SELECT id, author_id FROM crm_communications')->fetchAll(PDO::FETCH_KEY_PAIR);
        $db->exec('DELETE FROM crm_communications');
        $db->exec('DELETE FROM crm_tasks');
        $db->exec('DELETE FROM crm_logistics');
        $db->exec('DELETE FROM crm_orders');
        $db->exec('DELETE FROM crm_leads');
        $db->exec('DELETE FROM crm_construction_stages');
        $db->exec('DELETE FROM crm_sites');
        $previousAvatars=$db->query('SELECT id,avito_avatar_url FROM crm_clients')->fetchAll(PDO::FETCH_KEY_PAIR);
        $db->exec('DELETE FROM crm_clients');
        $insertClient = $db->prepare('INSERT INTO crm_clients (id, display_name, phone, email, source, notes, created_by, created_at, avito_avatar_url) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($clients as $row) $insertClient->execute([
            crm_required_text($row['id'] ?? '', 'идентификатор клиента', 36), crm_required_text($row['name'] ?? '', 'клиент', 200), crm_text($row['phone'] ?? '', 60), crm_text($row['email'] ?? '', 190), crm_text($row['source'] ?? '',120), crm_text($row['notes'] ?? '',10000), (int)$user['id'], crm_sql_datetime($row['createdAt'] ?? '') ?? date('Y-m-d H:i:s'), $previousAvatars[$row['id']] ?? '',
        ]);
        $insertSite = $db->prepare('INSERT INTO crm_sites (id, client_id, name, address, construction_status, manager_employee_id, contract_number, planned_start, planned_finish, actual_start, actual_finish, construction_notes, building_brief_json, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($sites as $row) {
            $siteId = crm_required_text($row['id'] ?? '', 'идентификатор объекта', 36);
            $brief = $row['buildingBrief'] ?? null;
            if ($brief !== null && (!is_array($brief) || ($brief !== [] && array_is_list($brief)))) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Параметры постройки имеют неверный формат.'], 422);
            $briefJson = $brief !== null ? json_encode($brief === [] ? new stdClass() : $brief, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) : ($previousBriefs[$siteId] ?? '{}');
            if (strlen($briefJson) > 30000) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Параметры постройки слишком велики.'], 422);
            $insertSite->execute([
            $siteId, crm_required_text($row['clientId'] ?? '', 'клиент объекта', 36), crm_required_text($row['name'] ?? '', 'объект', 220), crm_text($row['address'] ?? '', 500),
            in_array($row['status'] ?? '', ['planning','active','paused','complete'], true) ? $row['status'] : 'planning', isset($employeeIds[crm_text($row['managerId'] ?? '', 36)]) ? crm_text($row['managerId'], 36) : null,
            crm_text($row['contractNumber'] ?? '', 120), ($row['plannedStart'] ?? '') !== '' ? crm_date($row['plannedStart']) : null, ($row['plannedFinish'] ?? '') !== '' ? crm_date($row['plannedFinish']) : null,
            ($row['actualStart'] ?? '') !== '' ? crm_date($row['actualStart']) : null, ($row['actualFinish'] ?? '') !== '' ? crm_date($row['actualFinish']) : null, crm_text($row['notes'] ?? '', 10000), $briefJson, crm_sql_datetime($row['createdAt'] ?? '') ?? date('Y-m-d H:i:s'),
        ]);
        }
        $siteIds = array_fill_keys(array_column($sites, 'id'), true); $crewIds = array_fill_keys($db->query('SELECT id FROM crm_crews')->fetchAll(PDO::FETCH_COLUMN), true);
        $insertStage = $db->prepare('INSERT INTO crm_construction_stages (id, site_id, title, stage_group, stage_status, progress, planned_start, planned_finish, actual_start, actual_finish, assignee_id, crew_id, dependency_ids_json, notes, block_reason, comments_json, attachments_json, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($constructionStages as $row) {
            $siteId = crm_required_text($row['siteId'] ?? '', 'объект этапа', 36); if (!isset($siteIds[$siteId])) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Объект этапа не найден.'], 422);
            $status = in_array($row['status'] ?? '', ['planned','ready','doing','blocked','review','done'], true) ? $row['status'] : 'planned'; $progress = (int)($row['progress'] ?? 0); if ($progress < 0 || $progress > 100) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Проверьте готовность этапа.'], 422);
            $assignee = crm_text($row['assigneeId'] ?? '', 36); $crew = crm_text($row['crewId'] ?? '', 36);
            $insertStage->execute([crm_required_text($row['id'] ?? '', 'идентификатор этапа', 36), $siteId, crm_required_text($row['title'] ?? '', 'название этапа', 250), crm_required_text($row['group'] ?? '', 'раздел этапа', 120), $status, $progress,
              ($row['plannedStart'] ?? '') !== '' ? crm_date($row['plannedStart']) : null, ($row['plannedFinish'] ?? '') !== '' ? crm_date($row['plannedFinish']) : null, ($row['actualStart'] ?? '') !== '' ? crm_date($row['actualStart']) : null, ($row['actualFinish'] ?? '') !== '' ? crm_date($row['actualFinish']) : null,
              isset($employeeIds[$assignee]) ? $assignee : null, isset($crewIds[$crew]) ? $crew : null, json_encode(is_array($row['dependencyIds'] ?? null) ? $row['dependencyIds'] : [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), crm_text($row['notes'] ?? '', 10000), crm_text($row['blockReason'] ?? '', 10000),
              json_encode(is_array($row['comments'] ?? null) ? $row['comments'] : [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), json_encode(is_array($row['attachments'] ?? null) ? $row['attachments'] : [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), crm_sql_datetime($row['createdAt'] ?? '') ?? date('Y-m-d H:i:s'), crm_sql_datetime($row['updatedAt'] ?? '') ?? date('Y-m-d H:i:s')]);
        }
        $insertLead = $db->prepare('INSERT INTO crm_leads (id, site_id, public_number, status, owner_id, owner_employee_id, owner_employee_ids_json, next_action, next_action_at, source, notes, checklist_json, created_at) VALUES (?, ?, ?, ?, NULL, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($leads as $index => $row) {
            $status = (string)($row['status'] ?? 'new'); if ($status === 'working') $status = 'in_progress';
            if (!in_array($status, ['new','in_progress','calculation','offer','approval','contract','won','lost'], true)) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Некорректный этап заявки.'], 422);
            $owners = is_array($row['ownerIds'] ?? null) ? $row['ownerIds'] : [$row['ownerId'] ?? ''];
            $owners = array_values(array_unique(array_filter(array_map(static fn($value) => crm_text($value, 36), $owners), static fn($id) => isset($employeeIds[$id]))));
            if (count($owners) > 20) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'У заявки слишком много ответственных.'], 422);
            $owner = $owners[0] ?? '';
            $id = crm_required_text($row['id'] ?? '', 'идентификатор заявки', 36);
            $leadChecklist = is_array($row['checklist'] ?? null) ? $row['checklist'] : [];
            if (count($leadChecklist) > 200 || array_filter($leadChecklist, static fn($item) => !is_array($item) || empty($item['id']) || !isset($item['title']) || !is_string($item['title']) || !is_bool($item['done'] ?? null))) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Проверьте чек-лист заявки.'], 422);
            $insertLead->execute([$id, crm_required_text($row['siteId'] ?? '', 'объект заявки', 36), 'L-' . substr(hash('sha256', $id), 0, 16), $status, $owner ?: null, json_encode($owners, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), crm_text($row['nextAction'] ?? '', 250), crm_sql_datetime($row['dueAt'] ?? ''), crm_text($row['source'] ?? '', 120), crm_text($row['notes'] ?? '', 10000), json_encode($leadChecklist, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), crm_sql_datetime($row['createdAt'] ?? '') ?? date('Y-m-d H:i:s')]);
        }
        $insertOrder = $db->prepare('INSERT INTO crm_orders (id, public_number, site_id, lead_id, scope, reference_text, approved_by_employee_id, approved_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($orders as $row) {
            $approvedBy = crm_text($row['approvedBy'] ?? '', 36); if (!isset($employeeIds[$approvedBy])) $approvedBy = '';
            $insertOrder->execute([crm_required_text($row['id'] ?? '', 'идентификатор заказа', 36), crm_required_text($row['number'] ?? '', 'номер заказа', 32), crm_required_text($row['siteId'] ?? '', 'объект заказа', 36), crm_text($row['leadId'] ?? '', 36) ?: null, crm_required_text($row['scope'] ?? '', 'комплектация заказа', 10000), crm_text($row['reference'] ?? '', 1000), $approvedBy ?: null, crm_sql_datetime($row['approvedAt'] ?? ''), crm_sql_datetime($row['createdAt'] ?? '') ?? date('Y-m-d H:i:s')]);
        }
        $orderSites = $db->query('SELECT id, site_id FROM crm_orders')->fetchAll(PDO::FETCH_KEY_PAIR);
        $insertRoute = $db->prepare('INSERT INTO crm_logistics (id, public_number, site_id, order_id, planned_at, delivery_window, vehicle, driver_id, status, carrier, loading_address, unloading_address, notes, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($logistics as $row) {
            $siteId = crm_required_text($row['siteId'] ?? '', 'объект рейса', 36); if (!isset($siteIds[$siteId])) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Объект рейса не найден.'], 422);
            $orderId = crm_text($row['orderId'] ?? '', 36); if ($orderId !== '' && (!isset($orderSites[$orderId]) || $orderSites[$orderId] !== $siteId)) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Заказ рейса относится к другому объекту.'], 422);
            $driverId = crm_text($row['driverId'] ?? '', 36); if (!isset($employeeIds[$driverId])) $driverId = '';
            $status = in_array($row['status'] ?? '', ['planned','loading','in_transit','delivered','problem','cancelled'], true) ? $row['status'] : 'planned';
            $insertRoute->execute([crm_required_text($row['id'] ?? '', 'идентификатор рейса', 36), crm_required_text($row['number'] ?? '', 'номер рейса', 32), $siteId, $orderId ?: null, crm_sql_datetime($row['plannedAt'] ?? ''), crm_text($row['deliveryWindow'] ?? '', 120), crm_required_text($row['vehicle'] ?? '', 'машина', 200), $driverId ?: null, $status, crm_text($row['carrier'] ?? '', 200), crm_text($row['loadingAddress'] ?? '', 500), crm_text($row['unloadingAddress'] ?? '', 500), crm_text($row['note'] ?? '', 10000), crm_sql_datetime($row['createdAt'] ?? '') ?? date('Y-m-d H:i:s'), crm_sql_datetime($row['updatedAt'] ?? '') ?? date('Y-m-d H:i:s')]);
        }
        $stageSites = $db->query('SELECT id, site_id FROM crm_construction_stages')->fetchAll(PDO::FETCH_KEY_PAIR);
        $insertTask = $db->prepare('INSERT INTO crm_tasks (id, order_id, title, description, site_id, assignee_id, assignee_ids_json, crew_id, construction_stage_id, status, priority, due_at, quantity, completed_quantity, unit_name, block_reason, checklist_json, original_due_at, reschedule_history_json, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $saveQuestion = $db->prepare("INSERT INTO crm_task_questions (task_id, question, requester_user_id, answer) VALUES (?, ?, ?, '') ON DUPLICATE KEY UPDATE question=VALUES(question), requester_user_id=VALUES(requester_user_id), answer='', answered_by_user_id=NULL, answered_at=NULL, asked_at=NOW()");
        $deleteQuestion = $db->prepare('DELETE FROM crm_task_questions WHERE task_id=?');
        foreach ($tasks as $row) {
            $orderId = crm_text($row['orderId'] ?? '', 36);
            $assigneeIds = array_values(array_unique(array_filter(array_map(static fn($id) => crm_text($id, 36), is_array($row['assigneeIds'] ?? null) ? $row['assigneeIds'] : [$row['assigneeId'] ?? '']))));
            if (count($assigneeIds) > 50 || array_filter($assigneeIds, static fn($id) => !isset($employeeIds[$id]))) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Исполнитель не найден.'], 422);
            $assignee = $assigneeIds[0] ?? '';
            $siteId = crm_text($row['siteId'] ?? '', 36) ?: ($orderSites[$orderId] ?? ''); if (!isset($siteIds[$siteId])) $siteId = '';
            $crewId = crm_text($row['crewId'] ?? '', 36); if (!isset($crewIds[$crewId])) $crewId = '';
            $stageId = crm_text($row['constructionStageId'] ?? '', 36); if (!isset($stageSites[$stageId]) || $stageSites[$stageId] !== $siteId) $stageId = '';
            $status = in_array($row['status'] ?? '', ['planned','doing','review','blocked','done'], true) ? $row['status'] : 'planned';
            $priority = ($row['priority'] ?? '') === 'high' ? 'high' : 'normal';
            $taskId = crm_required_text($row['id'] ?? '', 'идентификатор задачи', 36);
            $question = array_key_exists('question', $row) ? crm_text($row['question'], 5000) : ($previousQuestions[$taskId] ?? '');
            if ($question !== '' && $assignee === '') crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Назначьте исполнителя для вопроса.'], 422);
            if ($question !== '' && $status === 'done' && ($question !== ($previousQuestions[$taskId] ?? '') || ($previousAnswers[$taskId] ?? '') === '')) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Сначала дождитесь ответа на вопрос.'], 422);
            $quantity = (float)($row['quantity'] ?? 1); $completed = (float)($row['completedQty'] ?? 0);
            if ($quantity <= 0 || $completed < 0 || $completed > $quantity) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Проверьте объём задания.'], 422);
            $insertTask->execute([$taskId, $orderId ?: null, crm_required_text($row['title'] ?? '', 'название задачи', 250), crm_text($row['description'] ?? '', 20000), $siteId ?: null, $assignee ?: null, json_encode($assigneeIds, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $crewId ?: null, $stageId ?: null, $status, $priority, crm_sql_datetime($row['dueAt'] ?? ''), $quantity, $completed, crm_required_text($row['unit'] ?? 'задача', 'единица', 80), crm_text($row['blockReason'] ?? '', 10000), json_encode(is_array($row['checklist'] ?? null) ? $row['checklist'] : [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), crm_sql_datetime($row['originalDueAt'] ?? ''), json_encode(is_array($row['rescheduleHistory'] ?? null) ? $row['rescheduleHistory'] : [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), ($previousTaskCreators[$taskId] ?? 0) ?: (int)$user['id'], crm_sql_datetime($row['createdAt'] ?? '') ?? date('Y-m-d H:i:s')]);
            $questionChanged = $question !== ($previousQuestions[$taskId] ?? '');
            if ($questionChanged) {
                if ($question === '') $deleteQuestion->execute([$taskId]);
                else $saveQuestion->execute([$taskId, $question, (int)$user['id']]);
            }
            if (!$initialize) foreach ($assigneeIds as $recipientId) if ($recipientId !== (string)($user['employeeId'] ?? '') && (!in_array($recipientId, $previousTasks[$taskId] ?? [], true) || $questionChanged && $question !== '')) {
                crm_push_emit_for_employee($recipientId, 'task', $question !== '' ? 'Вам задан вопрос' : 'Вам назначена задача', $question !== '' ? $question : crm_text($row['title'] ?? '', 250), '#task/' . $taskId, 'task:all:' . ($revision + 1) . ':' . $taskId);
            }
            $nextTaskState = [crm_text($row['title'] ?? '', 250), $status, crm_sql_datetime($row['dueAt'] ?? '')];
            if (!$initialize && (!isset($previousTaskState[$taskId]) || $previousTaskState[$taskId] !== $nextTaskState || ($previousTasks[$taskId] ?? []) !== $assigneeIds || $questionChanged)) {
                crm_push_emit_all('task', isset($previousTaskState[$taskId]) ? 'Задача изменена' : 'Новая задача', $nextTaskState[0], '#task/' . $taskId, 'task:all:' . ($revision + 1) . ':' . $taskId, (int)$user['id']);
            }
        }
        $db->exec('DELETE q FROM crm_task_questions q LEFT JOIN crm_tasks t ON t.id=q.task_id WHERE t.id IS NULL');
        $insertActivity = $db->prepare('INSERT INTO crm_communications (id, site_id, task_id, activity_type, channel, direction, external_key, subject, body, is_read, is_ignored, attachments_json, recipient_ids_json, delivery_status, delivery_error, occurred_at, author_id, author_employee_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($activities as $row) {
            $type = in_array($row['type'] ?? '', ['note','call','meeting','email','message','system'], true) ? $row['type'] : 'note';
            $channel = in_array($row['channel'] ?? '', ['note','call','email','telegram','whatsapp','max','avito','system'], true) ? $row['channel'] : (in_array($type, ['note','call','email','system'], true) ? $type : 'note');
            $direction = in_array($row['direction'] ?? '', ['internal','incoming','outgoing'], true) ? $row['direction'] : 'internal';
            $author = crm_text($row['authorId'] ?? '', 36); if (!isset($employeeIds[$author])) $author = $user['employeeId'] && isset($employeeIds[$user['employeeId']]) ? (string)$user['employeeId'] : '';
            $activityId = crm_required_text($row['id'] ?? '', 'идентификатор записи', 36);
            $externalKey = crm_text($row['externalKey'] ?? '', 255) ?: $activityId;
            $attachments = is_array($row['attachments'] ?? null) ? $row['attachments'] : [];
            $recipients = array_values(array_unique(array_filter(array_map(static fn($id) => crm_text($id, 36), is_array($row['recipientIds'] ?? null) ? $row['recipientIds'] : []))));
            if (count($recipients) > 50 || array_filter($recipients, static fn($id) => !isset($employeeIds[$id]))) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Получатель сообщения не найден.'], 422);
            $delivery = in_array($row['deliveryStatus'] ?? '', ['internal','saved','queued','sent','delivered','error'], true) ? $row['deliveryStatus'] : ($direction === 'internal' ? 'internal' : 'saved');
            // External messages have a NULL author. Saving the workspace must
            // neither attribute them to the editor nor replay connector alerts.
            $knownActivity = array_key_exists($activityId, $previousActivityAuthors);
            $authorId = $knownActivity ? $previousActivityAuthors[$activityId] : (int)$user['id'];
            if ($knownActivity && $authorId === null && empty($row['authorId'])) $author = '';
            $insertActivity->execute([$activityId, crm_text($row['siteId'] ?? '', 36) ?: null, crm_text($row['taskId'] ?? '', 36) ?: null, $type, $channel, $direction, $externalKey, crm_text($row['subject'] ?? '', 500), crm_required_text($row['text'] ?? '', 'текст записи', 20000), empty($row['read']) ? 0 : 1, !empty($row['ignored']) ? 1 : 0, json_encode($attachments, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), json_encode($recipients, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $delivery, crm_text($row['deliveryError'] ?? '', 1000), crm_sql_datetime($row['createdAt'] ?? '') ?? date('Y-m-d H:i:s'), $authorId, $author ?: null]);
            if (!$knownActivity && !$initialize && $type !== 'system' && $direction === 'internal') {
                if (empty($row['taskId']) && !empty($row['siteId'])) {
                    $notificationKeys[] = 'lead-message:' . $activityId;
                    $title = ($user['displayName'] ?? 'Сотрудник') . ' · Сообщение по заявке';
                    crm_push_notify_lead_activity((string)$row['siteId'], $activityId, $title, (string)$row['text'], $recipients, (int)$user['id']);
                } else foreach ($recipients as $recipientId) if ($recipientId !== (string)($user['employeeId'] ?? '')) {
                    crm_push_emit_for_employee($recipientId, 'message', 'Новый комментарий к задаче', crm_text($row['text'] ?? '', 300), '#task/' . $row['taskId'], 'activity:all:' . $activityId);
                }
                if (!empty($row['taskId'])) $notificationKeys[] = 'activity:all:' . $activityId;
                if (!empty($row['taskId'])) crm_push_emit_all('message', 'Новая запись по задаче', crm_text($row['text'] ?? '', 300), '#task/' . $row['taskId'], 'activity:all:' . $activityId, (int)$user['id']);
            }
        }
        $nextRevision = $revision + 1;
        $db->prepare("UPDATE crm_settings SET setting_value = ? WHERE setting_key = 'workspace_revision'")->execute([(string)$nextRevision]);
        $db->prepare("UPDATE crm_settings SET setting_value = '1' WHERE setting_key = 'workspace_initialized'")->execute();
        $db->commit();
        crm_audit((int)$user['id'], $initialize && !$initialized ? 'workspace.initialize' : 'workspace.save', 'workspace', (string)$nextRevision, ['clients' => count($clients), 'tasks' => count($tasks)]);
        try { foreach ($notificationKeys as $key) crm_push_dispatch(50, $key); } catch (Throwable $error) { error_log('EFT CRM push dispatch failed: ' . $error->getMessage()); }
        return crm_public_workspace();
    } catch (Throwable $error) {
        if ($db->inTransaction()) $db->rollBack();
        throw $error;
    }
}

function crm_finance_unlocked(): bool {
    crm_session_start();
    return !empty($_SESSION['finance_unlocked']);
}

function crm_require_finance_unlocked(): void {
    if (!crm_finance_unlocked()) crm_json(['ok' => false, 'code' => 'finance_locked', 'message' => 'Сначала откройте финансовую часть паролем.'], 403);
}

function crm_public_user(array $row): array {
    return ['id' => (int)$row['id'], 'username' => $row['username'], 'displayName' => $row['display_name'], 'role' => $row['role'], 'employeeId' => $row['employee_id'] ?: '', 'active' => (bool)$row['active'], 'lastLoginAt' => $row['last_login_at']];
}

function crm_can(array $user, string $capability): bool {
    $capabilities = crm_capabilities((string)$user['role']);
    return in_array('*', $capabilities, true) || in_array($capability, $capabilities, true);
}

function crm_require_capability(string $capability): array {
    $user = crm_user();
    if (!crm_can($user, $capability)) crm_json(['ok' => false, 'code' => 'forbidden', 'message' => 'Недостаточно прав.'], 403);
    return $user;
}

function crm_store_private_integration(string $channel, array $settings): void {
    if (!in_array($channel, ['mail', 'telegram', 'max', 'avito', 'assistant'], true)) throw new InvalidArgumentException('Unsupported integration');
    $path = __DIR__ . '/' . $channel . '.local.php';
    $temporary = tempnam(__DIR__, '.eft-' . $channel . '-');
    if ($temporary === false) throw new RuntimeException('Не удалось подготовить настройки подключения.');
    try {
        if (file_put_contents($temporary, "<?php\ndeclare(strict_types=1);\nreturn " . var_export($settings, true) . ";\n", LOCK_EX) === false || !chmod($temporary, 0600) || !rename($temporary, $path)) {
            throw new RuntimeException('Не удалось сохранить настройки подключения.');
        }
    } finally { if (is_file($temporary)) unlink($temporary); }
}

function crm_integration_config(string $channel): array {
    if (in_array($channel, ['mail', 'telegram', 'max', 'avito', 'assistant'], true)) {
        $privateFile = __DIR__ . '/' . $channel . '.local.php';
        if (is_file($privateFile)) {
            $private = require $privateFile;
            if (is_array($private)) return $private;
        }
    }
    $all = crm_config()['integrations'] ?? [];
    return is_array($all) && is_array($all[$channel] ?? null) ? $all[$channel] : [];
}

function crm_connector_statuses(): array {
    $definitions = [
        'email' => ['config' => 'mail', 'name' => 'Почта'],
        'telegram' => ['config' => 'telegram', 'name' => 'Telegram'],
        'whatsapp' => ['config' => 'whatsapp', 'name' => 'WhatsApp'],
        'max' => ['config' => 'max', 'name' => 'MAX'],
        'avito' => ['config' => 'avito', 'name' => 'Авито'],
    ];
    $result = [];
    foreach ($definitions as $id => $definition) {
        $config = crm_integration_config($definition['config']);
        $enabled = !empty($config['enabled']);
        $ready = match ($id) {
            'email' => $enabled && filter_var((string)($config['from'] ?? ''), FILTER_VALIDATE_EMAIL) && (
                (string)($config['smtp_host'] ?? '') === '' ||
                ((string)($config['smtp_user'] ?? '') !== '' && (string)($config['smtp_password'] ?? '') !== '')
            ),
            'telegram' => $enabled && (string)($config['bot_token'] ?? '') !== '',
            'whatsapp' => $enabled && (string)($config['access_token'] ?? '') !== '' && (string)($config['phone_number_id'] ?? '') !== '' && preg_match('/^v\d+\.\d+$/', (string)($config['api_version'] ?? '')),
            'max' => $enabled && (string)($config['bot_token'] ?? '') !== '',
            'avito' => $enabled && (string)($config['client_id'] ?? '') !== '' && (string)($config['client_secret'] ?? '') !== '' && preg_match('/^\d{1,20}$/', (string)($config['account_id'] ?? '')),
        };
        $detail = $ready ? ($id === 'email' && (string)($config['imap_host'] ?? '') !== '' && (string)($config['imap_password'] ?? '') !== '' ? 'Отправка и приём настроены' : (in_array($id, ['telegram', 'max'], true) ? 'Бот' . ((string)($config['bot_username'] ?? '') !== '' ? ' @' . (string)$config['bot_username'] : '') . ' подключён' : 'Отправка настроена')) : ($enabled ? 'Не хватает параметров' : 'Ожидает настройки');
        if ($id === 'max' && $ready) $detail = 'Токен сохранён · привязано диалогов: ' . count((array)($config['site_chat_ids'] ?? []));
        $linkedSites = in_array($id,['telegram','max','avito'],true) ? array_keys((array)($config['site_chat_ids'] ?? [])) : [];
        if (in_array($id,['max','avito'],true)) { $q=crm_db()->prepare('SELECT DISTINCT site_id FROM crm_communications WHERE channel=? AND site_id IS NOT NULL');$q->execute([$id]);$linkedSites=array_values(array_unique([...$linkedSites,...$q->fetchAll(PDO::FETCH_COLUMN)])); }
        if ($id === 'avito' && $ready) {
            $detail = 'Профиль '.$config['account_id'].' · объектов с перепиской '.count($linkedSites);
            $status = crm_db()->prepare('SELECT setting_value FROM crm_settings WHERE setting_key=?');
            foreach (['cron'=>'По расписанию','webhook'=>'Событие Авито'] as $source=>$label) {
                $status->execute(['avito_sync_'.$source.'_'.$config['account_id']]);
                $entry = json_decode((string)$status->fetchColumn(),true);
                $detail .= ' · '.$label.' — ';
                if (empty($entry['time'])) { $detail .= 'нет данных'; continue; }
                $detail .= date('d.m H:i',(int)$entry['time']);
                if (empty($entry['ok'])) $detail .= ' (ошибка)';
                elseif (!empty($entry['skipped'])) $detail .= ' (пропущено '.(int)$entry['skipped'].')';
            }
        }
        $result[] = ['id' => $id, 'name' => $definition['name'], 'status' => $ready ? 'active' : ($enabled ? 'error' : 'pending'), 'detail' => $detail,
            'linkedSiteIds' => $linkedSites];
    }
    return $result;
}

function crm_http_json(string $url, array $payload, array $headers = []): array {
    if (!function_exists('curl_init')) throw new RuntimeException('На сервере недоступен модуль cURL.');
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers), CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]);
    $raw = curl_exec($curl); $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE); $error = curl_error($curl); curl_close($curl);
    if ($raw === false || $error !== '') throw new RuntimeException('Канал не ответил: ' . $error);
    $data = json_decode((string)$raw, true);
    if ($status < 200 || $status >= 300) throw new RuntimeException((string)($data['code'] ?? $data['error']['message'] ?? $data['description'] ?? 'Ошибка внешнего канала'));
    return is_array($data) ? $data : [];
}

function crm_http_get_json(string $url, array $headers = []): array {
    if (!function_exists('curl_init')) throw new RuntimeException('На сервере недоступен модуль cURL.');
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 20, CURLOPT_HTTPHEADER => $headers]);
    $raw = curl_exec($curl); $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE); $error = curl_error($curl); curl_close($curl);
    if ($raw === false || $error !== '') throw new RuntimeException('Канал не ответил: ' . $error);
    $data = json_decode((string)$raw, true);
    if ($status < 200 || $status >= 300) throw new RuntimeException((string)($data['message'] ?? 'Ошибка внешнего канала'));
    return is_array($data) ? $data : [];
}

function crm_http_multipart(string $url, array $payload): array {
    if (!function_exists('curl_init')) throw new RuntimeException('На сервере недоступен модуль cURL.');
    $curl=curl_init($url); curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>40,CURLOPT_POSTFIELDS=>$payload]);
    $raw=curl_exec($curl);$status=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);$error=curl_error($curl);curl_close($curl);$data=json_decode((string)$raw,true);
    if($raw===false||$error!==''||$status<200||$status>=300){$message=(string)($data['description']??$error);throw new RuntimeException($message!==''?$message:'Ошибка отправки файла');}
    return is_array($data)?$data:[];
}

function crm_max_upload_attachment(string $token, array $file): array {
    $image = str_starts_with((string)$file['mime'], 'image/');
    $type = $image ? 'image' : 'file';
    $upload = crm_http_json('https://platform-api2.max.ru/uploads?type=' . $type, [], ['Authorization: ' . $token]);
    $url = (string)($upload['url'] ?? '');
    $host = strtolower((string)parse_url($url, PHP_URL_HOST));
    if (!str_starts_with($url, 'https://') || !preg_match('/(?:^|\.)(?:oneme\.ru|okcdn\.ru)$/', $host)) throw new RuntimeException('MAX вернул некорректную ссылку для загрузки файла.');
    $curl = curl_init($url);
    curl_setopt_array($curl, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_HTTPHEADER => ['Authorization: ' . $token], CURLOPT_POSTFIELDS => ['data' => new CURLFile((string)$file['path'], (string)$file['mime'], (string)$file['name'])]]);
    $raw = curl_exec($curl); $status = (int)curl_getinfo($curl, CURLINFO_RESPONSE_CODE); $error = curl_error($curl); curl_close($curl);
    if ($raw === false || $status < 200 || $status >= 300) throw new RuntimeException('MAX не принял файл: ' . ($error ?: (string)$status));
    $result = json_decode((string)$raw, true);
    $mediaToken = (string)($result['token'] ?? $upload['token'] ?? '');
    if ($image && $mediaToken === '') foreach ((array)($result['photos'] ?? []) as $photo) if (is_array($photo) && (string)($photo['token'] ?? '') !== '') { $mediaToken = (string)$photo['token']; break; }
    if ($mediaToken === '') throw new RuntimeException('MAX не вернул токен загруженного файла.');
    return ['type' => $type, 'payload' => ['token' => $mediaToken]];
}

function crm_communication_store_uploads(?array $files): array {
    $items = []; $dispatchFiles = [];
    if (!is_array($files) || !is_array($files['name'] ?? null)) return [$items, $dispatchFiles];
    if (count($files['name']) > 8) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'К сообщению можно приложить не больше 8 файлов.'], 422);
    $allowed = ['image/jpeg'=>'jpg','image/png'=>'png','image/webp'=>'webp','application/pdf'=>'pdf','text/plain'=>'txt','application/zip'=>'zip','application/vnd.openxmlformats-officedocument.wordprocessingml.document'=>'docx','application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'=>'xlsx'];
    $total = 0; $directory = dirname(__DIR__) . '/uploads/communications';
    if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) throw new RuntimeException('Cannot create communication upload directory');
    foreach ($files['name'] as $index => $originalName) {
        if ((int)($files['error'][$index] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) crm_json(['ok' => false, 'code' => 'upload_failed', 'message' => 'Один из файлов не удалось загрузить.'], 422);
        $size = (int)($files['size'][$index] ?? 0); $total += $size;
        if ($size < 1 || $size > 10*1024*1024 || $total > 25*1024*1024) crm_json(['ok' => false, 'code' => 'payload_too_large', 'message' => 'Один файл — до 10 МБ, все вложения — до 25 МБ.'], 413);
        $temporary = (string)($files['tmp_name'][$index] ?? '');
        if (!is_uploaded_file($temporary)) crm_json(['ok' => false, 'code' => 'upload_failed', 'message' => 'Файл не прошёл проверку загрузки.'], 422);
        $mime = (new finfo(FILEINFO_MIME_TYPE))->file($temporary);
        if (!isset($allowed[$mime])) crm_json(['ok' => false, 'code' => 'invalid_file_type', 'message' => 'Разрешены изображения, PDF, TXT, ZIP, DOCX и XLSX.'], 422);
        $key = 'm-' . bin2hex(random_bytes(16)) . '.' . $allowed[$mime];
        if (!move_uploaded_file($temporary, $directory . '/' . $key)) throw new RuntimeException('Cannot store communication attachment');
        $safeName = crm_text($originalName, 220); $storedPath = $directory . '/' . $key;
        $items[] = ['key'=>$key,'name'=>$safeName,'mime'=>$mime,'size'=>$size,'url'=>'/api/api.php?action=communications.file&key='.rawurlencode($key)];
        $dispatchFiles[] = ['path'=>$storedPath,'name'=>$safeName,'mime'=>$mime,'size'=>$size];
    }
    return [$items, $dispatchFiles];
}

function crm_max_send_message(string $token, string $chatId, string $body, array $files = []): array {
    $url = 'https://platform-api2.max.ru/messages?chat_id=' . rawurlencode($chatId);
    $last = [];
    if ($body !== '') foreach (mb_str_split($body, 4000) as $part) $last = crm_http_json($url, ['text' => $part, 'notify' => true], ['Authorization: ' . $token]);
    foreach ($files as $file) {
        $attachment = crm_max_upload_attachment($token, $file);
        for ($attempt = 0; $attempt < 4; $attempt++) {
            try { $last = crm_http_json($url, ['attachments' => [$attachment], 'notify' => true], ['Authorization: ' . $token]); break; }
            catch (RuntimeException $error) {
                if ($attempt === 3 || !str_contains($error->getMessage(), 'attachment.not.ready')) throw $error;
                usleep((int)(500000 * ($attempt + 1)));
            }
        }
    }
    return ['status' => 'sent', 'externalKey' => 'max-' . (string)($last['message']['body']['mid'] ?? '')];
}

function crm_dispatch_message(string $channel, string $siteId, string $recipientEmail, string $recipientPhone, string $subject, string $body, array $files = [], string $maxChatId = '', string $avitoChatId = ''): array {
    if (in_array($channel, ['note','call'], true)) return ['status' => 'internal', 'externalKey' => ''];
    if ($channel === 'email') {
        $config = crm_integration_config('mail');
        if (empty($config['enabled']) || ($config['from'] ?? '') === '') return ['status' => 'saved', 'externalKey' => ''];
        if ($recipientEmail === '') throw new RuntimeException('У клиента не указана электронная почта.');
        if ((string)($config['smtp_host'] ?? '') !== '') {
            crm_mail_send_smtp($config, $recipientEmail, $subject, $body, $files);
            return ['status' => 'sent', 'externalKey' => 'smtp-' . bin2hex(random_bytes(12))];
        }
        $from = str_replace(["\r","\n"], '', (string)$config['from']); $sender = str_replace(["\r","\n"], '', (string)($config['sender_name'] ?? 'ЭФТ'));
        $encodedSubject = '=?UTF-8?B?' . base64_encode($subject !== '' ? $subject : 'Сообщение от ЭФТ') . '?=';
        $headers = "MIME-Version: 1.0\r\nFrom: {$sender} <{$from}>\r\nReply-To: {$from}"; $mailBody=$body;
        if ($files) {
            $boundary='eft-'.bin2hex(random_bytes(12));$headers.="\r\nContent-Type: multipart/mixed; boundary=\"{$boundary}\"";
            $mailBody="--{$boundary}\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n{$body}\r\n";
            foreach($files as $file){$name=str_replace(["\r","\n",'"'],'',(string)$file['name']);$content=chunk_split(base64_encode((string)file_get_contents((string)$file['path'])));$mailBody.="--{$boundary}\r\nContent-Type: {$file['mime']}; name=\"{$name}\"\r\nContent-Disposition: attachment; filename=\"{$name}\"\r\nContent-Transfer-Encoding: base64\r\n\r\n{$content}\r\n";}$mailBody.="--{$boundary}--\r\n";
        } else $headers.="\r\nContent-Type: text/plain; charset=UTF-8";
        if (!mail($recipientEmail, $encodedSubject, $mailBody, $headers)) throw new RuntimeException('Почтовый сервер не принял письмо.');
        return ['status' => 'sent', 'externalKey' => 'mail-' . bin2hex(random_bytes(8))];
    }
    if ($channel === 'telegram') {
        $config = crm_integration_config('telegram'); $token = (string)($config['bot_token'] ?? ''); $map = is_array($config['site_chat_ids'] ?? null) ? $config['site_chat_ids'] : []; $chatId = (string)($map[$siteId] ?? '');
        if (empty($config['enabled']) || $token === '') return ['status' => 'saved', 'externalKey' => ''];
        if ($chatId === '') throw new RuntimeException('Для объекта не указан Telegram chat ID.');
        if(!preg_match('/^\d+:[A-Za-z0-9_-]+$/',$token)) throw new RuntimeException('Некорректный токен Telegram.');
        $result = $body !== '' ? crm_http_json('https://api.telegram.org/bot' . $token . '/sendMessage', ['chat_id' => $chatId, 'text' => $body]) : [];
        foreach($files as $file) $result = crm_http_multipart('https://api.telegram.org/bot'.$token.'/sendDocument',['chat_id'=>$chatId,'document'=>new CURLFile((string)$file['path'],(string)$file['mime'],(string)$file['name'])]);
        return ['status' => 'sent', 'externalKey' => 'tg-' . (string)($result['result']['message_id'] ?? '')];
    }
    if ($channel === 'whatsapp') {
        if ($files) throw new RuntimeException('Отправка файлов в WhatsApp пока не подключена.');
        $config = crm_integration_config('whatsapp'); $token = (string)($config['access_token'] ?? ''); $phoneId = (string)($config['phone_number_id'] ?? '');
        if (empty($config['enabled']) || $token === '' || $phoneId === '') return ['status' => 'saved', 'externalKey' => ''];
        $to = preg_replace('/\D+/', '', $recipientPhone); if ($to === '') throw new RuntimeException('У клиента не указан телефон для WhatsApp.');
        $version = (string)($config['api_version'] ?? ''); if(!preg_match('/^v\d+\.\d+$/',$version)) throw new RuntimeException('Укажите актуальную версию WhatsApp Graph API.');
        $result = crm_http_json("https://graph.facebook.com/{$version}/" . rawurlencode($phoneId) . '/messages', ['messaging_product' => 'whatsapp', 'recipient_type' => 'individual', 'to' => $to, 'type' => 'text', 'text' => ['preview_url' => false, 'body' => $body]], ['Authorization: Bearer ' . $token]);
        return ['status' => 'sent', 'externalKey' => (string)($result['messages'][0]['id'] ?? '')];
    }
    if ($channel === 'max') {
        $config=crm_integration_config('max');$token=(string)($config['bot_token']??'');$map=is_array($config['site_chat_ids']??null)?$config['site_chat_ids']:[];$chatId=$maxChatId!==''?$maxChatId:((string)($map[$siteId]??'') ?: crm_external_chat_for_site('max',$siteId));
        if(empty($config['enabled'])||$token==='') return ['status'=>'saved','externalKey'=>''];
        if($chatId===''||!preg_match('/^-?\d+$/',$chatId)) throw new RuntimeException('Для объекта не указан MAX chat ID.');
        return crm_max_send_message($token, $chatId, $body, $files);
    }
    if ($channel === 'avito') {
        $config=crm_integration_config('avito');
        if (empty($config['enabled'])) throw new RuntimeException('Сначала подключите Авито в настройках общения.');
        $chatId=$avitoChatId!==''?$avitoChatId:((string)($config['site_chat_ids'][$siteId] ?? '') ?: crm_external_chat_for_site('avito',$siteId));
        if ($chatId==='') throw new RuntimeException('У объекта нет привязанного диалога Авито.');
        return crm_avito_delivery(crm_avito_send($config,$chatId,$body,$files));
    }
    return ['status' => 'saved', 'externalKey' => ''];
}

function crm_csrf(): void {
    crm_session_start();
    $expected = (string)($_SESSION['csrf'] ?? '');
    $received = (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    if ($expected === '' || !hash_equals($expected, $received)) crm_json(['ok' => false, 'code' => 'csrf_failed', 'message' => 'Сессия изменилась. Повторите действие.'], 419);
}

function crm_audit(?int $userId, string $action, string $entityType, string $entityId = '', array $details = []): void {
    $statement = crm_db()->prepare('INSERT INTO crm_audit_log (user_id, action_name, entity_type, entity_id, details_json) VALUES (?, ?, ?, ?, ?)');
    $statement->execute([$userId, $action, $entityType, $entityId, $details ? json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null]);
}

function crm_public_employee(array $row, bool $includeFinance): array {
    $employee = [
        'id' => $row['id'],
        'name' => $row['full_name'],
        'role' => $row['role_name'],
        'department' => $row['department'],
        'phone' => $row['phone'],
        'email' => $row['email'],
        'avatarKey' => $row['avatar_key'],
        'attendanceMode' => $row['attendance_mode'],
        'active' => (bool)$row['active'],
        'notes' => $row['notes'],
    ];
    if ($includeFinance) {
        $employee['payRate'] = ((int)$row['pay_rate_cents']) / 100;
        $employee['advanceAmount'] = ((int)$row['advance_amount_cents']) / 100;
    }
    return $employee;
}

function crm_public_crews(): array {
    $crews = crm_db()->query('SELECT id, name, specialty, foreman_id, phone, notes, active FROM crm_crews ORDER BY active DESC, name')->fetchAll();
    $members = crm_db()->query('SELECT crew_id, employee_id FROM crm_crew_members ORDER BY joined_at')->fetchAll();
    $memberIds = [];
    foreach ($members as $member) $memberIds[$member['crew_id']][] = $member['employee_id'];
    return array_map(static fn(array $crew): array => [
        'id' => $crew['id'],
        'name' => $crew['name'],
        'specialty' => $crew['specialty'],
        'leadId' => $crew['foreman_id'] ?: '',
        'phone' => $crew['phone'],
        'notes' => $crew['notes'],
        'active' => (bool)$crew['active'],
        'memberIds' => $memberIds[$crew['id']] ?? [],
    ], $crews);
}

function crm_money_cents(mixed $value): int {
    if (!is_numeric($value)) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Проверьте сумму.'], 422);
    $number = round((float)$value * 100);
    if ($number < 0 || $number > 1000000000) crm_json(['ok' => false, 'code' => 'validation_failed', 'message' => 'Проверьте сумму.'], 422);
    return (int)$number;
}


function crm_external_chat_for_site(string $channel,string $siteId): string {
    $q=crm_db()->prepare('SELECT attachments_json FROM crm_communications WHERE channel=? AND site_id=? ORDER BY occurred_at DESC LIMIT 20'); $q->execute([$channel,$siteId]);
    foreach($q->fetchAll(PDO::FETCH_COLUMN) as $json) foreach((array)json_decode((string)$json,true) as $entry) if(($entry['kind'] ?? '')===$channel.'_chat') return (string)($entry['id'] ?? '');
    return '';
}

// One persistent CRM object per external conversation; never merge people by name.
function crm_external_conversation_site(string $channel,string $chatId,string $name,string $title): string {
    $db=crm_db(); $kind=$channel.'_chat';
    $find=$db->prepare("SELECT site_id FROM crm_communications WHERE channel=? AND site_id IS NOT NULL AND JSON_CONTAINS(attachments_json,JSON_OBJECT('kind',?,'id',?)) LIMIT 1");
    $find->execute([$channel,$kind,$chatId]); $linked=$find->fetchColumn(); if ($linked) return crm_resolve_site((string)$linked);
    $hash=hash('sha256',$channel.':'.$chatId);
    $uuid=static fn(string $seed):string => substr($seed,0,8).'-'.substr($seed,8,4).'-4'.substr($seed,13,3).'-a'.substr($seed,17,3).'-'.substr($seed,20,12);
    $siteId=$uuid($hash); $clientId=$uuid(hash('sha256','client:'.$hash)); $leadId=$uuid(hash('sha256','lead:'.$hash));
    $lock='crm-conversation:'.substr($hash,0,40); $q=$db->prepare('SELECT GET_LOCK(?,10)');$q->execute([$lock]);if (!(int)$q->fetchColumn()) throw new RuntimeException('Повторите загрузку диалога.');
    try {
        $db->beginTransaction();
        // A manual link may have been saved while waiting for the lock.
        $find->execute([$channel,$kind,$chatId]); $linked=$find->fetchColumn();
        if ($linked) { $db->commit(); return crm_resolve_site((string)$linked); }
        $account=$db->query("SELECT id,employee_id FROM crm_users WHERE active=1 AND role IN ('owner','admin') ORDER BY role='owner' DESC,id LIMIT 1")->fetch();
        if (!$account) throw new RuntimeException('Нет администратора для новой заявки.');
        $owner=$account['employee_id'] ?: null; $source=$channel==='avito'?'Авито':'MAX';
        $db->prepare("INSERT IGNORE INTO crm_clients (id,display_name,phone,email,source,notes,created_by) VALUES (?,?,'','',?,'',?)")->execute([$clientId,crm_text($name ?: $source,220),$source,(int)$account['id']]);
        $db->prepare('INSERT IGNORE INTO crm_sites (id,client_id,name,manager_employee_id) VALUES (?,?,?,?)')->execute([$siteId,$clientId,crm_text($title ?: 'Обращение из '.$source,220),$owner]);
        $db->prepare("INSERT IGNORE INTO crm_leads (id,site_id,public_number,status,owner_employee_id,owner_employee_ids_json,next_action,source,notes,checklist_json) VALUES (?,?,?,'new',?,?,?,?,'','[]')")->execute([$leadId,$siteId,'L-'.substr($hash,0,16),$owner,json_encode($owner?[$owner]:[]),'Ответить клиенту',$source]);
        $db->prepare("UPDATE crm_communications SET site_id=? WHERE channel=? AND site_id IS NULL AND JSON_CONTAINS(attachments_json,JSON_OBJECT('kind',?,'id',?))")->execute([$siteId,$channel,$kind,$chatId]);
        $db->exec("UPDATE crm_settings SET setting_value=CAST(setting_value AS UNSIGNED)+1 WHERE setting_key='workspace_revision'");
        $db->commit(); return $siteId;
    } catch (Throwable $error) { if ($db->inTransaction()) $db->rollBack(); throw $error; }
    finally { $q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]); }
}

function crm_resolve_site(string $siteId): string {
    $seen=[];while($siteId!=='' && !isset($seen[$siteId])) {$seen[$siteId]=true;$q=crm_db()->prepare('SELECT target_site_id FROM crm_site_aliases WHERE source_site_id=?');$q->execute([$siteId]);$next=$q->fetchColumn();if(!$next)break;$siteId=(string)$next;}return $siteId;
}

function crm_restore_recycled_record(string $id, array $user): void {
    $db=crm_db();$db->beginTransaction();
    try {
        $q=$db->prepare('SELECT * FROM crm_recycle_bin WHERE id=? AND restored_at IS NULL FOR UPDATE');$q->execute([$id]);$bin=$q->fetch();if(!$bin)throw new RuntimeException('Запись уже восстановлена или не найдена');
        if(!crm_can($user,$bin['domain']==='workspace'?'clients.manage':'procurement.manage'))throw new RuntimeException('Нет прав на восстановление');
        $tables=['crm_clients','crm_sites','crm_construction_stages','crm_leads','crm_orders','crm_tasks','crm_communications','crm_logistics','crm_suppliers','crm_materials','crm_supply_needs','crm_purchases','crm_stock_documents','crm_tools','crm_tool_events'];
        $payload=json_decode($bin['payload_json'],true,512,JSON_THROW_ON_ERROR);
        foreach($tables as $table)foreach($payload[$table] ?? [] as $row) {
            $columns=array_keys($row);foreach($columns as $column)if(!preg_match('/^[a-z_]+$/',$column))throw new RuntimeException('Неверный формат корзины');
            $q=$db->prepare('INSERT INTO '.$table.' (`'.implode('`,`',$columns).'`) VALUES ('.implode(',',array_fill(0,count($columns),'?')).')');$q->execute(array_values($row));
        }
        foreach($payload['_file_bindings'] ?? [] as $file)$db->prepare('UPDATE crm_shared_files SET site_id=? WHERE id=? AND site_id IS NULL')->execute([$file['site_id'],$file['id']]);
        $db->prepare('UPDATE crm_recycle_bin SET restored_at=NOW() WHERE id=?')->execute([$bin['id']]);$db->exec("UPDATE crm_settings SET setting_value=CAST(setting_value AS UNSIGNED)+1 WHERE setting_key IN ('workspace_revision','inventory_revision')");$db->commit();
    } catch (Throwable $error) {if($db->inTransaction())$db->rollBack();throw $error;}
}
