const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { JSDOM } = require('jsdom');

const editor = fs.readFileSync(path.join(__dirname, '..', 'assets', 'editor', 'runtime.js'), 'utf8');
const takeoff = fs.readFileSync(path.join(__dirname, '..', 'assets', 'editor', 'takeoff.js'), 'utf8');
const project = fs.readFileSync(path.join(__dirname, '..', 'assets', 'project_takeoff.js'), 'utf8');
const dashboard = fs.readFileSync(path.join(__dirname, '..', 'pages', 'project_dashboard.php'), 'utf8');
const viewerController = fs.readFileSync(path.join(__dirname, '..', 'assets', 'takeoff_viewer_controller.js'), 'utf8');

function bodyAfter(source, marker, endMarker) {
    const start = source.indexOf(marker);
    assert.notEqual(start, -1, `missing ${marker}`);
    const end = source.indexOf(endMarker, start + marker.length);
    assert.notEqual(end, -1, `missing ${endMarker} after ${marker}`);
    return source.slice(start, end);
}

test('wheel, trackpad pinch, fit, and the parent API report the resulting zoom', () => {
    assert.match(bodyAfter(editor, "addEventListener('wheel'", "}, { passive: false })"), /notifyTakeoffZoomChanged\('wheel'\)/);
    assert.match(bodyAfter(editor, "addEventListener('touchmove'", 'function resetPinch'), /notifyTakeoffZoomChanged\('pinch'\)/);
    assert.match(bodyAfter(editor, 'function centerPdfAtZoom', 'function pdfRenderScaleForViewport'), /notifyTakeoffZoomChanged\('fit'\)/);
    assert.match(bodyAfter(editor, "canvas.on('mouse:wheel'", "window.addEventListener('beforeunload'"), /notifyTakeoffZoomChanged\('wheel'\)/);
    assert.match(bodyAfter(editor, 'function computeWheelZoomFactor', "addEventListener('wheel'"), /e\?\.ctrlKey && Math\.abs\(delta\) < 40/);
    assert.match(bodyAfter(editor, "canvas.on('mouse:wheel'", 'schedulePdfRerender'), /evt\?\.ctrlKey && Math\.abs\(delta\) < 40/);
    assert.match(bodyAfter(takeoff, 'window.projectTakeoffSetZoom = function', 'window.projectTakeoffGetZoom'), /notifyTakeoffZoomChanged\?\.\('parent-api'\)/);
});

for (const targetSelector of ['.upper-canvas', '#konva-overlay']) {
    test(`pinch preserves the anchor and coexists with single-touch handling on ${targetSelector}`, () => {
        const { window } = new JSDOM('<main id="canvas-wrapper"><canvas class="upper-canvas"></canvas><div id="konva-overlay"><canvas></canvas></div></main>');
        const { document } = window;
        const target = document.querySelector(targetSelector);
        document.querySelector('.upper-canvas').getBoundingClientRect = () => ({
            left: 100, top: 60, width: 1000, height: 800
        });
        const canvas = {
            viewportTransform: [1, 0, 0, 1, 10, 20],
            getZoom() { return this.viewportTransform[0]; },
            getWidth() { return 500; },
            getHeight() { return 400; },
            zoomToPoint(point, nextZoom) {
                const [zoom, , , , x, y] = this.viewportTransform;
                const ratio = nextZoom / zoom;
                this.viewportTransform = [
                    nextZoom, 0, 0, nextZoom,
                    point.x - (point.x - x) * ratio,
                    point.y - (point.y - y) * ratio
                ];
            },
            setViewportTransform(transform) { this.viewportTransform = transform; },
            requestRenderAll() {}
        };
        const frames = [];
        vm.runInNewContext(bodyAfter(editor, '// --- PINCH ZOOM', "canvas.on('mouse:up'"), {
            document, window, canvas, pdfFitZoom: 1,
            fabric: { Point: class { constructor(x, y) { Object.assign(this, { x, y }); } } },
            clampViewportTransform() {},
            notifyTakeoffZoomChanged() {},
            updateTextScales() { assert.fail('pinch must defer text scaling'); },
            scheduleViewportFrameUpdate: zoom => frames.push(zoom)
        });

        let movesAtTarget = 0;
        let cancelsAtTarget = 0;
        target.addEventListener('touchmove', () => movesAtTarget++);
        target.addEventListener('touchcancel', () => cancelsAtTarget++);
        function dispatch(type, touches) {
            const event = new window.Event(type, { bubbles: true, cancelable: true });
            Object.defineProperty(event, 'touches', { value: touches });
            target.dispatchEvent(event);
            return event.defaultPrevented;
        }
        const touches = (x, y, d) => [{ clientX: x - d, clientY: y }, { clientX: x + d, clientY: y }];
        const anchor = () => {
            const [zoom, , , , x, y] = canvas.viewportTransform;
            return [90 * zoom + x, 60 * zoom + y];
        };
        assert.equal(dispatch('touchmove', touches(300, 220, 20).slice(0, 1)), false);
        assert.equal(dispatch('touchstart', touches(300, 220, 20)), true);
        assert.equal(dispatch('touchmove', touches(320, 240, 40)), true);
        assert.deepEqual(anchor(), [110, 90]);
        assert.equal(dispatch('touchmove', touches(350, 260, 60)), true);
        assert.deepEqual(anchor(), [125, 100]);
        assert.equal(movesAtTarget, 1);
        dispatch('touchcancel', []);
        assert.equal(cancelsAtTarget, 1);
        dispatch('touchmove', touches(370, 280, 80));
        assert.deepEqual(frames, [2, 3]);
        window.close();
    });
}

