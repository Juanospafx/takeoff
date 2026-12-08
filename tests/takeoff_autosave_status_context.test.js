const test = require('node:test');
const assert = require('node:assert/strict');
const { JSDOM } = require('jsdom');
const Coordinator = require('../assets/takeoff_save_coordinator.js');

function workspace(t) {
    const dom = new JSDOM('<span id="takeoffAutosaveStatus"><i></i><span class="takeoff-autosave-label"></span></span>');
    t.after(() => dom.window.close());
    const document = dom.window.document;
    const badge = document.getElementById('takeoffAutosaveStatus');
    const active = { drawingId: 12, estimateKey: 'active-estimate' };
    const coordinator = Coordinator.create({
        getElement: id => document.getElementById(id),
        getDocumentId: () => active.drawingId,
        getEstimateId: () => active.estimateKey
    });
    let dirty = false;
    function publish(payload) {
        const result = coordinator.handleStatus({ ...active, ...payload });
        if (result.dirty !== null) dirty = result.dirty;
    }
    const view = () => ({ dirty, className: badge.className, label: badge.textContent, title: badge.title });
    return { active, publish, view };
}

for (const [status, oldContext] of [
    ['pending', { drawingId: 7 }],
    ['saving', { estimateKey: 'previous-estimate' }],
    ['error', { drawingId: 7 }],
    ['error', { estimateKey: 'previous-estimate' }]
]) {
    test(`a late ${status} from another ${oldContext.drawingId ? 'drawing' : 'estimate'} leaves the active save alone`, t => {
        const { publish, view } = workspace(t);
        publish({ status: 'saved', dirty: false });
        const saved = view();
        publish({ ...oldContext, status, message: 'Late result from the former context' });
        assert.deepEqual(view(), saved);
    });
}

test('an active failure stays visible through stale acknowledgements and clears on active recovery', t => {
    const { publish, view } = workspace(t);
    publish({ status: 'error', message: 'Active save failed' });
    const failed = view();
    assert.equal(failed.dirty, true);
    assert.match(failed.className, /is-error/);
    assert.match(failed.label, /Save failed/);
    assert.equal(failed.title, 'Active save failed');

    publish({ status: 'saved', drawingId: 7, dirty: false });
    const afterOtherDrawing = view();
    publish({ status: 'saved', estimateKey: 'previous-estimate', dirty: false });
    const afterOtherEstimate = view();

    publish({ status: 'saved', dirty: false });
    const recovered = view();
    assert.equal(recovered.dirty, false);
    assert.match(recovered.className, /is-saved/);
    assert.equal(recovered.label, 'All changes saved');
    assert.equal(recovered.title, recovered.label);
    assert.deepEqual(afterOtherDrawing, failed);
    assert.deepEqual(afterOtherEstimate, failed);
});
