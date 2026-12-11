const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { JSDOM } = require('jsdom');

const assets = path.join(__dirname, '..', 'assets');
const source = fs.readFileSync(path.join(assets, 'project_takeoff.js'), 'utf8');

function response(code, body) {
    return { ok: code >= 200 && code < 300, status: code, json: async () => structuredClone(body) };
}

function setup(t, handlePost, { failedRead, sourceSeed, countMarker = false, onRead } = {}) {
    const dom = new JSDOM('<body></body>', { runScripts: 'outside-only' });
    t.after(() => dom.window.close());
    const { window } = dom;
    const sourceLayer = { id: 'source-layer', groupId: 'source-group', name: 'Cable',
        uom: 'ft', quantity: 12, baseQuantity: 2, estimateId: 'source' };
    const origin = { revision: 3, layers: [{ ...sourceLayer, baseQuantity: undefined, seed_quantity: sourceSeed }], markers: [],
        segments: [{ client_uid: 'source-line', layer_client_uid: sourceLayer.id, page_number: 1,
            points_json: [{ x: 0, y: 0 }, { x: 10, y: 0 }] }] };
    if (countMarker) {
        Object.assign(sourceLayer, { uom: 'ea', quantity: 1, baseQuantity: 1 });
        origin.layers = [{ client_uid: sourceLayer.id, metadata_json: { project_layer_id: sourceLayer.id, base_quantity: 0 },
            quantity: 1, seed_quantity: 0, page_number: 1 }];
        origin.markers = [{ client_uid: 'source-marker', layer_client_uid: sourceLayer.id, page_number: 1 }];
        origin.segments = [];
    }
    const destination = { revision: 7, layers: [{ client_uid: 'existing', page_number: 2 }], markers: [], segments: [] };
    const state = { groups: [{ id: 'source-group', name: 'Electrical', estimateId: 'source', layers: [sourceLayer] }] };
    const writes = [];
    const reads = [];
    const notices = [];
    const estimating = [];
    let click;
    let serial = 0;
    const noop = () => {};
    const currentLayers = () => Array.from(window.qaGroups()).flatMap(group => Array.from(group.layers));
    const currentIds = () => currentLayers().map(layer => layer.id);
    const fetch = async (url, options) => {
        if (options?.method === 'POST') {
            const write = JSON.parse(options.body);
            writes.push(write);
            return handlePost(write, destination, writes.length);
        }
        const query = new URL(url, 'https://qa.example/').searchParams;
        const drawing = query.get('drawing_id');
        reads.push({ drawing, action: query.get('action'), writes: writes.length });
        const snapshot = drawing === '10' ? origin : destination;
        if (query.get('action') === 'revision') return response(200, { status: 'success', revision: snapshot.revision });
        if (drawing === failedRead || onRead?.(drawing, writes.length) === false) return response(500, { status: 'error' });
        return response(200, { status: 'success', data: snapshot });
    };
    const listen = window.EventTarget.prototype.addEventListener;
    // The dialog is opened directly. Skip unrelated dashboard startup in this fixture.
    window.EventTarget.prototype.addEventListener = function (type, listener, options) {
        if (this === window.document && type === 'DOMContentLoaded') return;
        if (this.id === 'tkCopySubmitBtn' && type === 'click') {
            return listen.call(this, type, event => { click = listener.call(this, event); }, options);
        }
        return listen.call(this, type, listener, options);
    };
    Object.assign(window, {
        fetch, structuredClone,
        TakeoffSaveCoordinator: { create: () => ({}) },
        TakeoffLayerModalController: { create: () => ({}) },
        TakeoffCatalogBrowser: { create: () => ({}) },
        TakeoffViewerController: { create: () => ({}) },
        TakeoffScaleController: { create: () => ({}) },
        ProjectState: { projectId: 100 },
        qa: { state, noop, notices, estimating, nextId: prefix => prefix + '-' + ++serial,
            estimates: [{ id: 'source', name: 'Source' }, { id: 'destination', name: 'Destination' }],
            docs: [{ id: 10, name: 'Origin' }, { id: 20, name: 'Destination', pageCount: 2 }] }
    });
    const context = dom.getInternalVMContext();
    const controllers = fs.readdirSync(assets).filter(file => /^takeoff.*copy.*\.js$/.test(file));
    for (const file of controllers) vm.runInContext(fs.readFileSync(path.join(assets, file), 'utf8'), context);

    const end = source.lastIndexOf('})();');
    vm.runInContext(source.slice(0, end) + `
        takeoffState.groups = qa.state.groups;
        requireWrite = () => true;
        activeEstimateId = primaryEstimateId = () => 'source';
        activeDrawingDoc = () => qa.docs[0];
        drawingDocs = () => qa.docs;
        loadEstimatingStateForSync = () => ({ estimates: qa.estimates });
        takeoffWindow = () => ({ projectTakeoffSave: async () => true });
        layerBelongsToEstimate = groupBelongsToEstimate = (entry, estimate) => entry.estimateId === estimate;
        copyAssemblyContextOntoLayer = pushTakeoffHistory = syncAllLayersToCanvas
            = renderTakeoffPanel = updateSubheadSelectedItem = qa.noop;
        saveTakeoffState = options => { if (!options?.skipEstimatingSync) qa.estimating.push('source'); };
        syncTakeoffToEstimating = estimate => qa.estimating.push(estimate);
        layerCanvasPayload = layer => ({ name: layer.name, client_uid: layer.id });
        makeId = qa.nextId;
        showPrepared = message => qa.notices.push(message);
        window.qaOpenCopy = openCopyLayersModal;
        window.qaGroups = () => takeoffState.groups;
    ` + source.slice(end), context);
    function openDrawingCopy() {
        window.qaOpenCopy([sourceLayer.id]);
        window.document.querySelector('[data-tk-copy-mode="drawing_estimate"]').click();
        window.document.getElementById('tkCopyTargetPage').value = '2';
    }
    openDrawingCopy();
    const portal = () => window.document.querySelector('[data-takeoff-action-portal="copy"]');
    const button = () => window.document.getElementById('tkCopySubmitBtn');

    return { writes, reads, notices, estimating, currentIds, currentLayers, button, portal,
        setProject: projectId => { window.ProjectState.projectId = projectId; },
        escape: () => window.document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true })),
        openCopy: () => window.qaOpenCopy([sourceLayer.id]),
        openDrawingCopy,
        async submit() {
            button().click();
            await click;
        },
        async reopenDestination() {
            const result = await fetch('../api/takeoff.php?action=state&drawing_id=20&estimate_key=destination');
            return (await result.json()).data;
        }
    };
}

