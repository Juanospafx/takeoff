const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '../assets/project_takeoff.js'), 'utf8');
const coordinator = fs.readFileSync(path.join(__dirname, '../assets/takeoff_save_coordinator.js'), 'utf8');
const estimating = fs.readFileSync(path.join(__dirname, '../assets/project_estimating.js'), 'utf8');
const overview = fs.readFileSync(path.join(__dirname, '../assets/project_overview.js'), 'utf8');
const Workspace = require('../assets/estimating_workspace_service.js');
const acknowledged = {
    persisted: true, revision: 4, dirtyRemaining: false,
    projectId: 42, drawingId: 1, estimateKey: 'estimate-a'
};
const flush = () => new Promise(resolve => setImmediate(resolve));

function extract(text, first, next) {
    const begin = text.search(new RegExp(`^    (?:async )?function ${first}\\(`, 'm'));
    const end = text.search(new RegExp(`^    (?:async )?function ${next}\\(`, 'm'));
    assert.ok(begin >= 0 && end > begin, `Cannot locate navigation function ${first}`);
    return text.slice(begin, end);
}

function navigation() {
    const drawings = [1, 2, 3].map(id => ({ id, source: 'legacy_file' }));
    let selectedEstimate = 'estimate-a';
    const saves = [];
    const timers = [];
    const loadedUrls = [];
    const failures = [];
    const state = { activeEstimateId: 'estimate-a', estimates: [{ id: 'estimate-a' }, { id: 'estimate-b' }] };
    let dirty = true;
    let currentSrc = '/editor.php?id=1&estimate_key=estimate-a';
    const frame = {
        style: {},
        getAttribute: () => currentSrc,
        get src() { return currentSrc; },
        set src(value) { currentSrc = value; loadedUrls.push(value); },
        addEventListener() {},
        contentWindow: {
            isEditorTakeoffDirty: () => dirty,
            projectTakeoffSave() {
                return new Promise((resolve, reject) => saves.push({
                    resolve(receipt) {
                        if (receipt.persisted === true && receipt.dirtyRemaining === false
                            && Number.isInteger(receipt.revision) && receipt.revision > 0) dirty = false;
                        resolve(receipt);
                    },
                    reject
                }));
            }
        }
    };
    const noop = () => {};
    const context = {
        URL,
        Promise,
        Workspace,
        state,
        projectId: 42,
        startTakeoffInFlight: false,
        selectedDocumentsId: 'document-b',
        selectedDocumentsFolder: '',
        document: { getElementById: () => null },
        drawingDocuments: () => [{ id: 'document-b', backendId: 22, source: 'existing', originalSource: 'project_document' }],
        findDocumentById: id => context.drawingDocuments().find(row => row.id === id),
        fetch: async url => {
            assert.equal(url, '../api/project_document_takeoff.php');
            return { ok: true, json: async () => ({ success: true, file: { id: 2, filename: 'B.pdf', filepath: 'fixtures/B.pdf' } }) };
        },
        showToast: message => failures.push(message),
        isImageDrawingDoc: () => false,
        renderDrawingDropdown: noop,
        drawingDocs: () => drawings,
        ui: { selected: new Set() },
        estimateSwitchGeneration: 0,
        estimatingTableRenderGeneration: 0,
        preparingEstimateSwitch: false,
        isEstimatingTabActive: () => true,
        hydrateBrokenAssembliesInCurrentEstimate: async () => {},
        setEstimatingLoading: noop,
        syncEstimatingSubheadInfo: noop,
        saveLocal: noop,
        render: noop,
        publish: noop,
        showPrepared: message => failures.push(message),
        CustomEvent: class {
            constructor(type, options) { this.type = type; this.detail = options.detail; }
        },
        window: {
            location: { href: 'https://takeoff.test/pages/project_dashboard.php' },
            canChangeTakeoffDrawing: () => true,
            ProjectState: { projectId: 42, selectedDocumentId: 1, selectedDrawingId: 1, documents: [] },
            TakeoffAnnouncement: { show: noop, error: noop },
            dispatchEvent(event) {
                if (event.type === 'takeoff:active-estimate-changed') {
                    selectedEstimate = event.detail.estimateId;
                    context.ensureEditorEstimate(selectedEstimate);
                }
            }
        },
        $: id => id === 'takeoffFrame' ? frame : null,
        takeoffWindow: () => frame.contentWindow,
        callEditor: (name, ...args) => frame.contentWindow[name]?.(...args),
        takeoffEditorUrl: (id, estimate, page) => `/editor.php?id=${id}&estimate_key=${estimate}&page=${page}`,
        drawingState: { documents: drawings, selectedDocumentId: 1, selectedPage: 1, pendingCanvasPage: null, pendingPageJump: null },
        activeDrawingDoc: () => drawings.find(doc => doc.id === context.drawingState.selectedDocumentId),
        activeEstimateId: () => selectedEstimate,
        editorEstimateGeneration: 0,
        pendingDeletedTakeoffLayersByEstimate: new Map(),
        setDrawingLabel: noop,
        closeDrawingDropdown: noop,
        hideTakeoffCanvasLoader: noop,
        showTakeoffCanvasLoader: noop,
        armTakeoffCanvasLoaderFallback: noop,
        syncAllLayersToCanvas: noop,
        renderTakeoffPanel: noop,
        notifyEditorVisible: noop,
        setTimeout(callback) { timers.push(callback); return timers.length; },
        clearTimeout(id) { if (id > 0) timers[id - 1] = null; }
    };
    vm.createContext(context);
    vm.runInContext(coordinator, context);
    vm.runInContext([
        source.slice(source.indexOf('    const takeoffSaveCoordinator ='), source.indexOf('    function editorCanvas(')),
        extract(source, 'ensureEditorEstimate', 'setZoom'),
        extract(source, 'syncProjectDocument', 'showTakeoffCanvasLoader'),
        extract(source, 'selectDrawingSheet', 'orderedDirectoryDocuments'),
        source.slice(source.indexOf('    window.projectTakeoffRefreshDrawings ='), source.indexOf('    function toggleTakeoffSidebar(')),
        extract(overview, 'startDocumentsTakeoff', 'escapeHtml'),
        extract(estimating, 'selectEstimate', 'refreshTableIfActive')
    ].join('\n'), context);
    return {
        saves, timers, loadedUrls, failures,
        drawing: () => new URL(frame.src, context.window.location.href).searchParams.get('id'),
        estimate: () => new URL(frame.src, context.window.location.href).searchParams.get('estimate_key'),
        chooseDrawing(id, page = 1) {
            return context.selectDrawingSheet({ id, source: 'legacy_file' }, page);
        },
        chooseEstimate(id) {
            selectedEstimate = id;
            return context.ensureEditorEstimate(id);
        },
        chooseFromEstimating: id => context.selectEstimate(id),
        estimatingSelection: () => state.activeEstimateId,
        startFromDocuments: page => context.startDocumentsTakeoff(page),
        selection: () => [context.window.ProjectState.selectedDocumentId,
            context.window.ProjectState.selectedDrawingId, context.drawingState.selectedDocumentId],
        clean() { dirty = false; }
    };
}

