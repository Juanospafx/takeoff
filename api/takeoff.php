<?php
declare(strict_types=1);

require_once __DIR__ . '/../core/auth/session.php';

header('Content-Type: application/json; charset=utf-8');

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input))
    $input = [];
$readActions = ['bootstrap', 'state', 'revision', 'scale'];
$mutationActions = [
    'save_scale',
    'delete_scale',
    'save_state',
    'purge_deleted_layers',
    'save_catalog_item',
    'delete_catalog_item',
    'save_assembly',
    'delete_assembly',
];
$action = (string) ($_GET['action'] ?? $_POST['action'] ?? ($input['action'] ?? ''));
$projectMutationCapability = in_array($action, ['save_scale', 'delete_scale', 'save_state', 'purge_deleted_layers'], true)
    ? 'takeoff.write'
    : null;
$user = takeoff_guard_api_action($action, $readActions, $mutationActions, null, null, true, $projectMutationCapability);
$userId = (int) $user['user_id'];
require_once __DIR__ . '/../core/db/connection.php';
require_once __DIR__ . '/../core/auth/ProjectAccess.php';

class TakeoffObjectConflict extends RuntimeException
{
    public $conflicts;
    public function __construct(array $conflicts)
    {
        parent::__construct('One or more takeoff objects were changed by another user.');
        $this->conflicts = $conflicts;
    }
}

function out_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function n($value, float $default = 0.0): float
{
    return is_numeric($value) ? (float) $value : $default;
}

function i($value, int $default = 0): int
{
    return is_numeric($value) ? (int) $value : $default;
}

function json_value($value): ?string
{
    if ($value === null || $value === '')
        return null;
    if (is_string($value)) {
        json_decode($value, true);
        if (json_last_error() === JSON_ERROR_NONE)
            return $value;
    }
    $encoded = json_encode($value, JSON_UNESCAPED_SLASHES);
    return $encoded === false ? null : $encoded;
}

function decode_json_fields(array $rows, array $fields): array
{
    foreach ($rows as &$row) {
        foreach ($fields as $field) {
            if (array_key_exists($field, $row)) {
                $row[$field] = $row[$field] ? json_decode((string) $row[$field], true) : null;
            }
        }
    }
    return $rows;
}

function takeoff_columns(PDO $pdo, string $table): array
{
    try {
        return $pdo->query("SHOW COLUMNS FROM `$table`")->fetchAll(PDO::FETCH_COLUMN);
    } catch (Throwable $e) {
        return [];
    }
}

function takeoff_add_column(PDO $pdo, string $table, string $column, string $sql): void
{
    if (!in_array($column, takeoff_columns($pdo, $table), true)) {
        $pdo->exec($sql);
    }
}

function takeoff_table_exists(PDO $pdo, string $table): bool
{
    try {
        $stmt = $pdo->prepare(
            "SELECT 1
             FROM information_schema.TABLES
             WHERE TABLE_SCHEMA = DATABASE()
               AND TABLE_NAME = ?
             LIMIT 1"
        );
        $stmt->execute([$table]);
        return (bool) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return false;
    }
}

function assert_takeoff_runtime_schema(PDO $pdo): void
{
    $required = [
        'takeoff_layers' => ['integration_key', 'drawing_id', 'estimate_key', 'metadata_json', 'estimate_item_id'],
        'takeoff_count_markers' => ['client_uid', 'layer_id', 'multiplier', 'quantity', 'metadata_json'],
        'takeoff_linear_segments' => ['client_uid', 'layer_id', 'points_json', 'measured_length', 'multiplier', 'total_length', 'metadata_json'],
        'takeoff_measurement_summaries' => ['drawing_id', 'summary_json'],
        'takeoff_sheet_scales' => ['drawing_id', 'page_number', 'pixels_per_unit'],
        'takeoff_estimate_states' => ['estimate_key', 'drawing_id', 'state_json', 'revision'],
        'takeoff_estimate_scales' => ['estimate_key', 'drawing_id', 'page_number', 'pixels_per_unit'],
        'estimates' => ['id', 'project_id'],
        'estimate_items' => ['id', 'estimate_id', 'takeoff_layer_id', 'source_layer_key'],
    ];
    foreach ($required as $table => $columns) {
        if (!takeoff_table_exists($pdo, $table)) {
            throw new RuntimeException('Takeoff storage schema is incomplete. Missing required table.');
        }
        $available = takeoff_columns($pdo, $table);
        foreach ($columns as $column) {
            if (!in_array($column, $available, true)) {
                throw new RuntimeException('Takeoff storage schema is incomplete. Missing required column.');
            }
        }
    }
}

function ensure_takeoff_layer_columns(PDO $pdo): void
{
    takeoff_add_column($pdo, 'takeoff_layers', 'integration_key', "ALTER TABLE takeoff_layers ADD COLUMN integration_key VARCHAR(191) NULL");
    takeoff_add_column($pdo, 'takeoff_layers', 'drawing_id', "ALTER TABLE takeoff_layers ADD COLUMN drawing_id BIGINT UNSIGNED NULL");
    takeoff_add_column($pdo, 'takeoff_layers', 'page_number', "ALTER TABLE takeoff_layers ADD COLUMN page_number INT UNSIGNED NOT NULL DEFAULT 1");
    takeoff_add_column($pdo, 'takeoff_layers', 'type', "ALTER TABLE takeoff_layers ADD COLUMN type VARCHAR(50) NOT NULL DEFAULT 'mixed'");
    takeoff_add_column($pdo, 'takeoff_layers', 'group_name', "ALTER TABLE takeoff_layers ADD COLUMN group_name VARCHAR(191) NULL");
    takeoff_add_column($pdo, 'takeoff_layers', 'takeoff_type', "ALTER TABLE takeoff_layers ADD COLUMN takeoff_type VARCHAR(50) NOT NULL DEFAULT 'count'");
    takeoff_add_column($pdo, 'takeoff_layers', 'unit_of_measure', "ALTER TABLE takeoff_layers ADD COLUMN unit_of_measure VARCHAR(50) NOT NULL DEFAULT 'ea'");
    takeoff_add_column($pdo, 'takeoff_layers', 'assembly_id', "ALTER TABLE takeoff_layers ADD COLUMN assembly_id BIGINT UNSIGNED NULL");
    takeoff_add_column($pdo, 'takeoff_layers', 'color', "ALTER TABLE takeoff_layers ADD COLUMN color VARCHAR(50) NOT NULL DEFAULT '#2563eb'");
    takeoff_add_column($pdo, 'takeoff_layers', 'symbol', "ALTER TABLE takeoff_layers ADD COLUMN symbol VARCHAR(50) NOT NULL DEFAULT 'circle'");
    takeoff_add_column($pdo, 'takeoff_layers', 'symbol_size', "ALTER TABLE takeoff_layers ADD COLUMN symbol_size VARCHAR(50) NULL");
    takeoff_add_column($pdo, 'takeoff_layers', 'quantity', "ALTER TABLE takeoff_layers ADD COLUMN quantity DECIMAL(18,6) NOT NULL DEFAULT 0");
    takeoff_add_column($pdo, 'takeoff_layers', 'visible', "ALTER TABLE takeoff_layers ADD COLUMN visible TINYINT(1) NOT NULL DEFAULT 1");
    takeoff_add_column($pdo, 'takeoff_layers', 'locked', "ALTER TABLE takeoff_layers ADD COLUMN locked TINYINT(1) NOT NULL DEFAULT 0");
    takeoff_add_column($pdo, 'takeoff_layers', 'tag', "ALTER TABLE takeoff_layers ADD COLUMN tag VARCHAR(100) NULL");
    takeoff_add_column($pdo, 'takeoff_layers', 'estimate_item_id', "ALTER TABLE takeoff_layers ADD COLUMN estimate_item_id BIGINT UNSIGNED NULL");
    takeoff_add_column($pdo, 'takeoff_layers', 'metadata_json', "ALTER TABLE takeoff_layers ADD COLUMN metadata_json JSON NULL");
    takeoff_add_column($pdo, 'takeoff_layers', 'estimate_key', "ALTER TABLE takeoff_layers ADD COLUMN estimate_key VARCHAR(191) NULL");
}

