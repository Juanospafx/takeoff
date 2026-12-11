const test = require('node:test');
const assert = require('node:assert/strict');
const { spawnSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.join(__dirname, '..');
const editor = fs.readFileSync(path.join(root, 'assets/editor/takeoff.js'), 'utf8');
const php = String.raw`
$source = str_replace("\r\n", "\n", file_get_contents('api/takeoff.php'));
$start = strpos($source, 'class TakeoffObjectConflict');
$end = strpos($source, "\ntry {\n    // Production runtime credentials", $start);
if ($start === false || $end === false) {
    throw new RuntimeException('Cannot locate the Takeoff API function declarations');
}
eval(substr($source, $start, $end - $start));
$fixture = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR);
$body = $fixture['body'];
$current = $fixture['current'];
$snapshot = merge_takeoff_save_snapshot($current, $body, $body, $current['revision']);
$snapshot = recalculate_takeoff_snapshot_quantities(normalize_takeoff_snapshot_objects($snapshot));
$names = $fixture['stale']
    ? ['fixture-layer' => $current['layers'][0]['name']]
    : normalize_takeoff_layer_name_updates($body['layer_name_updates']);
$snapshot = apply_layer_name_updates_to_snapshot($snapshot, $names);
$snapshot['revision'] = $current['revision'] + 1;
echo json_encode(['status' => 'success', 'data' => $snapshot], JSON_THROW_ON_ERROR);
`;

async function saveRenamedLayer(stale) {
    const current = {
        revision: 1,
        layers: [{ client_uid: 'fixture-layer', integration_key: 'fixture-layer', name: 'Previous name', type: 'count' }],
        markers: [],
        segments: [],
        summary: []
    };
    const requests = [];
    const responses = [];
    const noop = () => {};
    const context = {
        window: {
            addEventListener: noop,
            location: { search: '' },
            CatalogMetadata: { clone: structuredClone },
            TakeoffCollaborationReconciler: require('../assets/takeoff_collaboration_reconciler.js'),
            __projectTakeoffEstimateKey: 'estimate'
        },
        document: { addEventListener: noop, readyState: 'loading', querySelectorAll: () => [] },
        URLSearchParams,
        fileId: 2,
        pageNum: 1,
        respond(action, body) {
            if (action === 'bootstrap') return { status: 'success' };
            if (action === 'state') return { status: 'success', data: current };
            assert.equal(action, 'save_state');
            requests.push(structuredClone(body));
            const result = spawnSync('php', ['-r', php], {
                cwd: root, input: JSON.stringify({ body, current, stale }), encoding: 'utf8'
            });
            assert.ifError(result.error);
            assert.equal(result.status, 0, result.stderr || result.stdout);
            const response = JSON.parse(result.stdout);
            responses.push(response);
            return response;
        }
    };
    const end = editor.lastIndexOf('})();');
    vm.runInNewContext(editor.slice(0, end) + `
        clearNodes = renderNodes = renderAll = renderSummary = renderProperties = markDirty
            = postTakeoffSaveStatus = flushPendingProjectStateEmit = () => {};
        calculateTakeoffSummary = () => [];
        request = async (action, body) => respond(action, body);
        globalThis.testRuntime = { loadTakeoff, buildSaveTakeoffPayload };
    ` + editor.slice(end), context);

    const { loadTakeoff, buildSaveTakeoffPayload } = context.testRuntime;
    await loadTakeoff();
    assert.equal(context.window.projectTakeoffUpdateLayerObjects('fixture-layer', {
        name: '  Updated name  ', metadataOnly: true
    }), true);
    const outcome = await context.window.projectTakeoffSave().then(
        receipt => ({ receipt }),
        error => ({ error })
    );
    assert.equal(requests.length, 1);
    assert.equal(requests[0].layer_name_updates[0].integration_key, 'fixture-layer');
    assert.equal(responses[0].status, 'success');
    assert.equal(responses[0].data.layers[0].client_uid, 'fixture-layer');
    return {
        ...outcome,
        persistedName: responses[0].data.layers[0].name,
        pendingIds: Array.from(buildSaveTakeoffPayload().body.dirty_layer_ids)
    };
}

test('Project Save accepts a layer name that PHP validly trims', async () => {
    const outcome = await saveRenamedLayer(false);
    assert.equal(outcome.persistedName, 'Updated name');
    assert.ifError(outcome.error);
    assert.equal(outcome.receipt.persisted, true);
    assert.equal(outcome.receipt.revision, 2);
    assert.deepEqual(outcome.pendingIds, []);
});

test('Project Save rejects the previous name and keeps the layer pending despite the matching ID', async () => {
    const outcome = await saveRenamedLayer(true);
    assert.equal(outcome.persistedName, 'Previous name');
    assert.match(outcome.error?.message || '', /does not contain the submitted Takeoff layer changes/);
    assert.deepEqual(outcome.pendingIds, ['fixture-layer']);
});
