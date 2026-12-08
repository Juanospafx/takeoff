const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const reconciler = require('../assets/takeoff_collaboration_reconciler.js');

const root = path.resolve(__dirname, '..');
const api = fs.readFileSync(path.join(root, 'api', 'takeoff.php'), 'utf8');
const editor = fs.readFileSync(path.join(root, 'assets', 'editor', 'takeoff.js'), 'utf8');

test('autosave preserves a vertex drag and an open trace through finish or cancellation', async () => {
    class CanvasNode {
        constructor(attributes = {}) {
            this.attributes = { ...attributes };
            this.events = {};
        }
        on(event, handler) { this.events[event] = handler; }
        position(value) {
            if (value) Object.assign(this.attributes, value);
            return { x: this.attributes.x, y: this.attributes.y };
        }
        points(value) { this.attributes.points = value; }
        moveToTop() {}
        text() {}
        destroy() { this.destroyed = true; }
    }
    const noop = () => {};
    const requests = [];
    const sandbox = {
        window: {
            addEventListener: noop,
            TakeoffCollaborationReconciler: reconciler,
            CatalogMetadata: { clone: structuredClone },
            __projectTakeoffEstimateKey: 'estimate'
        },
        document: { readyState: 'loading', addEventListener: noop, querySelectorAll: () => [] },
        Konva: { Line: CanvasNode, Text: CanvasNode, Circle: CanvasNode },
        konvaLayer: { add: noop, batchDraw: noop },
        konvaStage: null,
        pageNum: 1, fileId: 2, canvas: null, queueMicrotask, structuredClone,
        send(body) { return new Promise(resolve => requests.push({ body: structuredClone(body), resolve })); }
    };
    const end = editor.lastIndexOf('})();');
    vm.runInNewContext(editor.slice(0, end) + `
        ensureKonva = () => true;
        bindKonva = () => {};
        createVertexHandleNode = point => new Konva.Circle(point);
        applySegmentLockVisual = renderProperties = renderNodes = renderAll = renderSummary = renderLayers
            = postTakeoffSaveStatus = scheduleTakeoffAutosave = emitProjectState = () => {};
        getPlanScale = () => 10;
        flushKonvaCanvasDraw = updateDrawingStatus = emitToolState = applyTakeoffDrawingInteractivity
            = clearTakeoffSelection = scheduleEditorUiRefresh = emitFastLayerQuantityDelta
            = scheduleEmitProjectState = showToast = () => {};
        request = (_action, body) => send(body);
        globalThis.editorTest = { state, createSegmentNode, trackTakeoffObjects, applyRemoteTakeoffSnapshot,
            buildSaveTakeoffPayload, performSaveTakeoff, addLinearPoint, finishLinear, cancelLinearDraft };
    ` + editor.slice(end), sandbox);
    const runtime = sandbox.editorTest;
    const segment = { client_uid: 'run', type: 'linear', page_number: 1, updated_at: 'previous',
        points_json: [{ x: 0, y: 0 }, { x: 100, y: 0 }] };
    runtime.state.segments.push(segment);
    runtime.createSegmentNode(segment);
    runtime.trackTakeoffObjects([segment]);
    const oldSave = runtime.performSaveTakeoff(true, true);
    const handle = segment.handles[1];
    handle.events.dragstart({});
    handle.position({ x: 150, y: 0 });
    handle.events.dragmove({});
    assert.equal(segment.node.attributes.points[2], 150);
    const duringDrag = runtime.buildSaveTakeoffPayload().body.segments[0];
    assert.equal(duringDrag.points_json[1].x, 100);
    assert.equal(duringDrag.total_length, 10);

    const saved = { ...requests[0].body.segments[0], updated_at: 'acknowledged' };
    requests[0].resolve({ status: 'success', data: { revision: 2, layers: [], markers: [], segments: [saved] } });
    await oldSave;
    assert.equal(runtime.state.segments[0], segment);
    assert.equal(handle.destroyed, undefined);
    assert.equal(handle.position().x, 150);

    const other = { ...saved, client_uid: 'other' };
    runtime.applyRemoteTakeoffSnapshot({ revision: 3, layers: [], markers: [], segments: [saved, other] });
    assert.equal(runtime.state.segments.length, 1);
    handle.position({ x: 220, y: 0 });
    handle.events.dragmove({});
    handle.events.dragend({});
    await Promise.resolve();

    assert.equal(runtime.state.segments[0], segment);
    assert.equal(runtime.state.segments[1].client_uid, 'other');
    const finalRequest = runtime.performSaveTakeoff(true, true);
    const finalSave = requests[1].body;
    assert.equal(finalSave.segments[0].points_json[1].x, 220);
    assert.equal(finalSave.segments[0].total_length, 22);
    assert.equal(finalSave.dirty_object_ids.join(','), 'run');
    assert.equal(finalSave.object_base_versions.run, 'acknowledged');
    requests[1].resolve({ status: 'success', data: {
        revision: 4, layers: [], markers: [], segments: finalSave.segments
    } });
    assert.equal((await finalRequest).dirtyRemaining, false);
    assert.equal(runtime.state.segments[0].points_json[1].x, 220);

    runtime.state.layers.push({ client_uid: 'layer', type: 'linear', metadata_json: {} });
    runtime.state.selectedLayerUid = 'layer';
    runtime.trackTakeoffObjects([runtime.state.segments[0]]);
    const saveDuringDraft = runtime.performSaveTakeoff(true, true);
    runtime.addLinearPoint({ x: 10, y: 10 });
    runtime.addLinearPoint({ x: 110, y: 10 });
    const draft = runtime.state.draftLine;
    assert.equal(sandbox.window.projectTakeoffCanChangeDrawing(), false);
    assert.equal(sandbox.window.projectTakeoffSetTool('pan'), true);
    assert.equal(runtime.state.draftLine, draft);
    const priorWrite = requests[2].body;
    requests[2].resolve({ status: 'success', data: {
        revision: 5, layers: priorWrite.layers, markers: [], segments: priorWrite.segments
    } });
    await saveDuringDraft;
    assert.equal(runtime.state.draftLine, draft);
    assert.equal(draft.points.length, 2);
    assert.equal(runtime.buildSaveTakeoffPayload().body.segments.length, 2);
    sandbox.window.projectTakeoffSetTool('linear');
    assert.equal(runtime.state.panMode, false);
    runtime.addLinearPoint({ x: 210, y: 10 });
    assert.equal(runtime.finishLinear(), true);
    await Promise.resolve();
    assert.equal(runtime.state.draftLine, null);
    assert.equal(sandbox.window.projectTakeoffCanChangeDrawing(), true);
    const finished = runtime.state.segments.find(row => row.layer_client_uid === 'layer');
    assert.equal(finished.points_json.length, 3);
    assert.equal(finished.total_length, 20);
    assert.ok(runtime.buildSaveTakeoffPayload().body.dirty_object_ids.includes(finished.client_uid));

    runtime.addLinearPoint({ x: 30, y: 20 });
    const remote = { ...other, client_uid: 'remote', page_number: 2 };
    runtime.applyRemoteTakeoffSnapshot({ revision: 6, layers: priorWrite.layers, markers: [], segments: [remote] });
    assert.equal(runtime.state.segments.some(row => row.client_uid === 'remote'), false);
    runtime.cancelLinearDraft();
    await Promise.resolve();
    assert.equal(runtime.state.draftLine, null);
    assert.equal(runtime.state.segments.some(row => row.client_uid === 'remote'), true);
    assert.equal(runtime.state.segments.filter(row => row.layer_client_uid === 'layer').length, 1);
});

