const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'assets', 'editor', 'runtime.js'), 'utf8');
const takeoffSource = fs.readFileSync(path.join(__dirname, '..', 'assets', 'editor', 'takeoff.js'), 'utf8');
const parentSource = fs.readFileSync(path.join(__dirname, '..', 'assets', 'project_takeoff.js'), 'utf8');

test('Fit centers an image drawing using its world dimensions', () => {
    const start = source.indexOf('function fitPdfToView(');
    const end = source.indexOf('function pdfRenderScaleForViewport(', start);
    const transforms = [];
    const sandbox = {
        pdfWorldWidth: 0, pdfWorldHeight: 0, pdfFitZoom: 0, hasInitialPdfFit: false,
        PDF_PADDING: 20, useKonvaRuler: false,
        wrapperHasSize: () => true,
        getCanvasWrapper: () => ({ clientWidth: 640, clientHeight: 440 }),
        canvas: {
            backgroundImage: { width: 1200, height: 400, getScaledWidth: () => 1200, getScaledHeight: () => 400 },
            getZoom: () => 2,
            setViewportTransform: transform => transforms.push(Array.from(transform)),
            requestRenderAll() {}
        },
        notifyTakeoffZoomChanged() {},
        updateTextScales() {}
    };
    vm.runInNewContext(source.slice(start, end) + '\nfitPdfToView(true);', sandbox);
    assert.deepEqual(transforms, [[0.5, 0, 0, 0.5, 20, 120]]);
});

test('a newly selected sheet has no scale while its calibration loads', async () => {
    const start = source.indexOf('async function loadCalibrationForPage(');
    const end = source.indexOf('function saveCalibrationForPage(', start);
    let finish;
    const pending = new Promise(resolve => { finish = resolve; });
    const sandbox = {
        pageNum: 2, pixelsPerFoot: 12, scaleMutationEpoch: 0,
        fileId: 9, takeoffEstimateKey: 'estimate',
        window: { pixelsPerFoot: 12, sheetScales: { 1: 12 } },
        takeoffScaleRequest: () => pending,
        setScaleDisplay() {}, refreshMeasureLabels() {}
    };
    const loadScale = vm.runInNewContext(source.slice(start, end) + '\nloadCalibrationForPage', sandbox);
    const load = loadScale(false);
    assert.equal(sandbox.window.pixelsPerFoot, 0);
    finish(null);
    await load;
    assert.equal(sandbox.window.sheetScales[2], 0);
    assert.equal(sandbox.window.sheetScales[1], 12);
});

test('PDF zoom refresh remains silent while the existing background is visible', () => {
    assert.match(source, /const isBackgroundRefresh = !loadAnnotations && !!canvas\.backgroundImage/);
    assert.match(source, /if \(!isBackgroundRefresh\) showDrawingLoading\(true\)/);
    assert.match(source, /if \(isBackgroundRefresh\) return/);
});

test('annotated download keeps the requested sheet and marks after navigation', async () => {
    const start = source.indexOf('window.projectTakeoffDownloadAnnotatedDrawing =');
    const end = source.indexOf('function showToast(', start);
    const rendered = [];
    let finishPage;
    const pendingPage = new Promise(resolve => { finishPage = resolve; });
    const ctx = { fillRect() {}, scale() {}, drawImage() {} };
    const sandbox = {
        runtimeFilename: 'Drawings.pdf', pageNum: 1, pdfWorldWidth: 600, pdfWorldHeight: 400,
        PDF_DETAIL_MAX_DIMENSION: 4096, PDF_DETAIL_MAX_PIXELS: 8_000_000,
        activePageSwitch: null, konvaLayer: null, console, showToast() {},
        canvas: { backgroundImage: {}, getObjects: () => [{ render: () => rendered.push(sandbox.pageNum) }] },
        pdfDoc: { getPage: async page => { rendered.push(`pdf-${page}`); return pendingPage; } },
        document: { createElement: () => ({ getContext: () => ctx, toDataURL: () => '' }) },
        window: { jspdf: { jsPDF: class { addImage() {} save(name) { rendered.push(name); } } } }
    };
    vm.runInNewContext(source.slice(start, end), sandbox);
    const download = sandbox.window.projectTakeoffDownloadAnnotatedDrawing();
    sandbox.pageNum = 2;
    finishPage({
        getViewport: ({ scale }) => ({ width: 600 * scale, height: 400 * scale }),
        render: () => ({ promise: Promise.resolve() })
    });
    assert.equal(await download, true);
    assert.ok(rendered.includes('pdf-1'));
    assert.ok(rendered.includes('Drawings_Sheet_1_with_takeoff.pdf'));
    assert.deepEqual(rendered.filter(Number.isInteger), [1]);
});