function commit(write, destination) {
    for (const collection of ['layers', 'markers', 'segments']) {
        const objects = new Map(destination[collection].map(object => [object.client_uid, object]));
        for (const object of write[collection] ?? []) {
            const committed = collection === 'layers' && object.client_uid !== 'existing'
                ? { ...object, quantity: 17 } : object;
            objects.set(object.client_uid, committed);
        }
        destination[collection] = [...objects.values()];
    }
    destination.revision++;
    return response(200, { status: 'success', data: destination });
}

function assertUnpublished(qa) {
    assert.deepEqual(qa.currentIds(), ['source-layer'], 'failed copy must not publish to Takeoff');
    assert.deepEqual(qa.estimating, [], 'failed copy must not publish to Estimating');
    assert.ok(qa.button() && !qa.button().disabled, 'dialog must remain retryable');
    assert.ok(qa.notices.every(message => !/^Copied\b/.test(message)), 'failed copy must not report success');
}

for (const code of [409, 500]) {
    test(`copy dialog keeps a rejected HTTP ${code} write unpublished and retryable`, async t => {
        const qa = setup(t, () => response(code, { status: 'error' }));
        await qa.submit();
        assert.equal(qa.writes.length, 1);
        assertUnpublished(qa);
    });
}

for (const [which, drawing] of [['source', '10'], ['destination', '20']]) {
    test(`failed ${which} read prevents a write or local copy`, async t => {
        const qa = setup(t, () => response(500, { status: 'error' }), { failedRead: drawing });
        await qa.submit();
        assert.equal(qa.writes.length, 0);
        assertUnpublished(qa);
    });
}

