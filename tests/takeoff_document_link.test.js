const test = require('node:test');
const assert = require('node:assert/strict');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const os = require('node:os');
const path = require('node:path');

const api = path.resolve(__dirname, '..', 'api', 'project_documents.php');

const fixture = String.raw`
class LinkFixturePdo extends PDO {
    public function __construct() {}
    public function prepare(string $sql, array $options = []): PDOStatement|false {
        if (!preg_match('/^\s*SELECT\b/i', $sql)) throw new RuntimeException('GET attempted a write');
        return new LinkFixtureStatement($sql);
    }
    public function beginTransaction(): bool { throw new RuntimeException('GET started a mutation transaction'); }
    public function exec(string $statement): int|false { throw new RuntimeException('GET attempted a write'); }
}
class LinkFixtureStatement extends PDOStatement {
    public function __construct(private string $sql) {}
    public function execute(?array $params = null): bool {
        if ($params !== [17, 2]) throw new RuntimeException('Wrong project or document scope');
        return true;
    }
    private function filename(): string {
        return str_contains($this->sql, 'project_documents') ? 'Requested.pdf' : 'Unrelated.pdf';
    }
    public function fetch(int $mode = PDO::FETCH_DEFAULT, int $cursorOrientation = PDO::FETCH_ORI_NEXT, int $cursorOffset = 0): mixed {
        return ['id' => 17, 'project_id' => 2, 'filename' => $this->filename(), 'mime_type' => 'application/pdf'];
    }
    public function fetchColumn(int $column = 0): mixed { return 'uploads/' . $this->filename(); }
}
class ProjectAccess { const READ = 'read'; const WRITE = 'write'; }
function takeoff_guard_api_action(...$args): array { return ['user_id' => 101]; }
function takeoff_guard_project_access($pdo, $user, $project, $mode): void {
    if ($project !== 2 || $mode !== ProjectAccess::READ) throw new RuntimeException('Expected read-only project access');
}

$pdo = new LinkFixturePdo();
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['action' => 'start_takeoff', 'project_id' => '2', 'document_id' => '17', 'source' => $argv[3]];
$endpoint = file_get_contents($argv[1]);
$endpoint = preg_replace('~^require_once .*?/core/(?:auth/session|db/connection|auth/ProjectAccess)\.php[^\n]*\n~m', '', $endpoint);
$endpoint = str_replace('__DIR__', var_export($argv[2] . '/api', true), $endpoint);
eval('?>' . $endpoint);
`;

function startTakeoff(t, source) {
    const root = fs.mkdtempSync(path.join(os.tmpdir(), 'takeoff-link-'));
    t.after(() => fs.rmSync(root, { recursive: true, force: true }));
    fs.mkdirSync(path.join(root, 'api'));
    fs.mkdirSync(path.join(root, 'uploads'));
    for (const file of ['Requested.pdf', 'Unrelated.pdf']) {
        fs.writeFileSync(path.join(root, 'uploads', file), '%PDF-1.4\n');
    }
    const script = path.join(root, 'endpoint.php');
    fs.writeFileSync(script, '<?php\n' + fixture);
    return JSON.parse(execFileSync('php', [script, api, root, source], { encoding: 'utf8' }));
}

test('modern Start Takeoff URL preserves source when a different files row has the same ID', t => {
    const result = startTakeoff(t, 'project_document');
    assert.equal(result.success, true);
    assert.equal(result.document.filename, 'Requested.pdf');
    const { searchParams: query } = new URL(result.takeoff.url, 'https://takeoff.test/api/');
    assert.equal(query.get('id'), '2');
    assert.equal(query.get('tab'), 'takeoff');
    assert.equal(query.get('document_id'), '17');
    assert.equal(query.get('source'), 'project_document', 'an untyped ID opens Unrelated.pdf in the dashboard');
    assert.equal(query.has('file_id'), false);
});

test('legacy Start Takeoff URL uses the canonical files ID', t => {
    const result = startTakeoff(t, 'legacy_file');
    assert.equal(result.success, true);
    assert.equal(result.document.filename, 'Unrelated.pdf');
    const { searchParams: query } = new URL(result.takeoff.url, 'https://takeoff.test/api/');
    assert.equal(query.get('file_id'), '17');
    assert.equal(query.has('document_id'), false);
});

test('an invalid source returns no navigation URL', t => {
    const result = startTakeoff(t, 'unknown_source');
    assert.equal(result.success, false);
    assert.equal(result.error.code, 'invalid_source');
    assert.equal(result.takeoff, undefined);
});


