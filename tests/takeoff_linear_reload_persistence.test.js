'use strict';
const assert = require('assert');
const fs = require('fs');
const vm = require('node:vm');
const source = fs.readFileSync(require.resolve('../assets/editor/takeoff.js'), 'utf8');
const scaleHydration = source.indexOf('(data.scales || []).forEach');
const segmentRestore = source.indexOf('state.segments = (data.segments || []).map');
assert(scaleHydration >= 0 && scaleHydration < segmentRestore, 'sheet scales must be hydrated before segments are restored');
assert(source.includes('const persistedTotal = num(segment.total_length);'), 'linear calculation must preserve a persisted total without scale');
assert(!source.includes('Run takeoff_mysql_schema.sql first.'), 'client must not show the obsolete schema instruction');

const dashboard = fs.readFileSync(require.resolve('../assets/project_takeoff.js'), 'utf8');
const hydration = dashboard.slice(dashboard.indexOf('    function normalizeTakeoffType('), dashboard.indexOf('    function normalizeSavedGroups('));
const linearTypes = dashboard.slice(dashboard.indexOf('    function isLinearType('), dashboard.indexOf('    async function confirmTakeoffTypeChange('));
const context = {
    window: {
        ProjectState: {
            takeoffLayers: [
                { id: 'legacy', takeoff_type: 'linear', estimate_key: 'estimate-1' },
                { id: 'plain', takeoff_type: 'linear', estimate_key: 'estimate-1', metadata_json: '{"takeoff_subtype":"linear"}' },
                { id: 'drop', takeoff_type: 'linear_with_drop', estimate_key: 'estimate-1', metadata_json: '{"drop_length":3}' }
            ],
            takeoffDrawingStates: [{
                estimateId: 'estimate-1',
                layers: [
                    { id: 'legacy', type: 'linear', takeoff_subtype: 'linear_avg_with_drop', drop_length: 5 },
                    { id: 'plain', type: 'linear', takeoff_subtype: 'linear_avg_with_drop' }
                ]
            }]
        },
        CatalogMetadata: { clone: value => value }
    },
    typeToUom: () => 'ft'
};
const layers = vm.runInNewContext(`${hydration}\n${linearTypes}\nseedGroupsFromProjectLayers()[0].layers`, context);
assert.equal(layers[0].type, 'Linear avg. with drop');
assert.equal(layers[0].dropLength, 5);
assert.equal(layers[1].type, 'Linear', 'an explicitly saved Linear setting wins over a legacy snapshot');
assert.equal(layers[2].type, 'Linear with drop');
assert.equal(layers[2].dropLength, 3);

const catalogSelection = dashboard.slice(dashboard.indexOf('    async function applyCatalogItemsToLayerForm('), dashboard.indexOf('    function applyCatalogItemToLayerForm('));
const fields = new Map();
const catalogContext = {
    $: id => id === 'takeoffCreateLayerModal' ? null : fields.get(id) || fields.set(id, {}).get(id),
    takeoffState: { editingLayerId: 'layer-1' },
    findLayer: () => ({ type: 'Linear' }),
    getLayerModalActiveFormType: () => 'Linear avg. with drop',
    TAKEOFF_TYPE_HELP: {},
    TAKEOFF_SYMBOLS: [],
    assignDistinctCatalogColors() {},
    setLayerModalActiveFormType() {},
    filterUomDropdownByType() {},
    updateTypeDropdownTrigger() {},
    updateLayerTypeIcon() {},
    updateLayerTypeFields() {},
    setSelectValue(field, value) { field.value = value; },
    updateUomDropdownTrigger() {},
    updateAssociatedCatalogCard() {},
    updateCatalogSelectionIndicator() {},
    updateLayerSubmitState() {},
    closeCatalogModal() {},
    setTimeout() {},
    confirmTakeoffTypeChange: async () => true
};
const { test } = require('node:test');
test('replacing a linear catalog item preserves its drop subtype', async () => {
    const applyCatalogItems = vm.runInNewContext(`${linearTypes}\n${catalogSelection}\napplyCatalogItemsToLayerForm`, catalogContext);
    await applyCatalogItems([{ id: 23, name: 'Replacement conduit', measurement_type: 'linear', uom: 'ft' }]);
    assert.equal(fields.get('layerTypeInput').value, 'Linear avg. with drop');
    await applyCatalogItems([{ id: 24, name: 'Counted part', measurement_type: 'count', uom: 'ea' }]);
    assert.equal(fields.get('layerTypeInput').value, 'Count');
});
console.log('takeoff linear reload persistence test passed');