test('retry after a rejected write uses the original identities and reads a fresh revision', async t => {
    const qa = setup(t, (write, destination, attempt) => {
        if (attempt !== 1) return commit(write, destination);
        destination.revision++;
        return response(409, { status: 'error' });
    });
    await qa.submit();
    assertUnpublished(qa);
    await qa.submit();
    const [first, retry] = qa.writes;
    assert.deepEqual(retry.dirty_layer_ids, first.dirty_layer_ids);
    assert.deepEqual(retry.dirty_object_ids, first.dirty_object_ids);
    assert.equal(retry.expected_revision, first.expected_revision + 1);
    assert.equal((await qa.reopenDestination()).layers.length, 2);
});

test('copy recovers a lost acknowledgement without creating a second copy', async t => {
    const qa = setup(t, (write, destination, attempt) => {
        const result = commit(write, destination);
        if (attempt === 1) throw new Error('lost acknowledgement');
        return result;
    });
    await qa.submit();
    if (qa.button()) await qa.submit();
    assert.equal(qa.writes.length, 1, 'a complete persisted batch must only be confirmed');
    assert.ok(qa.reads.some(read => read.drawing === '20' && read.action === 'state' && read.writes === 1),
        'the destination must be read after losing the acknowledgement');
    assert.equal((await qa.reopenDestination()).layers.length, 2);
    assert.equal((await qa.reopenDestination()).segments.length, 1);
    assert.equal(qa.currentIds().length, 2);
    assert.deepEqual(qa.estimating, ['destination']);
    assert.equal(qa.button(), null);
});

test('successful copy sends only new objects and reopening shows the linked geometry and quantity', async t => {
    const qa = setup(t, commit);
    await qa.submit();
    const [write] = qa.writes;
    assert.equal(write.expected_revision, 7);
    assert.equal(write.layers.length, 1);
    assert.equal(write.segments.length, 1);
    const [layer] = write.layers;
    const [segment] = write.segments;
    assert.deepEqual(write.dirty_layer_ids, [layer.client_uid]);
    assert.deepEqual(write.dirty_object_ids, [segment.client_uid]);
    assert.ok(!write.replace_layers);
    const reopened = await qa.reopenDestination();
    assert.equal(reopened.layers.find(item => item.client_uid === layer.client_uid).quantity, 17);
    assert.equal(reopened.layers.find(item => item.client_uid === layer.client_uid).page_number, 2);
    assert.equal(reopened.segments[0].layer_client_uid, layer.client_uid);
    assert.equal(reopened.segments[0].page_number, 2);
    assert.deepEqual(qa.estimating, ['destination']);
    assert.match(qa.notices.find(message => /^Copied\b/.test(message)) ?? '', /17/);
    assert.equal(qa.button(), null);
});

test('a partially persisted batch stays unpublished and blocks a retry', async t => {
    const qa = setup(t, (write, destination) => {
        commit({ ...write, segments: [] }, destination);
        return response(200, { status: 'success', data: destination });
    });
    await qa.submit();
    assertUnpublished(qa);
    await qa.submit();
    assert.equal(qa.writes.length, 1, 'retry must not write after finding only part of the batch');
    assertUnpublished(qa);
});


test('copied geometry uses the saved seed even when the sidebar reports a stale nonzero base', async t => {
    const qa = setup(t, commit, { sourceSeed: 0 });
    await qa.submit();
    const [layer] = qa.writes[0].layers;
    assert.equal(layer.seed_quantity, 0);
    assert.equal(layer.baseQuantity, 0);
    assert.equal(layer.metadata_json.base_quantity, 0);
});

