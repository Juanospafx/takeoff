const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const modalSource = fs.readFileSync(path.join(__dirname, '../assets/takeoff_layer_modal.js'), 'utf8').replace(/\r\n/g, '\n');

function modalHarness() {
    const noop = () => {};
    const timers = new Map();
    let nextTimer = 0;
    const changes = [];
    const writes = [];
    const closed = [];
    const takeoffState = { activeLayerId: 'A', editingLayerId: 'A' };
    const form = {
        layerNameInput: { value: 'Item A edited' },
        layerTypeInput: { value: 'Count' },
        layerColorInput: { value: '#ff0000' }
    };
    const layers = new Map(['A', 'B'].map(id => [id, {
        id, name: 'Item ' + id, type: 'Count', uom: 'ea', symbol: 'Solid Circle',
        size: 'Medium', color: '#111111', strokeWidth: 2.5
    }]));
    const environment = {
        CSS: { escape: value => value }, console, module: { exports: {} },
        document: { querySelector: () => null, querySelectorAll: () => [] },
        window: { dispatchEvent: noop },
        CustomEvent: class CustomEvent {},
        setTimeout(callback, delayMs) {
            timers.set(++nextTimer, { callback, delayMs });
            return nextTimer;
        },
        clearTimeout: id => timers.delete(id)
    };
    const marker = '        return Object.freeze({\n            ensure, commit,';
    assert.ok(modalSource.includes(marker));
    const instrumented = modalSource.replace(marker, String.raw`
        // The fixture substitutes only the mounted drawer for a model.
        closeLayerModal = () => dependencies.qaClose();
        refreshTakeoffLayerRowDom = () => true;
        return Object.freeze({
            qaLiveEdit: scheduleLiveLayerModalSave,
            qaSwitch(layerId) {
                // Each opening creates a new drawer ownership even when returning to the same layer.
                flushActiveLayerModalSave();
                takeoffState.editingLayerId = layerId;
                takeoffState.activeLayerId = layerId;
            },
            ensure, commit,
`.trimEnd());
    vm.runInNewContext(instrumented, environment);
    const controller = environment.module.exports.create({
        getElement: id => form[id] ?? null,
        takeoffState,
        findLayer: id => layers.get(id),
        requireWrite: () => true,
        canWrite: () => true,
        takeoffSizeRadius: () => 6,
        typeToUom: () => 'ea',
        needsTakeoffTypeChangeWarning: () => false,
        takeoffDisplaySymbol: value => value,
        takeoffDisplaySize: value => value,
        isLayerModalNonAutoDirty: () => true,
        pushTakeoffHistory: noop,
        saveTakeoffState: noop,
        setActiveTakeoffLayer: noop,
        renderActiveLayerToolbar: noop,
        updateSubheadSelectedItem: noop,
        renderTakeoffPanel: noop,
        showPrepared: noop,
        qaClose() {
            closed.push(takeoffState.editingLayerId);
            takeoffState.editingLayerId = null;
            form.layerNameInput.value = '';
        },
        callEditor(command, id, patch) {
            if (command === 'projectTakeoffUpdateLayerObjects') changes.push({ id, patch });
            if (command === 'projectTakeoffSave') {
                return new Promise(resolve => writes.push({ layer: takeoffState.editingLayerId, resolve }));
            }
        }
    });
    return {
        controller, takeoffState, form, changes, writes, closed,
        runTimers() {
            while (timers.size) {
                const [id, timer] = timers.entries().next().value;
                timers.delete(id);
                timer.callback();
            }
        }
    };
}

test('one live modal edit applies one visual patch while the timer only submits the save', () => {
    const qa = modalHarness();
    qa.controller.qaLiveEdit();
    assert.equal(qa.changes.length, 1);
    assert.equal(qa.writes.length, 0);
    qa.runTimers();
    assert.equal(qa.writes.length, 1, 'durable save still runs');
    assert.equal(qa.changes.length, 1, 'debounce must not recreate the already updated marker');
});

test('acknowledging A after switching to B does not close or clear B', async () => {
    const qa = modalHarness();
    const saving = qa.controller.commit();
    assert.equal(qa.writes.length, 1);
    assert.equal(qa.writes[0].layer, 'A');
    qa.controller.qaSwitch('B');
    qa.form.layerNameInput.value = 'B has an unsaved note';
    qa.writes[0].resolve({ persisted: true, revision: 7, dirtyRemaining: true });
    assert.equal(await saving, true);
    assert.deepEqual(qa.closed, []);
    assert.equal(qa.takeoffState.editingLayerId, 'B');
    assert.equal(qa.form.layerNameInput.value, 'B has an unsaved note');
});