test('Start Takeoff from Documents keeps A selected until B can open after a complete save', async () => {
    const nav = navigation();
    const first = nav.startFromDocuments(3);
    await flush();
    assert.equal(nav.saves.length, 1);
    const before = nav.selection();
    nav.saves[0].reject(new Error('Documents navigation save failed'));
    await first;
    await flush();
    assert.deepEqual({ before, after: nav.selection(), open: nav.drawing() },
        { before: [1, 1, 1], after: [1, 1, 1], open: '1' });

    const retry = nav.startFromDocuments(3);
    await flush();
    assert.deepEqual(nav.selection(), [1, 1, 1]);
    assert.equal(nav.saves.length, 2);
    nav.saves[1].resolve(acknowledged);
    await retry;
    await flush();
    assert.deepEqual(nav.selection(), [2, 2, 2]);
    assert.deepEqual(nav.loadedUrls, ['/editor.php?id=2&estimate_key=estimate-a&page=3']);
});

test('a rejected save keeps the current drawing and permits a successful retry', async () => {
    const nav = navigation();
    nav.chooseDrawing(2);
    assert.equal(nav.drawing(), '1');
    nav.saves[0].reject(new Error('Synthetic save error'));
    await flush();
    assert.equal(nav.drawing(), '1', 'a rejected autosave must not replace the editor');
    assert.deepEqual(nav.failures, ['Synthetic save error']);
    nav.chooseDrawing(2);
    nav.saves[1].resolve(acknowledged);
    await flush();
    assert.equal(nav.drawing(), '2');
});

