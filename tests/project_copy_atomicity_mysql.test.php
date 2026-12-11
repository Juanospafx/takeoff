<?php
declare(strict_types=1);

function cloneQaConnect(int $port, string $schema = ''): PDO
{
    return new PDO("mysql:host=127.0.0.1;port={$port};dbname={$schema}", 'root', '', [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    ]);
}

if (($argv[1] ?? '') === '--copy-request') {
    $pdo = cloneQaConnect((int)$argv[2], $argv[3]);
    $_SERVER['REQUEST_METHOD'] = 'POST';
    function takeoff_guard_api_action(...$args): array { return ['user_id' => 101, 'role' => 'admin']; }
    register_shutdown_function(static function () use ($pdo): void {
        $reached = $pdo->query('SELECT @qa_clone_writes_reached')->fetchColumn();
        fwrite(STDERR, "\nHTTP " . (http_response_code() ?: 200) . " writes_reached=" . (int)$reached . "\n");
    });
    $directory = realpath(__DIR__ . '/../api');
    $endpoint = file_get_contents($directory . '/project_module.php');
    $endpoint = preg_replace('~^require_once .*?/core/(?:auth/session|db/connection)\.php[^\n]*\n~m', '', $endpoint);
    $endpoint = str_replace('__DIR__', var_export($directory, true), $endpoint);
    $endpoint = str_replace("file_get_contents('php://input')", '\'{"action":"copy","id":1}\'', $endpoint);
    eval(substr($endpoint, strpos($endpoint, '<?php') + 5));
    exit;
}

function cloneQaRequest(int $port, string $schema): array
{
    $command = [PHP_BINARY, '-d', 'extension_dir=' . ini_get('extension_dir'), '-d', 'extension=pdo_mysql',
        __FILE__, '--copy-request', (string)$port, $schema];
    $process = proc_open($command, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) throw new RuntimeException('Cannot launch project copy request');
    $body = stream_get_contents($pipes[1]);
    $response = json_decode($body, true);
    $diagnostic = stream_get_contents($pipes[2]);
    foreach ($pipes as $pipe) fclose($pipe);
    $exit = proc_close($process);
    return [$exit, $response, $diagnostic, $body];
}

$port = filter_var(getenv('TAKEOFF_QA_MYSQL_PORT'), FILTER_VALIDATE_INT, [
    'options' => ['min_range' => 1024, 'max_range' => 65535],
]);
if (!$port || $port === 3306) {
    fwrite(STDERR, "Select a disposable loopback MySQL server with TAKEOFF_QA_MYSQL_PORT.\n");
    exit(2);
}

$admin = cloneQaConnect($port);
$schema = 'takeoff_qa_33a_' . bin2hex(random_bytes(6));
$admin->exec("CREATE DATABASE \x60{$schema}\x60");
try {
    $fixture = cloneQaConnect($port, $schema);
    $fixture->exec("CREATE TABLE projects (
        id INT AUTO_INCREMENT PRIMARY KEY, project_template_id INT NULL, estimator_id INT NULL,
        project_number VARCHAR(50), name VARCHAR(100), description TEXT, status VARCHAR(30), client_name VARCHAR(100),
        job_address VARCHAR(100), bid_due_at DATETIME NULL, metadata_json JSON NULL,
        updated_at DATETIME NULL, deleted_at DATETIME NULL
    ) ENGINE=InnoDB");
    $fixture->exec("CREATE TABLE project_templates (
        id INT PRIMARY KEY, name VARCHAR(100), description TEXT, active INT, deleted_at DATETIME NULL
    ) ENGINE=InnoDB");
    $fixture->exec("CREATE TABLE project_members (
        project_id INT, user_id INT, member_role VARCHAR(30), active INT, updated_at DATETIME NULL,
        PRIMARY KEY (project_id, user_id)
    ) ENGINE=InnoDB");
    $fixture->exec("CREATE TABLE folders (
        id INT AUTO_INCREMENT PRIMARY KEY, project_id INT, parent_id INT NULL, name VARCHAR(100)
    ) ENGINE=InnoDB");
    $fixture->exec("CREATE TABLE document_folders (
        id INT AUTO_INCREMENT PRIMARY KEY, project_id INT, parent_folder_id INT NULL, name VARCHAR(100)
    ) ENGINE=InnoDB");
    $fixture->exec("INSERT INTO projects (id, name, project_number) VALUES (1, 'Source', 'SOURCE-1')");
    $fixture->exec("INSERT INTO folders (project_id, name) VALUES (1, 'First child')");
    $fixture->exec("INSERT INTO document_folders (project_id, name) VALUES (1, 'Second child')");
    $fixture->exec("CREATE TRIGGER qa_reject_document_folder BEFORE INSERT ON document_folders FOR EACH ROW
        BEGIN
            SET @qa_clone_writes_reached =
                EXISTS(SELECT 1 FROM projects WHERE id = NEW.project_id)
                AND EXISTS(SELECT 1 FROM project_members WHERE project_id = NEW.project_id AND user_id = 101)
                AND EXISTS(SELECT 1 FROM folders WHERE project_id = NEW.project_id);
            SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'QA failure after parent, creator permission and first child';
        END");

    [$exit, $response, $diagnostic, $body] = cloneQaRequest($port, $schema);
    if ($exit !== 0 || !str_contains($diagnostic, 'writes_reached=1')) {
        throw new RuntimeException("The forced failure did not reach the expected insert sequence: {$diagnostic} " . $body);
    }

    $remaining = [
        'projects' => (int)$fixture->query('SELECT COUNT(*) FROM projects WHERE id <> 1')->fetchColumn(),
        'project_members' => (int)$fixture->query('SELECT COUNT(*) FROM project_members')->fetchColumn(),
        'folders' => (int)$fixture->query('SELECT COUNT(*) FROM folders WHERE project_id <> 1')->fetchColumn(),
        'document_folders' => (int)$fixture->query('SELECT COUNT(*) FROM document_folders WHERE project_id <> 1')->fetchColumn(),
    ];
    $status = $response['status'] ?? null;
    if ($status !== 'error' || !str_contains($diagnostic, 'HTTP 500') || array_sum($remaining) !== 0) {
        throw new RuntimeException('Copy must fail atomically after a child write fails. ' .
            json_encode(['response_status' => $status, 'remaining' => $remaining]));
    }
    $fixture->exec('DROP TRIGGER qa_reject_document_folder');
    [$exit, $response, $diagnostic, $body] = cloneQaRequest($port, $schema);
    $cloneId = (int)($response['id'] ?? 0);
    if ($exit !== 0 || ($response['status'] ?? null) !== 'success' || $cloneId <= 1
        || (int)($response['data']['project']['id'] ?? 0) !== $cloneId) {
        throw new RuntimeException("Copy without the injected failure must return its new project: {$diagnostic} {$body}");
    }
    $counts = [];
    foreach (['projects' => 'id', 'project_members' => 'project_id', 'folders' => 'project_id', 'document_folders' => 'project_id'] as $table => $key) {
        $stmt = $fixture->prepare("SELECT COUNT(*) FROM {$table} WHERE {$key} = ?");
        $stmt->execute([$cloneId]);
        $counts[$table] = (int)$stmt->fetchColumn();
    }
    if ($counts !== array_fill_keys(array_keys($counts), 1)) {
        throw new RuntimeException('Successful copy must commit parent, creator permission and both children. ' . json_encode($counts));
    }
    echo "PASS: late failure leaves zero cloned rows, and retry commits the entire copy.\n";
} finally {
    $admin->exec("DROP DATABASE \x60{$schema}\x60");
}