test('copying a confirmed marker keeps seed zero despite the stale sidebar base quantity', async t => {
    const qa = setup(t, (write, destination) => {
        commit(write, destination);
        const copied = destination.layers.find(layer => layer.client_uid === write.layers[0].client_uid);
        copied.quantity = Number(copied.seed_quantity) + destination.markers.filter(marker =>
            marker.layer_client_uid === copied.client_uid).length;
        return response(200, { status: 'success', data: destination });
    }, { countMarker: true });

    await qa.submit();
    assert.equal(qa.writes.length, 1);
    const [write] = qa.writes;
    const reopened = await qa.reopenDestination();
    const copied = reopened.layers.find(layer => layer.client_uid === write.layers[0].client_uid);
    assert.equal(reopened.markers.length, 1);
    assert.equal(reopened.markers[0].layer_client_uid, copied.client_uid);
    assert.equal(copied.quantity, 1, 'one marker plus the confirmed zero seed must remain one');
    assert.equal(copied.seed_quantity, 0);
    assert.equal(copied.metadata_json.base_quantity, 0);
    const local = qa.currentLayers().find(layer => layer.id === copied.client_uid);
    assert.equal(local.quantity, 1);
    assert.equal(local.baseQuantity, 0);
    assert.deepEqual(qa.estimating, ['destination']);
});


function assertCopyLocked(qa, portal) {
    qa.escape();
    assert.equal(qa.portal(), portal, 'Escape must not discard the copy intent');
    portal.click();
    assert.equal(qa.portal(), portal, 'the backdrop must not discard the copy intent');
    portal.querySelector('[aria-label="Close"]').click();
    assert.equal(qa.portal(), portal, 'the close button must not discard the copy intent');
    for (const control of portal.querySelectorAll('select, input, [data-tk-copy-mode]')) {
        assert.ok(control.disabled, 'copy options must stay locked while the outcome is unresolved');
    }
}

test('pending and uncertain copies lock dialog options and recover on retry', async t => {
    let releasePost;
    let denyRecovery = true;
    const post = new Promise(resolve => { releasePost = resolve; });
    const qa = setup(t, async (write, destination) => {
        commit(write, destination);
        await post;
        throw new Error('lost acknowledgement');
    }, { onRead: (drawing, writes) => !(drawing === '20' && writes > 0 && denyRecovery) });

    const portal = qa.portal();
    const pending = qa.submit();
    try {
        assertCopyLocked(qa, portal);
    } finally {
        releasePost();
    }
    await pending;
    assert.equal(qa.writes.length, 1);
    assertUnpublished(qa);
    assertCopyLocked(qa, portal);
    denyRecovery = false;
    await qa.submit();
    assert.equal(qa.writes.length, 1, 'the original operation was confirmed without another write');
    assert.deepEqual(qa.estimating, ['destination']);
    assert.equal(qa.portal(), null);
});

test('changing the project before the destination write prevents a POST', async t => {
    const qa = setup(t, commit, {
        onRead: drawing => {
            if (drawing === '20') qa.setProject(200);
        }
    });
    await qa.submit();
    assert.equal(qa.writes.length, 0);
    assert.deepEqual(qa.currentIds(), ['source-layer']);
    assert.deepEqual(qa.estimating, []);
});