test('legacy hydration, undo and compact keepalive send only intended layer and object changes', async t => {
    const noop = () => {};
    const writes = [];
    const keepalive = [];
    let acknowledgeDeletion;
    let staleLayerAcknowledgement = false;
    const sandbox = {
        window: {
            addEventListener: noop,
            location: { search: '?inherit_legacy=1' },
            CatalogMetadata: { clone: structuredClone },
            TakeoffCollaborationReconciler: reconciler,
            __projectTakeoffEstimateKey: 'estimate'
        },
        document: { readyState: 'loading', addEventListener: noop, querySelectorAll: () => [] },
        fileId: 2, pageNum: 1, URLSearchParams, structuredClone,
        fetch: (_url, options) => keepalive.push(JSON.parse(options.body)),
        respond(action, body) {
            if (action === 'bootstrap') return { status: 'success' };
            if (action === 'state') return { status: 'success', data: {
                revision: 1,
                layers: [
                    { id: 21, integration_key: 'legacy', name: 'Original', type: 'count', quantity: 1 },
                    { id: 22, integration_key: 'remote', name: 'Remote', type: 'count',
                        metadata_json: { padding: 'x'.repeat(50000) } }
                ],
                markers: [{ id: 31, layer_id: 21, page_number: 1, x: 25, y: 30, updated_at: 'v1' }]
            } };
            assert.equal(action, 'save_state');
            writes.push(structuredClone(body));
            if (body.deleted_object_ids.includes('31')) {
                return new Promise(resolve => {
                    acknowledgeDeletion = () => resolve({ status: 'success', data: {
                        revision: 3, layers: body.layers, markers: [], segments: []
                    } });
                });
            }
            if (staleLayerAcknowledgement) {
                return { status: 'success', data: {
                    revision: 4,
                    layers: body.layers.map(layer => layer.client_uid === 'remote'
                        ? { ...layer, name: 'Previous server name' } : layer),
                    markers: body.markers, segments: body.segments
                } };
            }
            return { status: 'success', data: { revision: 2, layers: body.layers, markers: body.markers, segments: body.segments } };
        }
    };
    const end = editor.lastIndexOf('})();');
    vm.runInNewContext(editor.slice(0, end) + `
        clearNodes = renderNodes = renderAll = renderSummary = renderLayers = emitProjectState
            = scheduleTakeoffAutosave = postTakeoffSaveStatus = () => {};
        calculateTakeoffSummary = () => [];
        request = async (action, body) => respond(action, body);
        globalThis.editorTest = { state, loadTakeoff, snapshot, buildSaveTakeoffPayload, performSaveTakeoff,
            flushTakeoffKeepalive, trackTakeoffObjects };
    ` + editor.slice(end), sandbox);
    const runtime = sandbox.editorTest;
    const payload = () => structuredClone(runtime.buildSaveTakeoffPayload().body);
    await runtime.loadTakeoff();
    assert.deepEqual(payload().dirty_layer_ids, []);
    assert.deepEqual(payload().dirty_object_ids, []);
    assert.equal(payload().markers[0].layer_client_uid, 'legacy');

    runtime.snapshot();
    runtime.state.layers[0].name = 'Edited';
    runtime.state.markers[0].x = 90;
    assert.deepEqual(payload().dirty_layer_ids, ['legacy']);
    assert.equal(sandbox.window.projectTakeoffUndo(), true);
    assert.equal(payload().markers[0].x, 25);
    assert.deepEqual(payload().dirty_layer_ids, []);
    assert.deepEqual(payload().dirty_object_ids, ['31']);
    assert.equal(payload().object_base_versions['31'], 'v1');

    runtime.state.layers[1].name = 'Edited independently';
    runtime.state.layers[1].metadata_json.catalog_item = runtime.state.layers[1].metadata_json.padding;
    delete runtime.state.layers[1].metadata_json.padding;
    runtime.flushTakeoffKeepalive();
    assert.equal(keepalive[0].partial_keepalive, 1);
    assert.deepEqual(keepalive[0].dirty_layer_ids, ['remote']);
    assert.equal(keepalive[0].layers.find(layer => layer.client_uid === 'remote').name, 'Edited independently');
    assert.deepEqual(keepalive[0].dirty_object_ids, ['31']);

    await runtime.performSaveTakeoff(true, true);
    assert.deepEqual(writes[0].dirty_layer_ids, ['remote']);
    assert.deepEqual(payload().dirty_layer_ids, []);

    runtime.snapshot();
    runtime.trackTakeoffObjects([runtime.state.markers.pop()], true);
    const deleting = runtime.performSaveTakeoff(true, true);
    assert.deepEqual(writes[1].deleted_object_ids, ['31']);
    assert.equal(sandbox.window.projectTakeoffUndo(), true);
    assert.deepEqual(payload().dirty_object_ids, ['31']);
    acknowledgeDeletion();
    await deleting;
    const restored = payload();
    assert.deepEqual(restored.dirty_object_ids, ['31']);
    assert.deepEqual(restored.deleted_object_ids, []);
    assert.equal(restored.object_base_versions['31'], null);
    assert.equal(restored.markers[0].x, 25);

    await t.test('an acknowledgement with the right layer ID but stale properties leaves the edit pending', async () => {
        runtime.state.layers.find(layer => layer.client_uid === 'remote').name = 'Latest local name';
        staleLayerAcknowledgement = true;
        try {
            await assert.rejects(runtime.performSaveTakeoff(true, true), /acknowledg|unsaved/i);
        } finally {
            staleLayerAcknowledgement = false;
        }
        assert.deepEqual(payload().dirty_layer_ids, ['remote']);
        await runtime.performSaveTakeoff(true, true);
        assert.deepEqual(payload().dirty_layer_ids, []);
    });
});