test('failed overlay export restores the live Konva layer and selection handles', async () => {
    const start = source.indexOf('window.projectTakeoffDownloadAnnotatedDrawing =');
    const end = source.indexOf('function showToast(', start);
    const originalPosition = { x: 20, y: 30 };
    const originalScale = { x: 0.8, y: 0.8 };
    let position = originalPosition;
    let scale = originalScale;
    let visible = false;
    let rasterSize;
    const notices = [];
    const sandbox = {
        pageNum: 1, runtimeFilename: 'Plan.png', pdfDoc: null,
        PDF_DETAIL_MAX_DIMENSION: 4096, PDF_DETAIL_MAX_PIXELS: 8_000_000,
        console: { error() {} },
        showToast: (_, type) => notices.push(type),
        canvas: { backgroundImage: { getElement: () => ({ width: 12000, height: 8000 }) }, getObjects: () => [] },
        document: { createElement: () => ({ getContext: () => ({ drawImage() {} }) }) },
        konvaLayer: {
            find: () => [{ visible(next) { if (next !== undefined) visible = next; return visible; } }],
            position(next) { if (next) position = next; return position; },
            scale(next) { if (next) scale = next; return scale; },
            toCanvas({ width, height }) {
                rasterSize = { width, height };
                throw new Error('Cannot rasterize overlay');
            },
            batchDraw() {}
        },
        window: {}
    };
    vm.runInNewContext(source.slice(start, end), sandbox);
    assert.equal(await sandbox.window.projectTakeoffDownloadAnnotatedDrawing(), false);
    assert.equal(position, originalPosition);
    assert.equal(scale, originalScale);
    assert.equal(visible, false);
    assert.ok(rasterSize.width <= 4096 && rasterSize.width * rasterSize.height <= 8_000_000);
    assert.equal(notices.at(-1), 'error');
});

test('PDF detail waits for zoom to settle and follows the visible region', () => {
    const start = source.indexOf('function pdfDetailRenderScale');
    const schedule = source.indexOf('function schedulePdfRerender');
    const policy = source.slice(start, source.indexOf('function clearPdfDetail', start))
        + source.slice(schedule, source.indexOf('function setBg', schedule));
    const pending = new Map();
    let nextTimer = 0;
    let zoom = 0.35;
    const renders = [];
    const sandbox = {
        PDF_DETAIL_MAX_DIMENSION: 4096,
        PDF_DETAIL_MAX_PIXELS: 16_000_000,
        PDF_DETAIL_IDLE_MS: 220,
        PDF_DETAIL_MIN_GAIN: 1.2,
        pdfRerenderTimer: null,
        pdfDoc: {},
        pdfWorldWidth: 2592,
        pdfWorldHeight: 1728,
        canvas: {
            backgroundImage: {}, getZoom: () => zoom, getWidth: () => 1200, getHeight: () => 800,
            viewportTransform: [1, 0, 0, 1, 0, 0]
        },
        window: { devicePixelRatio: 2 },
        document: { hidden: false },
        currentPdfRenderScale: 1.2,
        currentPdfDetail: null,
        konvaIsPanning: false,
        isRenderingPage: false,
        pageNum: 3,
        clearTimeout: id => pending.delete(id),
        setTimeout: (callback, delay) => { pending.set(++nextTimer, { callback, delay }); return nextTimer; },
        renderPage: (...args) => renders.push(args)
    };
    vm.runInNewContext(policy, sandbox);
    assert.equal(sandbox.pdfDetailRenderScale(2592, 1728, 0.6, 2), 1.2);
    const capped = sandbox.pdfDetailRenderScale(2592, 1728, 4, 2);
    assert.ok(capped < 8);
    assert.ok(2592 * 1728 * capped ** 2 <= 16_000_001);
    sandbox.schedulePdfRerender();
    assert.equal(pending.size, 0);

    zoom = 1.2;
    sandbox.schedulePdfRerender();
    zoom = 1.6;
    sandbox.schedulePdfRerender();
    assert.equal(pending.size, 1);
    const [timer] = pending.values();
    assert.equal(timer.delay, 220);
    assert.deepEqual(renders, []);
    timer.callback();
    assert.deepEqual(renders, [[3, false]]);
    zoom = 4;
    sandbox.canvas.viewportTransform[4] = -1200;
    const detail = sandbox.requestedPdfDetail();
    assert.equal(detail.scale, 8);
    assert.equal(detail.x, 276);
    assert.ok((detail.right - detail.x) * detail.scale <= 4096);
    sandbox.currentPdfDetail = detail;
    assert.equal(sandbox.requestedPdfDetail(), null);
    sandbox.canvas.viewportTransform[4] = -2200;
    assert.ok(sandbox.requestedPdfDetail().x > detail.x);
});

