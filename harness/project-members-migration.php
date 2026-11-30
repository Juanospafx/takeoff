<?php

declare(strict_types=1);

const MIGRATION_TOKEN_SHA256 = '__MIGRATION_TOKEN_SHA256__';

function migrationResponse(int $status, array $payload): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=UTF-8');
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    echo json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    migrationResponse(405, ['ok' => false]);
}

$providedToken = (string)($_SERVER['HTTP_X_TAKEOFF_MIGRATION_TOKEN'] ?? '');
if (
    preg_match('/^[a-f0-9]{64}$/D', MIGRATION_TOKEN_SHA256) !== 1
    || $providedToken === ''
    || !hash_equals(MIGRATION_TOKEN_SHA256, hash('sha256', $providedToken))
) {
    migrationResponse(401, ['ok' => false]);
}

$result = [
    'ok' => false,
    'migration' => '20261123_project_members',
    'database_connected' => false,
    'project_members_table' => false,
    'project_members_role_column' => false,
    'project_presence_table' => false,
    'user_display_name_column' => false,
    'backfilled_rows' => 0,
    'cleanup' => false,
];

try {
    require __DIR__ . '/core/db/connection.php';
    if (!isset($pdo) || !$pdo instanceof PDO) {
        throw new RuntimeException('Database connection unavailable.');
    }
    $result['database_connected'] = true;

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS project_members (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            project_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            member_role VARCHAR(32) NOT NULL DEFAULT 'viewer',
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            UNIQUE KEY uq_project_members_project_user (project_id, user_id),
            KEY idx_project_members_user_active (user_id, active),
            CONSTRAINT fk_project_members_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
            CONSTRAINT fk_project_members_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE,
            CONSTRAINT chk_project_members_role CHECK (member_role IN ('owner','editor','viewer'))
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );

    $tableExists = $pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='project_members' LIMIT 1")->fetchColumn();
    $roleColumnExists = $pdo->query("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='project_members' AND column_name='member_role' LIMIT 1")->fetchColumn();
    $activeColumnExists = $pdo->query("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='project_members' AND column_name='active' LIMIT 1")->fetchColumn();
    if (!$tableExists || !$roleColumnExists || !$activeColumnExists) {
        throw new RuntimeException('Project membership schema is incomplete.');
    }

    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS project_presence (
            project_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            client_id VARCHAR(96) NOT NULL,
            display_name VARCHAR(191) NOT NULL,
            user_role VARCHAR(32) NOT NULL,
            last_seen DATETIME(6) NOT NULL,
            PRIMARY KEY (project_id, user_id, client_id),
            KEY idx_project_presence_active (project_id, last_seen),
            CONSTRAINT fk_project_presence_project FOREIGN KEY (project_id) REFERENCES projects (id) ON DELETE CASCADE,
            CONSTRAINT fk_project_presence_user FOREIGN KEY (user_id) REFERENCES users (id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
    $presenceTableExists = $pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='project_presence' LIMIT 1")->fetchColumn();
    if (!$presenceTableExists) {
        throw new RuntimeException('Project presence schema is incomplete.');
    }

    $userDisplayNameExists = $pdo->query("SELECT 1 FROM information_schema.columns WHERE table_schema=DATABASE()
        AND table_name='users' AND column_name='display_name'")->fetchColumn();
    if (!$userDisplayNameExists) {
        $pdo->exec('ALTER TABLE users ADD COLUMN display_name VARCHAR(191) NULL');
    }
    $pdo->exec("UPDATE users AS u
        INNER JOIN (
            SELECT user_id, display_name FROM (
                SELECT user_id, display_name,
                    ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY last_seen DESC, client_id DESC) AS position_in_history
                FROM project_presence
                WHERE TRIM(display_name) <> '' AND LOWER(display_name) NOT LIKE 'sso%'
            ) AS names_by_recency WHERE position_in_history = 1
        ) AS known_names ON known_names.user_id = u.id
        SET u.display_name = known_names.display_name
        WHERE u.display_name IS NULL OR TRIM(u.display_name) = ''");
    $result['user_display_name_column'] = true;

    $backfilledRows = 0;
    $directoryExists = $pdo->query("SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name='directory' LIMIT 1")->fetchColumn();
    if ($directoryExists) {
        $backfilledRows += (int)$pdo->exec(
            "INSERT IGNORE INTO project_members (project_id,user_id,member_role,active)
             SELECT project_id,user_id,'editor',1 FROM directory"
        );
    }

    $projectColumns = $pdo->query("SELECT column_name FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name='projects'")->fetchAll(PDO::FETCH_COLUMN);
    if (in_array('created_by', $projectColumns, true)) {
        $backfilledRows += (int)$pdo->exec(
            "INSERT IGNORE INTO project_members (project_id,user_id,member_role,active)
             SELECT id,created_by,'owner',1 FROM projects WHERE created_by IS NOT NULL"
        );
    }
    if (in_array('assigned_user_id', $projectColumns, true)) {
        $backfilledRows += (int)$pdo->exec(
            "INSERT IGNORE INTO project_members (project_id,user_id,member_role,active)
             SELECT id,assigned_user_id,'editor',1 FROM projects WHERE assigned_user_id IS NOT NULL"
        );
    }

    $result['project_members_table'] = true;
    $result['project_members_role_column'] = true;
    $result['project_presence_table'] = true;
    $result['backfilled_rows'] = $backfilledRows;
    $result['ok'] = true;
} catch (Throwable) {
    $result['ok'] = false;
} finally {
    $result['cleanup'] = @unlink(__FILE__);
}

migrationResponse(200, $result);