test('a late acknowledgement does not publish into a different project or close its dialog', async t => {
    let notifyWrite;
    let finishWrite;
    let savedDestination;
    const writing = new Promise(resolve => { notifyWrite = resolve; });
    const hold = new Promise(resolve => { finishWrite = resolve; });
    const qa = setup(t, async (write, destination) => {
        notifyWrite();
        await hold;
        savedDestination = destination;
        return commit(write, destination);
    });

    const pending = qa.submit();
    await writing;
    qa.setProject(200);
    qa.openCopy();
    const replacement = qa.portal();
    finishWrite();
    await pending;
    assert.deepEqual(qa.currentIds(), ['source-layer']);
    assert.deepEqual(qa.estimating, []);
    assert.equal(qa.portal(), replacement, 'late completion must not dismiss the current dialog');
    const copiedId = qa.writes[0].layers[0].client_uid;
    savedDestination.layers.find(layer => layer.client_uid === copiedId).quantity = 23;
    savedDestination.revision++;
    qa.setProject(100);
    qa.openDrawingCopy();
    await qa.submit();
    assert.equal(qa.writes.length, 1, 'the acknowledged operation must survive returning to the original context');
    assert.equal((await qa.reopenDestination()).layers.length, 2);
    assert.equal(qa.currentLayers().find(layer => layer.id === copiedId).quantity, 23,
        'returning to the source must use the current destination quantity');
    assert.deepEqual(qa.estimating, ['destination']);
    assert.equal(qa.portal(), null);
});

test('reopening a replaced dialog recovers an unresolved copy without posting it twice', async t => {
    let denyRecovery = true;
    const qa = setup(t, (write, destination, attempt) => {
        const result = commit(write, destination);
        if (attempt === 1) throw new Error('lost acknowledgement');
        return result;
    }, { onRead: (drawing, writes) => !(drawing === '20' && writes > 0 && denyRecovery) });

    const original = qa.portal();
    await qa.submit();
    assert.equal(qa.writes.length, 1);
    assertUnpublished(qa);
    assertCopyLocked(qa, original);

    qa.setProject(200);
    qa.openCopy();
    assert.ok(!original.isConnected, 'another workflow replaced the original portal');
    qa.setProject(100);
    denyRecovery = false;
    qa.openDrawingCopy();
    await qa.submit();

    assert.equal(qa.writes.length, 1);
    const reopened = await qa.reopenDestination();
    assert.equal(reopened.layers.length, 2, 'existing layer plus the original copy');
    assert.equal(reopened.segments.length, 1);
    assert.deepEqual(qa.estimating, ['destination']);
    assert.equal(qa.portal(), null);
});

test('returning after a late acknowledgement does not resurrect a concurrently deleted copy', async t => {
    let notifyWrite;
    let finishWrite;
    let savedDestination;
    const writing = new Promise(resolve => { notifyWrite = resolve; });
    const hold = new Promise(resolve => { finishWrite = resolve; });
    const qa = setup(t, async (write, destination) => {
        const acknowledgement = commit(write, destination);
        // Capture the response body before another request can change the stored destination.
        const captured = response(200, await acknowledgement.json());
        savedDestination = destination;
        notifyWrite();
        await hold;
        return captured;
    });

    const pending = qa.submit();
    await writing;
    qa.setProject(200);
    qa.openCopy();
    finishWrite();
    await pending;
    assert.equal(qa.writes.length, 1);
    assert.deepEqual(qa.estimating, []);
    assert.deepEqual(qa.currentIds(), ['source-layer']);

    const copiedId = qa.writes[0].layers[0].client_uid;
    savedDestination.layers = savedDestination.layers.filter(layer => layer.client_uid !== copiedId);
    savedDestination.segments = savedDestination.segments.filter(segment => segment.layer_client_uid !== copiedId);
    savedDestination.revision++;

    qa.setProject(100);
    qa.openDrawingCopy();
    const readCount = qa.reads.length;
    await qa.submit();

    assert.equal(qa.writes.length, 1, 'a deleted, previously confirmed copy must not be resent');
    assert.ok(qa.reads.slice(readCount).some(read => read.drawing === '20' && read.action === 'state'),
        'resuming after a context change must read the destination again');
    assert.deepEqual(qa.currentIds(), ['source-layer'], 'the earlier acknowledgement cannot republish a deleted layer');
    assert.deepEqual(qa.estimating, []);
    assert.ok(qa.notices.some(notice => /deleted|removed|eliminad/i.test(notice)));
    assert.equal((await qa.reopenDestination()).layers.some(layer => layer.client_uid === copiedId), false);
});