test('page switching uses a bounded screen-resolution raster without PNG transcoding', () => {
    assert.match(source, /const PAGE_SWITCH_MAX_DIMENSION = 3072/);
    assert.match(source, /function pdfRenderScaleForViewport\(baseViewport\)[\s\S]*?PAGE_SWITCH_MAX_DIMENSION \/ largestSide/);
    assert.match(source, /renderScale,/);
    assert.match(source, /currentPdfRenderScale = bitmap\.renderScale/);
    const raster = source.slice(source.indexOf('async function renderPageToBitmap'), source.indexOf('function pageSwitchPercentile'));
    assert.doesNotMatch(raster, /toBlob|toDataURL|image\/png/);
    assert.match(raster, /canvas:\s*renderCanvas/);
    assert.match(source, /commit\(new fabric\.Image\(bitmap\.canvas\)\)/);
    assert.match(source, /img\.excludeFromExport = true/);
});

test('stale PDF renders are cancelled or rejected before replacing the background', () => {
    assert.match(source, /cancelActivePdfRender\(\)/);
    assert.match(source, /if \(token !== renderToken\) return/);
    assert.match(source, /if \(error\?\.name === 'RenderingCancelledException'\) return/);
    assert.match(source, /if \(isRenderingPage\)[\s\S]*?renderToken\+\+;[\s\S]*?cancelActivePdfRender\(\)/);
});

test('page-switch completion reports latency and the parent hides its loader only for the latest sheet', () => {
    assert.match(source, /type:\s*'takeoff-page-rendered'/);
    assert.match(source, /p50:[\s\S]*?p95:[\s\S]*?p99:/);
    assert.match(parentSource, /type === 'takeoff-page-rendered'[\s\S]*?renderedPage !== Number\(drawingState\.selectedPage/);
    assert.match(parentSource, /drawingState\.pendingCanvasPage = null;[\s\S]*?hideTakeoffCanvasLoader\(\)/);
    const selection = parentSource.slice(parentSource.indexOf('function selectDrawingSheet'), parentSource.indexOf('function orderedDirectoryDocuments'));
    assert.doesNotMatch(selection, /frame\.addEventListener\('load'/);
    assert.doesNotMatch(selection, /syncEditorInfo\(\)/);
});

test('entering a sheet triggers exactly one navigation path and skips discarded preview work', () => {
    const sheetDelegation = parentSource.slice(parentSource.indexOf('function bindSheetListDelegation'), parentSource.indexOf('function bindDocumentListDelegation'));
    const clickPath = sheetDelegation.slice(sheetDelegation.indexOf("box.addEventListener('click'"));
    assert.match(clickPath, /selectDrawingSheet\(target\.doc, target\.page\)/);
    assert.doesNotMatch(clickPath, /renderSheetPreview\(target\.doc, target\.page\)/);
    const bindings = parentSource.slice(parentSource.indexOf('function bindDrawingDropdown'), parentSource.indexOf('window.cloneTakeoffWorkspaceForEstimate'));
    assert.doesNotMatch(bindings, /takeoffOpenSheetBtn[\s\S]*?addEventListener\('click'/);
    assert.match(parentSource, /openBtn\.onclick = \(\) => selectDrawingSheet\(doc, targetPage\)/);
});

test('all editor zoom paths publish one authoritative zoom-change event', () => {
    assert.match(source, /type: 'project-takeoff-zoom-changed'/);
    assert.match(source, /notifyTakeoffZoomChanged\('wheel'\)/);
    assert.match(source, /notifyTakeoffZoomChanged\('pinch'\)/);
    assert.match(source, /notifyTakeoffZoomChanged\('fit'\)/);
    assert.match(source, /if \(zoomNotificationFrame !== null\) return/);
    assert.match(takeoffSource, /notifyTakeoffZoomChanged\?\.\('parent-api'\)/);
    assert.match(parentSource, /type === 'project-takeoff-zoom-changed'[\s\S]*?updateZoomUi\([^)]*Percent\)/);
});

test('PDF loading falls back from range requests and Retry restarts the document load', () => {
    assert.match(source, /function loadPdfDocument\(forceFullDownload = false\)/);
    assert.match(source, /disableRange:\s*forceFullDownload/);
    assert.match(source, /disableStream:\s*forceFullDownload/);
    assert.match(source, /if \(!forceFullDownload\)[\s\S]*loadPdfDocument\(true\)/,
        'a failed ranged load must retry once using a complete download');
    assert.match(source, /function retryPdfLoad\(\)[\s\S]*pdfDoc = null[\s\S]*loadPdfDocument\(true\)/);
    assert.match(source, /onclick="retryPdfLoad\(\)"/,
        'Retry must reload the PDF document instead of rendering with a null pdfDoc');
});

test('recoverable malformed TrueType hints do not flood the production console', () => {
    assert.match(source, /verbosity:\s*pdfjsLib\.VerbosityLevel\?\.ERRORS \?\? 0/);
});
