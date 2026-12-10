const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const source = fs.readFileSync(path.join(__dirname, '..', 'assets/editor/takeoff.js'), 'utf8');
const points = (...pairs) => pairs.map(([x, y]) => ({ x, y }));
const square = () => points([0, 0], [10, 0], [10, 10], [0, 10]);
const crossed = () => points([0, 0], [10, 10], [0, 10], [10, 0]);

function editorFixture() {
    class CanvasNode {
        constructor(attributes = {}) { this.attributes = { ...attributes }; this.events = {}; }
        on(event, handler) { this.events[event] = handler; }
        position(point) {
            if (point) Object.assign(this.attributes, point);
            return { x: this.attributes.x, y: this.attributes.y };
        }
        points(value) { this.attributes.points = value; }
        moveToTop() {}
        text() {}
        destroy() {}
    }
    const noop = () => {};
    const changes = { history: 0, dirty: 0, tracked: 0 };
    const sandbox = {
        changes,
        window: {
            addEventListener: noop, sheetScales: { 1: 10 }, pixelsPerFoot: 10,
            __projectTakeoffEstimateKey: 'estimate', CatalogMetadata: { clone: structuredClone }
        },
        document: { readyState: 'loading', addEventListener: noop },
        Konva: { Line: CanvasNode, Text: CanvasNode, Circle: CanvasNode },
        konvaLayer: { add: noop, batchDraw: noop },
        konvaStage: null,
        pageNum: 1, fileId: 2, canvas: null, queueMicrotask
    };
    const end = source.lastIndexOf('})();');
    vm.runInNewContext(source.slice(0, end) + `
        ensureKonva = () => true;
        applySegmentLockVisual = renderProperties = renderLayers = emitProjectState = showToast =
            selectElement = clearTakeoffSelection = updateDrawingStatus = emitToolState =
            flushKonvaCanvasDraw = applyTakeoffDrawingInteractivity = scheduleTakeoffAutosave = () => {};
        snapshot = () => changes.history++;
        markDirty = () => changes.dirty++;
        trackTakeoffObjects = () => changes.tracked++;
        globalThis.editorTest = { state, addAreaPoint, finishArea, createSegmentNode, insertSegmentVertex,
            getPlanScale, calculateAreaQuantity, hasActiveTakeoffGesture, buildSaveTakeoffPayload,
            normalizeServerTakeoffState };
    ` + source.slice(end), sandbox);
    const editor = sandbox.editorTest;
    editor.state.layers.push({ client_uid: 'area', type: 'area' });
    editor.state.selectedLayerUid = 'area';
    return { ...editor, sandbox, changes };
}

test('crossed closure leaves no history or measurement and an unchanged draft can be retried', () => {
    const fixture = editorFixture();
    const invalid = crossed();
    fixture.state.draftArea = { points: invalid, layerUid: 'area' };
    assert.equal(fixture.finishArea(), false);
    assert.equal(fixture.state.draftArea.points, invalid);
    assert.deepEqual(fixture.changes, { history: 0, dirty: 0, tracked: 0 });
    assert.equal(fixture.state.segments.length, 0);

    const firstThree = points([0, 0], [10, 0], [10, 10]);
    fixture.state.draftArea.points = firstThree;
    assert.equal(fixture.addAreaPoint({ x: 5, y: -5 }), false);
    assert.equal(firstThree.length, 3);
    assert.equal(fixture.addAreaPoint({ x: 0, y: 10 }), true);
    assert.equal(fixture.state.draftArea, null);
    assert.equal(fixture.state.segments[0].total_area, 1);

    fixture.state.draftArea = {
        points: points([0, 0], [10, 0], [5, 5], [10, 10], [0, 10]), layerUid: 'area'
    };
    assert.equal(fixture.finishArea(), true);
    assert.equal(fixture.state.segments[1].total_area, 0.75);
});

test('area drag previews without writing and rolls back a crossed candidate', () => {
    const fixture = editorFixture();
    const area = { type: 'area', page_number: 1, points_json: square(), updated_at: 'before' };
    fixture.createSegmentNode(area);
    const handle = area.handles[1];
    handle.events.dragstart({});
    handle.position({ x: -2, y: 5 });
    handle.events.dragmove({});
    assert.equal(fixture.hasActiveTakeoffGesture(), true);
    assert.deepEqual(area.points_json, square());
    assert.equal(area.node.attributes.points[2], -2);
    handle.events.dragend({});
    assert.deepEqual(handle.position(), { x: 10, y: 0 });
    assert.equal(area.node.attributes.points[2], 10);
    assert.equal(area.updated_at, 'before');
    assert.equal(fixture.hasActiveTakeoffGesture(), false);
    assert.deepEqual(fixture.changes, { history: 0, dirty: 0, tracked: 0 });

    handle.events.dragstart({});
    handle.position({ x: 5, y: 3 });
    handle.events.dragmove({});
    handle.events.dragend({});
    assert.equal(area.points_json[1].x, 5);
    assert.equal(area.points_json[1].y, 3);
    assert.deepEqual(fixture.changes, { history: 1, dirty: 1, tracked: 1 });
});