test('desktop zoom keeps the viewport center anchored after zooming and panning', () => {
    const canvas = {
        viewportTransform: [1, 0, 0, 1, 0, 0],
        getWidth() { return 800; },
        getHeight() { return 600; },
        getVpCenter() {
            const [zoom, , , , x, y] = this.viewportTransform;
            return { x: (400 - x) / zoom, y: (300 - y) / zoom };
        },
        zoomToPoint(point, nextZoom) {
            const [zoom, , , , x, y] = this.viewportTransform;
            const ratio = nextZoom / zoom;
            this.setViewportTransform([
                nextZoom, 0, 0, nextZoom,
                point.x - (point.x - x) * ratio,
                point.y - (point.y - y) * ratio
            ]);
        },
        setViewportTransform(transform) { this.viewportTransform = transform; },
        requestRenderAll() {}
    };
    const window = {};
    vm.runInNewContext(bodyAfter(takeoff, 'window.projectTakeoffSetZoom = function', 'window.projectTakeoffGetZoom'), {
        window, canvas, document: { getElementById: () => null }
    });

    assert.equal(window.projectTakeoffSetZoom(200), 200);
    canvas.setViewportTransform([2, 0, 0, 2, -250, -100]);
    const centerBefore = canvas.getVpCenter();
    assert.equal(window.projectTakeoffSetZoom(225), 225);
    assert.deepEqual(canvas.getVpCenter(), centerBefore);
});

test('zoom notifications use one throttled channel and never toggle the document loader', () => {
    const notifier = bodyAfter(editor, 'function notifyTakeoffZoomChanged', 'window.notifyTakeoffZoomChanged');
    assert.match(notifier, /requestAnimationFrame/);
    assert.match(notifier, /project-takeoff-zoom-changed/);
    assert.doesNotMatch(notifier, /showDrawingLoading/);
    assert.equal((editor.match(/type:\s*'project-takeoff-zoom-changed'/g) || []).length, 1);
    assert.equal((editor.match(/type:\s*'project-takeoff-zoom-state'/g) || []).length, 0);
});

