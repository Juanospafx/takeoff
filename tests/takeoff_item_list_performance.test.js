const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const vm = require('node:vm');
const { JSDOM } = require('jsdom');

const root = path.join(__dirname, '..');
const source = fs.readFileSync(path.join(root, 'assets/project_takeoff.js'), 'utf8');
const editor = fs.readFileSync(path.join(root, 'assets/editor/takeoff.js'), 'utf8');
const css = fs.readFileSync(path.join(root, 'assets/project_takeoff.css'), 'utf8');

test('Takeoff list indexes Estimating links once per render', () => {
    assert.match(source, /function buildEstimatingOverrideIndex\(estimateId/);
    assert.match(source, /const estimatingOverrideIndex = buildEstimatingOverrideIndex\(estimateId\);/);
    assert.match(source, /getLayerEstimatingOverride\(layer, estimateId, estimatingOverrideIndex\)/);
});

test('Takeoff list reads each editor lock state once per render', () => {
    assert.match(source, /callEditor\('projectTakeoffGetAllLayerLockStates'\)/);
    assert.match(source, /const layerLockStateById = new Map\(renderLayers\.map\(layer =>/);
    const renderStart = source.indexOf('function renderTakeoffPanel()');
    const renderEnd = source.indexOf('function patchTakeoffSelectionClassesDom()', renderStart);
    const renderBody = source.slice(renderStart, renderEnd);
    assert.doesNotMatch(renderBody, /projectTakeoffGetLayerLockState/);
    assert.match(editor, /window\.projectTakeoffGetAllLayerLockStates = function \(\)/);
    const batchStart = editor.indexOf('window.projectTakeoffGetAllLayerLockStates');
    const batchEnd = editor.indexOf('window.projectTakeoffGetSelectionLockState', batchStart);
    const batchBody = editor.slice(batchStart, batchEnd);
    assert.match(batchBody, /state\.markers\.forEach\(countObject\)/);
    assert.match(batchBody, /state\.segments\.forEach\(countObject\)/);
});

test('offscreen Takeoff rows use browser rendering containment', () => {
    assert.match(css, /\.pro-tree-item\s*\{[\s\S]*?content-visibility:\s*auto;[\s\S]*?contain-intrinsic-size:\s*auto 36px;/);
    assert.match(css, /\.pro-preview-item-row\s*\{[\s\S]*?content-visibility:\s*auto;[\s\S]*?contain-intrinsic-size:\s*auto 30px;/);
});

test('selecting a Takeoff item patches a large mounted tree with a bounded number of model scans', () => {
    const layers = Array.from({ length: 600 }, (_, id) => ({
        id: String(id), groupId: id < 300 ? 'expanded' : 'collapsed', name: `Item ${id}`
    }));
    const groups = ['expanded', 'collapsed'].map(id => ({
        id, isExpanded: id === 'expanded', layers: layers.filter(layer => layer.groupId === id)
    }));
    const treeHtml = groups.map(group => `
        <section data-group-id="${group.id}">
            <div data-takeoff-group-row="${group.id}"></div>
            <div class="pro-tree-children" ${group.isExpanded ? '' : 'hidden'}>
                ${group.layers.map(layer => `<div data-layer-row="${layer.id}">
                    <input type="checkbox" data-layer-select="${layer.id}">
                </div>`).join('')}
            </div>
        </section>`).join('');
    const { window } = new JSDOM(`<div id="takeoffItemsTree">${treeHtml}</div>`);
    try {
        let modelScans = 0;
        let renders = 0;
        const takeoffState = {
            get groups() { modelScans++; return groups; },
            query: '', activeLayerId: '0', activeGroupId: 'expanded'
        };
        const context = {
            window,
            document: window.document,
            takeoffState,
            selectionState: { selectedGroupIds: [], selectedLayerIds: [] },
            $: id => window.document.getElementById(id),
            activeEstimateId: () => 'estimate',
            layerBelongsToEstimate: () => true,
            groupBelongsToEstimate: () => true,
            renderActiveLayerToolbar() {},
            updateSubheadSelectedItem() {},
            renderTakeoffPanel() { renders++; }
        };
        const functions = [
            ['allLayers', 'findGroup'],
            ['findLayer', 'groupForLayer'],
            ['patchTakeoffSelectionClassesDom', 'renderInspector'],
            ['selectTakeoffContext', 'clearActiveTakeoffLayer']
        ].map(([start, end]) => {
            const from = source.indexOf(`function ${start}(`);
            const to = source.indexOf(`function ${end}(`, from);
            assert.ok(from >= 0 && to > from, `missing source for ${start}`);
            return source.slice(from, to);
        });
        const row = window.document.querySelector('[data-layer-row="299"]');
        vm.runInNewContext(functions.join('\n') + '\nselectTakeoffContext("299");', context);

        assert.equal(renders, 0, 'selection must preserve the mounted list');
        assert.equal(takeoffState.activeLayerId, '299');
        assert.equal(row.classList.contains('active'), true);
        assert.equal(row.querySelector('input').checked, true);
        assert.ok(modelScans <= 5, `selection read the whole model ${modelScans} times for 600 rows`);
    } finally {
        window.close();
    }
});