test('Documents previews the explicitly selected modern row when a legacy file has the same ID', () => {
    const dashboard = fs.readFileSync(path.resolve(__dirname, '..', 'pages', 'project_dashboard.php'), 'utf8');
    const start = dashboard.indexOf('        function selectedDocument(');
    const end = dashboard.indexOf('        function setActiveDrawing(', start);
    assert.ok(start >= 0 && end > start);
    const vm = require('node:vm');
    const state = { selectedDocumentId: 17, selectedDrawingId: 17, documents: [
        { id: 17, source: 'legacy_file', path: '../uploads/Unrelated.pdf' },
        { id: 17, source: 'project_document', path: '../uploads/Requested.pdf' }
    ] };
    const previewFrame = { style: {} };
    const downloadDocBtn = {};
    vm.runInNewContext(dashboard.slice(start, end) + "\nselectDocument(17, 'project_document');", {
        ProjectState: state, previewFrame, downloadDocBtn, docButtons: []
    });
    assert.equal(previewFrame.src, '../uploads/Requested.pdf');
    assert.equal(downloadDocBtn.href, '../uploads/Requested.pdf');
});


test('reloading Overview keeps an explicit modern link pending despite a colliding legacy file', () => {
    const dashboard = fs.readFileSync(path.resolve(__dirname, '..', 'pages', 'project_dashboard.php'), 'utf8');
    const stateStart = dashboard.indexOf("$activeTab = $_GET['tab']");
    const stateEnd = dashboard.indexOf("if (!function_exists('dash_table_exists'))", stateStart);
    const selectionStart = dashboard.indexOf('if ($typedTakeoffLink) {');
    const selectionEnd = dashboard.indexOf('$drawings = [];', selectionStart);
    assert.ok(stateStart >= 0 && stateEnd > stateStart && selectionStart >= 0 && selectionEnd > selectionStart);
    const input = "<?php\n$_GET = ['tab' => 'overview', 'source' => 'project_document', 'document_id' => '203'];\n"
        + "$documents = [['id' => 203, 'source' => 'legacy_file', 'extension' => 'pdf']];\n"
        + dashboard.slice(stateStart, stateEnd) + dashboard.slice(selectionStart, selectionEnd)
        + "echo json_encode([$selectedDocumentId, $takeoffLinkPending]);";
    const [selectedId, pending] = JSON.parse(execFileSync('php', { input, encoding: 'utf8' }));
    assert.equal(selectedId, 0);
    assert.match(pending.message, /not found/i);
});


test('Documents previews the selected modern document when a legacy file shares its ID', () => {
    const dashboard = fs.readFileSync(path.resolve(__dirname, '..', 'pages', 'project_dashboard.php'), 'utf8');
    const selection = dashboard.match(/        function selectedDocument\(\) \{[\s\S]*?(?=        function setActiveDrawing\()/)?.[0];
    assert.ok(selection);
    const projectState = { activeTab: 'documents', selectedDocumentId: 17,
        selectedDocumentSource: 'project_document', documents: [
            { id: 17, source: 'project_document', path: '/Requested.pdf' },
            { id: 17, source: 'legacy_file', path: '/Unrelated.pdf' }
        ] };
    const preview = { style: {} };
    const select = new Function('ProjectState', 'docButtons', 'previewFrame', 'downloadDocBtn',
        selection + '\nreturn selectDocument;')(projectState, [], preview, null);
    select(17, 'project_document');
    assert.equal(preview.src, '/Requested.pdf');
});

test('an unresolved modern link cannot become an untyped legacy ID after switching to Overview', () => {
    const dashboard = fs.readFileSync(path.resolve(__dirname, '..', 'pages', 'project_dashboard.php'), 'utf8');
    const navigation = dashboard.match(/            if \(push\) \{[\s\S]*?history\.pushState[\s\S]*?\n            \}/)?.[0];
    assert.ok(navigation);
    let nextUrl;
    new Function('push', 'tab', 'window', 'history', 'ProjectState', navigation)(
        true, 'overview', { location: { href: 'https://takeoff.test/project_dashboard.php?id=2&tab=takeoff&source=project_document&document_id=203' } },
        { pushState: (_state, _title, url) => { nextUrl = new URL(url); } },
        { selectedDocumentId: 0, takeoffLinkPending: { documentId: 203 } });
    assert.equal(nextUrl.searchParams.get('tab'), 'overview');
    assert.notEqual(nextUrl.searchParams.get('file_id'), '203');
    if (!nextUrl.searchParams.has('document_id')) {
        assert.equal(nextUrl.searchParams.has('source'), false);
        return;
    }
    assert.equal(nextUrl.searchParams.get('source'), 'project_document');
    const php = dashboard.match(/\$activeTab = \$_GET\['tab'\][\s\S]*?\$takeoffLinkPending = null;/)?.[0];
    assert.ok(php);
    const result = execFileSync('php', ['-r', 'parse_str($argv[1], $_GET); ' + php + ' echo json_encode($typedTakeoffLink);',
        nextUrl.searchParams.toString()], { encoding: 'utf8' });
    assert.equal(JSON.parse(result), true, 'PHP must keep the modern identity after reloading Overview');
});
