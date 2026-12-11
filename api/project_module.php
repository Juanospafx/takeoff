<?php
declare(strict_types=1);


require_once __DIR__ . '/../core/auth/session.php';

header('Content-Type: application/json; charset=utf-8');

$input = json_decode(file_get_contents('php://input'), true);
if (!is_array($input)) $input = [];
$action = $_GET['action'] ?? $_POST['action'] ?? $input['action'] ?? null;

$readActions = ['list', 'detail', 'templates'];
$mutationActions = ['save', 'copy', 'archive', 'delete', 'document_action', 'convert_to_template', 'apply_template'];

$projectMutationCapability = in_array($action, ['save', 'copy', 'document_action'], true)
    ? 'project.write'
    : null;
$user = takeoff_guard_api_action($action, $readActions, $mutationActions, 'list', null, true, $projectMutationCapability);

require_once __DIR__ . '/../core/db/connection.php';
require_once __DIR__ . '/../core/auth/ProjectAccess.php';
require_once __DIR__ . '/../core/services/ProjectTemplateService.php';

function project_json(array $payload, int $status = 200): void
{
    http_response_code($status);
    echo json_encode($payload, JSON_UNESCAPED_SLASHES);
    exit;
}

function project_int($value, int $default = 0): int
{
    return is_numeric($value) ? (int)$value : $default;
}

function project_date_or_null($value): ?string
{
    $value = trim((string)($value ?? ''));
    if ($value === '') return null;
    try {
        $date = new DateTimeImmutable($value);
    } catch (Throwable $e) {
        return null;
    }
    $year = (int)$date->format('Y');
    if ($year < 2000 || $year > 2100) return null;
    return $date->format('Y-m-d');
}

function project_datetime_or_null($value): ?string
{
    $value = trim((string)($value ?? ''));
    if ($value === '') return null;
    try {
        $date = new DateTimeImmutable($value);
    } catch (Throwable $e) {
        return null;
    }
    $year = (int)$date->format('Y');
    if ($year < 2000 || $year > 2100) return null;
    return $date->format('Y-m-d H:i:s');
}

function project_json_value($value): ?string
{
    if ($value === null || $value === '') return null;
    if (is_string($value)) {
        json_decode($value, true);
        if (json_last_error() === JSON_ERROR_NONE) return $value;
    }
    $encoded = json_encode($value, JSON_UNESCAPED_SLASHES);
    return $encoded === false ? null : $encoded;
}

function project_table_exists(PDO $pdo, string $table): bool
{
    try {
        $stmt = $pdo->prepare('SELECT 1 FROM information_schema.tables WHERE table_schema=DATABASE() AND table_name=? LIMIT 1');
        $stmt->execute([$table]);
        if ($stmt->fetchColumn()) return true;
    } catch (Throwable $e) {}
    try {
        $stmt = $pdo->query("SELECT 1 FROM {$table} LIMIT 1");
        return $stmt !== false;
    } catch (Throwable $e) {
        return false;
    }
}

function project_column_exists(PDO $pdo, string $table, string $column): bool
{
    static $cache = [];
    $key = spl_object_hash($pdo) . ':' . $table . ':' . $column;
    if (array_key_exists($key, $cache)) return $cache[$key];
    $found = false;
    try {
        $stmt = $pdo->query("SHOW COLUMNS FROM `{$table}` LIKE " . $pdo->quote($column));
        $found = (bool)($stmt && $stmt->fetch(PDO::FETCH_ASSOC));
    } catch (Throwable $e) {
        $found = false;
    }
    $cache[$key] = $found;
    return $found;
}

