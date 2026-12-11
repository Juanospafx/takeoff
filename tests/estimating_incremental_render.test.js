const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');

const root = path.resolve(__dirname, '..');
const source = fs.readFileSync(path.join(root, 'assets/project_estimating.js'), 'utf8');
const css = fs.readFileSync(path.join(root, 'assets/design_system.css'), 'utf8');

function tableFixture(groupSizes, search = '', insertionCost = 0, componentCount = 0, searchCost = 1) {
    let searched = 0;
    let time = 0;
    const groups = groupSizes.map((size, group) => ({
        id: group, name: `Group ${group}`, expanded: true,
        items: Array.from({ length: size }, (_, index) => ({
            id: `${group}-${index}`,
            get name() {
                searched++;
                time += searchCost;
                return index === size - 1 ? 'Rare match' : 'Conduit';
            }
        }))
    }));
    const frames = [];
    const rendered = [];
    const batches = [];
    let finished = 0;
    const body = {
        isConnected: true,
        html: '',
        set innerHTML(html) { this.html = ''; this.insertAdjacentHTML('beforeend', html); },
        insertAdjacentHTML(_, html) {
            this.html += html;
            batches.push((html.match(/<tr\b/g) || []).length);
            time += insertionCost;
        }
    };
    const elements = { estTableHead: {}, estTableBody: body };
    const estimate = { id: 'first', groups, settings: {} };
    const assembly = componentCount ? groups[0].items[0] : null;
    if (assembly) {
        assembly.children = Array.from({ length: componentCount }, (_, index) => ({ id: `component-${index}` }));
    }
    const args = {
        estimatingTableRenderGeneration: 0,
        estimatingTableEstimate: null,
        ESTIMATING_TABLE_CHUNK_SIZE: 60,
        ESTIMATING_TABLE_CHUNK_THRESHOLD: 120,
        performance: { now: () => time },
        requestAnimationFrame: callback => frames.push(callback),
        $: id => elements[id],
        root: { querySelector: () => null },
        current: () => estimate,
        getColumnWidths: () => ({}),
        getOrderedActiveColumns: () => [],
        allItems: () => groups.flatMap(group => group.items.map(item => ({ item }))),
        Calc: { calculateSummary: () => ({ rows: assembly ? [{ item: assembly, calc: {} }] : [] }), calculateItem: () => ({}) },
        ui: { search, selected: new Set(), expandedAssemblies: new Set(assembly ? [assembly.id] : []) },
        esc: String,
        isAssemblyItem: item => item === assembly,
        getItemChildren: item => item.children || [],
        findDirectAssemblyChild: (_, child) => child,
        renderItemRow(item) { rendered.push(item.id); return `<tr data-id="${item.id}"></tr>`; },
        finalizeEstimatingTableRender() { finished++; },
        syncEstimatingSubheadInfo() {},
        attachTableResizeAndDragOnce() {}
    };
    const code = source.slice(source.indexOf('function renderEstimatingRows'), source.indexOf('function closeEstimatingSubheadMovePopover'));
    const searchCode = source.slice(source.indexOf('function itemMatchesQuery'), source.indexOf('function findDirectAssemblyChild'));
    vm.runInNewContext(code + '\n' + searchCode + '\nrenderTable()', args);
    return { body, frames, rendered, batches, estimate, elements, args, finished: () => finished, searched: () => searched };
}

test('large tables defer HTML generation and preserve row order across bounded insertions', () => {
    const table = tableFixture([300, 300]);
    assert.ok(table.rendered.length > 0 && table.rendered.length < 60);
    assert.equal(table.batches.length, 1);
    assert.equal(table.finished(), 0);
    while (table.frames.length) table.frames.shift()();
    assert.ok(table.batches.every(count => count <= 60));
    assert.equal(table.rendered.length, 600);
    assert.equal(table.batches.reduce((sum, count) => sum + count, 0), 602);
    assert.match(table.body.html, /data-id="0-299"[\s\S]*data-group-id="1"[\s\S]*data-id="1-299"/);
    assert.equal(table.finished(), 1);
});

test('small and empty tables retain synchronous rendering and final table bindings', () => {
    const small = tableFixture([2]);
    assert.deepEqual(small.rendered, ['0-0', '0-1']);
    assert.equal(small.frames.length, 0);
    assert.equal(small.finished(), 1);
    const empty = tableFixture([]);
    assert.match(empty.body.html, /No estimate items\. Create a group or add items in Takeoff\./);
    assert.equal(empty.finished(), 1);
    assert.match(source, /attachTableResizeAndDragOnce\(\)/);
});

test('candidates rejected by search still yield to the frame clock', () => {
    const table = tableFixture([300], 'no match');
    assert.ok(table.searched() > 0 && table.searched() < 60);
    while (table.frames.length) table.frames.shift()();
    assert.equal(table.searched(), 300);
    assert.deepEqual(table.rendered, []);
    assert.equal(table.finished(), 1);
});

test('sparse search uses idle frame budget while preserving the last match', () => {
    const table = tableFixture([600], 'rare match', 0, 0, 0.02);
    assert.ok(table.searched() < 600, 'the search should yield before scanning the whole estimate');
    let scheduledFrames = 0;
    while (table.frames.length && scheduledFrames < 20) {
        const before = table.args.performance.now();
        table.frames.shift()();
        scheduledFrames++;
        assert.ok(table.args.performance.now() - before <= 8.03, 'cheap scans must still respect the frame budget');
    }
    assert.equal(table.searched(), 600);
    assert.deepEqual(table.rendered, ['0-599']);
    assert.equal(table.finished(), 1);
    assert.ok(scheduledFrames <= 8, `600 cheap comparisons needed ${scheduledFrames} scheduled frames`);
});

test('an expanded assembly keeps its components ordered and renders them in batches', () => {
    const table = tableFixture([2], '', 0, 180);
    assert.ok(table.rendered.length < 60);
    while (table.frames.length) table.frames.shift()();
    assert.deepEqual(table.rendered.slice(0, 3), ['0-0', 'component-0', 'component-1']);
    assert.deepEqual(table.rendered.slice(-2), ['component-179', '0-1']);
    assert.equal(table.rendered.length, 182);
    assert.ok(table.batches.every(count => count <= 60));
    assert.equal(table.finished(), 1);
});

test('insertion cost reduces the next batch and stale batches stop without finalizing', () => {
    for (const invalidate of [
        table => { table.args.estimatingTableRenderGeneration++; },
        table => { table.estimate.id = 'second'; },
        table => { table.args.current = () => ({ ...table.estimate }); },
        table => { table.elements.estTableBody = {}; },
        table => { table.body.isConnected = false; }
    ]) {
        const table = tableFixture([300], '', 30);
        table.frames.shift()();
        assert.ok(table.batches[1] < table.batches[0]);
        invalidate(table);
        table.frames.shift()();
        assert.equal(table.batches.length, 2);
        assert.equal(table.frames.length, 0);
        assert.equal(table.finished(), 0);
    }
});

test('repeated static inline table styles are represented by reusable CSS classes', () => {
    for (const className of [
        'est-toolbar-actions',
        'est-group-item-count',
        'est-group-subtotal',
        'est-group-labor-margin',
        'est-assembly-empty-note'
    ]) {
        assert.match(source, new RegExp(`class="[^"]*${className}`));
        assert.match(css, new RegExp(`\\.${className}\\s*\\{`));
    }
    assert.doesNotMatch(source, /class="est-toolbar-actions" style=/);
    assert.doesNotMatch(source, /No components defined in this assembly<\/span>[\s\S]{0,200}font-style:/);
});
