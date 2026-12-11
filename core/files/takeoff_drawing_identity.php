<?php

function takeoff_table_columns(PDO $pdo, string $table): array
{
    static $cache = [];
    if (isset($cache[$table])) return $cache[$table];
    $columns = [];
    // The table name is always an internal constant, never request input.
    foreach ($pdo->query("SHOW COLUMNS FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC) as $column) {
        $columns[(string)$column['Field']] = true;
    }
    return $cache[$table] = $columns;
}

function takeoff_active_clause(array $columns): string
{
    return isset($columns['deleted_at']) ? ' AND deleted_at IS NULL' : '';
}

function takeoff_first_column(array $columns, array $candidates): ?string
{
    foreach ($candidates as $candidate) if (isset($columns[$candidate])) return $candidate;
    return null;
}

function takeoff_optional_columns(PDO $pdo, string $table): array
{
    try {
        return takeoff_table_columns($pdo, $table);
    } catch (PDOException $e) {
        if (($e->errorInfo[0] ?? null) === '42S02' && (int)($e->errorInfo[1] ?? 0) === 1146) {
            return [];
        }
        throw $e;
    }
}

function takeoff_query_has_row(PDO $pdo, string $sql, array $params): bool
{
    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    return $stmt->fetchColumn() !== false;
}

function takeoff_file_has_saved_work(PDO $pdo, int $projectId, int $fileId): bool
{
    foreach (['takeoff_sheet_scales', 'takeoff_estimate_scales'] as $table) {
        if (takeoff_optional_columns($pdo, $table)
            && takeoff_query_has_row(
                $pdo,
                "SELECT 1 FROM {$table} WHERE drawing_id=? AND pixels_per_unit>0 LIMIT 1",
                [$fileId]
            )) {
            return true;
        }
    }

    foreach (['takeoff_estimate_states', 'takeoff_drawing_states'] as $table) {
        if (!takeoff_optional_columns($pdo, $table)) continue;
        $stmt = $pdo->prepare("SELECT state_json FROM {$table} WHERE drawing_id=?");
        $stmt->execute([$fileId]);
        while (($json = $stmt->fetchColumn()) !== false) {
            $state = json_decode((string)$json, true, 512, JSON_THROW_ON_ERROR);
            foreach (['layers', 'markers', 'segments'] as $collection) {
                if (!empty($state[$collection]) && is_array($state[$collection])) return true;
            }
        }
    }

    return takeoff_file_has_legacy_work($pdo, $projectId, $fileId)
        || takeoff_file_has_report_annotations($pdo, $fileId);
}

function takeoff_file_has_legacy_work(PDO $pdo, int $projectId, int $fileId): bool
{
    $takeoffColumns = takeoff_optional_columns($pdo, 'takeoffs');
    if (!$takeoffColumns) return false;

    // drawing_id may reference drawings.id, a different identity from files.id.
    $namedScope = 't.drawing_id IS NULL AND t.name=?';
    $scope = "({$namedScope})";
    $scopeParams = ['Drawing Takeoff #' . $fileId];
    if (isset($takeoffColumns['metadata_json'])) {
        $fileKey = "JSON_UNQUOTE(JSON_EXTRACT(t.metadata_json, '$.file_drawing_id'))";
        $scope = "({$fileKey}=? OR ({$fileKey} IS NULL AND {$namedScope}))";
        array_unshift($scopeParams, (string)$fileId);
    }

    foreach (['takeoff_layers', 'takeoff_measurements'] as $table) {
        $columns = takeoff_optional_columns($pdo, $table);
        if (!$columns) continue;

        $workScope = $scope;
        $workParams = $scopeParams;
        if ($table === 'takeoff_layers') {
            $geometry = [];
            if (isset($columns['quantity'])) $geometry[] = 'w.quantity<>0';
            foreach (['takeoff_count_markers', 'takeoff_linear_segments'] as $geometryTable) {
                if (isset($columns['drawing_id']) && takeoff_optional_columns($pdo, $geometryTable)) {
                    $geometry[] = "EXISTS (SELECT 1 FROM {$geometryTable} g WHERE g.layer_id=w.id)";
                }
            }
            if (isset($columns['metadata_json'])) {
                $layerKey = "JSON_UNQUOTE(JSON_EXTRACT(w.metadata_json, '$.file_drawing_id'))";
                $workScope = "({$layerKey}=? OR ({$layerKey} IS NULL AND {$workScope}))";
                array_unshift($workParams, (string)$fileId);
            }
            if (isset($columns['drawing_id']) && $geometry) {
                // The editor reads effective relational work by drawing_id even with stale metadata.
                $hasDirectWork = 'w.drawing_id>0 AND (' . implode(' OR ', $geometry) . ')';
                $workScope = "(CASE WHEN {$hasDirectWork} THEN w.drawing_id=? ELSE {$workScope} END)";
                array_unshift($workParams, $fileId);
            }
        }
        $params = [$projectId, ...$workParams];
        $active = (isset($takeoffColumns['deleted_at']) ? ' AND t.deleted_at IS NULL' : '')
            . (isset($columns['deleted_at']) ? ' AND w.deleted_at IS NULL' : '');
        if (isset($columns['project_id'])) {
            $active .= ' AND (w.project_id IS NULL OR w.project_id=?)';
            $params[] = $projectId;
        }
        if (takeoff_query_has_row(
            $pdo,
            "SELECT 1 FROM {$table} w INNER JOIN takeoffs t ON t.id=w.takeoff_id
             WHERE t.project_id=? AND {$workScope}{$active} LIMIT 1",
            $params
        )) {
            return true;
        }
    }

    return false;
}

function takeoff_file_has_report_annotations(PDO $pdo, int $fileId): bool
{
    if (!takeoff_optional_columns($pdo, 'file_reports')) return false;

    // Keep the same latest-report selection and page formats as the editor.
    $stmt = $pdo->prepare('SELECT annotations_json FROM file_reports WHERE file_id=? ORDER BY created_at DESC LIMIT 1');
    $stmt->execute([$fileId]);
    $pages = json_decode((string)$stmt->fetchColumn(), true);
    if (!is_array($pages)) return false;

    foreach ($pages as $page) {
        $fabric = is_string($page) ? $page : ($page['fabric'] ?? null);
        if (is_string($fabric)) $fabric = json_decode($fabric, true);
        if (is_array($fabric['objects'] ?? null) && $fabric['objects']) return true;

        foreach (['notes', 'rulers', 'clouds', 'pins'] as $collection) {
            $objects = $page['konva'][$collection] ?? null;
            if (is_array($objects) && $objects) return true;
        }
    }
    return false;
}

/**
 * Read the canonical files row for an already-resolved storage path.
 * Callers that can insert aliases hold the project and source document locks.
 */
function takeoff_find_drawing_alias(PDO $pdo, int $projectId, string $path): array
{
    $alternatePath = strpos($path, 'api/') === 0 ? substr($path, 4) : 'api/' . $path;
    $fileColumns = takeoff_table_columns($pdo, 'files');
    $lookup = $pdo->prepare('SELECT id,filename,filepath,file_type FROM files WHERE project_id=?'
        . takeoff_active_clause($fileColumns) . ' AND (filepath=? OR filepath=?) ORDER BY id');
    $lookup->execute([$projectId, $path, $alternatePath]);
    $aliases = $lookup->fetchAll(PDO::FETCH_ASSOC);
    $file = $aliases[0] ?? null;
    if (count($aliases) > 1) {
        $withWork = array_values(array_filter($aliases, static fn(array $alias): bool =>
            takeoff_file_has_saved_work($pdo, $projectId, (int)$alias['id'])));
        if (count($withWork) > 1) return ['status' => 'ambiguous', 'file' => null];
        $file = $withWork[0] ?? $file;
    }

    return ['status' => $file ? 'resolved' : 'pending', 'file' => $file];
}