function project_deep_clone(PDO $pdo, int $sourceId, int $newId): void
{
    $inTransaction = $pdo->inTransaction();
    if (!$inTransaction) {
        $pdo->beginTransaction();
    }
    try {
        $folderMap = [];
        $docFolderMap = [];
        $fileMap = [];
        $docMap = [];
        $takeoffMap = [];
        $layerMap = [];
        $estimateMap = [];

        // 1. Folders
        if (project_table_exists($pdo, 'folders')) {
            $stmt = $pdo->prepare("SELECT * FROM folders WHERE project_id = ? ORDER BY COALESCE(parent_id, 0) ASC, id ASC");
            $stmt->execute([$sourceId]);
            $folders = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($folders as $f) {
                $oldFid = (int)$f['id'];
                unset($f['id'], $f['created_at'], $f['updated_at']);
                $f['project_id'] = $newId;
                if (isset($f['parent_id']) && $f['parent_id'] !== null && isset($folderMap[(int)$f['parent_id']])) {
                    $f['parent_id'] = $folderMap[(int)$f['parent_id']];
                }
                $cols = array_keys($f);
                $ins = $pdo->prepare("INSERT INTO folders (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
                $ins->execute(array_values($f));
                $folderMap[$oldFid] = (int)$pdo->lastInsertId();
            }
        }

        // 1b. Document Folders
        if (project_table_exists($pdo, 'document_folders')) {
            $stmt = $pdo->prepare("SELECT * FROM document_folders WHERE project_id = ? ORDER BY COALESCE(parent_folder_id, 0) ASC, id ASC");
            $stmt->execute([$sourceId]);
            $docFolders = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($docFolders as $df) {
                $oldDfid = (int)$df['id'];
                unset($df['id'], $df['created_at'], $df['updated_at'], $df['deleted_at']);
                $df['project_id'] = $newId;
                if (isset($df['parent_folder_id']) && $df['parent_folder_id'] !== null && isset($docFolderMap[(int)$df['parent_folder_id']])) {
                    $df['parent_folder_id'] = $docFolderMap[(int)$df['parent_folder_id']];
                }
                $cols = array_keys($df);
                $ins = $pdo->prepare("INSERT INTO document_folders (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
                $ins->execute(array_values($df));
                $docFolderMap[$oldDfid] = (int)$pdo->lastInsertId();
            }
        }

        // 2. Files
        if (project_table_exists($pdo, 'files')) {
            $stmt = $pdo->prepare("SELECT * FROM files WHERE project_id = ? AND deleted_at IS NULL");
            $stmt->execute([$sourceId]);
            $files = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($files as $fl) {
                $oldFlId = (int)$fl['id'];
                unset($fl['id'], $fl['created_at'], $fl['updated_at'], $fl['deleted_at']);
                $fl['project_id'] = $newId;
                if (isset($fl['folder_id']) && $fl['folder_id'] !== null && isset($folderMap[(int)$fl['folder_id']])) {
                    $fl['folder_id'] = $folderMap[(int)$fl['folder_id']];
                }
                $cols = array_keys($fl);
                $ins = $pdo->prepare("INSERT INTO files (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
                $ins->execute(array_values($fl));
                $fileMap[$oldFlId] = (int)$pdo->lastInsertId();
            }
        }

        // 2b. Project Documents
        if (project_table_exists($pdo, 'project_documents')) {
            $stmt = $pdo->prepare("SELECT * FROM project_documents WHERE project_id = ? AND deleted_at IS NULL");
            $stmt->execute([$sourceId]);
            $docs = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($docs as $dc) {
                $oldDcId = (int)$dc['id'];
                unset($dc['id'], $dc['created_at'], $dc['updated_at'], $dc['deleted_at']);
                $dc['project_id'] = $newId;
                if (isset($dc['document_folder_id']) && $dc['document_folder_id'] !== null && isset($docFolderMap[(int)$dc['document_folder_id']])) {
                    $dc['document_folder_id'] = $docFolderMap[(int)$dc['document_folder_id']];
                }
                if (isset($dc['file_id']) && $dc['file_id'] !== null && isset($fileMap[(int)$dc['file_id']])) {
                    $dc['file_id'] = $fileMap[(int)$dc['file_id']];
                }
                $cols = array_keys($dc);
                $ins = $pdo->prepare("INSERT INTO project_documents (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
                $ins->execute(array_values($dc));
                $docMap[$oldDcId] = (int)$pdo->lastInsertId();
            }
        }

        // 3. Takeoffs
        if (project_table_exists($pdo, 'takeoffs')) {
            $stmt = $pdo->prepare("SELECT * FROM takeoffs WHERE project_id = ? AND deleted_at IS NULL");
            $stmt->execute([$sourceId]);
            $takeoffs = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($takeoffs as $tk) {
                $oldTkId = (int)$tk['id'];
                unset($tk['id'], $tk['created_at'], $tk['updated_at'], $tk['deleted_at']);
                $tk['project_id'] = $newId;
                if (isset($tk['drawing_id']) && $tk['drawing_id'] !== null) {
                    if (isset($fileMap[(int)$tk['drawing_id']])) $tk['drawing_id'] = $fileMap[(int)$tk['drawing_id']];
                    elseif (isset($docMap[(int)$tk['drawing_id']])) $tk['drawing_id'] = $docMap[(int)$tk['drawing_id']];
                }
                $cols = array_keys($tk);
                $ins = $pdo->prepare("INSERT INTO takeoffs (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
                $ins->execute(array_values($tk));
                $takeoffMap[$oldTkId] = (int)$pdo->lastInsertId();
            }
        }

        // 4. Takeoff Layers
        if (project_table_exists($pdo, 'takeoff_layers')) {
            $layerOrderBy = project_column_exists($pdo, 'takeoff_layers', 'sort_order') ? 'ORDER BY sort_order ASC, id ASC' : 'ORDER BY id ASC';
            $stmt = $pdo->prepare("SELECT * FROM takeoff_layers WHERE project_id = ? AND deleted_at IS NULL {$layerOrderBy}");
            $stmt->execute([$sourceId]);
            $layers = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($layers as $ly) {
                $oldLyId = (int)$ly['id'];
                unset($ly['id'], $ly['created_at'], $ly['updated_at'], $ly['deleted_at']);
                $ly['project_id'] = $newId;
                if (isset($ly['takeoff_id']) && isset($takeoffMap[(int)$ly['takeoff_id']])) {
                    $ly['takeoff_id'] = $takeoffMap[(int)$ly['takeoff_id']];
                }
                if (isset($ly['drawing_id']) && $ly['drawing_id'] !== null) {
                    if (isset($fileMap[(int)$ly['drawing_id']])) $ly['drawing_id'] = $fileMap[(int)$ly['drawing_id']];
                    elseif (isset($docMap[(int)$ly['drawing_id']])) $ly['drawing_id'] = $docMap[(int)$ly['drawing_id']];
                }
                $cols = array_keys($ly);
                $ins = $pdo->prepare("INSERT INTO takeoff_layers (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
                $ins->execute(array_values($ly));
                $layerMap[$oldLyId] = (int)$pdo->lastInsertId();
            }
        }

        // 5. Takeoff Count Markers
        if (project_table_exists($pdo, 'takeoff_count_markers') && !empty($layerMap)) {
            $layerIds = array_keys($layerMap);
            $inClause = implode(',', array_fill(0, count($layerIds), '?'));
            $stmt = $pdo->prepare("SELECT * FROM takeoff_count_markers WHERE layer_id IN ($inClause)");
            $stmt->execute($layerIds);
            $markers = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($markers as $mk) {
                unset($mk['id'], $mk['created_at'], $mk['updated_at']);
                $mk['layer_id'] = $layerMap[(int)$mk['layer_id']] ?? $mk['layer_id'];
                if (isset($mk['file_id']) && isset($fileMap[(int)$mk['file_id']])) {
                    $mk['file_id'] = $fileMap[(int)$mk['file_id']];
                }
                if (isset($mk['drawing_id']) && isset($fileMap[(int)$mk['drawing_id']])) {
                    $mk['drawing_id'] = $fileMap[(int)$mk['drawing_id']];
                }
                $cols = array_keys($mk);
                $ins = $pdo->prepare("INSERT INTO takeoff_count_markers (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
                $ins->execute(array_values($mk));
            }
        }

        // 6. Takeoff Linear Segments
        if (project_table_exists($pdo, 'takeoff_linear_segments') && !empty($layerMap)) {
            $layerIds = array_keys($layerMap);
            $inClause = implode(',', array_fill(0, count($layerIds), '?'));
            $stmt = $pdo->prepare("SELECT * FROM takeoff_linear_segments WHERE layer_id IN ($inClause)");
            $stmt->execute($layerIds);
            $segments = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($segments as $sg) {
                unset($sg['id'], $sg['created_at'], $sg['updated_at']);
                $sg['layer_id'] = $layerMap[(int)$sg['layer_id']] ?? $sg['layer_id'];
                if (isset($sg['file_id']) && isset($fileMap[(int)$sg['file_id']])) {
                    $sg['file_id'] = $fileMap[(int)$sg['file_id']];
                }
                if (isset($sg['drawing_id']) && isset($fileMap[(int)$sg['drawing_id']])) {
                    $sg['drawing_id'] = $fileMap[(int)$sg['drawing_id']];
                }
                $cols = array_keys($sg);
                $ins = $pdo->prepare("INSERT INTO takeoff_linear_segments (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
                $ins->execute(array_values($sg));
            }
        }

        // 7. Scales (takeoff_sheet_scales & drawing_scales)
        if (project_table_exists($pdo, 'takeoff_sheet_scales')) {
            $stmt = $pdo->prepare("SELECT * FROM takeoff_sheet_scales WHERE project_id = ?");
            $stmt->execute([$sourceId]);
            $scales = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($scales as $sc) {
                unset($sc['id'], $sc['created_at'], $sc['updated_at']);
                $sc['project_id'] = $newId;
                if (isset($sc['drawing_id']) && isset($fileMap[(int)$sc['drawing_id']])) {
                    $sc['drawing_id'] = $fileMap[(int)$sc['drawing_id']];
                }
                $cols = array_keys($sc);
                $ins = $pdo->prepare("INSERT INTO takeoff_sheet_scales (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
                $ins->execute(array_values($sc));
            }
        }
        if (project_table_exists($pdo, 'drawing_scales')) {
            $stmt = $pdo->prepare("SELECT * FROM drawing_scales WHERE project_id = ?");
            $stmt->execute([$sourceId]);
            $dscales = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($dscales as $dsc) {
                unset($dsc['id'], $dsc['created_at'], $dsc['updated_at']);
                $dsc['project_id'] = $newId;
                if (isset($dsc['drawing_id']) && isset($fileMap[(int)$dsc['drawing_id']])) {
                    $dsc['drawing_id'] = $fileMap[(int)$dsc['drawing_id']];
                }
                $cols = array_keys($dsc);
                $ins = $pdo->prepare("INSERT INTO drawing_scales (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
                $ins->execute(array_values($dsc));
            }
        }

        // 8. Estimates
        if (project_table_exists($pdo, 'estimates')) {
            $stmt = $pdo->prepare("SELECT * FROM estimates WHERE project_id = ? AND deleted_at IS NULL");
            $stmt->execute([$sourceId]);
            $estimates = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($estimates as $est) {
                $oldEstId = (int)$est['id'];
                unset($est['id'], $est['created_at'], $est['updated_at'], $est['deleted_at']);
                $est['project_id'] = $newId;
                $cols = array_keys($est);
                $ins = $pdo->prepare("INSERT INTO estimates (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
                $ins->execute(array_values($est));
                $estimateMap[$oldEstId] = (int)$pdo->lastInsertId();
            }
        }

        // 9. Estimate Items
        if (project_table_exists($pdo, 'estimate_items') && !empty($estimateMap)) {
            $estIds = array_keys($estimateMap);
            $inClause = implode(',', array_fill(0, count($estIds), '?'));
            $itemOrderBy = project_column_exists($pdo, 'estimate_items', 'sort_order') ? 'ORDER BY sort_order ASC, id ASC' : 'ORDER BY id ASC';
            $stmt = $pdo->prepare("SELECT * FROM estimate_items WHERE estimate_id IN ($inClause) AND deleted_at IS NULL {$itemOrderBy}");
            $stmt->execute($estIds);
            $estItems = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($estItems as $ei) {
                unset($ei['id'], $ei['created_at'], $ei['updated_at'], $ei['deleted_at']);
                if (array_key_exists('project_id', $ei)) {
                    $ei['project_id'] = $newId;
                }
                if (isset($ei['estimate_id']) && isset($estimateMap[(int)$ei['estimate_id']])) {
                    $ei['estimate_id'] = $estimateMap[(int)$ei['estimate_id']];
                }
                if (isset($ei['takeoff_layer_id']) && isset($layerMap[(int)$ei['takeoff_layer_id']])) {
                    $ei['takeoff_layer_id'] = $layerMap[(int)$ei['takeoff_layer_id']];
                }
                $cols = array_keys($ei);
                $ins = $pdo->prepare("INSERT INTO estimate_items (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
                $ins->execute(array_values($ei));
            }
        }

        // 10. Estimate Markups
        if (project_table_exists($pdo, 'estimate_markups') && !empty($estimateMap)) {
            $estIds = array_keys($estimateMap);
            $inClause = implode(',', array_fill(0, count($estIds), '?'));
            $stmt = $pdo->prepare("SELECT * FROM estimate_markups WHERE estimate_id IN ($inClause)");
            $stmt->execute($estIds);
            $markups = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($markups as $mkp) {
                unset($mkp['id'], $mkp['created_at'], $mkp['updated_at']);
                $mkp['estimate_id'] = $estimateMap[(int)$mkp['estimate_id']] ?? $mkp['estimate_id'];
                $cols = array_keys($mkp);
                $ins = $pdo->prepare("INSERT INTO estimate_markups (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
                $ins->execute(array_values($mkp));
            }
        }

        // 11. Estimate Workspace States (Preserves Summary rates, margins, markups, taxes, notes & groups)
        if (project_table_exists($pdo, 'estimate_workspace_states') && !empty($estimateMap)) {
            $estIds = array_keys($estimateMap);
            $inClause = implode(',', array_fill(0, count($estIds), '?'));
            $stmt = $pdo->prepare("SELECT * FROM estimate_workspace_states WHERE estimate_id IN ($inClause)");
            $stmt->execute($estIds);
            $wsRows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
            foreach ($wsRows as $ws) {
                $oldEstId = (int)$ws['estimate_id'];
                $newEstId = $estimateMap[$oldEstId] ?? null;
                if (!$newEstId) continue;
                unset($ws['id'], $ws['created_at'], $ws['updated_at']);
                $ws['estimate_id'] = $newEstId;
                $ws['project_id'] = $newId;
                $newClientId = 'estimate_' . substr(md5($newId . '_' . $newEstId . '_' . uniqid('', true)), 0, 14);
                $ws['client_estimate_id'] = $newClientId;
                if (!empty($ws['state_json'])) {
                    $decoded = json_decode((string)$ws['state_json'], true);
                    if (is_array($decoded)) {
                        $decoded['id'] = $newClientId;
                        $decoded['dbEstimateId'] = $newEstId;
                        $decoded['estimateItemId'] = $newEstId;
                        $decoded['projectId'] = $newId;
                        $ws['state_json'] = json_encode($decoded, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    }
                }
                $cols = array_keys($ws);
                $ins = $pdo->prepare("INSERT INTO estimate_workspace_states (" . implode(', ', $cols) . ") VALUES (" . implode(', ', array_fill(0, count($cols), '?')) . ")");
                $ins->execute(array_values($ws));
            }
        }

        if (!$inTransaction) {
            $pdo->commit();
        }
    } catch (Throwable $e) {
        if (!$inTransaction && $pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }
}

function project_validate_schema(PDO $pdo): void
{
    $requiredTables = ['projects', 'project_templates'];
    foreach ($requiredTables as $table) {
        if (!project_table_exists($pdo, $table)) {
            project_json(['status' => 'error', 'msg' => 'Database schema is incomplete'], 503);
        }
    }

    $requiredSchema = [
        'projects' => [
            'id',
            'project_template_id',
            'estimator_id',
            'project_number',
            'name',
            'status',
            'client_name',
            'job_address',
            'bid_due_at',
            'metadata_json',
            'updated_at',
            'deleted_at',
        ],
        'project_templates' => [
            'id',
            'name',
            'description',
            'active',
            'deleted_at',
        ],
    ];

    try {
        $driver = '';
        try {
            $driver = (string)$pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        } catch (Throwable $e) {}

        foreach ($requiredSchema as $table => $requiredColumns) {
            $columns = [];
            if ($driver === 'sqlite') {
                $stmt = $pdo->query("PRAGMA table_info({$table})");
                if ($stmt) {
                    $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
                    $columns = array_column($rows, 'name');
                }
            } else {
                $stmt = $pdo->query("SHOW COLUMNS FROM {$table}");
                $columns = $stmt ? $stmt->fetchAll(PDO::FETCH_COLUMN) : [];
            }

            foreach ($requiredColumns as $col) {
                if (!in_array($col, $columns, true)) {
                    project_json(['status' => 'error', 'msg' => 'Database schema is incomplete'], 503);
                }
            }
        }
    } catch (Throwable $e) {
        project_json(['status' => 'error', 'msg' => 'Database schema is incomplete'], 503);
    }
}

function project_extract_estimate_total(array $estRow, array $snapshot): array
{
    if (isset($snapshot['estimateSummary']) && is_array($snapshot['estimateSummary'])) {
        if (array_key_exists('estimateTotal', $snapshot['estimateSummary'])) {
            return [true, (float)$snapshot['estimateSummary']['estimateTotal']];
        }
        if (array_key_exists('total', $snapshot['estimateSummary'])) {
            return [true, (float)$snapshot['estimateSummary']['total']];
        }
    }
    if (array_key_exists('estimateTotal', $snapshot)) {
        return [true, (float)$snapshot['estimateTotal']];
    }
    if (array_key_exists('totalSales', $snapshot)) {
        return [true, (float)$snapshot['totalSales']];
    }
    $dbTotal = isset($estRow['total_cost']) ? (float)$estRow['total_cost'] : 0.0;
    if ($dbTotal > 0) {
        return [true, $dbTotal];
    }
    return [false, 0.0];
}

function project_enrich_primary_estimates(PDO $pdo, array $projects): array
{
    if (!$projects) return $projects;
    if (!project_table_exists($pdo, 'estimates') || !project_table_exists($pdo, 'estimate_workspace_states')) {
        return $projects;
    }
    $projectIds = array_values(array_unique(array_filter(array_map(function ($p) {
        return (int)($p['id'] ?? 0);
    }, $projects))));
    if (!$projectIds) return $projects;

    $placeholders = implode(',', array_fill(0, count($projectIds), '?'));
    $estimateColumns = ProjectTemplateService::tableColumns($pdo, 'estimates');
    $workspaceColumns = ProjectTemplateService::tableColumns($pdo, 'estimate_workspace_states');
    $estimateUpdatedAt = isset($estimateColumns['updated_at']) ? 'e.updated_at' : 'NULL AS updated_at';
    $workspaceUpdatedAt = isset($workspaceColumns['updated_at']) ? 'ws.updated_at' : 'NULL';
    $stmt = $pdo->prepare(
        "SELECT e.id, e.project_id, e.total_cost, $estimateUpdatedAt, ws.client_estimate_id, ws.state_json, $workspaceUpdatedAt AS ws_updated_at
         FROM estimates e
         LEFT JOIN estimate_workspace_states ws ON ws.estimate_id = e.id
         WHERE e.project_id IN ($placeholders) AND e.deleted_at IS NULL
         ORDER BY e.project_id ASC, e.id ASC"
    );
    $stmt->execute($projectIds);
    $byProject = [];
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $pid = (int)$row['project_id'];
        $snap = !empty($row['state_json']) ? json_decode((string)$row['state_json'], true) : [];
        if (!is_array($snap)) $snap = [];
        $row['_snapshot'] = $snap;
        $row['_client_id'] = !empty($row['client_estimate_id']) ? (string)$row['client_estimate_id'] : (string)$row['id'];
        $byProject[$pid][] = $row;
    }

    foreach ($projects as &$proj) {
        $pid = (int)($proj['id'] ?? 0);
        if (empty($byProject[$pid])) continue;
        $meta = !empty($proj['metadata_json']) ? json_decode((string)$proj['metadata_json'], true) : [];
        if (!is_array($meta)) $meta = [];
        $metaPrimaryId = isset($meta['primary_estimate_id']) ? (string)$meta['primary_estimate_id'] : '';

        $candidates = [];
        $metaMatch = null;
        foreach ($byProject[$pid] as $estRow) {
            $snap = $estRow['_snapshot'];
            if (!empty($snap['is_primary']) || !empty($snap['isPrimary'])) {
                $candidates[] = $estRow;
            }
            if ($metaPrimaryId !== '' && ($estRow['_client_id'] === $metaPrimaryId || (string)$estRow['id'] === $metaPrimaryId)) {
                $metaMatch = $estRow;
            }
        }
        $chosen = null;
        if (count($candidates) === 1) {
            $chosen = $candidates[0];
        } elseif (count($candidates) > 1) {
            usort($candidates, function ($a, $b) {
                $ta = (string)($a['ws_updated_at'] ?: $a['updated_at'] ?: '');
                $tb = (string)($b['ws_updated_at'] ?: $b['updated_at'] ?: '');
                $cmp = strcmp($tb, $ta);
                return $cmp !== 0 ? $cmp : ((int)$b['id'] - (int)$a['id']);
            });
            $chosen = $candidates[0];
        } elseif ($metaMatch) {
            $chosen = $metaMatch;
        } else {
            $chosen = $byProject[$pid][0];
        }

        [$hasExplicitTotal, $resolvedTotal] = project_extract_estimate_total($chosen, $chosen['_snapshot']);
        $proj['primary_estimate_id'] = $chosen['_client_id'];
        $meta['primary_estimate_id'] = $chosen['_client_id'];
        if ($hasExplicitTotal) {
            $proj['primary_estimate_total'] = $resolvedTotal;
            $proj['has_primary_estimate_total'] = true;
            $proj['primary_estimate_updated_at'] = $chosen['ws_updated_at'] ?: $chosen['updated_at'] ?: ($meta['primary_estimate_updated_at'] ?? null);
            $meta['primary_estimate_total'] = $resolvedTotal;
            $meta['primary_quote_value'] = $resolvedTotal;
            $meta['total_sales'] = $resolvedTotal;
            $meta['estimate_total'] = $resolvedTotal;
            $encodedMeta = json_encode($meta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if ($encodedMeta !== false) {
                $proj['metadata_json'] = $encodedMeta;
            }
        }
    }
    unset($proj);
    return $projects;
}

function project_payload(PDO $pdo, array $user, ?int $projectId = null): array
{
    $templates = ProjectTemplateService::listTemplates($pdo);
    $accessibleIds = ProjectAccess::accessibleProjectIds($pdo, $user);
    $accessSql = '';
    $accessParams = [];
    if (is_array($accessibleIds)) {
        if (!$accessibleIds) {
            $accessSql = ' AND 1=0';
        } else {
            $accessSql = ' AND p.id IN (' . implode(',', array_fill(0, count($accessibleIds), '?')) . ')';
            $accessParams = $accessibleIds;
        }
    }
    $projectsStmt = $pdo->prepare(
        "SELECT p.*, pt.name AS template_name
         FROM projects p
         LEFT JOIN project_templates pt ON pt.id = p.project_template_id
         WHERE p.deleted_at IS NULL{$accessSql}
         ORDER BY p.updated_at DESC, p.id DESC"
    );
    $projectsStmt->execute($accessParams);
    $projects = $projectsStmt->fetchAll(PDO::FETCH_ASSOC);
    $projects = project_enrich_primary_estimates($pdo, $projects);

    $project = null;
    if ($projectId) {
        $stmt = $pdo->prepare(
            "SELECT p.*, pt.name AS template_name, pt.description AS template_description
             FROM projects p
             LEFT JOIN project_templates pt ON pt.id = p.project_template_id
             WHERE p.id = ? AND p.deleted_at IS NULL{$accessSql}"
        );
        $stmt->execute(array_merge([$projectId], $accessParams));
        $fetched = $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($fetched) {
            $enriched = project_enrich_primary_estimates($pdo, [$fetched]);
            $project = $enriched[0];
        }
    }

    return compact('templates', 'projects', 'project');
}

function project_input_data(array $input): array
{
    return [
        'project_template_id' => project_int($input['project_template_id'] ?? 0) ?: null,
        'project_number' => trim((string)($input['project_number'] ?? '')) ?: null,
        'name' => trim((string)($input['name'] ?? '')),
        'description' => trim((string)($input['description'] ?? '')) ?: null,
        'status' => trim((string)($input['status'] ?? 'draft')) ?: 'draft',
        'client_name' => trim((string)($input['client_name'] ?? '')) ?: null,
        'job_address' => trim((string)($input['job_address'] ?? '')) ?: null,
        'city' => trim((string)($input['city'] ?? '')) ?: null,
        'state' => trim((string)($input['state'] ?? '')) ?: null,
        'postal_code' => trim((string)($input['postal_code'] ?? '')) ?: null,
        'country' => trim((string)($input['country'] ?? '')) ?: null,
        'bid_due_at' => project_datetime_or_null($input['bid_due_at'] ?? null),
        'start_date' => project_date_or_null($input['start_date'] ?? null),
        'end_date' => project_date_or_null($input['end_date'] ?? null),
        'metadata_json' => project_json_value($input['metadata_json'] ?? null),
    ];
}

try {
    project_validate_schema($pdo);

    switch ($action) {
        case 'list':
            project_json(['status' => 'success', 'data' => project_payload($pdo, $user)]);

        case 'templates':
            project_json(['status' => 'success', 'templates' => ProjectTemplateService::listTemplates($pdo)]);

        case 'detail':
            $id = project_int($_GET['id'] ?? $input['id'] ?? 0);
            takeoff_guard_project_access($pdo, $user, $id, ProjectAccess::READ);
            project_json(['status' => 'success', 'data' => project_payload($pdo, $user, $id)]);

        case 'save':
            $id = project_int($input['id'] ?? 0);
            $isCreate = ($id <= 0);
            if (!$isCreate) takeoff_guard_project_access($pdo, $user, $id, ProjectAccess::WRITE);
            $data = project_input_data($input);
            if ($data['name'] === '') project_json(['status' => 'error', 'msg' => 'Project name is required'], 422);

            $existingCols = $pdo->query("SHOW COLUMNS FROM projects")->fetchAll(PDO::FETCH_COLUMN);
            $filteredData = array_filter($data, function ($key) use ($existingCols) {
                return in_array($key, $existingCols, true);
            }, ARRAY_FILTER_USE_KEY);
            if ($isCreate && in_array('created_by', $existingCols, true)) {
                $filteredData['created_by'] = (int)$user['user_id'];
            }
            if ($isCreate && in_array('assigned_user_id', $existingCols, true)) {
                $filteredData['assigned_user_id'] = (int)$user['user_id'];
            }

            $templateCreateTransaction = $isCreate
                && !empty($filteredData['project_template_id'])
                && !$pdo->inTransaction();
            if ($templateCreateTransaction) {
                $pdo->beginTransaction();
            }

            try {
                if ($id > 0) {
                if (array_key_exists('metadata_json', $filteredData)) {
                    $existingMetaStmt = $pdo->prepare("SELECT metadata_json FROM projects WHERE id = ? LIMIT 1");
                    $existingMetaStmt->execute([$id]);
                    $existingMetaRaw = $existingMetaStmt->fetchColumn();
                    $existingMeta = is_string($existingMetaRaw) ? json_decode($existingMetaRaw, true) : null;
                    $incomingMeta = is_string($filteredData['metadata_json']) ? json_decode($filteredData['metadata_json'], true) : (is_array($filteredData['metadata_json']) ? $filteredData['metadata_json'] : null);
                    if (is_array($existingMeta) && is_array($incomingMeta)) {
                        foreach (['primary_estimate_id', 'primary_estimate_total', 'primary_quote_value', 'total_sales', 'estimate_total', 'primary_estimate_updated_at', 'is_template', 'converted_from_project_id'] as $preserveKey) {
                            if (array_key_exists($preserveKey, $existingMeta) && (!array_key_exists($preserveKey, $incomingMeta) || $incomingMeta[$preserveKey] === null || $incomingMeta[$preserveKey] === '')) {
                                $incomingMeta[$preserveKey] = $existingMeta[$preserveKey];
                            }
                        }
                        $filteredData['metadata_json'] = json_encode($incomingMeta, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                    }
                }
                $set = implode(', ', array_map(function ($column) {
                    return "$column = ?";
                }, array_keys($filteredData)));
                $stmt = $pdo->prepare("UPDATE projects SET $set WHERE id = ?");
                $stmt->execute(array_merge(array_values($filteredData), [$id]));
                ProjectTemplateService::syncPrimaryEstimateMetadata($pdo, $id, false);
                } else {
                $columns = array_keys($filteredData);
                $stmt = $pdo->prepare("INSERT INTO projects (" . implode(', ', $columns) . ") VALUES (" . implode(', ', array_fill(0, count($columns), '?')) . ")");
                $stmt->execute(array_values($filteredData));
                $id = (int)$pdo->lastInsertId();
                ProjectAccess::grantCreator($pdo, $id, (int)$user['user_id']);
                }

                if ($isCreate && !empty($filteredData['project_template_id'])) {
                    ProjectTemplateService::instantiateTemplateIntoProject(
                        $pdo,
                        (int)$filteredData['project_template_id'],
                        $id,
                        (string)$filteredData['name']
                    );
                }
                ProjectTemplateService::syncTemplateStatusForProject($pdo, $id);
                if ($templateCreateTransaction && $pdo->inTransaction()) {
                    $pdo->commit();
                }
            } catch (Throwable $e) {
                if ($templateCreateTransaction && $pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                throw $e;
            }

            $payload = project_payload($pdo, $user, $id);
            if (empty($payload['project'])) project_json(['status' => 'error', 'msg' => 'Project could not be loaded after saving'], 500);
            project_json([
                'status' => 'success',
                'id' => $id,
                'project_id' => $id,
                'project' => $payload['project'],
                'data' => $payload,
            ]);

        case 'convert_to_template':
            $id = project_int($input['id'] ?? $input['project_id'] ?? 0);
            if ($id <= 0) project_json(['status' => 'error', 'msg' => 'Valid project id is required'], 422);
            takeoff_guard_project_access($pdo, $user, $id, ProjectAccess::WRITE);
            $templateName = isset($input['name']) ? trim((string)$input['name']) : null;
            $result = ProjectTemplateService::convertProjectToTemplate($pdo, $id, $templateName ?: null);
            $newId = (int)$result['project_id'];
            ProjectAccess::grantCreator($pdo, $newId, (int)$user['user_id']);
            project_json([
                'status' => 'success',
                'id' => $newId,
                'project_id' => $newId,
                'template_id' => $result['template_id'],
                'name' => $result['name'],
                'data' => project_payload($pdo, $user, $newId),
            ]);

        case 'apply_template':
            $id = project_int($input['id'] ?? $input['project_id'] ?? 0);
            $templateId = project_int($input['template_id'] ?? $input['project_template_id'] ?? 0);
            if ($id <= 0 || $templateId <= 0) {
                project_json(['status' => 'error', 'msg' => 'Project id and template id are required'], 422);
            }
            takeoff_guard_project_access($pdo, $user, $id, ProjectAccess::WRITE);
            $pdo->beginTransaction();
            $applied = ProjectTemplateService::applyTemplateToProject($pdo, $id, $templateId);
            $payload = project_payload($pdo, $user, $id);
            $pdo->commit();
            project_json([
                'status' => 'success',
                'id' => $id,
                'project_id' => $id,
                'estimate' => $applied,
                'data' => $payload,
            ]);

        case 'copy':
            $id = project_int($input['id'] ?? 0);
            takeoff_guard_project_access($pdo, $user, $id, ProjectAccess::WRITE);
            $stmt = $pdo->prepare("SELECT * FROM projects WHERE id = ? AND deleted_at IS NULL");
            $stmt->execute([$id]);
            $project = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$project) project_json(['status' => 'error', 'msg' => 'Project not found'], 404);
            unset($project['id'], $project['created_at'], $project['updated_at'], $project['deleted_at']);
            $project['name'] = $project['name'] . ' Copy';
            $project['project_number'] = null;
            $columns = array_keys($project);
            $stmt = $pdo->prepare("INSERT INTO projects (" . implode(', ', $columns) . ") VALUES (" . implode(', ', array_fill(0, count($columns), '?')) . ")");
            $pdo->beginTransaction();
            $stmt->execute(array_values($project));
            $newId = (int)$pdo->lastInsertId();
            ProjectAccess::grantCreator($pdo, $newId, (int)$user['user_id']);
            project_deep_clone($pdo, $id, $newId);
            $payload = project_payload($pdo, $user, $newId);
            if ((int)($payload['project']['id'] ?? 0) !== $newId) {
                throw new RuntimeException('Could not verify the copied project');
            }
            $pdo->commit();
            project_json(['status' => 'success', 'id' => $newId, 'data' => $payload]);

        case 'archive':
            $id = project_int($input['id'] ?? 0);
            takeoff_guard_project_access($pdo, $user, $id, ProjectAccess::WRITE);
            $stmt = $pdo->prepare("UPDATE projects SET status = 'archived' WHERE id = ?");
            $stmt->execute([$id]);
            project_json(['status' => 'success', 'data' => project_payload($pdo, $user, $id)]);

        case 'delete':
            $id = project_int($input['id'] ?? 0);
            takeoff_guard_project_access($pdo, $user, $id, ProjectAccess::WRITE);
            $stmt = $pdo->prepare("UPDATE projects SET deleted_at = CURRENT_TIMESTAMP WHERE id = ?");
            $stmt->execute([$id]);
            project_json(['status' => 'success', 'data' => project_payload($pdo, $user)]);

        case 'document_action':
            $projectId = project_int($input['project_id'] ?? 0);
            $documentId = project_int($input['id'] ?? 0);
            $source = (string)($input['source'] ?? '');
            $operation = (string)($input['operation'] ?? '');
            if ($projectId < 1 || $documentId < 1) project_json(['status' => 'error', 'msg' => 'Invalid document reference'], 422);
            takeoff_guard_project_access($pdo, $user, $projectId, ProjectAccess::WRITE);
            $sources = [
                'legacy_file' => ['table' => 'files', 'name' => 'filename', 'folder' => 'folder_id'],
                'project_document' => ['table' => 'project_documents', 'name' => 'title', 'folder' => 'document_folder_id'],
            ];
            if (!isset($sources[$source]) || !in_array($operation, ['rename', 'move', 'delete'], true)) {
                project_json(['status' => 'error', 'msg' => 'Unsupported document action'], 422);
            }
            $config = $sources[$source];
            if (!project_table_exists($pdo, $config['table'])) project_json(['status' => 'error', 'msg' => 'Document storage is unavailable'], 503);
            $owned = $pdo->prepare("SELECT * FROM {$config['table']} WHERE id=? AND project_id=? AND deleted_at IS NULL LIMIT 1");
            $owned->execute([$documentId, $projectId]);
            $ownedDocument = $owned->fetch(PDO::FETCH_ASSOC);
            if (!$ownedDocument) project_json(['status' => 'error', 'msg' => 'Document not found'], 404);
            $mirrorPaths = [];
            if ($source === 'project_document') {
                $storedPath = ltrim(str_replace('\\', '/', (string)($ownedDocument['storage_path'] ?? '')), '/');
                if ($storedPath !== '') {
                    $mirrorPaths[] = $storedPath;
                    if (strpos($storedPath, 'api/') === 0) $mirrorPaths[] = substr($storedPath, 4);
                }
            }
            $pdo->beginTransaction();
            if ($operation === 'delete') {
                $stmt = $pdo->prepare("UPDATE {$config['table']} SET deleted_at=CURRENT_TIMESTAMP WHERE id=? AND project_id=? AND deleted_at IS NULL");
                $stmt->execute([$documentId, $projectId]);
                if ($mirrorPaths && project_table_exists($pdo, 'files')) {
                    $marks = implode(',', array_fill(0, count($mirrorPaths), '?'));
                    $mirror = $pdo->prepare("UPDATE files SET deleted_at=CURRENT_TIMESTAMP WHERE project_id=? AND deleted_at IS NULL AND filepath IN ($marks)");
                    $mirror->execute(array_merge([$projectId], $mirrorPaths));
                }
            } elseif ($operation === 'rename') {
                $name = trim((string)($input['name'] ?? ''));
                if ($name === '') project_json(['status' => 'error', 'msg' => 'Document name is required'], 422);
                if ($source === 'project_document') {
                    $title = pathinfo($name, PATHINFO_FILENAME) ?: $name;
                    $stmt = $pdo->prepare('UPDATE project_documents SET title=?,original_filename=? WHERE id=? AND project_id=? AND deleted_at IS NULL');
                    $stmt->execute([$title, $name, $documentId, $projectId]);
                    if ($mirrorPaths && project_table_exists($pdo, 'files')) {
                        $marks = implode(',', array_fill(0, count($mirrorPaths), '?'));
                        $mirror = $pdo->prepare("UPDATE files SET filename=? WHERE project_id=? AND deleted_at IS NULL AND filepath IN ($marks)");
                        $mirror->execute(array_merge([$name, $projectId], $mirrorPaths));
                    }
                } else {
                    $stmt = $pdo->prepare("UPDATE {$config['table']} SET {$config['name']}=? WHERE id=? AND project_id=? AND deleted_at IS NULL");
                    $stmt->execute([$name, $documentId, $projectId]);
                }
            } else {
                $folderId = project_int($input['folder_id'] ?? 0) ?: null;
                $stmt = $pdo->prepare("UPDATE {$config['table']} SET {$config['folder']}=? WHERE id=? AND project_id=? AND deleted_at IS NULL");
                $stmt->execute([$folderId, $documentId, $projectId]);
            }
            $pdo->commit();
            project_json(['status' => 'success', 'id' => $documentId, 'operation' => $operation]);

        default:
            project_json(['status' => 'error', 'msg' => 'Invalid action'], 404);
    }
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) $pdo->rollBack();
    error_log('Project module error');
    if ($action === 'apply_template') {
        $reference = bin2hex(random_bytes(8));
        error_log(sprintf('Apply template error %s %s:%d (%s %s)', $reference, basename($e->getFile()), $e->getLine(), get_class($e), $e->getCode()));
        project_json(['status' => 'error', 'msg' => "Could not apply template. Reference: $reference"], 500);
    }
    project_json(['status' => 'error', 'msg' => 'Server error occurred while processing the request'], 500);
}