test('the parent mirrors editor zoom into controls without feeding it back to the editor', () => {
    const handler = bodyAfter(project, "if (event.data?.type === 'project-takeoff-zoom-changed')", "if (event.data?.type !== 'takeoff-editor-ready')");
    assert.match(handler, /event\.source\s*!==\s*takeoffWindow\(\)/);
    assert.match(handler, /updateZoomUi\(/);
    assert.doesNotMatch(handler, /^\s*setZoom\(/m, 'an editor notification must not recursively set editor zoom');

    const updateUi = bodyAfter(project, 'function updateZoomUi', 'function currentZoomPercent');
    assert.match(updateUi, /takeoffZoomSlider/);
    assert.match(updateUi, /takeoffZoomPercent/);
    assert.doesNotMatch(updateUi, /projectTakeoffSetZoom|setZoom\(/);
});

test('zoom reported by the editor below 25% stays visible in both indicators', () => {
    const { window } = new JSDOM('<input id="takeoffZoomSlider" type="range" min="25" max="400"><span id="takeoffZoomPercent"></span><iframe></iframe>');
    try {
        const editorWindow = window.document.querySelector('iframe').contentWindow;
        editorWindow.document.body.innerHTML = '<span id="zoom-disp"></span>';
        const $ = id => window.document.getElementById(id);
        const handler = bodyAfter(project, "if (event.data?.type === 'project-takeoff-zoom-changed')", "if (event.data?.type !== 'takeoff-editor-ready')");
        const updateUi = bodyAfter(project, 'function updateZoomUi', 'function currentZoomPercent');
        vm.runInNewContext(`${updateUi}\nwindow.addEventListener('message', event => { ${handler} });`, {
            window, $, takeoffWindow: () => editorWindow
        });
        window.dispatchEvent(new window.MessageEvent('message', {
            source: editorWindow, data: { type: 'project-takeoff-zoom-changed', payload: { percent: 18 } }
        }));
        assert.equal($('takeoffZoomPercent').textContent, '18%');
        assert.equal(editorWindow.document.getElementById('zoom-disp').textContent, '18%');
        assert.equal($('takeoffZoomSlider').value, '25');
    } finally {
        window.close();
    }
});

test('editor zoom below 25% updates both labels and preserves the command floor', () => {
    const controlsMarkup = dashboard.match(/<input id="takeoffZoomSlider"[^>]*>\s*<span id="takeoffZoomPercent"[^>]*>[^<]*<\/span>/)?.[0];
    assert.ok(controlsMarkup);
    const controlsDom = JSDOM.fragment(controlsMarkup);
    const slider = controlsDom.querySelector('#takeoffZoomSlider');
    const label = controlsDom.querySelector('#takeoffZoomPercent');
    const embedded = { textContent: '12%' };
    const editorWindow = { document: { getElementById: () => embedded } };
    const calls = [];
    const context = vm.createContext({
        $: id => ({ takeoffZoomSlider: slider, takeoffZoomPercent: label }[id]),
        takeoffWindow: () => editorWindow,
        callEditor(command, percent) { calls.push([command, percent]); return percent; }
    });
    const controls = bodyAfter(project, 'function setZoom(percent)', 'function currentZoomPercent');
    const message = bodyAfter(project, "if (event.data?.type === 'project-takeoff-zoom-changed')", "if (event.data?.type === 'project-takeoff-scale-changed')");
    vm.runInContext(controls + '\nfunction handleMessage(event) { ' + message + ' }', context);
    context.handleMessage({ source: editorWindow, data: { type: 'project-takeoff-zoom-changed', payload: { percent: 12 } } });
    assert.equal(label.textContent, '12%');
    assert.equal(embedded.textContent, '12%');
    assert.notEqual(label.style.display, 'none');
    assert.equal(label.hidden, false);
    assert.equal(slider.value, '25');
    assert.deepEqual(calls, []);

    context.setZoom(12);
    assert.deepEqual(calls, [['projectTakeoffSetZoom', 25]]);
    assert.equal(label.textContent, '25%');
});

test('buttons and slider remain command paths into the editor', () => {
    const commands = bodyAfter(viewerController, 'function runViewerCommand', 'function showPrepared');
    assert.match(commands, /zoom-out[\s\S]*setZoom\(currentZoomPercent\(\)\s*-\s*25\)/);
    assert.match(commands, /zoom-in[\s\S]*setZoom\(currentZoomPercent\(\)\s*\+\s*25\)/);
    assert.match(project, /takeoffZoomSlider[\s\S]*addEventListener\('input',\s*event\s*=>\s*setZoom\(event\.target\.value\)\)/);
});