test('area insertion uses the closing edge and rejected insertion or deletion does not write', () => {
    const fixture = editorFixture();
    const triangle = { type: 'area', page_number: 1, points_json: points([0, 0], [10, 0], [10, 10]) };
    fixture.createSegmentNode(triangle);
    triangle.handles[1].events['dblclick dbltap']({});
    assert.equal(triangle.points_json.length, 3);
    assert.equal(fixture.insertSegmentVertex(triangle, { x: 0, y: 0 }), false);

    const original = points([0, 0], [0, 10], [2, 3], [4, 8], [7, 1]);
    const area = { type: 'area', page_number: 1, points_json: original };
    fixture.createSegmentNode(area);
    area.handles[0].events['dblclick dbltap']({});
    assert.equal(area.points_json, original);
    assert.deepEqual(fixture.changes, { history: 0, dirty: 0, tracked: 0 });

    assert.equal(fixture.insertSegmentVertex(triangle, { x: 5, y: 5 }), true);
    assert.deepEqual(JSON.parse(JSON.stringify(triangle.points_json)), points([0, 0], [10, 0], [10, 10], [5, 5]));
    triangle.handles[3].events['dblclick dbltap']({});
    assert.equal(triangle.points_json.length, 3);
    assert.equal(fixture.changes.dirty, 2);
});

test('historical contours render unchanged and a valid vertex move can repair them', () => {
    const fixture = editorFixture();
    const { segments: [area] } = fixture.normalizeServerTakeoffState({ segments: [{
        client_uid: 'historical-area', layer_client_uid: 'area', type: 'area', page_number: 1,
        points_json: crossed(), measured_area: 7, total_area: 14, total_length: 14, multiplier: 2
    }] });
    const original = area.points_json;
    fixture.state.segments.push(area);
    fixture.createSegmentNode(area);
    assert.equal(area.points_json, original);
    assert.deepEqual(JSON.parse(JSON.stringify(area.points_json)), crossed());
    assert.equal(fixture.getPlanScale(1), 10);
    assert.equal(fixture.calculateAreaQuantity(area), 14);
    assert.equal(area.measured_area, 7);
    assert.equal(fixture.changes.dirty, 0);

    fixture.state.segments.push({
        client_uid: 'neighbor', layer_client_uid: 'area', type: 'area', page_number: 1, points_json: square()
    });
    const saved = fixture.buildSaveTakeoffPayload().body.segments.find(segment => segment.client_uid === 'historical-area');
    assert.equal(saved.measured_area, 7);
    assert.equal(saved.total_area, 14);
    assert.equal(saved.total_length, 14);
    assert.deepEqual(JSON.parse(JSON.stringify(saved.points_json)), crossed());

    const handle = area.handles[3];
    handle.events.dragstart({});
    handle.position({ x: -5, y: 0 });
    handle.events.dragmove({});
    handle.events.dragend({});
    assert.notEqual(area.points_json, original);
    assert.equal(area.points_json[3].x, -5);
    assert.notEqual(area.total_area, 14);
    assert.equal(fixture.changes.dirty, 1);
});

test('sheet scale is scoped to its own page and legacy scale only applies without a map', () => {
    const fixture = editorFixture();
    fixture.sandbox.window.sheetScales = { 1: 10, 3: 0, 4: 20 };
    assert.equal(fixture.getPlanScale(), 10);
    assert.equal(fixture.getPlanScale(2), 0);
    assert.equal(fixture.getPlanScale(3), 0);
    assert.equal(fixture.getPlanScale(4), 20);
    fixture.sandbox.pageNum = 2;
    assert.equal(fixture.getPlanScale(), 0);
    const historical = { page_number: 2, points_json: square(), total_area: 7 };
    assert.equal(fixture.calculateAreaQuantity(historical), 7);
    delete fixture.sandbox.window.sheetScales;
    assert.equal(fixture.getPlanScale(), 10);
});