test('Takeoff autosave identifies only pages changed by this client', () => {
    assert.match(editor, /const dirtyTakeoffPages = new Set\(\)/);
    assert.match(editor, /dirtyTakeoffPages\.add\(Number\(pageNum \|\| 1\)\)/);
    assert.match(editor, /dirty_page_numbers: fallbackPages/);
    assert.match(editor, /dirtyTakeoffPageGenerations/);
});

test('object saves send stable IDs and the API exposes conflicts', () => {
    assert.match(editor, /dirty_object_ids: \[\.\.\.dirtyTakeoffObjects\.keys\(\)\]/);
    assert.match(editor, /deleted_object_ids: \[\.\.\.deletedTakeoffObjects\.keys\(\)\]/);
    assert.match(api, /code' => 'object_conflict'/);
});

// Snapshot behavior is exercised by takeoff_save_mutations.test.php.
test('save and mirror retry merge against their own locked drawing snapshot', () => {
    const saveCase = api.slice(api.indexOf("case 'save_state':"), api.indexOf("case 'save_catalog_item':"));
    const retryStart = saveCase.indexOf('catch (Throwable $mirrorError)');
    assert.ok(retryStart > 0, 'save_state handles mirror failures');
    const primary = saveCase.slice(0, retryStart);
    const retry = saveCase.slice(retryStart);
    const lock = /SELECT state_json, revision FROM takeoff_estimate_states WHERE estimate_key = \? AND drawing_id = \? LIMIT 1 FOR UPDATE/;
    const primaryMerge = /merge_takeoff_save_snapshot\(\(array\) \$currentSnapshot, \$incomingSnapshot, \$saveOptions, \$currentRevision\)/;
    const retryMerge = /merge_takeoff_save_snapshot\(\(array\) \$latestSnapshot, \$incomingSnapshot, \$saveOptions, \(int\) \(\$latestRow\['revision'\] \?\? 0\)\)/;
    for (const [branch, merge] of [[primary, primaryMerge], [retry, retryMerge]]) {
        assert.match(branch, lock);
        assert.match(branch, merge);
        assert.ok(branch.search(lock) < branch.search(merge), 'merge must follow the drawing lock');
    }
});

test('server makes placement retries idempotent before calculating quantities', () => {
    assert.match(api, /function normalize_takeoff_snapshot_objects/);
    assert.match(api, /placement_operation_id/);
    assert.match(api, /seenGeometrySignatures/);
    assert.match(api, /geometrySignature/);
    assert.match(api, /\$row\['points_json'\]/);
    assert.match(api, /\$snapshot = normalize_takeoff_snapshot_objects\(\$snapshot\)/);
    assert.ok(
        api.indexOf('$snapshot = normalize_takeoff_snapshot_objects($snapshot)')
            < api.indexOf('$snapshot = recalculate_takeoff_snapshot_quantities($snapshot)'),
        'duplicate operations must be removed before quantity calculation'
    );
});