test('a save timeout does not switch drawings', async () => {
    const nav = navigation();
    nav.chooseDrawing(2);
    nav.timers.forEach(timer => timer?.());
    await flush();
    assert.equal(nav.drawing(), '1', 'the timeout is not a persistence acknowledgement');
    assert.match(nav.failures[0], /did not finish/i);
});

test('a successful save with changes still pending does not switch drawings', async () => {
    const nav = navigation();
    nav.chooseDrawing(2);
    nav.saves[0].resolve({ ...acknowledged, dirtyRemaining: true });
    await flush();
    assert.equal(nav.drawing(), '1', 'a partial acknowledgement cannot authorize navigation');
    assert.match(nav.failures[0], /unsaved changes/i);
});

for (const [key, otherValue] of [
    ['projectId', 99],
    ['drawingId', 7],
    ['estimateKey', 'other-estimate']
]) {
    test(`a complete acknowledgement with a different ${key} cannot release navigation`, async () => {
        const nav = navigation();
        nav.chooseDrawing(2);
        assert.equal(nav.saves.length, 1);
        // The editor can report clean by the time another context's receipt arrives.
        nav.saves[0].resolve({ ...acknowledged, [key]: otherValue });
        await flush();
        assert.equal(nav.drawing(), '1');
        assert.deepEqual(nav.loadedUrls, []);
    });
}

test('overlapping drawing requests cannot navigate back to an older target', async () => {
    const nav = navigation();
    nav.chooseDrawing(2);
    nav.chooseDrawing(3, 2);
    assert.equal(nav.drawing(), '1');
    assert.equal(nav.saves.length, 1, 'both requests share the source editor save');
    nav.saves[0].resolve(acknowledged);
    await flush();
    assert.equal(nav.drawing(), '3', 'the latest navigation intent wins even if the earlier save resolves last');
    assert.equal(nav.loadedUrls.at(-1), '/editor.php?id=3&estimate_key=estimate-a&page=2');
});

test('choosing the current drawing cancels a queued switch without saving again', async () => {
    const nav = navigation();
    nav.chooseDrawing(2);
    nav.chooseDrawing(1);
    assert.equal(nav.saves.length, 1);
    nav.saves[0].resolve(acknowledged);
    await flush();
    assert.equal(nav.drawing(), '1');
    assert.deepEqual(nav.loadedUrls, []);
});

test('choosing the current estimate cancels a queued switch without saving again', async () => {
    const nav = navigation();
    nav.chooseFromEstimating('estimate-b');
    nav.chooseFromEstimating('estimate-a');
    assert.equal(nav.saves.length, 1);
    nav.saves[0].resolve(acknowledged);
    await flush();
    assert.equal(nav.estimatingSelection(), 'estimate-a');
    assert.equal(nav.estimate(), 'estimate-a');
    assert.deepEqual(nav.loadedUrls, []);
});

