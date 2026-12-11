<?php
declare(strict_types=1);

// Run only against the disposable MySQL server selected by TAKEOFF_QA_MYSQL_PORT.
function qaConnect(int $port, string $schema = ''): PDO
{
    return new PDO("mysql:host=127.0.0.1;port={$port};dbname={$schema}", 'root', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
}

if (($argv[1] ?? '') === '--session') {
    $pdo = qaConnect((int)$argv[2], $argv[3]);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $projectId = 1;
    $userId = (int)$argv[4];
    $user = ['user_id' => $userId];
    $body = ['project_id' => $projectId, 'document_id' => (int)$argv[6], 'source' => $argv[5]];
    class ProjectAccess { public const WRITE = 'write'; }
    function takeoff_guard_project_access(...$args): void {}
    function takeoff_resolve_stored_file(string $path): ?array
    {
        return ['storage_path' => preg_replace('~^api/~', '', $path)];
    }
    // Execute the actual endpoint branch with a local PDO and an authenticated fixture.
    $endpoint = file_get_contents(__DIR__ . '/../api/project_document_takeoff.php');
    $start = strpos($endpoint, 'const MAX_DOCUMENT_BYTES');
    if ($start === false) throw new RuntimeException('Could not locate endpoint entry point');
    register_shutdown_function(static fn() => fwrite(STDERR, '\nHTTP ' . (http_response_code() ?: 200) . "\n"));

    eval(str_replace('__DIR__', var_export(realpath(__DIR__ . '/../api'), true), substr($endpoint, $start)));
    exit;
}

function qaStart(int $port, string $schema, int $userId, string $source, int $documentId): array
{
    $command = [PHP_BINARY, '-d', 'extension_dir=' . ini_get('extension_dir'),
        '-d', 'extension=pdo_mysql', __FILE__, '--session', (string)$port, $schema,
        (string)$userId, $source, (string)$documentId];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Unable to launch a PHP session');
    return [$process, $pipes];
}

function qaFinish(array $session, int $expectedStatus = 200): int
{
    [$process, $pipes] = $session;
    $text = stream_get_contents($pipes[1]);
    $errors = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $result = json_decode($text, true);
    if ($exit !== 0 || !str_contains($errors, "HTTP {$expectedStatus}\n")
        || (bool)($result['success'] ?? false) !== ($expectedStatus === 200)
        || ($expectedStatus === 200 && empty($result['file']['id']))) {
        throw new RuntimeException("Takeoff preparation failed: {$text} {$errors}");
    }
    return (int)($result['file']['id'] ?? 0);
}

function qaExpect(mixed $expected, mixed $actual, string $message): void
{
    if ($actual !== $expected) {
        throw new RuntimeException($message . ' ' . json_encode(['expected' => $expected, 'actual' => $actual]));
    }
}

$port = filter_var(getenv('TAKEOFF_QA_MYSQL_PORT'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1024, 'max_range' => 65535]]);
if (!$port || $port === 3306) {
    fwrite(STDERR, "Set TAKEOFF_QA_MYSQL_PORT to an isolated MySQL server on a nondefault loopback port.\n");
    exit(2);
}
$schema = 'takeoff_qa_43_' . bin2hex(random_bytes(6));
$admin = qaConnect($port);
$admin->exec("CREATE DATABASE `{$schema}`");
$sessions = [];
$locked = false;
try {
    $fixture = qaConnect($port, $schema);
    $fixture->exec('CREATE TABLE projects (id INT PRIMARY KEY) ENGINE=InnoDB');
    $fixture->exec('INSERT INTO projects VALUES (1)');
    $fixture->exec('CREATE TABLE project_documents (
        id INT PRIMARY KEY, project_id INT NOT NULL, storage_path VARCHAR(255), original_filename VARCHAR(100),
        mime_type VARCHAR(100), deleted_at DATETIME NULL
    ) ENGINE=InnoDB');
    // Deliberately use the older files schema without deleted_at.
    $fixture->exec('CREATE TABLE files (
        id INT AUTO_INCREMENT PRIMARY KEY, project_id INT NOT NULL, folder_id INT NULL,
        filename VARCHAR(100), filepath VARCHAR(255), file_type VARCHAR(100), uploaded_by INT, version_number INT
    ) ENGINE=InnoDB');
    $fixture->exec("INSERT INTO project_documents VALUES
        (10, 1, 'uploads/new.pdf', 'new.pdf', 'application/pdf', NULL),
        (11, 1, 'uploads/shared.pdf', 'shared.pdf', 'application/pdf', NULL),
        (12, 1, 'api/uploads/shared.pdf', 'shared.pdf', 'application/pdf', NULL),
        (20, 1, 'uploads/measured.pdf', 'measured.pdf', 'application/pdf', NULL)");
    $fixture->exec("INSERT INTO files VALUES (42, 1, NULL, 'measured.pdf', 'api/uploads/measured.pdf', 'pdf', 101, 1)");

    $fixture->exec('CREATE TABLE takeoff_sheet_scales (drawing_id INT, page_number INT, pixels_per_unit INT) ENGINE=InnoDB');
    $fixture->exec('CREATE TABLE takeoff_estimate_states (drawing_id INT, estimate_key VARCHAR(32), state_json JSON) ENGINE=InnoDB');
    $fixture->exec('INSERT INTO takeoff_sheet_scales VALUES (42, 1, 100)');
    $state = $fixture->prepare('INSERT INTO takeoff_estimate_states VALUES (42, ?, ?)');
    $state->execute(['estimate', json_encode(['markers' => [['client_uid' => 'saved-marker']]])]);

    // Resolve the existing measured drawing through each entry point.
    $legacy = qaStart($port, $schema, 101, 'legacy_file', 42);
    $modern = qaStart($port, $schema, 102, 'project_document', 20);
    foreach ([$legacy, $modern] as $session) {
        $drawingId = qaFinish($session);
        qaExpect(42, $drawingId, 'Measured drawing changed identity.');
        $reader = qaConnect($port, $schema);
        $scale = $reader->prepare('SELECT pixels_per_unit FROM takeoff_sheet_scales WHERE drawing_id = ? AND page_number = 1');
        $scale->execute([$drawingId]);
        $marks = $reader->prepare("SELECT state_json FROM takeoff_estimate_states WHERE drawing_id = ? AND estimate_key = 'estimate'");
        $marks->execute([$drawingId]);
        qaExpect(100, (int)$scale->fetchColumn(), 'Resolved drawing lost its confirmed scale.');
        qaExpect(['markers' => [['client_uid' => 'saved-marker']]], json_decode((string)$marks->fetchColumn(), true),
            'Resolved drawing lost its confirmed measurement.');
    }

    foreach ([[10, 10, 'uploads/new.pdf'], [11, 12, 'uploads/shared.pdf']] as [$first, $second, $path]) {
        // Allow both sessions to read files while blocking alias INSERT. With the fix,
        // session B waits for session A's project row lock.
        $fixture->exec('LOCK TABLES files READ');
        $locked = true;
        $sessions[] = qaStart($port, $schema, 101, 'project_document', $first);
        $sessions[] = qaStart($port, $schema, 102, 'project_document', $second);
        $deadline = microtime(true) + 8;
        do {
            $statements = array_filter($admin->query('SHOW FULL PROCESSLIST')->fetchAll(PDO::FETCH_ASSOC),
                static fn(array $row): bool => $row['db'] === $schema
                    && preg_match('~INSERT\s+INTO\s+`?files|SELECT.*(?:project_documents|projects).*FOR UPDATE~is', $row['Info'] ?? ''));
            if (count($statements) === 2) break;
            usleep(20000);
        } while (microtime(true) < $deadline);
        $fixture->exec('UNLOCK TABLES');
        $locked = false;
        qaExpect(2, count($statements), 'Both sessions must reach the database barrier.');
        $ids = [];
        while ($sessions) $ids[] = qaFinish(array_shift($sessions));
        $countAliases = $fixture->prepare('SELECT COUNT(*) FROM files WHERE project_id=1 AND filepath IN (?, ?)');
        $countAliases->execute([$path, 'api/' . $path]);
        $aliases = (int)$countAliases->fetchColumn();
        qaExpect([$ids[0], 1], [$ids[1], $aliases], "Concurrent preparation of documents {$first} and {$second} returned different drawing IDs or inserted duplicate aliases.");
    }

    $fixture->exec("INSERT INTO project_documents VALUES
        (30, 1, 'uploads/history.pdf', 'history.pdf', 'application/pdf', NULL),
        (40, 1, 'uploads/empty.pdf', 'empty.pdf', 'application/pdf', NULL),
        (50, 1, 'uploads/retry.pdf', 'retry.pdf', 'application/pdf', NULL)");
    $fixture->exec("INSERT INTO files VALUES
        (50, 1, NULL, 'history.pdf', 'api/uploads/history.pdf', 'pdf', 101, 1),
        (51, 1, NULL, 'history.pdf', 'uploads/history.pdf', 'pdf', 102, 1),
        (60, 1, NULL, 'empty.pdf', 'uploads/empty.pdf', 'pdf', 101, 1),
        (61, 1, NULL, 'empty.pdf', 'api/uploads/empty.pdf', 'pdf', 102, 1)");
    $state = $fixture->prepare('INSERT INTO takeoff_estimate_states VALUES (?, ?, ?)');
    $state->execute([50, 'estimate', json_encode(['markers' => [['client_uid' => 'history-marker']]])]);
    qaExpect(50, qaFinish(qaStart($port, $schema, 101, 'project_document', 30)), 'Existing measured alias must take precedence.');
    qaExpect(51, qaFinish(qaStart($port, $schema, 102, 'legacy_file', 51)), 'An unused historical alias must remain accessible.');
    qaExpect(60, qaFinish(qaStart($port, $schema, 101, 'project_document', 40)), 'Empty aliases must select the lowest ID.');
    $fixture->exec('INSERT INTO takeoff_sheet_scales VALUES (51, 1, 250)');
    qaFinish(qaStart($port, $schema, 102, 'project_document', 30), 409);
    qaExpect(50, qaFinish(qaStart($port, $schema, 101, 'legacy_file', 50)), 'Conflict must not change the original measured ID.');
    qaExpect(51, qaFinish(qaStart($port, $schema, 102, 'legacy_file', 51)), 'Conflict must not change the second measured ID.');

    $fixture->exec("CREATE TRIGGER qa_fail_insert BEFORE INSERT ON files FOR EACH ROW
        SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'QA injected alias write failure'");
    qaFinish(qaStart($port, $schema, 101, 'project_document', 50), 500);
    qaExpect(0, (int)$fixture->query("SELECT COUNT(*) FROM files WHERE filepath = 'uploads/retry.pdf'")->fetchColumn(),
        'A failed preparation must not publish an alias.');
    $fixture->exec('DROP TRIGGER qa_fail_insert');
    $retried = qaFinish(qaStart($port, $schema, 102, 'project_document', 50));
    qaExpect($retried, qaFinish(qaStart($port, $schema, 101, 'project_document', 50)), 'Retry must leave one stable identity.');
    $fixture->exec('CREATE TABLE takeoffs (
        id INT PRIMARY KEY, project_id INT NOT NULL, drawing_id INT NULL, name VARCHAR(100), metadata_json JSON NULL
    ) ENGINE=InnoDB');
    $fixture->exec('CREATE TABLE takeoff_layers (
        id INT PRIMARY KEY, takeoff_id INT NOT NULL, project_id INT, drawing_id INT NULL,
        page_number INT, quantity INT, metadata_json JSON NULL
    ) ENGINE=InnoDB');
    $fixture->exec('CREATE TABLE takeoff_count_markers (
        id INT PRIMARY KEY, layer_id INT NOT NULL, client_uid VARCHAR(100), metadata_json JSON NULL
    ) ENGINE=InnoDB');
    $fixture->exec('CREATE TABLE takeoff_linear_segments (
        id INT PRIMARY KEY, layer_id INT NOT NULL, points_json JSON, metadata_json JSON NULL
    ) ENGINE=InnoDB');
    $fixture->exec('CREATE TABLE file_reports (
        id INT AUTO_INCREMENT PRIMARY KEY, file_id INT, annotations_json JSON, created_at DATETIME
    ) ENGINE=InnoDB');

    $fixture->exec("INSERT INTO project_documents VALUES
        (70, 1, 'uploads/mirror.pdf', 'mirror.pdf', 'application/pdf', NULL),
        (80, 1, 'uploads/report.pdf', 'report.pdf', 'application/pdf', NULL),
        (90, 1, 'uploads/empty-report.pdf', 'empty-report.pdf', 'application/pdf', NULL)");
    $fixture->exec("INSERT INTO files VALUES
        (70, 1, NULL, 'mirror.pdf', 'uploads/mirror.pdf', 'pdf', 101, 1),
        (71, 1, NULL, 'mirror.pdf', 'api/uploads/mirror.pdf', 'pdf', 102, 1),
        (80, 1, NULL, 'report.pdf', 'uploads/report.pdf', 'pdf', 101, 1),
        (81, 1, NULL, 'report.pdf', 'api/uploads/report.pdf', 'pdf', 102, 1),
        (90, 1, NULL, 'empty-report.pdf', 'uploads/empty-report.pdf', 'pdf', 101, 1),
        (91, 1, NULL, 'empty-report.pdf', 'api/uploads/empty-report.pdf', 'pdf', 102, 1)");

    // Shape-backed legacy state loaded by state_payload through the layer's drawing_id.
    $fixture->exec("INSERT INTO takeoffs VALUES (1, 1, 71, 'Drawing Takeoff #71', NULL)");
    $fixture->exec("INSERT INTO takeoff_layers VALUES (1, 1, 1, 71, 1, 0, NULL)");
    $fixture->exec("INSERT INTO takeoff_count_markers VALUES (1, 1, 'legacy-marker', NULL)");

    $report = $fixture->prepare('INSERT INTO file_reports (file_id, annotations_json, created_at) VALUES (?, ?, ?)');
    $fabric = json_encode(['objects' => [['type' => 'line', 'x1' => 0, 'x2' => 10]]]);
    $emptyFabric = json_encode(['objects' => []]);
    $report->execute([80, json_encode(['1' => $fabric]), '2026-01-01 00:00:00']);
    $report->execute([80, json_encode(['1' => ['fabric' => $emptyFabric,
        'konva' => ['notes' => [], 'rulers' => [], 'clouds' => [], 'pins' => []]]]), '2026-01-02 00:00:00']);
    $report->execute([81, json_encode(['2' => ['fabric' => $emptyFabric,
        'konva' => ['notes' => [], 'rulers' => [], 'clouds' => [], 'pins' => [['x' => 10, 'y' => 20]]]]]), '2026-01-02 00:00:00']);
    $report->execute([91, json_encode(['1' => $fabric]), '2026-01-02 00:00:00']);

    $failures = [];
    foreach ([
        [70, 71, 'The relational drawing_id and marker identify saved work without file_drawing_id metadata.'],
        [80, 81, 'Only the latest report for each file counts, and a Konva pin is saved work.'],
        [90, 91, 'A legacy per-page Fabric JSON string containing objects is saved work.'],
    ] as [$documentId, $expected, $message]) {
        try {
            qaExpect($expected, qaFinish(qaStart($port, $schema, 101, 'project_document', $documentId)), $message);
        } catch (RuntimeException $error) {
            $failures[] = $error->getMessage();
        }
    }
    if ($failures) throw new RuntimeException(implode("\n", $failures));
    $prepared = qaFinish(qaStart($port, $schema, 101, 'project_document', 70));
    $reopened = qaFinish(qaStart($port, $schema, 102, 'legacy_file', $prepared));
    $reader = qaConnect($port, $schema);
    $markers = $reader->prepare('SELECT m.client_uid FROM takeoff_count_markers m
        INNER JOIN takeoff_layers l ON l.id = m.layer_id WHERE l.drawing_id = ?');
    $markers->execute([$reopened]);
    qaExpect(['legacy-marker'], $markers->fetchAll(PDO::FETCH_COLUMN),
        'Reopening the returned drawing must show its saved marker despite zero layer quantity.');
    // An older file ID in metadata must not make the empty alias look measured.
    $staleMetadata = $fixture->prepare('UPDATE takeoff_layers SET metadata_json = ? WHERE id = 1');
    $staleMetadata->execute([json_encode(['file_drawing_id' => 70])]);
    $prepared = qaFinish(qaStart($port, $schema, 101, 'project_document', 70));
    qaExpect(71, $prepared, 'The direct drawing_id must take precedence over stale file_drawing_id metadata.');
    $reopened = qaFinish(qaStart($port, $schema, 102, 'legacy_file', $prepared));
    $markers->execute([$reopened]);
    qaExpect(['legacy-marker'], $markers->fetchAll(PDO::FETCH_COLUMN),
        'The chosen alias must reopen the marker despite zero quantity and stale metadata.');
    $markers->execute([70]);
    qaExpect([], $markers->fetchAll(PDO::FETCH_COLUMN), 'The legacy metadata alias must remain empty.');

    echo "PASS: drawing concurrency, measurements, historical aliases, and rollback/retry.\n";
} finally {
    if ($locked) $fixture->exec('UNLOCK TABLES');
    foreach ($sessions as [$process, $pipes]) {
        proc_terminate($process);
        foreach ($pipes as $pipe) fclose($pipe);
        proc_close($process);
    }
    $admin->exec("DROP DATABASE `{$schema}`");
}
