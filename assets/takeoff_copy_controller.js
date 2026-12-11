(function () {
    'use strict';

    const endpoint = '../api/takeoff.php';
    const collections = ['layers', 'markers', 'segments'];
    // In-flight or committed copies survive replacement of the action portal.
    const unsettledCopies = new Map();

    async function request(url, options) {
        const response = await fetch(url, options);
        if (!response.ok) throw new Error('Takeoff request failed (HTTP ' + response.status + ').');
        const result = await response.json();
        if (result?.status !== 'success') throw new Error('Takeoff did not confirm the request.');
        return result;
    }

    function readDrawing(action, drawingId, estimateId) {
        const query = new URLSearchParams({
            action, drawing_id: drawingId, estimate_key: estimateId, inherit_legacy: 1
        });
        return request(endpoint + '?' + query);
    }

    function isSnapshot(data) {
        return collections.every(key => Array.isArray(data?.[key]));
    }

    async function readSnapshot(drawingId, estimateId) {
        const { data } = await readDrawing('state', drawingId, estimateId);
        if (!isSnapshot(data)) throw new Error('Drawing state is unavailable.');
        return data;
    }

    function hasRevision(data) {
        return Number.isSafeInteger(data.revision) && data.revision >= 0;
    }

    async function readDestination(drawingId, estimateId) {
        const data = await readSnapshot(drawingId, estimateId);
        if (hasRevision(data)) return data;
        const { revision } = await readDrawing('revision', drawingId, estimateId);
        if (revision === 0) return { ...data, revision };
        // A scoped snapshot may have been created after the inherited state was read.
        const scoped = await readSnapshot(drawingId, estimateId);
        if (!hasRevision(scoped)) throw new Error('Destination revision is unavailable.');
        return scoped;
    }

    function inspectBatch(data, batch) {
        if (!isSnapshot(data)) return { state: 'unknown' };
        let found = 0;
        let missing = 0;
        const layers = new Map();
        for (const key of collections) {
            const rows = new Map(data[key].map(row => [String(row.client_uid), row]));
            for (const item of batch[key]) {
                const row = rows.get(item.client_uid);
                if (!row) {
                    missing++;
                    continue;
                }
                if (Number(row.page_number) !== Number(item.page_number)
                    || (key !== 'layers' && String(row.layer_client_uid) !== item.layer_client_uid)
                    || (key === 'layers' && (row.quantity == null || !Number.isFinite(Number(row.quantity))))) {
                    return { state: 'partial' };
                }
                found++;
                if (key === 'layers') layers.set(item.client_uid, row);
            }
        }
        if (!found) return { state: 'absent' };
        return missing ? { state: 'partial' } : { state: 'complete', layers };
    }

    async function persistBatch(drawingId, estimateId, batch, intent) {
        const current = await readDestination(drawingId, estimateId);
        const existing = inspectBatch(current, batch);
        intent.uncertain = existing.state !== 'absent' && existing.state !== 'complete';
        if (existing.state === 'complete') return existing.layers;
        if (intent.uncertain) throw new Error('Destination contains an incomplete copy.');
        intent.assertContext();
        intent.uncertain = true;
        try {
            const { data } = await request(endpoint, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                    action: 'save_state',
                    drawing_id: drawingId,
                    project_id: intent.projectId,
                    estimate_key: estimateId,
                    inherit_legacy: 1,
                    expected_revision: current.revision,
                    dirty_layer_ids: batch.layers.map(layer => layer.client_uid),
                    dirty_object_ids: [...batch.markers, ...batch.segments].map(row => row.client_uid),
                    ...batch
                })
            });
            const saved = inspectBatch(data, batch);
            if (saved.state === 'complete') {
                intent.uncertain = false;
                return saved.layers;
            }
            throw new Error('Destination did not confirm the complete copy.');
        } catch (error) {
            let destination;
            try {
                destination = await readDestination(drawingId, estimateId);
            } catch {
                throw new Error('Could not confirm the copy. Retry here to check the same operation.');
            }
            const recovered = inspectBatch(destination, batch);
            intent.uncertain = recovered.state !== 'absent' && recovered.state !== 'complete';
            if (recovered.state === 'complete') return recovered.layers;
            if (intent.uncertain) throw new Error('Destination contains an incomplete copy.');
            throw error;
        }
    }

    function layerKeys(layer) {
        return [layer.id, layer.client_uid, layer.integration_key, layer.metadata_json?.project_layer_id]
            .filter(value => value != null && value !== '').map(String);
    }

    function storedBaseQuantity(layer) {
        let metadata = layer.metadata_json;
        if (typeof metadata === 'string') metadata = JSON.parse(metadata);
        return Number(layer.baseQuantity ?? layer.base_quantity ?? layer.seed_quantity ?? metadata?.base_quantity ?? 0);
    }

    function prepareCopies(options, context, deps, srcServerState) {
        const { sourceLayers, srcEstId, dstEstId, dstDrawingId, dstPage } = context;
        const { targetGroupChoice, copyShapes } = options;
        const { findGroup, groupBelongsToEstimate, makeId, copyAssemblyContextOntoLayer,
            insertCopiedLayerAfterSource, layerCanvasPayload } = deps;
        const groups = deps.groups().map(group => ({ ...group, layers: [...(group.layers || [])] }));
        const copies = [];
        const dstLayers = [];
        const dstMarkers = [];
        const dstSegments = [];
        const findOrCreateTargetGroup = (sourceLayer) => {
            if (targetGroupChoice && targetGroupChoice !== '__same__') {
                const chosen = groups.find(group => String(group.id) === String(targetGroupChoice));
                if (chosen && groupBelongsToEstimate(chosen, dstEstId)) return chosen;
            }
            const srcGroup = findGroup(sourceLayer.groupId);
            const wantedName = srcGroup?.name || sourceLayer.groupName || 'Project Takeoff';
            let existing = groups.find(g => groupBelongsToEstimate(g, dstEstId)
                && String(g.name || '').trim().toLowerCase() === wantedName.trim().toLowerCase());
            if (!existing) {
                const gid = makeId('grp');
                existing = {
                    id: gid,
                    estimatingGroupId: `takeoff_group_${gid}`,
                    estimateId: dstEstId,
                    name: wantedName,
                    isExpanded: true,
                    isDefault: false,
                    layers: []
                };
                groups.push(existing);
            }
            return existing;
        };

        sourceLayers.forEach(srcLayer => {
            const targetGroup = findOrCreateTargetGroup(srcLayer);
            const newId = makeId('layer');
            const srcKeys = new Set(layerKeys(srcLayer));
            const storedLayer = srcServerState?.layers.find(layer => layerKeys(layer).some(key => srcKeys.has(key)));
            if (storedLayer) layerKeys(storedLayer).forEach(key => srcKeys.add(key));
            const srcQty = Number(srcLayer.quantity || 0);

            let copiedMarkersForLayer = [];
            let copiedSegmentsForLayer = [];
            if (copyShapes && srcServerState) {
                copiedMarkersForLayer = (srcServerState.markers || [])
                    .filter(m => srcKeys.has(String(m.layer_client_uid || m.layer_id || '')))
                    .map(m => {
                        const cloneM = JSON.parse(JSON.stringify(m));
                        cloneM.client_uid = makeId('m');
                        cloneM.id = undefined;
                        cloneM.layer_client_uid = newId;
                        cloneM.page_number = dstPage;
                        cloneM.document_id = String(dstDrawingId);
                        return cloneM;
                    });
                copiedSegmentsForLayer = (srcServerState.segments || [])
                    .filter(s => srcKeys.has(String(s.layer_client_uid || s.layer_id || '')))
                    .map(s => {
                        const cloneS = JSON.parse(JSON.stringify(s));
                        cloneS.client_uid = makeId('seg');
                        cloneS.id = undefined;
                        cloneS.layer_client_uid = newId;
                        cloneS.page_number = dstPage;
                        cloneS.document_id = String(dstDrawingId);
                        return cloneS;
                    });
            }

            const hasCopiedCanvasGeometry = copiedMarkersForLayer.length > 0 || copiedSegmentsForLayer.length > 0;
            if (hasCopiedCanvasGeometry && !storedLayer) throw new Error('The source layer could not be confirmed.');
            const baseQtyToPersist = hasCopiedCanvasGeometry ? storedBaseQuantity(storedLayer) : srcQty;

            const existingColors = (targetGroup.layers || []).map(item => item.color);
            const isSameGroupAndEst = dstEstId === srcEstId && String(targetGroup.id) === String(srcLayer.groupId);
            const copyName = isSameGroupAndEst ? `${srcLayer.name} Copy` : srcLayer.name;

            const clonedMeta = JSON.parse(JSON.stringify(srcLayer.metadata_json || {}));
            delete clonedMeta.estimating_item_id;
            clonedMeta.project_layer_id = newId;
            clonedMeta.base_quantity = baseQtyToPersist;
            clonedMeta.estimate_id = dstEstId;
            clonedMeta.estimating_group_id = targetGroup.estimatingGroupId || `takeoff_group_${targetGroup.id}`;

            const newLayer = {
                ...JSON.parse(JSON.stringify(srcLayer)),
                id: newId,
                client_uid: newId,
                integration_key: newId,
                groupId: targetGroup.id,
                groupName: targetGroup.name,
                estimateId: dstEstId,
                estimatingGroupId: clonedMeta.estimating_group_id,
                name: copyName,
                color: isSameGroupAndEst ? window.TakeoffColorPalette.duplicateColor(srcLayer.color, existingColors) : srcLayer.color,
                quantity: srcQty,
                baseQuantity: baseQtyToPersist,
                shapes: [],
                takeoffObjects: [],
                metadata: { ...(JSON.parse(JSON.stringify(srcLayer.metadata || {}))), project_layer_id: newId, base_quantity: baseQtyToPersist },
                metadata_json: clonedMeta
            };
            delete newLayer.estimatingItemId;
            copyAssemblyContextOntoLayer(srcLayer, newLayer, srcEstId);
            insertCopiedLayerAfterSource(targetGroup, srcLayer, newLayer);
            copies.push({ targetGroup, srcLayer, newLayer });

            if (dstDrawingId > 0) {
                const payloadLayer = {
                    ...layerCanvasPayload(newLayer),
                    client_uid: newId,
                    integration_key: newId,
                    page_number: dstPage,
                    baseQuantity: baseQtyToPersist,
                    seed_quantity: baseQtyToPersist,
                    quantity: srcQty,
                    group_name: targetGroup.name,
                    visible: newLayer.visible !== false,
                    estimating_group_id: clonedMeta.estimating_group_id,
                    metadata_json: clonedMeta
                };
                dstLayers.push(payloadLayer);
                dstMarkers.push(...copiedMarkersForLayer);
                dstSegments.push(...copiedSegmentsForLayer);
            }
        });


        return { copies, batch: { layers: dstLayers, markers: dstMarkers, segments: dstSegments } };
    }

    async function copy(options, deps, intent) {
        intent.assertContext();
        const { projectId, srcEstId, srcDocId, drafts } = intent;
        const dstEstId = String(options.targetEstimateId || srcEstId);
        const dstDrawingId = Number(options.targetDrawingId || 0);
        const dstPage = Math.max(1, Number(options.targetPage || 1));
        const key = JSON.stringify([projectId, srcEstId, srcDocId, dstEstId, dstDrawingId, dstPage,
            [...options.layerIds].sort(), options.targetGroupChoice, options.copyShapes]);
        const operation = unsettledCopies.get(key) || { draft: drafts.get(key), uncertain: false };
        if (operation.busy) {
            intent.uncertain = true;
            throw new Error('This copy is still in progress. Retry here to check the same operation.');
        }

        operation.busy = true;
        unsettledCopies.set(key, operation);
        intent.uncertain = operation.uncertain;
        try {
            if (!operation.draft) {
                const sourceLayers = options.layerIds.map(id => deps.findLayer(id))
                    .filter(layer => layer && deps.layerBelongsToEstimate(layer, srcEstId));
                if (!sourceLayers.length) return false;
                let source = null;
                if (options.copyShapes && dstDrawingId > 0) {
                    const editor = deps.takeoffWindow();
                    if (!srcDocId || typeof editor?.projectTakeoffSave !== 'function') {
                        throw new Error('Open the source drawing before copying its measurements.');
                    }
                    const saved = await editor.projectTakeoffSave();
                    if (!saved || saved.dirtyRemaining || saved.ok === false) {
                        throw new Error('The source drawing still has unsaved changes.');
                    }
                    intent.assertContext();
                    source = await readSnapshot(srcDocId, srcEstId);
                }
                operation.draft = prepareCopies(options, {
                    sourceLayers, srcEstId, dstEstId, dstDrawingId, dstPage
                }, deps, source);
            }

            const { copies, batch } = operation.draft;
            if (operation.receipt) {
                intent.uncertain = true;
                const current = await readDestination(dstDrawingId, dstEstId);
                const verified = inspectBatch(current, batch);
                if (verified.state === 'absent') {
                    operation.receipt = null;
                    operation.draft = null;
                    intent.uncertain = false;
                    throw new Error('The confirmed copy was deleted from the destination.');
                }
                if (verified.state !== 'complete') {
                    throw new Error('Destination contains an incomplete copy.');
                }
                operation.receipt = verified.layers;
                intent.uncertain = false;
            } else if (dstDrawingId > 0) {
                operation.receipt = await persistBatch(dstDrawingId, dstEstId, batch, intent);
            }
            intent.assertContext();
            deps.publish(copies, operation.receipt, { srcEstId, srcDocId, dstEstId, dstDrawingId, dstPage });
            operation.receipt = null;
            operation.draft = null;
            return true;
        } finally {
            operation.busy = false;
            operation.uncertain = intent.uncertain;
            if (operation.draft) drafts.set(key, operation.draft);
            else drafts.delete(key);
            // A verified absence can be retried in this portal or safely abandoned.
            if (!operation.uncertain && !operation.receipt) unsettledCopies.delete(key);
        }
    }

    window.TakeoffCopyController = { copy };
})();