test('a switch initiated in Estimating waits for recovery before publishing the new estimate', async () => {
    const nav = navigation();
    nav.chooseFromEstimating('estimate-b');
    assert.equal(nav.estimatingSelection(), 'estimate-a');
    assert.equal(nav.estimate(), 'estimate-a');
    nav.saves[0].reject(new Error('Estimating navigation save failed'));
    await flush();
    assert.equal(nav.estimatingSelection(), 'estimate-a');
    assert.equal(nav.estimate(), 'estimate-a');
    assert.deepEqual(nav.failures, ['Estimating navigation save failed']);

    nav.chooseFromEstimating('estimate-b');
    nav.saves[1].resolve(acknowledged);
    await flush();
    nav.timers.forEach(timer => timer?.());
    await flush();
    assert.equal(nav.estimatingSelection(), 'estimate-b');
    assert.equal(nav.estimate(), 'estimate-b');
    assert.equal(nav.drawing(), '1');
    assert.equal(nav.loadedUrls.length, 1);
});

test('a newer drawing request supersedes an Estimating switch waiting on the same save', async () => {
    const nav = navigation();
    nav.chooseFromEstimating('estimate-b');
    nav.chooseDrawing(3, 2);
    assert.equal(nav.saves.length, 1);
    nav.saves[0].resolve(acknowledged);
    await flush();
    nav.timers.forEach(timer => timer?.());
    await flush();
    assert.equal(nav.estimatingSelection(), 'estimate-a');
    assert.deepEqual(nav.loadedUrls, ['/editor.php?id=3&estimate_key=estimate-a&page=2']);
});

test('switching estimates keeps the current editor until its dirty save is acknowledged', async () => {
    const nav = navigation();
    nav.chooseEstimate('estimate-b');
    const immediately = nav.estimate();
    if (nav.saves[0]) nav.saves[0].reject(new Error('Synthetic save error'));
    await flush();
    assert.equal(immediately, 'estimate-a');
    assert.equal(nav.estimate(), 'estimate-a');
    nav.chooseEstimate('estimate-b');
    nav.saves[1].resolve(acknowledged);
    await flush();
    assert.equal(nav.estimate(), 'estimate-b');
    assert.equal(nav.drawing(), '1');
});

test('clean editors navigate without a save and retain the chosen drawing when switching estimates', async () => {
    const nav = navigation();
    nav.clean();
    nav.chooseDrawing(2, 3);
    await flush();
    nav.chooseEstimate('estimate-b');
    await flush();
    assert.equal(nav.drawing(), '2');
    assert.equal(nav.estimate(), 'estimate-b');
    assert.equal(nav.loadedUrls.at(-1), '/editor.php?id=2&estimate_key=estimate-b&page=3');
    assert.equal(nav.saves.length, 0);
});

test('a clone notification cannot replace another navigation or reload an inactive estimate', () => {
    const first = source.indexOf("        window.addEventListener('takeoff:active-estimate-changed'");
    const last = source.indexOf("        window.addEventListener('takeoff:primary-estimate-changed'", first);
    assert.ok(first >= 0 && last > first);
    let listener;
    let pending = true;
    let active = 'estimate-a';
    let guardCalls = 0;
    const timers = [];
    const scratch = {
        window: {
            addEventListener: (_name, callback) => { listener = callback; },
            deferTakeoffNavigation: () => { guardCalls++; return false; }
        },
        takeoffSaveCoordinator: { hasPendingNavigation: () => pending },
        takeoffState: { activeEstimateId: active },
        activeEstimateId: () => active,
        estimatingSyncTimer: null,
        activeEstimateSwitchTimer: null,
        setSelectedObjects() {},
        renderTakeoffEstimateFooter() {},
        clearTimeout() {},
        setTimeout: callback => timers.push(callback),
        ensureEstimateTakeoffWorkspace: () => assert.fail('inactive clone must not reload')
    };
    vm.runInNewContext(source.slice(first, last), scratch);
    const notifyClone = estimateId => listener({ detail: { estimateId, cloned: true } });
    notifyClone('estimate-a');
    pending = false;
    notifyClone('estimate-b');
    assert.equal(guardCalls, 0);
    assert.equal(timers.length, 0);
    notifyClone('estimate-a');
    assert.equal(timers.length, 1);
    active = 'estimate-b';
    timers[0]();
});
