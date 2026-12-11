<?php
require_once __DIR__ . '/../core/auth/session.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$readActions = [];
$mutationActions = ['prepare_takeoff', 'start_takeoff'];

$rawBody = file_get_contents('php://input');
$body = json_decode($rawBody ?: '', true);
if (!is_array($body)) {
    $body = [];
}
$action = (string)($_POST['action'] ?? $_GET['action'] ?? ($body['action'] ?? ''));

$user = takeoff_guard_api_action($action, $readActions, $mutationActions, 'prepare_takeoff', null, true, 'documents.write');
$userId = (int)$user['user_id'];

require_once __DIR__ . '/../core/db/connection.php';
require_once __DIR__ . '/../core/auth/ProjectAccess.php';
require_once __DIR__ . '/../core/files/upload_storage.php';

const MAX_DOCUMENT_BYTES = 10737418240;

function takeoff_json_error(int $status, string $code, string $message): void
{
    http_response_code($status);
    echo json_encode(['success' => false, 'code' => $code, 'message' => $message], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    exit;
}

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

try {
    if (strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
        http_response_code(405);
        echo json_encode(['success' => false, 'message' => 'Method not allowed.']);
        exit;
    }
    // If a multipart POST was sent but both $_POST and $_FILES are empty,
    // PHP dropped the payload because it exceeded post_max_size.
    $isMultipart = isset($_SERVER['CONTENT_TYPE']) && stripos($_SERVER['CONTENT_TYPE'], 'multipart/form-data') !== false;
    if ($isMultipart && empty($_POST) && empty($_FILES) && isset($_SERVER['CONTENT_LENGTH']) && (int)$_SERVER['CONTENT_LENGTH'] > 0) {
        takeoff_json_error(413, 'POST_TOO_LARGE', 'The uploaded file exceeds the server upload limit.');
    }

    $projectValue = $_POST['project_id'] ?? ($body['project_id'] ?? null);
    $projectId = is_numeric($projectValue) ? (int)$projectValue : 0;
    if ($projectId < 1) takeoff_json_error(422, 'INVALID_PROJECT', 'A valid project is required.');
    takeoff_guard_project_access($pdo, $user, $projectId, ProjectAccess::WRITE);

    if (isset($_FILES['file']) && !empty($_FILES['file']['error']) && $_FILES['file']['error'] !== UPLOAD_ERR_OK) {
        $uploadErr = (int)$_FILES['file']['error'];
        if ($uploadErr === UPLOAD_ERR_INI_SIZE || $uploadErr === UPLOAD_ERR_FORM_SIZE) {
            takeoff_json_error(413, 'FILE_TOO_LARGE', 'The uploaded file exceeds the maximum allowed file size.');
        } elseif ($uploadErr === UPLOAD_ERR_PARTIAL) {
            takeoff_json_error(400, 'UPLOAD_PARTIAL', 'The upload was interrupted. Please try again.');
        } else {
            takeoff_json_error(500, 'UPLOAD_FAILED', 'Failed to upload file (Error code: ' . $uploadErr . ').');
        }
    }

    if (!empty($_FILES['file']) && is_uploaded_file($_FILES['file']['tmp_name'])) {
        if ((int)($_FILES['file']['size'] ?? 0) > MAX_DOCUMENT_BYTES) {
            takeoff_json_error(413, 'FILE_TOO_LARGE', 'The uploaded file exceeds the 10 GB limit.');
        }
        $original = basename((string)$_FILES['file']['name']);
        $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        $allowedExtensions = ['pdf', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'bmp', 'tif', 'tiff', 'svg'];
        if (!$extension || !in_array($extension, $allowedExtensions, true)) takeoff_json_error(415, 'UNSUPPORTED_DOCUMENT', 'Only PDF and image files are supported.');
        $targetDir = __DIR__ . '/../uploads/';
        if (!is_dir($targetDir) && !mkdir($targetDir, 0755, true)) throw new RuntimeException('Upload directory is unavailable.');
        $safeName = preg_replace('/[^A-Za-z0-9._-]/', '_', $original);
        $targetPath = '';
        $storedName = '';
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $storedName = bin2hex(random_bytes(12)) . '_' . $safeName;
            $targetPath = $targetDir . $storedName;
            $reservation = @fopen($targetPath, 'x');
            if ($reservation !== false) {
                fclose($reservation);
                break;
            }
            $targetPath = '';
        }
        if ($targetPath === '') throw new RuntimeException('Unable to reserve upload storage.');
        if (!move_uploaded_file($_FILES['file']['tmp_name'], $targetPath)) {
            @unlink($targetPath);
            throw new RuntimeException('Unable to store drawing.');
        }
        $uploadedBy = $userId;
        $path = 'uploads/' . $storedName;
        $requestedFolderName = trim((string)($_POST['folder_name'] ?? ''));
        $resolvedFolderId = null;
        if ($requestedFolderName !== '') {
            try {
                $folderCols = takeoff_table_columns($pdo, 'folders');
                if (isset($folderCols['id'], $folderCols['project_id'], $folderCols['name'])) {
                    $findFolder = $pdo->prepare('SELECT id FROM folders WHERE project_id=? AND name=?' . takeoff_active_clause($folderCols) . ' LIMIT 1');
                    $findFolder->execute([$projectId, $requestedFolderName]);
                    $foundId = $findFolder->fetchColumn();
                    if ($foundId) {
                        $resolvedFolderId = (int)$foundId;
                    } else {
                        $insFolder = $pdo->prepare('INSERT INTO folders (project_id, name) VALUES (?, ?)');
                        $insFolder->execute([$projectId, $requestedFolderName]);
                        $resolvedFolderId = (int)$pdo->lastInsertId() ?: null;
                    }
                }
            } catch (Throwable $_) {
                $resolvedFolderId = null;
            }
        }
        try {
            $insert = $pdo->prepare('INSERT INTO files (project_id,folder_id,filename,filepath,file_type,uploaded_by,version_number) VALUES (?,?,?,?,?,?,1)');
            $insert->execute([$projectId, $resolvedFolderId, $original, $path, $extension, $uploadedBy]);
        } catch (Throwable $e) {
            @unlink($targetPath);
            throw $e;
        }
        echo json_encode(['success' => true, 'file' => ['id' => (int)$pdo->lastInsertId(), 'filename' => $original, 'filepath' => $path, 'file_type' => $extension, 'folder_id' => $resolvedFolderId, 'folder_name' => $requestedFolderName ?: null]], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    $documentId = is_numeric($body['document_id'] ?? null) ? (int)$body['document_id'] : 0;
    if ($documentId < 1) takeoff_json_error(422, 'INVALID_DOCUMENT', 'A valid project document is required.');

    $source = (string)($body['source'] ?? 'project_document');
    if (!in_array($source, ['legacy_file', 'project_document'], true)) {
        http_response_code(422);
        echo json_encode(['success' => false, 'message' => 'A valid document source is required.']);
        exit;
    }

    if ($source === 'legacy_file') {
        // Some long-lived installations predate files.deleted_at. The editor's
        // canonical identity is still files.id, so keep this bridge compatible
        // and validate the physical file instead of depending on that column.
        $fileColumns = takeoff_table_columns($pdo, 'files');
        $stmt = $pdo->prepare('SELECT id,filename,filepath,file_type FROM files WHERE id=? AND project_id=?' . takeoff_active_clause($fileColumns) . ' LIMIT 1');
        $stmt->execute([$documentId, $projectId]);
        $file = $stmt->fetch(PDO::FETCH_ASSOC);
        $resolved = $file ? takeoff_resolve_stored_file((string)$file['filepath']) : null;
        if (!$file || !$resolved) {
            http_response_code(404);
            echo json_encode(['success' => false, 'message' => 'The uploaded drawing file could not be found. Please upload it again.']);
            exit;
        }
        if ((string)$file['filepath'] !== $resolved['storage_path']) {
            $pdo->prepare('UPDATE files SET filepath=? WHERE id=? AND project_id=?')->execute([$resolved['storage_path'], $documentId, $projectId]);
            $file['filepath'] = $resolved['storage_path'];
        }
        echo json_encode(['success' => true, 'file' => $file], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        exit;
    }

    $documentColumns = takeoff_table_columns($pdo, 'project_documents');
    $storageColumn = takeoff_first_column($documentColumns, ['storage_path', 'filepath', 'file_path', 'path']);
    if (!$storageColumn) takeoff_json_error(503, 'DOCUMENT_SCHEMA_UNAVAILABLE', 'Document storage is not configured. Please contact support.');
    $pdo->beginTransaction();
    // Different source documents can resolve to the same file path in one project.
    // Acquire the project lock first so both paths share the same alias allocation.
    if (!takeoff_query_has_row($pdo, 'SELECT id FROM projects WHERE id=? FOR UPDATE', [$projectId])) {
        $pdo->rollBack();
        takeoff_json_error(404, 'PROJECT_NOT_FOUND', 'Project not found.');
    }
    $stmt = $pdo->prepare('SELECT * FROM project_documents WHERE id=? AND project_id=?' . takeoff_active_clause($documentColumns) . ' LIMIT 1 FOR UPDATE');
    $stmt->execute([$documentId, $projectId]);
    $document = $stmt->fetch(PDO::FETCH_ASSOC);
    if (!$document) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'Project document not found.']);
        exit;
    }

    $resolved = takeoff_resolve_stored_file((string)($document[$storageColumn] ?? ''));
    if (!$resolved) {
        $pdo->rollBack();
        http_response_code(404);
        echo json_encode(['success' => false, 'message' => 'The uploaded drawing file could not be found. Please upload it again.']);
        exit;
    }
    $path = $resolved['storage_path'];
    $alternatePath = strpos($path, 'api/') === 0 ? substr($path, 4) : 'api/' . $path;
    $fileColumns = takeoff_table_columns($pdo, 'files');
    $lookup = $pdo->prepare('SELECT id,filename,filepath,file_type FROM files WHERE project_id=?' . takeoff_active_clause($fileColumns) . ' AND (filepath=? OR filepath=?) ORDER BY id');
    $lookup->execute([$projectId, $path, $alternatePath]);
    $aliases = $lookup->fetchAll(PDO::FETCH_ASSOC);
    $file = $aliases[0] ?? null;
    if (count($aliases) > 1) {
        $withWork = array_values(array_filter($aliases, static fn(array $alias): bool =>
            takeoff_file_has_saved_work($pdo, $projectId, (int)$alias['id'])));
        if (count($withWork) > 1) {
            $pdo->rollBack();
            takeoff_json_error(409, 'AMBIGUOUS_DRAWING_IDENTITY',
                'Multiple drawing IDs for this document contain Takeoff work. Open the original drawing by its file ID.');
        }
        $file = $withWork[0] ?? $file;
    }

    if (!$file) {
        $filenameColumn = takeoff_first_column($documentColumns, ['original_filename', 'filename', 'name', 'title']);
        $titleColumn = takeoff_first_column($documentColumns, ['title', 'name', 'filename']);
        $filename = trim((string)($filenameColumn ? ($document[$filenameColumn] ?? '') : ''));
        if ($filename === '' && $titleColumn) $filename = trim((string)($document[$titleColumn] ?? ''));
        if ($filename === '') $filename = basename($path);
        $extension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        $uploadedBy = $userId;
        $insert = $pdo->prepare('INSERT INTO files (project_id,folder_id,filename,filepath,file_type,uploaded_by,version_number) VALUES (?,NULL,?,?,?,?,1)');
        $mimeColumn = takeoff_first_column($documentColumns, ['mime_type', 'file_type', 'content_type']);
        $fileType = $extension ?: (string)($mimeColumn ? ($document[$mimeColumn] ?? '') : '');
        $insert->execute([$projectId, $filename, $path, $fileType, $uploadedBy]);
        $file = ['id' => (int)$pdo->lastInsertId(), 'filename' => $filename, 'filepath' => $path, 'file_type' => $extension];
    } elseif ((string)$file['filepath'] !== $path) {
        $pdo->prepare('UPDATE files SET filepath=? WHERE id=? AND project_id=?')->execute([$path, $file['id'], $projectId]);
        $file['filepath'] = $path;
    }

    $pdo->commit();
    echo json_encode(['success' => true, 'file' => $file], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) $pdo->rollBack();
    $errorId = bin2hex(random_bytes(4));
    error_log("project_document_takeoff.php [{$errorId}]: " . get_class($e) . ': ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['success' => false, 'code' => 'TAKEOFF_PREPARATION_FAILED', 'message' => 'Unable to prepare this document for Takeoff. Please retry; if it continues, contact support with error ' . $errorId . '.']);
}