function ensure_takeoff_geometry_tables(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS takeoff_count_markers (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, client_uid VARCHAR(191) NULL,
        layer_id BIGINT UNSIGNED NOT NULL, catalog_item_id BIGINT UNSIGNED NULL, assembly_id BIGINT UNSIGNED NULL,
        page_number INT UNSIGNED NOT NULL DEFAULT 1, x DECIMAL(18,6) NOT NULL DEFAULT 0, y DECIMAL(18,6) NOT NULL DEFAULT 0,
        symbol VARCHAR(50) NOT NULL DEFAULT 'circle', color VARCHAR(50) NOT NULL DEFAULT '#2563eb', label VARCHAR(191) NULL,
        multiplier DECIMAL(18,6) NOT NULL DEFAULT 1, quantity DECIMAL(18,6) NOT NULL DEFAULT 1, notes TEXT NULL,
        metadata_json JSON NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY uq_takeoff_count_marker_uid (layer_id, client_uid), KEY idx_takeoff_count_marker_page (layer_id, page_number)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS takeoff_linear_segments (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, client_uid VARCHAR(191) NULL,
        layer_id BIGINT UNSIGNED NOT NULL, catalog_item_id BIGINT UNSIGNED NULL, assembly_id BIGINT UNSIGNED NULL,
        page_number INT UNSIGNED NOT NULL DEFAULT 1, points_json JSON NOT NULL,
        measured_length DECIMAL(18,6) NOT NULL DEFAULT 0, multiplier DECIMAL(18,6) NOT NULL DEFAULT 1,
        total_length DECIMAL(18,6) NOT NULL DEFAULT 0, unit VARCHAR(50) NOT NULL DEFAULT 'ft',
        color VARCHAR(50) NOT NULL DEFAULT '#2563eb', stroke_width DECIMAL(10,4) NOT NULL DEFAULT 4,
        label VARCHAR(191) NULL, metadata_json JSON NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id), UNIQUE KEY uq_takeoff_linear_segment_uid (layer_id, client_uid), KEY idx_takeoff_linear_segment_page (layer_id, page_number)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS takeoff_measurement_summaries (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT, drawing_id BIGINT UNSIGNED NOT NULL,
        summary_json JSON NOT NULL, created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        PRIMARY KEY (id), KEY idx_takeoff_summary_drawing_created (drawing_id, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function ensure_takeoff_scale_table(PDO $pdo): void
{
    // Keep runtime bootstrapping self-contained. Deployments that restore an
    // older database must not lose scale access merely because a migration
    // file was not replayed after the code was updated.
    $pdo->exec("CREATE TABLE IF NOT EXISTS takeoff_sheet_scales (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        project_id BIGINT UNSIGNED NULL,
        drawing_id BIGINT UNSIGNED NOT NULL,
        page_number INT UNSIGNED NOT NULL DEFAULT 1,
        scale_name VARCHAR(100) NOT NULL,
        pixels_per_unit DECIMAL(18,8) NOT NULL,
        unit VARCHAR(50) NOT NULL DEFAULT 'ft',
        calibration_json JSON NULL,
        created_by BIGINT UNSIGNED NULL,
        updated_by BIGINT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (id),
        UNIQUE KEY uq_takeoff_sheet_scale (drawing_id, page_number),
        KEY idx_takeoff_sheet_scales_project (project_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function ensure_takeoff_state_table(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS takeoff_drawing_states (
        drawing_id BIGINT UNSIGNED NOT NULL,
        project_id BIGINT UNSIGNED NULL,
        state_json JSON NOT NULL,
        revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (drawing_id),
        KEY idx_takeoff_drawing_states_project (project_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS takeoff_estimate_states (
        estimate_key VARCHAR(191) NOT NULL,
        drawing_id BIGINT UNSIGNED NOT NULL,
        project_id BIGINT UNSIGNED NULL,
        state_json JSON NOT NULL,
        revision BIGINT UNSIGNED NOT NULL DEFAULT 1,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (estimate_key, drawing_id),
        KEY idx_takeoff_estimate_states_project (project_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
    $pdo->exec("CREATE TABLE IF NOT EXISTS takeoff_estimate_scales (
        estimate_key VARCHAR(191) NOT NULL,
        project_id BIGINT UNSIGNED NULL,
        drawing_id BIGINT UNSIGNED NOT NULL,
        page_number INT UNSIGNED NOT NULL DEFAULT 1,
        scale_name VARCHAR(100) NOT NULL,
        pixels_per_unit DECIMAL(18,8) NOT NULL,
        unit VARCHAR(50) NOT NULL DEFAULT 'ft',
        calibration_json JSON NULL,
        created_by BIGINT UNSIGNED NULL,
        updated_by BIGINT UNSIGNED NULL,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        PRIMARY KEY (estimate_key, drawing_id, page_number),
        KEY idx_takeoff_estimate_scales_project (project_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
}

function ensure_estimate_schema(PDO $pdo): void
{
    $pdo->exec("CREATE TABLE IF NOT EXISTS estimates (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        project_id BIGINT UNSIGNED NOT NULL,
        name VARCHAR(191) NOT NULL,
        status VARCHAR(50) NOT NULL DEFAULT 'draft',
        currency_code CHAR(3) NOT NULL DEFAULT 'USD',
        subtotal_cost DECIMAL(18,4) NOT NULL DEFAULT 0,
        total_cost DECIMAL(18,4) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        deleted_at TIMESTAMP NULL DEFAULT NULL,
        PRIMARY KEY (id),
        KEY idx_estimates_project (project_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    $pdo->exec("CREATE TABLE IF NOT EXISTS estimate_items (
        id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
        estimate_id BIGINT UNSIGNED NOT NULL,
        takeoff_layer_id BIGINT UNSIGNED NULL,
        catalog_item_id BIGINT UNSIGNED NULL,
        source_type VARCHAR(50) NOT NULL DEFAULT 'manual',
        is_quantity_locked_from_takeoff TINYINT(1) NOT NULL DEFAULT 0,
        name VARCHAR(191) NOT NULL,
        description TEXT NULL,
        group_name VARCHAR(191) NULL,
        cost_type VARCHAR(100) NULL,
        quantity DECIMAL(18,6) NOT NULL DEFAULT 0,
        unit_of_measure VARCHAR(50) NOT NULL DEFAULT 'ea',
        unit_cost DECIMAL(18,4) NOT NULL DEFAULT 0,
        unit_labor_time DECIMAL(18,4) NOT NULL DEFAULT 0,
        labor_hours DECIMAL(18,4) NOT NULL DEFAULT 0,
        material_cost DECIMAL(18,4) NOT NULL DEFAULT 0,
        labor_cost DECIMAL(18,4) NOT NULL DEFAULT 0,
        waste_percentage DECIMAL(9,4) NOT NULL DEFAULT 0,
        markup_percent DECIMAL(9,4) NOT NULL DEFAULT 0,
        taxable TINYINT(1) NOT NULL DEFAULT 1,
        subtotal_cost DECIMAL(18,4) NOT NULL DEFAULT 0,
        total_cost DECIMAL(18,4) NOT NULL DEFAULT 0,
        created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
        updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
        deleted_at TIMESTAMP NULL DEFAULT NULL,
        PRIMARY KEY (id),
        KEY idx_estimate_items_estimate (estimate_id),
        KEY idx_estimate_items_takeoff_layer (takeoff_layer_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

    foreach ([
        'takeoff_layer_id' => "ALTER TABLE estimate_items ADD COLUMN takeoff_layer_id BIGINT UNSIGNED NULL",
        'source_layer_key' => "ALTER TABLE estimate_items ADD COLUMN source_layer_key VARCHAR(191) NULL",
        'catalog_item_id' => "ALTER TABLE estimate_items ADD COLUMN catalog_item_id BIGINT UNSIGNED NULL",
        'source_type' => "ALTER TABLE estimate_items ADD COLUMN source_type VARCHAR(50) NOT NULL DEFAULT 'manual'",
        'is_quantity_locked_from_takeoff' => "ALTER TABLE estimate_items ADD COLUMN is_quantity_locked_from_takeoff TINYINT(1) NOT NULL DEFAULT 0",
        'group_name' => "ALTER TABLE estimate_items ADD COLUMN group_name VARCHAR(191) NULL",
        'unit_labor_time' => "ALTER TABLE estimate_items ADD COLUMN unit_labor_time DECIMAL(18,4) NOT NULL DEFAULT 0",
        'material_cost' => "ALTER TABLE estimate_items ADD COLUMN material_cost DECIMAL(18,4) NOT NULL DEFAULT 0",
        'subtotal_cost' => "ALTER TABLE estimate_items ADD COLUMN subtotal_cost DECIMAL(18,4) NOT NULL DEFAULT 0",
    ] as $column => $sql) {
        takeoff_add_column($pdo, 'estimate_items', $column, $sql);
    }
}

function catalog_payload(PDO $pdo): array
{
    $catalogColumns = takeoff_columns($pdo, 'catalogs');
    $catalogWhere = in_array('deleted_at', $catalogColumns, true) ? "WHERE deleted_at IS NULL" : "";
    $catalogs = takeoff_table_exists($pdo, 'catalogs')
        ? $pdo->query("SELECT * FROM catalogs $catalogWhere ORDER BY name")->fetchAll(PDO::FETCH_ASSOC)
        : [];
    $groupColumns = takeoff_columns($pdo, 'catalog_groups');
    $groupWhere = in_array('deleted_at', $groupColumns, true) ? "WHERE g.deleted_at IS NULL" : "";
    $categories = takeoff_table_exists($pdo, 'catalog_groups')
        ? $pdo->query("SELECT g.*, c.name AS catalog_name FROM catalog_groups g LEFT JOIN catalogs c ON c.id = g.catalog_id $groupWhere ORDER BY c.name, g.name")->fetchAll(PDO::FETCH_ASSOC)
        : (takeoff_table_exists($pdo, 'catalog_categories') ? $pdo->query("SELECT * FROM catalog_categories ORDER BY name")->fetchAll(PDO::FETCH_ASSOC) : []);
    $itemColumns = takeoff_columns($pdo, 'catalog_items');
    $itemDeleted = in_array('deleted_at', $itemColumns, true) ? "AND ci.deleted_at IS NULL" : "";
    $itemActive = in_array('active', $itemColumns, true) ? "ci.active = 1" : "1 = 1";
    $hasGroups = takeoff_table_exists($pdo, 'catalog_groups') && in_array('catalog_group_id', $itemColumns, true);
    $groupJoin = $hasGroups ? "LEFT JOIN catalog_groups g ON g.id = ci.catalog_group_id" : "";
    $groupNameSelect = $hasGroups ? "g.name AS group_name" : "NULL AS group_name";
    $groupOrder = $hasGroups ? "g.name," : "";
    $items = takeoff_table_exists($pdo, 'catalog_items')
        ? $pdo->query(
            "SELECT ci.*, c.name AS catalog_name, $groupNameSelect
             FROM catalog_items ci
             LEFT JOIN catalogs c ON c.id = ci.catalog_id
             $groupJoin
             WHERE $itemActive $itemDeleted
             ORDER BY c.name, $groupOrder ci.name"
        )->fetchAll(PDO::FETCH_ASSOC)
        : [];
    return [
        'catalogs' => $catalogs,
        'categories' => $categories,
        'groups' => $categories,
        'items' => decode_json_fields($items, ['tags', 'attributes_json']),
    ];
}

function assemblies_payload(PDO $pdo): array
{
    if (takeoff_table_exists($pdo, 'assemblies')) {
        $assemblies = $pdo->query("SELECT * FROM assemblies WHERE active = 1 ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
        $items = takeoff_table_exists($pdo, 'assembly_items') ? $pdo->query(
            "SELECT ai.*, ci.name AS catalog_item_name, ci.unit_of_measure, ci.unit_cost, ci.material_cost, ci.labor_cost, ci.labor_hours
             FROM assembly_items ai
             JOIN catalog_items ci ON ci.id = ai.catalog_item_id
             ORDER BY ai.assembly_id, ai.id"
        )->fetchAll(PDO::FETCH_ASSOC) : [];
        return ['assemblies' => $assemblies, 'items' => $items];
    }

    $assemblies = takeoff_table_exists($pdo, 'catalog_items')
        ? $pdo->query("SELECT * FROM catalog_items WHERE active = 1 AND deleted_at IS NULL AND item_type = 'assembly' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC)
        : [];
    $items = takeoff_table_exists($pdo, 'assembly_parts') ? $pdo->query(
        "SELECT ap.*, ap.assembly_catalog_item_id AS assembly_id, ap.part_catalog_item_id AS catalog_item_id,
                ci.name AS catalog_item_name, ci.unit_of_measure, ci.unit_cost, ci.material_cost, ci.labor_cost, ci.labor_hours
         FROM assembly_parts ap
         JOIN catalog_items ci ON ci.id = ap.part_catalog_item_id
         WHERE ap.deleted_at IS NULL
         ORDER BY ap.assembly_catalog_item_id, ap.id"
    )->fetchAll(PDO::FETCH_ASSOC) : [];
    return ['assemblies' => $assemblies, 'items' => $items];
}

function project_id_for_file(PDO $pdo, int $fileId, int $fallback = 0): int
{
    if (!takeoff_table_exists($pdo, 'files'))
        return 0;
    $stmt = $pdo->prepare("SELECT project_id FROM files WHERE id = ? AND deleted_at IS NULL LIMIT 1");
    $stmt->execute([$fileId]);
    $actual = (int)($stmt->fetchColumn() ?: 0);
    if ($actual <= 0 || ($fallback > 0 && $fallback !== $actual)) return 0;
    return $actual;
}

function takeoff_guard_drawing_access(PDO $pdo, array $user, int $drawingId, string $capability, int $claimedProjectId = 0): int
{
    $projectId = project_id_for_file($pdo, $drawingId, $claimedProjectId);
    takeoff_guard_project_access($pdo, $user, $projectId, $capability);
    return $projectId;
}

function ensure_project_estimate(PDO $pdo, int $projectId): int
{
    $stmt = $pdo->prepare("SELECT id FROM estimates WHERE project_id = ? AND deleted_at IS NULL ORDER BY id LIMIT 1");
    $stmt->execute([$projectId]);
    $id = (int) $stmt->fetchColumn();
    if ($id > 0)
        return $id;
    $stmt = $pdo->prepare("INSERT INTO estimates (project_id, name, status, currency_code) VALUES (?, ?, 'draft', 'USD')");
    $stmt->execute([$projectId, 'Takeoff Estimate']);
    return (int) $pdo->lastInsertId();
}

function takeoff_drawing_row_exists(PDO $pdo, int $drawingId): bool
{
    if ($drawingId <= 0)
        return false;
    static $cache = [];
    if (array_key_exists($drawingId, $cache))
        return $cache[$drawingId];
    try {
        $stmt = $pdo->prepare("SELECT 1 FROM drawings WHERE id = ? LIMIT 1");
        $stmt->execute([$drawingId]);
        return $cache[$drawingId] = (bool) $stmt->fetchColumn();
    } catch (Throwable $e) {
        return $cache[$drawingId] = false;
    }
}

function ensure_drawing_takeoff(PDO $pdo, int $projectId, int $drawingId): int
{
    $stmt = $pdo->prepare("SELECT id FROM takeoffs WHERE project_id = ? AND drawing_id = ? AND deleted_at IS NULL ORDER BY id LIMIT 1");
    $stmt->execute([$projectId, $drawingId]);
    $id = (int) $stmt->fetchColumn();
    if ($id > 0)
        return $id;
    $fallbackName = 'Drawing Takeoff #' . $drawingId;
    if (takeoff_drawing_row_exists($pdo, $drawingId)) {
        try {
            $stmt = $pdo->prepare("INSERT INTO takeoffs (project_id, drawing_id, name, status) VALUES (?, ?, ?, 'draft')");
            $stmt->execute([$projectId, $drawingId, 'Drawing Takeoff']);
            return (int) $pdo->lastInsertId();
        } catch (Throwable $e) {
            // Fall back to legacy file-scoped row below if the FK check fails concurrently.
        }
    }
    // Some installations constrain takeoffs.drawing_id to the drawings table,
    // while editor.php identifies plans through files.id. Keep a dedicated row
    // per file ID using metadata_json / name so layers never collide across PDFs.
    $stmt = $pdo->prepare("SELECT id FROM takeoffs WHERE project_id = ? AND drawing_id IS NULL AND name = ? AND deleted_at IS NULL ORDER BY id LIMIT 1");
    $stmt->execute([$projectId, $fallbackName]);
    $existingByName = (int) $stmt->fetchColumn();
    if ($existingByName > 0)
        return $existingByName;
    try {
        $stmt = $pdo->prepare("INSERT INTO takeoffs (project_id, drawing_id, name, status, metadata_json) VALUES (?, NULL, ?, 'draft', ?)");
        $stmt->execute([$projectId, $fallbackName, json_value(['file_drawing_id' => $drawingId])]);
        return (int) $pdo->lastInsertId();
    } catch (Throwable $e) {
        $stmt = $pdo->prepare("SELECT id FROM takeoffs WHERE project_id = ? AND deleted_at IS NULL ORDER BY id LIMIT 1");
        $stmt->execute([$projectId]);
        $existing = (int) $stmt->fetchColumn();
        if ($existing > 0)
            return $existing;
        $stmt = $pdo->prepare("INSERT INTO takeoffs (project_id, drawing_id, name, status) VALUES (?, NULL, ?, 'draft')");
        $stmt->execute([$projectId, 'Project Takeoff']);
        return (int) $pdo->lastInsertId();
    }
}

function merge_takeoff_layers(array $currentLayers, array $incomingLayers, bool $preserveMissing = false): array
{
    $byId = [];
    foreach ($currentLayers as $row) {
        if (!is_array($row))
            continue;
        $id = (string) ($row['client_uid'] ?? $row['id'] ?? '');
        if ($id === '')
            continue;
        $byId[$id] = $row;
    }
    foreach ($incomingLayers as $row) {
        if (!is_array($row))
            continue;
        $id = (string) ($row['client_uid'] ?? $row['id'] ?? '');
        if ($id === '')
            continue;
        $existing = $byId[$id] ?? null;
        if (is_array($existing)) {
            $existingMeta = is_array($existing['metadata_json'] ?? null) ? $existing['metadata_json'] : [];
            $incomingMeta = is_array($row['metadata_json'] ?? null) ? $row['metadata_json'] : [];
            $mergedMeta = array_merge($existingMeta, $incomingMeta);
            if ($preserveMissing) {
                $row = array_merge($existing, $row);
            }
            $row['metadata_json'] = $mergedMeta;
        }
        $byId[$id] = $row;
    }
    return array_values($byId);
}

function merge_takeoff_pages(array $current, array $incoming, array $dirtyPages, bool $replace = false): array
{
    $pages = array_fill_keys(array_map('intval', $dirtyPages), true);
    $mergeRows = function ($key) use ($current, $incoming, $pages, $replace) {
        $kept = array_values(array_filter(is_array($current[$key] ?? null) ? $current[$key] : [], function ($row) use ($pages) {
            return is_array($row) && empty($pages[(int) ($row['page_number'] ?? 1)]);
        }));
        $pageRows = [];
        foreach (is_array($current[$key] ?? null) ? $current[$key] : [] as $row) {
            if (!is_array($row) || empty($pages[(int) ($row['page_number'] ?? 1)]))
                continue;
            $id = (string) ($row['client_uid'] ?? $row['id'] ?? '');
            if ($id !== '')
                $pageRows[$id] = $row;
        }
        $changed = array_values(array_filter(is_array($incoming[$key] ?? null) ? $incoming[$key] : [], function ($row) use ($pages) {
            return is_array($row) && !empty($pages[(int) ($row['page_number'] ?? 1)]);
        }));
        if ($replace) return array_merge($kept, $changed);
        foreach ($changed as $row) {
            $id = (string) ($row['client_uid'] ?? $row['id'] ?? '');
            if ($id === '')
                continue;
            $existing = $pageRows[$id] ?? null;
            $existingVersion = is_array($existing) ? (string) ($existing['updated_at'] ?? $existing['updatedAt'] ?? '') : '';
            $incomingVersion = (string) ($row['updated_at'] ?? $row['updatedAt'] ?? '');
            // Stable IDs make a same-page save a union. A newer remote object
            // wins over a stale full-page payload; explicit object patches are
            // applied afterwards and retain conflict detection.
            if (!$existing || $existingVersion === '' || $incomingVersion === '' || $incomingVersion >= $existingVersion)
                $pageRows[$id] = $row;
        }
        return array_merge($kept, array_values($pageRows));
    };
    $layers = merge_takeoff_layers(
        is_array($current['layers'] ?? null) ? $current['layers'] : [],
        is_array($incoming['layers'] ?? null) ? $incoming['layers'] : [],
        false
    );
    $markers = $mergeRows('markers');
    $segments = $mergeRows('segments');
    $summaryByUid = [];
    foreach (is_array($current['summary'] ?? null) ? $current['summary'] : [] as $row) {
        if (!is_array($row))
            continue;
        $uid = (string) ($row['layerUid'] ?? '');
        if ($uid !== '')
            $summaryByUid[$uid] = $row;
    }
    foreach (is_array($incoming['summary'] ?? null) ? $incoming['summary'] : [] as $row) {
        if (!is_array($row))
            continue;
        $uid = (string) ($row['layerUid'] ?? '');
        if ($uid !== '')
            $summaryByUid[$uid] = $row;
    }
    return ['layers' => $layers, 'markers' => $markers, 'segments' => $segments, 'summary' => array_values($summaryByUid)];
}

function takeoff_object_map(array $snapshot): array
{
    $map = [];
    foreach (['markers', 'segments'] as $kind) {
        foreach (is_array($snapshot[$kind] ?? null) ? $snapshot[$kind] : [] as $row) {
            if (!is_array($row))
                continue;
            $id = (string) ($row['client_uid'] ?? '');
            if ($id !== '')
                $map[$id] = ['kind' => $kind, 'row' => $row];
        }
    }
    return $map;
}

function merge_takeoff_objects(array $current, array $incoming, array $dirtyIds, array $deletedIds, array $layerIds = []): array
{
    $dirty = array_fill_keys(array_map('strval', $dirtyIds), true);
    $deleted = array_fill_keys(array_map('strval', $deletedIds), true);
    $incomingMap = takeoff_object_map($incoming);
    $originalMap = takeoff_object_map($current);
    foreach (['markers', 'segments'] as $kind) {
        $rows = [];
        foreach (is_array($current[$kind] ?? null) ? $current[$kind] : [] as $row) {
            if (!is_array($row))
                continue;
            $id = (string) ($row['client_uid'] ?? '');
            if ($id !== '' && (!empty($dirty[$id]) || !empty($deleted[$id])))
                continue;
            $rows[] = $row;
        }
        foreach ($dirty as $id => $_) {
            if (!isset($deleted[$id]) && isset($incomingMap[$id]) && $incomingMap[$id]['kind'] === $kind)
                $rows[] = $incomingMap[$id]['row'];
        }
        $current[$kind] = $rows;
    }
    $dirtyLayerIds = array_fill_keys($layerIds, true);
    foreach (array_merge($dirtyIds, $deletedIds) as $id) {
        $source = $incomingMap[(string) $id]['row'] ?? ($originalMap[(string) $id]['row'] ?? null);
        if (is_array($source) && !empty($source['layer_client_uid']))
            $dirtyLayerIds[(string) $source['layer_client_uid']] = true;
    }
    if ($dirtyLayerIds) {
        $currentSummary = is_array($current['summary'] ?? null) ? $current['summary'] : [];
        $incomingSummary = is_array($incoming['summary'] ?? null) ? $incoming['summary'] : [];
        $current['summary'] = array_values(array_filter($currentSummary, function ($row) use ($dirtyLayerIds) {
            return is_array($row) && empty($dirtyLayerIds[(string) ($row['layerUid'] ?? '')]);
        }));
        foreach ($incomingSummary as $row) {
            if (is_array($row) && !empty($dirtyLayerIds[(string) ($row['layerUid'] ?? '')]))
                $current['summary'][] = $row;
        }
    }
    return $current;
}

function normalize_takeoff_snapshot_objects(array $snapshot): array
{
    $seenObjectIds = [];
    $seenOperationIds = [];
    $seenGeometrySignatures = [];
    foreach (['markers', 'segments'] as $kind) {
        $normalized = [];
        foreach (is_array($snapshot[$kind] ?? null) ? $snapshot[$kind] : [] as $row) {
            if (!is_array($row))
                continue;
            $metadata = is_array($row['metadata_json'] ?? null)
                ? $row['metadata_json']
                : (json_decode((string) ($row['metadata_json'] ?? '{}'), true) ?: []);
            $objectId = trim((string) ($row['client_uid'] ?? $row['object_uid'] ?? ''));
            $operationId = trim((string) ($row['placement_operation_id'] ?? $metadata['placement_operation_id'] ?? ''));
            if ($kind === 'markers') {
                $geometrySignature = json_encode([
                    (string) ($row['layer_client_uid'] ?? $row['layer_id'] ?? ''),
                    max(1, i($row['page_number'] ?? 1, 1)),
                    n($row['x'] ?? 0), n($row['y'] ?? 0),
                    (string) ($row['symbol'] ?? 'circle'), (string) ($row['color'] ?? ''),
                    (string) ($row['label'] ?? ''), n($row['multiplier'] ?? 1, 1),
                    n($row['quantity'] ?? $row['multiplier'] ?? 1, 1),
                    (string) ($row['notes'] ?? ''), n($row['symbol_size'] ?? $row['size'] ?? 0),
                    i($row['locked'] ?? $metadata['element_locked'] ?? 0),
                    (string) ($row['catalog_item_id'] ?? ''), (string) ($row['assembly_id'] ?? '')
                ], JSON_UNESCAPED_SLASHES);
            } else {
                $points = is_array($row['points_json'] ?? null)
                    ? $row['points_json']
                    : (json_decode((string) ($row['points_json'] ?? '[]'), true) ?: []);
                $normalizedPoints = array_map(static fn($point) => [
                    n(is_array($point) ? ($point['x'] ?? 0) : 0),
                    n(is_array($point) ? ($point['y'] ?? 0) : 0)
                ], $points);
                $geometrySignature = json_encode([
                    (string) ($row['layer_client_uid'] ?? $row['layer_id'] ?? ''),
                    max(1, i($row['page_number'] ?? 1, 1)),
                    $normalizedPoints,
                    n($row['measured_length'] ?? 0), n($row['multiplier'] ?? 1, 1),
                    n($row['total_length'] ?? 0), n($row['total_area'] ?? 0),
                    (string) ($row['unit'] ?? ''), (string) ($row['color'] ?? ''),
                    n($row['stroke_width'] ?? 0), (string) ($row['label'] ?? ''),
                    (string) ($row['notes'] ?? ''),
                    (string) ($row['takeoff_subtype'] ?? $row['takeoff_type'] ?? $row['type'] ?? ''),
                    n($row['drop_length'] ?? $row['dropLength'] ?? 0),
                    n($row['spacing'] ?? $metadata['spacing'] ?? 0),
                    i($row['locked'] ?? $metadata['element_locked'] ?? 0),
                    (string) ($row['catalog_item_id'] ?? ''), (string) ($row['assembly_id'] ?? '')
                ], JSON_UNESCAPED_SLASHES);
            }
            if (($objectId !== '' && isset($seenObjectIds[$objectId]))
                || ($operationId !== '' && isset($seenOperationIds[$operationId]))
                || ($geometrySignature !== false && isset($seenGeometrySignatures[$kind][$geometrySignature]))) {
                continue;
            }
            if ($objectId !== '')
                $seenObjectIds[$objectId] = true;
            if ($operationId !== '') {
                $seenOperationIds[$operationId] = true;
                $row['placement_operation_id'] = $operationId;
                $metadata['placement_operation_id'] = $operationId;
                $row['metadata_json'] = $metadata;
            }
            if ($geometrySignature !== false)
                $seenGeometrySignatures[$kind][$geometrySignature] = true;
            $normalized[] = $row;
        }
        $snapshot[$kind] = $normalized;
    }
    return $snapshot;
}

/**
 * Removes deleted layer entries and their associated objects/summary rows from a snapshot.
 */
function strip_deleted_layers_from_snapshot(array $snapshot, array $deletedLayerIds): array
{
    $deletedLayerIds = array_values(array_unique(array_filter(array_map('strval', $deletedLayerIds), static fn($id) => $id !== '')));
    if (!$deletedLayerIds) {
        return $snapshot;
    }
    $delLayerSet = array_fill_keys($deletedLayerIds, true);
    $snapshot['layers'] = array_values(array_filter(is_array($snapshot['layers'] ?? null) ? $snapshot['layers'] : [], static function ($row) use ($delLayerSet) {
        if (!is_array($row))
            return false;
        $meta = is_array($row['metadata_json'] ?? null) ? $row['metadata_json'] : [];
        foreach ([$row['client_uid'] ?? '', $row['integration_key'] ?? '', $meta['project_layer_id'] ?? '', $row['id'] ?? ''] as $k) {
            if ($k !== '' && isset($delLayerSet[(string) $k]))
                return false;
        }
        return true;
    }));
    foreach (['markers', 'segments'] as $objKind) {
        $snapshot[$objKind] = array_values(array_filter(is_array($snapshot[$objKind] ?? null) ? $snapshot[$objKind] : [], static function ($row) use ($delLayerSet) {
            if (!is_array($row))
                return false;
            $lk = (string) ($row['layer_client_uid'] ?? $row['layer_id'] ?? '');
            return $lk === '' || !isset($delLayerSet[$lk]);
        }));
    }
    $snapshot['summary'] = array_values(array_filter(is_array($snapshot['summary'] ?? null) ? $snapshot['summary'] : [], static function ($row) use ($delLayerSet) {
        if (!is_array($row))
            return false;
        $uid = (string) ($row['layerUid'] ?? '');
        return $uid === '' || !isset($delLayerSet[$uid]);
    }));
    return $snapshot;
}

function strip_deleted_layers_from_project_estimate_states(PDO $pdo, int $projectId, string $estimateKey, array $deletedLayerIds, int $excludeDrawingId = 0): void
{
    if (!$deletedLayerIds || $projectId <= 0 || $estimateKey === '' || !takeoff_table_exists($pdo, 'takeoff_estimate_states')) {
        return;
    }
    $sql = "SELECT estimate_key, drawing_id, state_json FROM takeoff_estimate_states WHERE estimate_key = ? AND (project_id = ? OR drawing_id IN (SELECT id FROM files WHERE project_id = ?))";
    $params = [$estimateKey, $projectId, $projectId];
    if ($excludeDrawingId > 0) {
        $sql .= " AND drawing_id <> ?";
        $params[] = $excludeDrawingId;
    }
    $sql .= " FOR UPDATE";
    $stRows = $pdo->prepare($sql);
    $stRows->execute($params);
    $updState = $pdo->prepare("UPDATE takeoff_estimate_states SET state_json = ?, revision = revision + 1, updated_at = CURRENT_TIMESTAMP WHERE estimate_key = ? AND drawing_id = ?");
    foreach ($stRows->fetchAll(PDO::FETCH_ASSOC) ?: [] as $stRow) {
        $rawJson = (string) ($stRow['state_json'] ?? '{}');
        $decoded = json_decode($rawJson, true);
        if (!is_array($decoded) || !isset($decoded['layers'])) {
            continue;
        }
        $stripped = strip_deleted_layers_from_snapshot($decoded, $deletedLayerIds);
        if (isset($stripped['layers'], $stripped['markers'], $stripped['segments'])) {
            $stripped = recalculate_takeoff_snapshot_quantities($stripped);
        }
        $encoded = json_value($stripped) ?? '{}';
        if ($encoded !== $rawJson) {
            $updState->execute([$encoded, (string) $stRow['estimate_key'], (int) $stRow['drawing_id']]);
        }
    }
}

function normalize_takeoff_layer_name_updates($raw): array
{
    if (!is_array($raw))
        return [];
    $updates = [];
    foreach ($raw as $key => $entry) {
        if ($entry instanceof stdClass)
            $entry = (array) $entry;
        $integrationKey = is_array($entry)
            ? trim((string) ($entry['integration_key'] ?? $entry['key'] ?? ''))
            : trim((string) $key);
        $name = trim((string) (is_array($entry) ? ($entry['name'] ?? '') : $entry));
        if ($integrationKey !== '' && $name !== '')
            $updates[$integrationKey] = $name;
    }
    return $updates;
}

function apply_layer_name_updates_to_snapshot(array $snapshot, array $updates): array
{
    if (!$updates || !is_array($snapshot['layers'] ?? null))
        return $snapshot;
    foreach ($snapshot['layers'] as &$layer) {
        if (!is_array($layer))
            continue;
        $meta = is_array($layer['metadata_json'] ?? null) ? $layer['metadata_json'] : [];
        $integrationKey = trim((string) ($layer['integration_key'] ?? $meta['project_layer_id'] ?? $layer['client_uid'] ?? $layer['id'] ?? ''));
        if ($integrationKey !== '' && isset($updates[$integrationKey]))
            $layer['name'] = $updates[$integrationKey];
    }
    unset($layer);
    return $snapshot;
}

function fetch_takeoff_layer_name_workspace(PDO $pdo, int $projectId, string $estimateKey, bool $forUpdate = false): ?array
{
    if ($projectId <= 0 || $estimateKey === '' || !takeoff_table_exists($pdo, 'estimate_workspace_states'))
        return null;
    $lock = $forUpdate ? ' FOR UPDATE' : '';
    $stmt = $pdo->prepare(
        "SELECT estimate_id, state_json
         FROM estimate_workspace_states
         WHERE project_id = ? AND client_estimate_id = ?
         ORDER BY estimate_id
         LIMIT 1{$lock}"
    );
    $stmt->execute([$projectId, $estimateKey]);
    return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
}

function lock_takeoff_layer_name_registry(PDO $pdo, int $projectId, string $estimateKey, array $updates): ?array
{
    $row = fetch_takeoff_layer_name_workspace($pdo, $projectId, $estimateKey, true);
    if (!$row)
        return null;
    $workspace = json_decode((string) ($row['state_json'] ?? '{}'));
    if (!$workspace instanceof stdClass)
        $workspace = new stdClass();
    $registry = normalize_takeoff_layer_name_updates((array) ($workspace->takeoffLayerNames ?? []));
    $merged = array_replace($registry, $updates);
    if ($merged !== $registry) {
        $workspace->takeoffLayerNames = (object) $merged;
        $workspaceColumns = takeoff_columns($pdo, 'estimate_workspace_states');
        $preserveUpdatedAt = in_array('updated_at', $workspaceColumns, true)
            ? ', updated_at = updated_at'
            : '';
        $update = $pdo->prepare("UPDATE estimate_workspace_states SET state_json = ?{$preserveUpdatedAt} WHERE estimate_id = ?");
        $update->execute([json_encode($workspace, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), (int) $row['estimate_id']]);
    }
    return $merged;
}

function apply_explicit_takeoff_layer_name_updates(PDO $pdo, int $projectId, string $estimateKey, array $updates): void
{
    if ($projectId <= 0 || $estimateKey === '' || !$updates)
        return;
    $hasProjectId = in_array('project_id', takeoff_columns($pdo, 'takeoff_layers'), true);
    $updateLayer = $hasProjectId
        ? $pdo->prepare("UPDATE takeoff_layers SET name = ? WHERE project_id = ? AND estimate_key = ? AND integration_key = ? AND deleted_at IS NULL AND BINARY name <> BINARY ?")
        : $pdo->prepare("UPDATE takeoff_layers SET name = ? WHERE estimate_key = ? AND integration_key = ? AND deleted_at IS NULL AND takeoff_id IN (SELECT id FROM takeoffs WHERE project_id = ? AND deleted_at IS NULL) AND BINARY name <> BINARY ?");
    foreach ($updates as $integrationKey => $name) {
        $updateLayer->execute($hasProjectId
            ? [$name, $projectId, $estimateKey, $integrationKey, $name]
            : [$name, $estimateKey, $integrationKey, $projectId, $name]);
    }
}

/**
 * Purges takeoff_layers (and dependent markers/segments) matching client layer keys in an estimate.
 */
function purge_deleted_takeoff_layer_rows(PDO $pdo, int $projectId, string $estimateKey, array $deletedLayerIds): int
{
    $delSet = array_fill_keys(array_values(array_unique(array_filter(array_map('strval', $deletedLayerIds), static fn($id) => $id !== ''))), true);
    if (!$delSet || $projectId <= 0 || $estimateKey === '') {
        return 0;
    }
    $stmt = $pdo->prepare("SELECT tl.id, tl.integration_key, tl.metadata_json FROM takeoff_layers tl LEFT JOIN takeoffs t ON t.id = tl.takeoff_id WHERE (tl.project_id = ? OR t.project_id = ?) AND tl.estimate_key = ?");
    $stmt->execute([$projectId, $projectId, $estimateKey]);
    $matchedDbIds = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $ik = (string) ($row['integration_key'] ?? '');
        $meta = is_string($row['metadata_json'] ?? null) ? (json_decode($row['metadata_json'], true) ?: []) : [];
        $plk = (string) ($meta['project_layer_id'] ?? '');
        if (($ik !== '' && isset($delSet[$ik])) || ($plk !== '' && isset($delSet[$plk]))) {
            $matchedDbIds[] = (int) $row['id'];
        }
    }
    if (!$matchedDbIds) {
        return 0;
    }
    $in = implode(',', array_fill(0, count($matchedDbIds), '?'));
    $pdo->prepare("DELETE FROM takeoff_count_markers WHERE layer_id IN ($in)")->execute($matchedDbIds);
    $pdo->prepare("DELETE FROM takeoff_linear_segments WHERE layer_id IN ($in)")->execute($matchedDbIds);
    $pdo->prepare("DELETE FROM takeoff_layers WHERE id IN ($in)")->execute($matchedDbIds);
    return count($matchedDbIds);
}

function assert_takeoff_object_versions(array $current, array $dirtyIds, array $deletedIds, array $baseVersions): void
{
    $map = takeoff_object_map($current);
    $conflicts = [];
    foreach (array_unique(array_merge($dirtyIds, $deletedIds)) as $rawId) {
        $id = (string) $rawId;
        $row = $map[$id]['row'] ?? null;
        $actual = (string) ($row['updated_at'] ?? $row['updatedAt'] ?? '');
        $expected = array_key_exists($id, $baseVersions) ? (string) ($baseVersions[$id] ?? '') : '';
        $missingEdit = $row === null && !in_array($id, $deletedIds, true);
        if ($expected !== '' && ($missingEdit || ($actual !== '' && $expected !== $actual))) {
            $conflicts[] = ['id' => $id, 'expected' => $expected, 'current' => $actual];
        }
    }
    if ($conflicts) {
        throw new TakeoffObjectConflict($conflicts);
    }
}

function assert_takeoff_save_base(array $current, array $input, int $revision): void
{
    $expected = $input['expected_revision'] ?? null;
    if ($expected !== null && $expected !== $revision) {
        $ids = ($input['dirty_layer_ids'] ?? []) ?: ['drawing'];
        throw new TakeoffObjectConflict(array_map(static fn($id) => [
            'id' => $id, 'expected' => $expected, 'current' => $revision, 'reason' => 'revision_mismatch',
        ], $ids));
    }

    $edited = array_intersect($input['existing_layer_ids'] ?? [], $input['dirty_layer_ids'] ?? []);
    $stored = array_map('strval', array_column($current['layers'] ?? [], 'client_uid'));
    $missing = array_values(array_diff($edited, $stored, $input['deleted_layer_ids']));
    if ($missing) {
        throw new TakeoffObjectConflict(array_map(static fn($id) => [
            'id' => $id, 'reason' => 'missing_layer',
        ], $missing));
    }
}

function merge_takeoff_save_snapshot(array $current, array $incoming, array $input, int $currentRevision = 0): array
{
    assert_takeoff_save_base($current, $input, $currentRevision);
    $dirtyIds = $input['dirty_object_ids'];
    $deletedIds = $input['deleted_object_ids'];
    assert_takeoff_object_versions($current, $dirtyIds, $deletedIds, $input['object_base_versions']);
    $deletedLayers = $input['deleted_layer_ids'];
    $layerIds = $input['dirty_layer_ids'] ?? null;
    $objectChanges = $incoming;
    $incoming = strip_deleted_layers_from_snapshot($incoming, $deletedLayers);
    $replacePages = isset($input['expected_revision']) && !empty($input['replace_layers'])
        && empty($input['partial_keepalive']) && !$dirtyIds && !$deletedIds && $input['dirty_page_numbers'];
    if ($replacePages) {
        $current = strip_deleted_layers_from_snapshot($current, $deletedLayers);
        return merge_takeoff_pages($current, $incoming, $input['dirty_page_numbers'], true);
    }
    if (!isset($current['layers'], $current['markers'], $current['segments'])) {
        if ($layerIds !== null) {
            $incoming = canonicalize_takeoff_patch_layers($incoming['layers'], $objectChanges, $dirtyIds, $deletedIds);
            $incoming = strip_deleted_layers_from_snapshot($incoming, $deletedLayers);
        }
        return merge_takeoff_objects($incoming, $incoming, [], $deletedIds);
    }
    $current = strip_deleted_layers_from_snapshot($current, $deletedLayers);

    if ($layerIds !== null) {
        $layerChanges = array_filter($incoming['layers'], static fn($row) =>
            is_array($row) && in_array((string) ($row['client_uid'] ?? $row['id'] ?? ''), $layerIds, true));
        $current['layers'] = merge_takeoff_layers($current['layers'], $layerChanges, true);
        $incoming = canonicalize_takeoff_patch_layers($current['layers'], $objectChanges, $dirtyIds, $deletedIds);
        return merge_takeoff_objects($current, $incoming, $dirtyIds, $deletedIds, $layerIds);
    }

    if ($dirtyIds || $deletedIds) {
        $current['layers'] = merge_takeoff_layers($incoming['layers'], $current['layers'], true);
        return merge_takeoff_objects($current, $incoming, $dirtyIds, $deletedIds);
    }
    if (!empty($input['partial_keepalive'])) {
        $incoming = array_replace($current, [
            'layers' => merge_takeoff_layers($current['layers'], $incoming['layers'], true),
        ]);
    }
    if ($input['dirty_page_numbers']) {
        $merged = merge_takeoff_pages($current, $incoming, $input['dirty_page_numbers']);
        if (!empty($input['replace_layers']) && empty($input['partial_keepalive'])) {
            $merged['layers'] = $incoming['layers'];
        }
        return $merged;
    }
    return $incoming;
}

function canonicalize_takeoff_patch_layers(array $layers, array $incoming, array $dirtyIds, array $deletedIds): array
{
    $keys = [];
    foreach ($layers as $layer) {
        $uid = (string) ($layer['client_uid'] ?? $layer['id'] ?? '');
        foreach ([$uid, $layer['integration_key'] ?? '',
            $layer['metadata_json']['project_layer_id'] ?? '', $layer['id'] ?? ''] as $key) {
            if ((string) $key !== '' && $uid !== '') $keys[(string) $key] = $uid;
        }
    }
    $pending = array_fill_keys(array_diff($dirtyIds, $deletedIds), '');
    foreach (['markers', 'segments'] as $kind) {
        foreach ($incoming[$kind] as &$row) {
            $id = (string) ($row['client_uid'] ?? '');
            if (!isset($pending[$id])) continue;
            $key = (string) ($row['layer_client_uid'] ?? $row['layer_id'] ?? '');
            if (isset($keys[$key])) {
                $row['layer_client_uid'] = $keys[$key];
                unset($pending[$id]);
            } else {
                $pending[$id] = $key;
            }
        }
        unset($row);
    }
    if ($pending) {
        throw new TakeoffObjectConflict(array_map(static fn($id, $layer) =>
            ['id' => (string) $id, 'layer_id' => $layer, 'reason' => 'missing_object_or_layer'],
            array_keys($pending), array_values($pending)));
    }
    return $incoming;
}

function takeoff_save_base_snapshot(PDO $pdo, int $drawingId, $stored, array $input): array
{
    $snapshot = (array) json_decode((string) $stored, true);
    if (isset($snapshot['layers'], $snapshot['markers'], $snapshot['segments']) || empty($input['inherit_legacy'])) {
        return $snapshot;
    }
    $snapshot = state_payload($pdo, $drawingId, '', true);
    $layerKeys = [];
    foreach ($snapshot['layers'] as &$layer) {
        $uid = (string) ($layer['metadata_json']['project_layer_id'] ?? $layer['client_uid']
            ?? $layer['integration_key'] ?? $layer['id'] ?? '');
        foreach ([$layer['id'] ?? '', $layer['client_uid'] ?? '', $layer['integration_key'] ?? ''] as $key) {
            if ((string) $key !== '') $layerKeys[(string) $key] = $uid;
        }
        $layer['client_uid'] = $uid;
    }
    unset($layer);
    foreach (['markers', 'segments'] as $kind) {
        foreach ($snapshot[$kind] as &$row) {
            $key = (string) ($row['layer_client_uid'] ?? $row['layer_id'] ?? '');
            $row['layer_client_uid'] = $layerKeys[$key] ?? $key;
            $row['client_uid'] = (string) (($row['client_uid'] ?? '') ?: ($row['id'] ?? ''));
        }
        unset($row);
    }
    unset($snapshot['scales']);
    return $snapshot;
}

function normalize_takeoff_layer_subtype(array $layer, array $metadata = []): string
{
    $raw = strtolower(trim((string) (
        $layer['takeoff_subtype']
        ?? $metadata['takeoff_subtype']
        ?? $layer['original_takeoff_type']
        ?? $layer['takeoff_type']
        ?? $layer['type']
        ?? ''
    )));
    if ($raw === 'linear_avg_with_drop' || $raw === 'linear avg. with drop' || $raw === 'linear avg with drop') {
        return 'linear_avg_with_drop';
    }
    if ($raw === 'linear_with_drop' || $raw === 'linear with drop') {
        return 'linear_with_drop';
    }
    if ($raw === 'count_by_distance' || $raw === 'count by distance') {
        return 'count_by_distance';
    }
    if ($raw === 'area' || $raw === 'area / volume' || $raw === 'vertical wall area' || $raw === 'volume') {
        return 'area';
    }
    if ($raw === 'linear') {
        return 'linear';
    }
    return 'count';
}

function calculate_takeoff_layer_quantities(array $layers, array $markers, array $segments): array
{
    $quantities = [];
    $avgMeta = [];
    foreach ($layers as $layer) {
        if (!is_array($layer))
            continue;
        $key = (string) ($layer['client_uid'] ?? $layer['id'] ?? '');
        if ($key === '')
            continue;
        $metadata = is_array($layer['metadata_json'] ?? null)
            ? $layer['metadata_json']
            : (json_decode((string) ($layer['metadata_json'] ?? '{}'), true) ?: []);
        $quantities[$key] = n($layer['baseQuantity'] ?? $layer['base_quantity']
            ?? $layer['seed_quantity'] ?? $metadata['base_quantity'] ?? 0);
        if (normalize_takeoff_layer_subtype($layer, $metadata) === 'linear_avg_with_drop') {
            $avgMeta[$key] = [
                'dropLength' => n($layer['dropLength'] ?? $layer['drop_length'] ?? $metadata['drop_length'] ?? $metadata['dropLength'] ?? 0),
                'multiplier' => n($layer['multiplier'] ?? $metadata['multiplier'] ?? 1, 1),
                'sumRounded' => 0.0,
                'count' => 0,
            ];
        }
    }
    foreach ($markers as $row) {
        if (!is_array($row))
            continue;
        $key = (string) ($row['layer_client_uid'] ?? $row['layer_id'] ?? '');
        if ($key !== '') {
            $quantities[$key] = ($quantities[$key] ?? 0) + n($row['quantity'] ?? $row['multiplier'] ?? 1, 1);
        }
    }
    foreach ($segments as $row) {
        if (!is_array($row))
            continue;
        $key = (string) ($row['layer_client_uid'] ?? $row['layer_id'] ?? '');
        if ($key === '')
            continue;
        if (isset($avgMeta[$key])) {
            $segMeta = is_array($row['metadata_json'] ?? null)
                ? $row['metadata_json']
                : (json_decode((string) ($row['metadata_json'] ?? '{}'), true) ?: []);
            $horizontal = $segMeta['horizontal_length'] ?? $row['measured_length'] ?? $row['total_length'] ?? 0;
            $avgMeta[$key]['sumRounded'] += round(n($horizontal));
            $avgMeta[$key]['count'] += 1;
        } else {
            $quantities[$key] = ($quantities[$key] ?? 0) + n($row['total_area'] ?? $row['total_length'] ?? $row['measured_length'] ?? 0);
        }
    }
    foreach ($avgMeta as $key => $info) {
        if ($info['count'] > 0) {
            $avgLen = $info['sumRounded'] / $info['count'];
            $quantities[$key] = round(($quantities[$key] ?? 0) + (($avgLen + $info['dropLength']) * $info['multiplier']), 4);
        }
    }
    return $quantities;
}

function recalculate_takeoff_snapshot_quantities(array $snapshot): array
{
    $quantities = calculate_takeoff_layer_quantities(
        is_array($snapshot['layers'] ?? null) ? $snapshot['layers'] : [],
        is_array($snapshot['markers'] ?? null) ? $snapshot['markers'] : [],
        is_array($snapshot['segments'] ?? null) ? $snapshot['segments'] : []
    );
    foreach ($snapshot['layers'] as &$layer) {
        if (!is_array($layer))
            continue;
        $key = (string) ($layer['client_uid'] ?? $layer['id'] ?? '');
        $metadata = is_array($layer['metadata_json'] ?? null) ? $layer['metadata_json'] : [];
        $baseQty = n($layer['baseQuantity'] ?? $layer['base_quantity']
            ?? $layer['seed_quantity'] ?? $metadata['base_quantity'] ?? 0);
        if ($key !== '') {
            $layer['baseQuantity'] = $baseQty;
            $layer['base_quantity'] = $baseQty;
            $layer['seed_quantity'] = $baseQty;
            $layer['quantity'] = $quantities[$key] ?? 0;
        }
    }
    unset($layer);
    foreach ($snapshot['summary'] as &$row) {
        if (!is_array($row))
            continue;
        $key = (string) ($row['layerUid'] ?? '');
        if ($key === '' || !array_key_exists($key, $quantities))
            continue;
        $oldQty = n($row['quantity'] ?? 0);
        $newQty = n($quantities[$key]);
        $factor = $oldQty > 0 ? $newQty / $oldQty : 0;
        $row['quantity'] = $newQty;
        foreach (['laborHours', 'material', 'labor', 'equipment', 'total', 'waste', 'markup'] as $field) {
            if (isset($row[$field]))
                $row[$field] = n($row[$field]) * $factor;
        }
    }
    unset($row);
    return $snapshot;
}

function sync_estimate_items(PDO $pdo, int $estimateId, array $summary, array $layerMap): void
{
    if (!$summary)
        return;
    $insert = $pdo->prepare(
        "INSERT INTO estimate_items
         (estimate_id, takeoff_layer_id, source_layer_key, catalog_item_id, source_type, is_quantity_locked_from_takeoff, name, group_name, quantity, unit_of_measure, unit_cost, unit_labor_time, labor_hours, material_cost, labor_cost, subtotal_cost, total_cost)
         VALUES (?, ?, ?, ?, 'takeoff', 1, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
    );
    $update = $pdo->prepare(
        "UPDATE estimate_items SET source_layer_key = ?, catalog_item_id = ?, source_type = 'takeoff', is_quantity_locked_from_takeoff = 1, name = ?, group_name = ?, quantity = ?, unit_of_measure = ?, unit_cost = ?, unit_labor_time = ?, labor_hours = ?, material_cost = ?, labor_cost = ?, subtotal_cost = ?, total_cost = ?, deleted_at = NULL WHERE estimate_id = ? AND takeoff_layer_id = ?"
    );
    foreach ($summary as $row) {
        if (!is_array($row))
            continue;
        $clientUid = (string) ($row['layerUid'] ?? '');
        $layerId = $layerMap[$clientUid] ?? 0;
        if ($layerId <= 0)
            continue;
        $qty = n($row['quantity'] ?? 0);
        $unitCost = n($row['unitCost'] ?? 0);
        $laborHours = n($row['laborHours'] ?? 0);
        $material = n($row['material'] ?? ($qty * $unitCost));
        $labor = n($row['labor'] ?? 0);
        $total = n($row['total'] ?? ($material + $labor));
        $common = [
            $clientUid !== '' ? $clientUid : null,
            !empty($row['itemId']) ? (int) $row['itemId'] : null,
            trim((string) ($row['item'] ?? 'Takeoff Item')) ?: 'Takeoff Item',
            $row['group'] ?? null,
            $qty,
            $row['unit'] ?? 'ea',
            $unitCost,
            $qty > 0 ? $laborHours / $qty : 0,
            $laborHours,
            $material,
            $labor,
            $material + $labor,
            $total,
        ];
        $exists = $pdo->prepare("SELECT id FROM estimate_items WHERE estimate_id = ? AND takeoff_layer_id = ? LIMIT 1");
        $exists->execute([$estimateId, $layerId]);
        if ($exists->fetchColumn()) {
            $update->execute(array_merge($common, [$estimateId, $layerId]));
        } else {
            $insert->execute(array_merge([$estimateId, $layerId], $common));
        }
    }
    $pdo->prepare("UPDATE estimates SET subtotal_cost = (SELECT COALESCE(SUM(subtotal_cost),0) FROM estimate_items WHERE estimate_id = ? AND deleted_at IS NULL), total_cost = (SELECT COALESCE(SUM(total_cost),0) FROM estimate_items WHERE estimate_id = ? AND deleted_at IS NULL) WHERE id = ?")
        ->execute([$estimateId, $estimateId, $estimateId]);
}

function state_payload(PDO $pdo, int $drawingId, string $estimateKey = '', bool $inheritLegacy = false): array
{
    if ($estimateKey !== '') {
        $stmt = $pdo->prepare("SELECT state_json, revision FROM takeoff_estimate_states WHERE estimate_key = ? AND drawing_id = ? LIMIT 1");
        $stmt->execute([$estimateKey, $drawingId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($row) {
            $snapshot = json_decode((string) $row['state_json'], true);
            if (is_array($snapshot)) {
                $snapshot['revision'] = (int) $row['revision'];
                $stmt = $pdo->prepare("SELECT project_id, drawing_id, page_number, scale_name, pixels_per_unit, unit, calibration_json, updated_at FROM takeoff_sheet_scales WHERE drawing_id = ? ORDER BY page_number");
                $stmt->execute([$drawingId]);
                $snapshot['scales'] = decode_json_fields($stmt->fetchAll(PDO::FETCH_ASSOC), ['calibration_json']);
                return $snapshot;
            }
        }
        if (!$inheritLegacy)
            return ['layers' => [], 'markers' => [], 'segments' => [], 'summary' => [], 'scales' => [], 'revision' => 0];
    }
    if ($inheritLegacy && takeoff_table_exists($pdo, 'takeoff_drawing_states')) {
        $stmt = $pdo->prepare("SELECT state_json FROM takeoff_drawing_states WHERE drawing_id = ? LIMIT 1");
        $stmt->execute([$drawingId]);
        $stored = $stmt->fetchColumn();
        if ($stored) {
            $snapshot = json_decode((string) $stored, true);
            if (is_array($snapshot) && isset($snapshot['layers'], $snapshot['markers'], $snapshot['segments'])) {
                $stmt = $pdo->prepare("SELECT id, project_id, drawing_id, page_number, scale_name, pixels_per_unit, unit, calibration_json, updated_at FROM takeoff_sheet_scales WHERE drawing_id = ? ORDER BY page_number");
                $stmt->execute([$drawingId]);
                $snapshot['scales'] = decode_json_fields($stmt->fetchAll(PDO::FETCH_ASSOC), ['calibration_json']);
                return $snapshot;
            }
        }
    }
    $stmt = $pdo->prepare("SELECT * FROM takeoff_layers WHERE drawing_id = ? ORDER BY page_number, id");
    $stmt->execute([$drawingId]);
    $layers = decode_json_fields($stmt->fetchAll(PDO::FETCH_ASSOC), ['metadata_json']);

    $markers = [];
    $segments = [];
    if ($layers) {
        $ids = array_column($layers, 'id');
        $in = implode(',', array_fill(0, count($ids), '?'));
        $stmt = $pdo->prepare("SELECT * FROM takeoff_count_markers WHERE layer_id IN ($in) ORDER BY id");
        $stmt->execute($ids);
        $markers = decode_json_fields($stmt->fetchAll(PDO::FETCH_ASSOC), ['metadata_json']);

        $stmt = $pdo->prepare("SELECT * FROM takeoff_linear_segments WHERE layer_id IN ($in) ORDER BY id");
        $stmt->execute($ids);
        $segments = decode_json_fields($stmt->fetchAll(PDO::FETCH_ASSOC), ['points_json', 'metadata_json']);
    }

    $stmt = $pdo->prepare("SELECT summary_json FROM takeoff_measurement_summaries WHERE drawing_id = ? ORDER BY created_at DESC LIMIT 1");
    $stmt->execute([$drawingId]);
    $summary = $stmt->fetchColumn();

    $scales = [];
    if (takeoff_table_exists($pdo, 'takeoff_sheet_scales')) {
        $stmt = $pdo->prepare("SELECT id, project_id, drawing_id, page_number, scale_name, pixels_per_unit, unit, calibration_json, updated_at FROM takeoff_sheet_scales WHERE drawing_id = ? ORDER BY page_number");
        $stmt->execute([$drawingId]);
        $scales = decode_json_fields($stmt->fetchAll(PDO::FETCH_ASSOC), ['calibration_json']);
    }

    return [
        'layers' => $layers,
        'markers' => $markers,
        'segments' => $segments,
        'summary' => $summary ? json_decode((string) $summary, true) : [],
        'scales' => $scales,
    ];
}

try {
    // Production runtime credentials are DML-only. Schema changes belong to
    // reviewed migrations; requests perform a read-only compatibility check.
    assert_takeoff_runtime_schema($pdo);

    switch ($action) {
        case 'bootstrap':
            out_json([
                'status' => 'success',
                'catalog' => catalog_payload($pdo),
                'assemblies' => assemblies_payload($pdo),
            ]);

        case 'state':
            $drawingId = i($_GET['drawing_id'] ?? $input['drawing_id'] ?? 0);
            $estimateKey = trim((string) ($_GET['estimate_key'] ?? $input['estimate_key'] ?? ''));
            $inheritLegacy = !empty($_GET['inherit_legacy'] ?? $input['inherit_legacy'] ?? false);
            if ($drawingId <= 0)
                out_json(['status' => 'error', 'msg' => 'drawing_id is required'], 422);
            if ($estimateKey === '')
                out_json(['status' => 'error', 'msg' => 'estimate_key is required'], 422);
            $projectId = takeoff_guard_drawing_access($pdo, $user, $drawingId, ProjectAccess::READ, i($_GET['project_id'] ?? $input['project_id'] ?? 0));
            $snapshot = state_payload($pdo, $drawingId, $estimateKey, $inheritLegacy);
            $workspace = fetch_takeoff_layer_name_workspace($pdo, $projectId, $estimateKey);
            $names = json_decode((string) ($workspace['state_json'] ?? '{}'), true);
            $snapshot = apply_layer_name_updates_to_snapshot($snapshot, normalize_takeoff_layer_name_updates($names['takeoffLayerNames'] ?? []));
            out_json(['status' => 'success', 'data' => $snapshot]);

        case 'revision':
            $drawingId = i($_GET['drawing_id'] ?? $input['drawing_id'] ?? 0);
            $estimateKey = trim((string) ($_GET['estimate_key'] ?? $input['estimate_key'] ?? ''));
            if ($drawingId <= 0)
                out_json(['status' => 'error', 'msg' => 'drawing_id is required'], 422);
            if ($estimateKey === '')
                out_json(['status' => 'error', 'msg' => 'estimate_key is required'], 422);
            takeoff_guard_drawing_access($pdo, $user, $drawingId, ProjectAccess::READ, i($_GET['project_id'] ?? $input['project_id'] ?? 0));
            $revisionStmt = $pdo->prepare("SELECT revision FROM takeoff_estimate_states WHERE estimate_key = ? AND drawing_id = ? LIMIT 1");
            $revisionStmt->execute([$estimateKey, $drawingId]);
            out_json(['status' => 'success', 'revision' => (int) ($revisionStmt->fetchColumn() ?: 0)]);

        case 'scale':
            $drawingId = i($_GET['drawing_id'] ?? $input['drawing_id'] ?? 0);
            $pageNumber = max(1, i($_GET['page_number'] ?? $input['page_number'] ?? 1, 1));
            $estimateKey = trim((string) ($_GET['estimate_key'] ?? $input['estimate_key'] ?? ''));
            if ($drawingId <= 0)
                out_json(['status' => 'error', 'msg' => 'drawing_id is required'], 422);
            if ($estimateKey === '')
                out_json(['status' => 'error', 'msg' => 'estimate_key is required'], 422);
            takeoff_guard_drawing_access($pdo, $user, $drawingId, ProjectAccess::READ, i($_GET['project_id'] ?? $input['project_id'] ?? 0));
            $stmt = $pdo->prepare("SELECT project_id, drawing_id, page_number, scale_name, pixels_per_unit, unit, calibration_json, updated_at FROM takeoff_sheet_scales WHERE drawing_id = ? AND page_number = ? LIMIT 1");
            $stmt->execute([$drawingId, $pageNumber]);
            $shared = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$shared) {
                $legacy = $pdo->prepare("SELECT project_id, drawing_id, page_number, scale_name, pixels_per_unit, unit, calibration_json, updated_at FROM takeoff_estimate_scales WHERE drawing_id = ? AND page_number = ? ORDER BY updated_at DESC LIMIT 1");
                $legacy->execute([$drawingId, $pageNumber]);
                $shared = $legacy->fetch(PDO::FETCH_ASSOC);
                if ($shared) {
                    $copy = $pdo->prepare("INSERT INTO takeoff_sheet_scales (project_id, drawing_id, page_number, scale_name, pixels_per_unit, unit, calibration_json) VALUES (?, ?, ?, ?, ?, ?, ?) ON DUPLICATE KEY UPDATE drawing_id=VALUES(drawing_id)");
                    $copy->execute([$shared['project_id'], $drawingId, $pageNumber, $shared['scale_name'], $shared['pixels_per_unit'], $shared['unit'], $shared['calibration_json']]);
                }
            }
            $rows = decode_json_fields(array_filter([$shared]), ['calibration_json']);
            out_json(['status' => 'success', 'data' => $rows[0] ?? null]);

        case 'save_scale':
            $drawingId = i($input['drawing_id'] ?? 0);
            $pageNumber = max(1, i($input['page_number'] ?? 1, 1));
            $pixelsPerUnit = n($input['pixels_per_unit'] ?? 0);
            $scaleName = trim((string) ($input['scale_name'] ?? 'Custom')) ?: 'Custom';
            $estimateKey = trim((string) ($input['estimate_key'] ?? ''));
            $applyToAll = !empty($input['apply_to_all']);
            $pageCount = max(1, i($input['page_count'] ?? 1, 1));
            if ($drawingId <= 0 || $pixelsPerUnit <= 0)
                out_json(['status' => 'error', 'msg' => 'drawing_id and a positive pixels_per_unit are required'], 422);
            if ($estimateKey === '')
                out_json(['status' => 'error', 'msg' => 'estimate_key is required'], 422);
            $projectId = takeoff_guard_drawing_access($pdo, $user, $drawingId, ProjectAccess::WRITE, i($input['project_id'] ?? 0));
            $userId = (int) $user['user_id'];
            $stmt = $pdo->prepare(
                "INSERT INTO takeoff_sheet_scales (project_id, drawing_id, page_number, scale_name, pixels_per_unit, unit, calibration_json, created_by, updated_by)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
                 ON DUPLICATE KEY UPDATE project_id=VALUES(project_id), scale_name=VALUES(scale_name), pixels_per_unit=VALUES(pixels_per_unit), unit=VALUES(unit), calibration_json=VALUES(calibration_json), updated_by=VALUES(updated_by), updated_at=CURRENT_TIMESTAMP"
            );
            if ($applyToAll && $pageCount > 1) {
                for ($p = 1; $p <= $pageCount; $p++) {
                    $stmt->execute([$projectId ?: null, $drawingId, $p, $scaleName, $pixelsPerUnit, $input['unit'] ?? 'ft', json_value($input['calibration_json'] ?? null), $userId, $userId]);
                }
            } else {
                $stmt->execute([$projectId ?: null, $drawingId, $pageNumber, $scaleName, $pixelsPerUnit, $input['unit'] ?? 'ft', json_value($input['calibration_json'] ?? null), $userId, $userId]);
            }
            $stmt = $pdo->prepare("SELECT project_id, drawing_id, page_number, scale_name, pixels_per_unit, unit, calibration_json, updated_at FROM takeoff_sheet_scales WHERE drawing_id = ? AND page_number = ? LIMIT 1");
            $stmt->execute([$drawingId, $pageNumber]);
            $rows = decode_json_fields(array_filter([$stmt->fetch(PDO::FETCH_ASSOC)]), ['calibration_json']);
            out_json(['status' => 'success', 'data' => $rows[0] ?? null]);

        case 'delete_scale':
            $drawingId = i($input['drawing_id'] ?? 0);
            $pageNumber = max(1, i($input['page_number'] ?? 1, 1));
            $estimateKey = trim((string) ($input['estimate_key'] ?? ''));
            if ($drawingId <= 0)
                out_json(['status' => 'error', 'msg' => 'drawing_id is required'], 422);
            if ($estimateKey === '')
                out_json(['status' => 'error', 'msg' => 'estimate_key is required'], 422);
            takeoff_guard_drawing_access($pdo, $user, $drawingId, ProjectAccess::WRITE, i($input['project_id'] ?? 0));
            $stmt = $pdo->prepare("DELETE FROM takeoff_sheet_scales WHERE drawing_id = ? AND page_number = ?");
            $stmt->execute([$drawingId, $pageNumber]);
            out_json(['status' => 'success']);

        case 'purge_deleted_layers':
            $projectId = i($input['project_id'] ?? 0);
            $estimateKey = trim((string) ($input['estimate_key'] ?? ''));
            $deletedLayerIds = array_values(array_unique(array_filter(
                array_map('strval', is_array($input['layer_ids'] ?? null) ? $input['layer_ids'] : []),
                static fn($id) => $id !== ''
            )));
            if ($projectId <= 0 || $estimateKey === '') {
                out_json(['status' => 'error', 'msg' => 'project_id and estimate_key are required'], 422);
            }
            takeoff_guard_project_access($pdo, $user, $projectId, ProjectAccess::WRITE);
            if (!$deletedLayerIds) {
                out_json(['status' => 'success', 'purged' => 0]);
            }
            $pdo->beginTransaction();
            try {
                lock_takeoff_layer_name_registry($pdo, $projectId, $estimateKey, []);
                strip_deleted_layers_from_project_estimate_states($pdo, $projectId, $estimateKey, $deletedLayerIds);
                $purged = purge_deleted_takeoff_layer_rows($pdo, $projectId, $estimateKey, $deletedLayerIds);
                $pdo->commit();
                out_json(['status' => 'success', 'purged' => $purged]);
            } catch (Throwable $purgeErr) {
                if ($pdo->inTransaction())
                    $pdo->rollBack();
                throw $purgeErr;
            }

        case 'save_state':
            $drawingId = i($input['drawing_id'] ?? 0);
            if ($drawingId <= 0)
                out_json(['status' => 'error', 'msg' => 'drawing_id is required'], 422);
            $estimateKey = trim((string) ($input['estimate_key'] ?? ''));
            if ($estimateKey === '')
                out_json(['status' => 'error', 'msg' => 'estimate_key is required'], 422);
            $projectId = takeoff_guard_drawing_access($pdo, $user, $drawingId, ProjectAccess::WRITE, i($input['project_id'] ?? 0));
            $layers = is_array($input['layers'] ?? null) ? $input['layers'] : [];
            $markers = is_array($input['markers'] ?? null) ? $input['markers'] : [];
            $segments = is_array($input['segments'] ?? null) ? $input['segments'] : [];
            $summary = is_array($input['summary'] ?? null) ? $input['summary'] : [];
            $dirtyPages = array_values(array_unique(array_filter(array_map('intval', is_array($input['dirty_page_numbers'] ?? null)
                ? $input['dirty_page_numbers'] : []), function ($page) {
                    return $page > 0;
                })));
            $dirtyObjectIds = array_values(array_unique(array_map('strval', is_array($input['dirty_object_ids'] ?? null) ? $input['dirty_object_ids'] : [])));
            $deletedObjectIds = array_values(array_unique(array_map('strval', is_array($input['deleted_object_ids'] ?? null) ? $input['deleted_object_ids'] : [])));
            $deletedLayerIds = array_values(array_unique(array_filter(array_map('strval', is_array($input['deleted_layer_ids'] ?? null) ? $input['deleted_layer_ids'] : []), function ($id) {
                return $id !== '';
            })));
            $objectBaseVersions = is_array($input['object_base_versions'] ?? null) ? $input['object_base_versions'] : [];
            $layerNameUpdates = normalize_takeoff_layer_name_updates($input['layer_name_updates'] ?? []);
            if (array_key_exists('dirty_layer_ids', $input) && !is_array($input['dirty_layer_ids'])) {
                out_json(['status' => 'error', 'msg' => 'dirty_layer_ids must be an array'], 422);
            }
            if (array_key_exists('existing_layer_ids', $input) && !is_array($input['existing_layer_ids'])) {
                out_json(['status' => 'error', 'msg' => 'existing_layer_ids must be an array'], 422);
            }
            $expectedRevision = null;
            if (array_key_exists('expected_revision', $input)) {
                $expectedRevision = filter_var($input['expected_revision'], FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
                if ($expectedRevision === false || is_bool($input['expected_revision'])) {
                    out_json(['status' => 'error', 'msg' => 'expected_revision must be a nonnegative integer'], 422);
                }
            }

            $saveWarning = null;
            try {
                $takeoffId = ensure_drawing_takeoff($pdo, $projectId, $drawingId);
                $mirrorDrawingId = takeoff_drawing_row_exists($pdo, $drawingId) ? $drawingId : null;

                $pdo->beginTransaction();
                // Every drawing in the estimate takes this workspace lock first.
                // Explicit renames become canonical before any drawing snapshot
                // is locked, so a later stale autosave cannot win by row id.
                $canonicalLayerNames = lock_takeoff_layer_name_registry($pdo, $projectId, $estimateKey, $layerNameUpdates);
                $ensureState = $pdo->prepare("INSERT IGNORE INTO takeoff_estimate_states (estimate_key, drawing_id, project_id, state_json, revision) VALUES (?, ?, ?, '{}', 0)");
                $ensureState->execute([$estimateKey, $drawingId, $projectId ?: null]);
                $currentStmt = $pdo->prepare("SELECT state_json, revision FROM takeoff_estimate_states WHERE estimate_key = ? AND drawing_id = ? LIMIT 1 FOR UPDATE");
                $currentStmt->execute([$estimateKey, $drawingId]);
                $currentRow = $currentStmt->fetch(PDO::FETCH_ASSOC) ?: [];
                $currentRevision = (int) ($currentRow['revision'] ?? 0);
                $currentSnapshot = takeoff_save_base_snapshot($pdo, $drawingId, $currentRow['state_json'] ?? '', $input);
                $isPartialKeepalive = !empty($input['partial_keepalive']);
                $saveOptions = [
                    'partial_keepalive' => $isPartialKeepalive,
                    'replace_layers' => !empty($input['replace_layers']),
                    'dirty_page_numbers' => $dirtyPages,
                    'dirty_object_ids' => $dirtyObjectIds,
                    'deleted_object_ids' => $deletedObjectIds,
                    'deleted_layer_ids' => $deletedLayerIds,
                    'object_base_versions' => $objectBaseVersions,
                    'dirty_layer_ids' => is_array($input['dirty_layer_ids'] ?? null)
                        ? array_map('strval', $input['dirty_layer_ids']) : null,
                    'existing_layer_ids' => array_map('strval', $input['existing_layer_ids'] ?? []),
                    'expected_revision' => $expectedRevision ?? $input['expected_revision'] ?? null,
                ];
                $incomingSnapshot = [
                    'layers' => $layers,
                    'markers' => $markers,
                    'segments' => $segments,
                    'summary' => $summary
                ];
                $snapshot = merge_takeoff_save_snapshot((array) $currentSnapshot, $incomingSnapshot, $saveOptions, $currentRevision);
                $snapshot = normalize_takeoff_snapshot_objects($snapshot);
                $snapshot = recalculate_takeoff_snapshot_quantities($snapshot);
                $layers = $snapshot['layers'];
                $markers = $snapshot['markers'];
                $segments = $snapshot['segments'];
                $summary = $snapshot['summary'];
                $snapshot = apply_layer_name_updates_to_snapshot($snapshot, $canonicalLayerNames ?? $layerNameUpdates);
                $layers = $snapshot['layers'];
                $stmt = $pdo->prepare(
                    "INSERT INTO takeoff_estimate_states (estimate_key, drawing_id, project_id, state_json, revision)
                 VALUES (?, ?, ?, ?, 1)
                 ON DUPLICATE KEY UPDATE project_id=VALUES(project_id), state_json=VALUES(state_json), revision=revision+1, updated_at=CURRENT_TIMESTAMP"
                );
                $stmt->execute([$estimateKey, $drawingId, $projectId ?: null, json_value($snapshot) ?? '{}']);
                $old = $pdo->prepare("SELECT id FROM takeoff_layers WHERE estimate_key = ? AND (drawing_id = ? OR (drawing_id IS NULL AND takeoff_id = ?))");
                $old->execute([$estimateKey, $drawingId, $takeoffId]);
                $oldIds = $old->fetchAll(PDO::FETCH_COLUMN);
                if ($oldIds) {
                    $in = implode(',', array_fill(0, count($oldIds), '?'));
                    $pdo->prepare("DELETE FROM takeoff_count_markers WHERE layer_id IN ($in)")->execute($oldIds);
                    $pdo->prepare("DELETE FROM takeoff_linear_segments WHERE layer_id IN ($in)")->execute($oldIds);
                    $pdo->prepare("DELETE FROM takeoff_layers WHERE id IN ($in)")->execute($oldIds);
                }
                if ($deletedLayerIds && $projectId > 0) {
                    strip_deleted_layers_from_project_estimate_states($pdo, $projectId, $estimateKey, $deletedLayerIds, $drawingId);
                    purge_deleted_takeoff_layer_rows($pdo, $projectId, $estimateKey, $deletedLayerIds);
                }

                $savedLayers = is_array($snapshot['layers'] ?? null) ? $snapshot['layers'] : $layers;
                $savedMarkers = is_array($snapshot['markers'] ?? null) ? $snapshot['markers'] : $markers;
                $savedSegments = is_array($snapshot['segments'] ?? null) ? $snapshot['segments'] : $segments;

                $hasLayerProjectIdCol = in_array('project_id', takeoff_columns($pdo, 'takeoff_layers'), true);
                $layerMap = [];
                $layerStmt = $pdo->prepare($hasLayerProjectIdCol ? "
                INSERT INTO takeoff_layers
                 (takeoff_id, project_id, integration_key, drawing_id, estimate_key, page_number, name, type, takeoff_type, unit_of_measure, group_name, catalog_item_id, assembly_id, color, symbol, symbol_size, quantity, visible, locked, tag, estimate_item_id, metadata_json)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            " : "
                INSERT INTO takeoff_layers
                 (takeoff_id, integration_key, drawing_id, estimate_key, page_number, name, type, takeoff_type, unit_of_measure, group_name, catalog_item_id, assembly_id, color, symbol, symbol_size, quantity, visible, locked, tag, estimate_item_id, metadata_json)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
            ");
                $computedLayerQuantities = calculate_takeoff_layer_quantities($savedLayers, $savedMarkers, $savedSegments);
                foreach ($savedLayers as $layer) {
                    if (!is_array($layer))
                        continue;
                    $layerClientId = (string) ($layer['client_uid'] ?? $layer['id'] ?? '');
                    $layerMetadata = is_array($layer['metadata_json'] ?? null) ? $layer['metadata_json'] : [];
                    $takeoffType = $layer['takeoff_type'] ?? $layer['type'] ?? 'count';
                    $subtype = normalize_takeoff_layer_subtype($layer, $layerMetadata);
                    if (in_array($subtype, ['linear', 'linear_with_drop', 'linear_avg_with_drop', 'count_by_distance'], true)) {
                        $takeoffType = str_replace('_', ' ', $subtype);
                        $layerMetadata['takeoff_subtype'] = $subtype;
                        $layerMetadata['drop_length'] = n($layer['drop_length'] ?? $layer['dropLength'] ?? $layerMetadata['drop_length'] ?? 0);
                        $layerMetadata['spacing'] = n($layer['spacing'] ?? $layerMetadata['spacing'] ?? 0);
                    }
                    if ($mirrorDrawingId === null) {
                        $layerMetadata['file_drawing_id'] = $drawingId;
                    }
                    if (isset($layer['difficulty'])) {
                        $layerMetadata['difficulty'] = (float) $layer['difficulty'];
                    }
                    if (isset($layer['multiplier'])) {
                        $layerMetadata['multiplier'] = (float) $layer['multiplier'];
                    }
                    $layerQty = $layerClientId !== '' && array_key_exists($layerClientId, $computedLayerQuantities)
                        ? $computedLayerQuantities[$layerClientId]
                        : n($layer['baseQuantity'] ?? $layer['base_quantity'] ?? $layer['seed_quantity'] ?? $layerMetadata['base_quantity'] ?? 0);
                    $layerParams = [$takeoffId];
                    if ($hasLayerProjectIdCol)
                        $layerParams[] = $projectId ?: null;
                    array_push(
                        $layerParams,
                        $layerClientId !== '' ? $layerClientId : null,
                        $mirrorDrawingId,
                        $estimateKey,
                        i($layer['page_number'] ?? 1, 1),
                        trim((string) ($layer['name'] ?? 'Takeoff Layer')) ?: 'Takeoff Layer',
                        $layer['type'] ?? 'mixed',
                        $takeoffType,
                        $layer['unit_of_measure'] ?? (($layer['takeoff_type'] ?? $layer['type'] ?? '') === 'linear' ? 'ft' : 'ea'),
                        $layer['group_name'] ?? $layer['tag'] ?? null,
                        !empty($layer['catalog_item_id']) ? (int) $layer['catalog_item_id'] : null,
                        !empty($layer['assembly_id']) ? (int) $layer['assembly_id'] : null,
                        $layer['color'] ?? '#2563eb',
                        $layer['symbol'] ?? 'circle',
                        $layer['symbol_size'] ?? null,
                        $layerQty,
                        !empty($layer['visible']) ? 1 : 0,
                        !empty($layer['locked']) ? 1 : 0,
                        $layer['tag'] ?? null,
                        !empty($layer['estimate_item_id']) && is_numeric($layer['estimate_item_id']) ? (int) $layer['estimate_item_id'] : null,
                        json_value($layerMetadata)
                    );
                    $layerStmt->execute($layerParams);
                    $clientId = (string) ($layer['client_uid'] ?? $layer['id'] ?? '');
                    if ($clientId !== '')
                        $layerMap[$clientId] = (int) $pdo->lastInsertId();
                }

                $markerStmt = $pdo->prepare(
                    "INSERT INTO takeoff_count_markers
                 (client_uid, layer_id, catalog_item_id, assembly_id, page_number, x, y, symbol, color, label, multiplier, quantity, notes, metadata_json)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                foreach ($savedMarkers as $marker) {
                    if (!is_array($marker))
                        continue;
                    $layerKey = (string) ($marker['layer_client_uid'] ?? $marker['layer_id'] ?? '');
                    $layerId = $layerMap[$layerKey] ?? i($marker['layer_id'] ?? 0);
                    if ($layerId <= 0)
                        continue;
                    $markerStmt->execute([
                        $marker['client_uid'] ?? null,
                        $layerId,
                        !empty($marker['catalog_item_id']) ? (int) $marker['catalog_item_id'] : null,
                        !empty($marker['assembly_id']) ? (int) $marker['assembly_id'] : null,
                        i($marker['page_number'] ?? 1, 1),
                        n($marker['x'] ?? 0),
                        n($marker['y'] ?? 0),
                        $marker['symbol'] ?? 'circle',
                        $marker['color'] ?? '#2563eb',
                        $marker['label'] ?? null,
                        n($marker['multiplier'] ?? 1, 1),
                        n($marker['quantity'] ?? 1, 1),
                        $marker['notes'] ?? null,
                        json_value($marker['metadata_json'] ?? null),
                    ]);
                }

                $segmentStmt = $pdo->prepare(
                    "INSERT INTO takeoff_linear_segments
                 (client_uid, layer_id, catalog_item_id, assembly_id, page_number, points_json, measured_length, multiplier, total_length, unit, color, stroke_width, label, metadata_json)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                foreach ($savedSegments as $segment) {
                    if (!is_array($segment))
                        continue;
                    $layerKey = (string) ($segment['layer_client_uid'] ?? $segment['layer_id'] ?? '');
                    $layerId = $layerMap[$layerKey] ?? i($segment['layer_id'] ?? 0);
                    if ($layerId <= 0)
                        continue;
                    $segmentStmt->execute([
                        $segment['client_uid'] ?? null,
                        $layerId,
                        !empty($segment['catalog_item_id']) ? (int) $segment['catalog_item_id'] : null,
                        !empty($segment['assembly_id']) ? (int) $segment['assembly_id'] : null,
                        i($segment['page_number'] ?? 1, 1),
                        json_value($segment['points_json'] ?? []),
                        n($segment['measured_length'] ?? 0),
                        n($segment['multiplier'] ?? 1, 1),
                        n($segment['total_length'] ?? 0),
                        $segment['unit'] ?? 'ft',
                        $segment['color'] ?? '#2563eb',
                        n($segment['stroke_width'] ?? 4, 4),
                        $segment['label'] ?? null,
                        json_value($segment['metadata_json'] ?? null),
                    ]);
                }

                $stmt = $pdo->prepare("INSERT INTO takeoff_measurement_summaries (drawing_id, summary_json) VALUES (?, ?)");
                $stmt->execute([$drawingId, json_value($summary) ?? '[]']);
                // Estimating is the sole writer of estimate_items. The browser sends
                // an estimate-scoped layer snapshot to its workspace owner, avoiding
                // the former bug where Takeoff silently updated the project's first estimate.
                apply_explicit_takeoff_layer_name_updates($pdo, $projectId, $estimateKey, $canonicalLayerNames ?? $layerNameUpdates);
                $savedData = state_payload($pdo, $drawingId, $estimateKey);
                $pdo->commit();
            } catch (TakeoffObjectConflict $conflict) {
                throw $conflict;
            } catch (Throwable $mirrorError) {
                if ($pdo->inTransaction())
                    $pdo->rollBack();
                if ($deletedLayerIds || !isset($incomingSnapshot)) {
                    throw $mirrorError;
                }
                error_log('Takeoff relational mirror failed: ' . $mirrorError->getMessage());
                // Preserve the authoritative JSON snapshot even when a legacy
                // relational mirror is unavailable. Re-lock and re-merge so a
                // concurrent save on another page cannot be overwritten here.
                $pdo->beginTransaction();
                $canonicalLayerNames = lock_takeoff_layer_name_registry($pdo, $projectId, $estimateKey, $layerNameUpdates);
                if ($canonicalLayerNames === null && $layerNameUpdates) {
                    throw $mirrorError;
                }
                $retryState = $pdo->prepare("SELECT state_json, revision FROM takeoff_estimate_states WHERE estimate_key = ? AND drawing_id = ? LIMIT 1 FOR UPDATE");
                $retryState->execute([$estimateKey, $drawingId]);
                $latestRow = $retryState->fetch(PDO::FETCH_ASSOC) ?: [];
                $latestSnapshot = takeoff_save_base_snapshot($pdo, $drawingId, $latestRow['state_json'] ?? '', $input);
                $retrySnapshot = merge_takeoff_save_snapshot((array) $latestSnapshot, $incomingSnapshot, $saveOptions, (int) ($latestRow['revision'] ?? 0));
                $retrySnapshot = normalize_takeoff_snapshot_objects($retrySnapshot);
                $retrySnapshot = recalculate_takeoff_snapshot_quantities($retrySnapshot);
                $retrySnapshot = apply_layer_name_updates_to_snapshot($retrySnapshot, $canonicalLayerNames ?? []);
                $retrySave = $pdo->prepare(
                    "INSERT INTO takeoff_estimate_states (estimate_key, drawing_id, project_id, state_json, revision) VALUES (?, ?, ?, ?, 1)
                     ON DUPLICATE KEY UPDATE project_id=VALUES(project_id), state_json=VALUES(state_json), revision=revision+1, updated_at=CURRENT_TIMESTAMP"
                );
                $retrySave->execute([$estimateKey, $drawingId, $projectId ?: null, json_value($retrySnapshot) ?? '{}']);
                $savedData = state_payload($pdo, $drawingId, $estimateKey);
                $pdo->commit();
                $saveWarning = 'Takeoff saved; relational mirror will retry on the next save.';
            }
            $response = ['status' => 'success', 'data' => $savedData];
            if ($saveWarning !== null) {
                $response['warning'] = $saveWarning;
            }
            out_json($response);

        case 'save_catalog_item':
            $item = is_array($input['item'] ?? null) ? $input['item'] : $input;
            $id = i($item['id'] ?? 0);
            if (trim((string) ($item['name'] ?? '')) === '')
                out_json(['status' => 'error', 'msg' => 'name is required'], 422);
            if ($id > 0) {
                $stmt = $pdo->prepare(
                    "UPDATE catalog_items SET catalog_id=?, category_id=?, name=?, description=?, sku=?, item_type=?, cost_type=?,
                     unit_of_measure=?, unit_cost=?, material_cost=?, labor_cost=?, equipment_cost=?, subcontractor_cost=?,
                     labor_hours=?, labor_rate=?, markup=?, waste_factor=?, size=?, diameter=?, trade_size=?, thickness=?,
                     gauge=?, material=?, color=?, symbol=?, cost_code=?, masterformat=?, uniformat=?, attachment_url=?,
                     tags=?, attributes_json=?, active=? WHERE id=?"
                );
                $stmt->execute([
                    i($item['catalog_id'] ?? 1, 1),
                    !empty($item['category_id']) ? (int) $item['category_id'] : null,
                    trim((string) $item['name']),
                    $item['description'] ?? null,
                    $item['sku'] ?? null,
                    $item['item_type'] ?? 'Part',
                    $item['cost_type'] ?? null,
                    $item['unit_of_measure'] ?? 'ea',
                    n($item['unit_cost'] ?? 0),
                    n($item['material_cost'] ?? 0),
                    n($item['labor_cost'] ?? 0),
                    n($item['equipment_cost'] ?? 0),
                    n($item['subcontractor_cost'] ?? 0),
                    n($item['labor_hours'] ?? 0),
                    n($item['labor_rate'] ?? 0),
                    n($item['markup'] ?? 0),
                    n($item['waste_factor'] ?? 0),
                    $item['size'] ?? null,
                    $item['diameter'] ?? null,
                    $item['trade_size'] ?? null,
                    $item['thickness'] ?? null,
                    $item['gauge'] ?? null,
                    $item['material'] ?? null,
                    $item['color'] ?? '#2563eb',
                    $item['symbol'] ?? 'circle',
                    $item['cost_code'] ?? null,
                    $item['masterformat'] ?? null,
                    $item['uniformat'] ?? null,
                    $item['attachment_url'] ?? null,
                    json_value($item['tags'] ?? null),
                    json_value($item['attributes_json'] ?? null),
                    !empty($item['active']) ? 1 : 0,
                    $id,
                ]);
            } else {
                $stmt = $pdo->prepare(
                    "INSERT INTO catalog_items
                     (catalog_id, category_id, name, description, sku, item_type, cost_type, unit_of_measure, unit_cost,
                      material_cost, labor_cost, equipment_cost, subcontractor_cost, labor_hours, labor_rate, markup,
                      waste_factor, size, diameter, trade_size, thickness, gauge, material, color, symbol, cost_code,
                      masterformat, uniformat, attachment_url, tags, attributes_json, active)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)"
                );
                $stmt->execute([
                    i($item['catalog_id'] ?? 1, 1),
                    !empty($item['category_id']) ? (int) $item['category_id'] : null,
                    trim((string) $item['name']),
                    $item['description'] ?? null,
                    $item['sku'] ?? null,
                    $item['item_type'] ?? 'Part',
                    $item['cost_type'] ?? null,
                    $item['unit_of_measure'] ?? 'ea',
                    n($item['unit_cost'] ?? 0),
                    n($item['material_cost'] ?? 0),
                    n($item['labor_cost'] ?? 0),
                    n($item['equipment_cost'] ?? 0),
                    n($item['subcontractor_cost'] ?? 0),
                    n($item['labor_hours'] ?? 0),
                    n($item['labor_rate'] ?? 0),
                    n($item['markup'] ?? 0),
                    n($item['waste_factor'] ?? 0),
                    $item['size'] ?? null,
                    $item['diameter'] ?? null,
                    $item['trade_size'] ?? null,
                    $item['thickness'] ?? null,
                    $item['gauge'] ?? null,
                    $item['material'] ?? null,
                    $item['color'] ?? '#2563eb',
                    $item['symbol'] ?? 'circle',
                    $item['cost_code'] ?? null,
                    $item['masterformat'] ?? null,
                    $item['uniformat'] ?? null,
                    $item['attachment_url'] ?? null,
                    json_value($item['tags'] ?? null),
                    json_value($item['attributes_json'] ?? null),
                    !empty($item['active']) ? 1 : 0,
                ]);
                $id = (int) $pdo->lastInsertId();
            }
            out_json(['status' => 'success', 'id' => $id, 'catalog' => catalog_payload($pdo)]);

        case 'delete_catalog_item':
            $id = i($input['id'] ?? $_POST['id'] ?? 0);
            if ($id <= 0)
                out_json(['status' => 'error', 'msg' => 'id is required'], 422);
            $stmt = $pdo->prepare("UPDATE catalog_items SET active = 0 WHERE id = ?");
            $stmt->execute([$id]);
            out_json(['status' => 'success']);

        case 'save_assembly':
            $assembly = is_array($input['assembly'] ?? null) ? $input['assembly'] : $input;
            $components = is_array($assembly['items'] ?? null) ? $assembly['items'] : [];
            $id = i($assembly['id'] ?? 0);
            if (trim((string) ($assembly['name'] ?? '')) === '')
                out_json(['status' => 'error', 'msg' => 'name is required'], 422);
            $pdo->beginTransaction();
            if ($id > 0) {
                $stmt = $pdo->prepare("UPDATE assemblies SET name=?, description=?, unit_of_measure=?, override_cost=?, active=? WHERE id=?");
                $stmt->execute([
                    trim((string) $assembly['name']),
                    $assembly['description'] ?? null,
                    $assembly['unit_of_measure'] ?? 'ea',
                    ($assembly['override_cost'] ?? '') === '' ? null : n($assembly['override_cost']),
                    !empty($assembly['active']) ? 1 : 0,
                    $id,
                ]);
                $pdo->prepare("DELETE FROM assembly_items WHERE assembly_id = ?")->execute([$id]);
            } else {
                $stmt = $pdo->prepare("INSERT INTO assemblies (name, description, unit_of_measure, override_cost, active) VALUES (?, ?, ?, ?, ?)");
                $stmt->execute([
                    trim((string) $assembly['name']),
                    $assembly['description'] ?? null,
                    $assembly['unit_of_measure'] ?? 'ea',
                    ($assembly['override_cost'] ?? '') === '' ? null : n($assembly['override_cost']),
                    !empty($assembly['active']) ? 1 : 0,
                ]);
                $id = (int) $pdo->lastInsertId();
            }
            $stmt = $pdo->prepare(
                "INSERT INTO assembly_items (assembly_id, catalog_item_id, quantity, ratio_type, spacing_value, waste_factor, notes)
                 VALUES (?, ?, ?, ?, ?, ?, ?)"
            );
            foreach ($components as $component) {
                if (!is_array($component) || empty($component['catalog_item_id']))
                    continue;
                $stmt->execute([
                    $id,
                    (int) $component['catalog_item_id'],
                    n($component['quantity'] ?? 1, 1),
                    $component['ratio_type'] ?? 'per_unit',
                    ($component['spacing_value'] ?? '') === '' ? null : n($component['spacing_value']),
                    n($component['waste_factor'] ?? 0),
                    $component['notes'] ?? null,
                ]);
            }
            $pdo->commit();
            out_json(['status' => 'success', 'id' => $id, 'assemblies' => assemblies_payload($pdo)]);

        case 'delete_assembly':
            $id = i($input['id'] ?? $_POST['id'] ?? 0);
            if ($id <= 0)
                out_json(['status' => 'error', 'msg' => 'id is required'], 422);
            $stmt = $pdo->prepare("UPDATE assemblies SET active = 0 WHERE id = ?");
            $stmt->execute([$id]);
            out_json(['status' => 'success']);

        default:
            out_json(['status' => 'error', 'msg' => 'Invalid action'], 404);
    }
} catch (TakeoffObjectConflict $e) {
    if ($pdo->inTransaction())
        $pdo->rollBack();
    out_json([
        'status' => 'error',
        'code' => 'object_conflict',
        'msg' => $e->getMessage(),
        'conflicts' => $e->conflicts
    ], 409);
} catch (Throwable $e) {
    if ($pdo->inTransaction())
        $pdo->rollBack();
    error_log('takeoff.php: ' . get_class($e) . ': ' . $e->getMessage());
    out_json(['status' => 'error', 'code' => 'takeoff_storage_unavailable', 'msg' => 'Takeoff storage is temporarily unavailable.'], 500);
}
