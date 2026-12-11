(function (root, factory) {
    if (typeof module === 'object' && module.exports) module.exports = factory();
    else root.TakeoffSaveCoordinator = factory();
})(typeof window !== 'undefined' ? window : globalThis, function () {
    function create(options = {}) {
        const getElement = options.getElement || (id => document.getElementById(id));
        const getEditorWindow = options.getEditorWindow || (() => null);
        let navigationGeneration = 0;
        let navigationSave = null;

        async function waitForService(timeoutMs = 12000) {
            const frame = getElement('takeoffFrame');
            if (!frame) {
                throw new Error('Takeoff could not be saved because its editor frame is missing. Your changes remain pending.');
            }
            if (!frame.getAttribute('src')) {
                const documentId = options.getDocumentId?.();
                if (!documentId) {
                    throw new Error('Takeoff could not be saved because no drawing is loaded. Your changes remain pending.');
                }
                frame.src = options.buildEditorUrl(documentId, options.getEstimateId?.(), options.getPage?.());
            }
            const deadline = Date.now() + Math.max(1000, Number(timeoutMs) || 12000);
            while (Date.now() < deadline) {
                const win = getEditorWindow();
                try {
                    if (win && typeof win.projectTakeoffSave === 'function') return win;
                } catch (_) {}
                await new Promise(resolve => setTimeout(resolve, 100));
            }
            throw new Error('Takeoff editor is still loading and could not confirm persistence. Your recovery draft was preserved; wait for the drawing to finish loading and retry Save.');
        }

        async function saveWithService() {
            let editor = await waitForService();
            try {
                return await editor.projectTakeoffSave();
            } catch (error) {
                // Retry only when navigation replaced the iframe. A database or
                // validation failure from the current editor must remain visible.
                if (editor === getEditorWindow() && typeof editor?.projectTakeoffSave === 'function') throw error;
                editor = await waitForService(5000);
                return editor.projectTakeoffSave();
            }
        }

        function canChangeDrawing() {
            const visible = getElement('tab-takeoff')?.classList.contains('active');
            if (getEditorWindow()?.projectTakeoffCanChangeDrawing?.(visible) !== false) return true;
            if (!visible) window.TakeoffAnnouncement?.show({
                type: 'warning',
                title: 'Drawing in progress',
                message: 'Return to Takeoff and finish the drawing with Enter or double-click, or press Esc to cancel.',
                primaryText: 'Continue',
                force: true,
                showDontShow: false
            });
            return false;
        }

        function deferNavigation(resume, onFailure) {
            const generation = ++navigationGeneration;
            const editor = getEditorWindow();
            if (!editor?.isEditorTakeoffDirty?.()) return false;
            const frame = getElement('takeoffFrame');
            const src = frame?.getAttribute('src');
            const params = new URL(src || '', 'https://takeoff.invalid').searchParams;
            const projectId = Number(options.getProjectId?.() || 0);
            const drawingId = Number(editor.takeoffGetDocumentInfo?.()?.fileId || params.get('id'));
            const estimateKey = String(editor.__projectTakeoffEstimateKey || params.get('estimate_key') || '');
            const save = editor.projectTakeoffSave;
            if (!drawingId || !estimateKey || typeof save !== 'function') {
                onFailure('Takeoff could not confirm the save. The current drawing is still open.');
                return true;
            }
            if (navigationSave?.editor !== editor || navigationSave.src !== src || navigationSave.save !== save) {
                let timeout;
                const deadline = new Promise((_, reject) => {
                    timeout = setTimeout(() => reject(new Error('Takeoff save did not finish. The current drawing is still open.')), 12000);
                });
                let saving;
                try { saving = save.call(editor); } catch (error) { saving = Promise.reject(error); }
                const pending = { editor, src, save, receipt: Promise.race([saving, deadline]).finally(() => {
                    clearTimeout(timeout);
                    if (navigationSave === pending) navigationSave = null;
                }) };
                navigationSave = pending;
            }
            navigationSave.receipt.then(receipt => {
                if (generation !== navigationGeneration || frame !== getElement('takeoffFrame')
                    || src !== frame?.getAttribute('src') || editor !== getEditorWindow()
                    || save !== editor.projectTakeoffSave) return;
                if (receipt?.persisted !== true || receipt.dirtyRemaining !== false
                    || !Number.isInteger(Number(receipt.revision)) || Number(receipt.revision) < 1
                    || editor.isEditorTakeoffDirty()) {
                    throw new Error('Takeoff still has unsaved changes. The current drawing is still open.');
                }
                if ((projectId && Number(receipt.projectId) !== projectId)
                    || Number(receipt.drawingId) !== drawingId || String(receipt.estimateKey || '') !== estimateKey) {
                    throw new Error('Takeoff confirmed a different drawing or estimate. The current drawing is still open.');
                }
                resume();
            }).catch(error => {
                if (generation === navigationGeneration) onFailure(error.message);
            });
            return true;
        }

        function cancelNavigation() {
            navigationGeneration++;
        }

        function setStatus(state, message = '') {
            const status = getElement('takeoffAutosaveStatus');
            if (!status) return;
            const states = {
                idle: { label: 'Autosave ready', icon: 'fa-cloud' },
                pending: { label: 'Changes pending', icon: 'fa-clock' },
                saving: { label: 'Saving…', icon: 'fa-circle-notch' },
                saved: { label: 'All changes saved', icon: 'fa-check' },
                error: { label: 'Save failed — Retry', icon: 'fa-exclamation' }
            };
            const statusKey = Object.hasOwn(states, state) ? state : 'idle';
            const { label, icon } = states[statusKey];
            status.className = `takeoff-autosave-status is-${statusKey}`;
            status.querySelector('i').className = `fas ${icon}`;
            const text = status.querySelector('.takeoff-autosave-label');
            if (text.textContent !== label) text.textContent = label;
            status.title = message || label;
        }

        function handleStatus(payload = {}) {
            const status = String(payload.status || 'idle');
            const documentMatches = !payload.drawingId
                || Number(payload.drawingId) === Number(options.getDocumentId?.() || 0);
            const estimateMatches = !payload.estimateKey
                || String(payload.estimateKey) === String(options.getEstimateId?.() || '');
            if (!documentMatches || !estimateMatches) return { dirty: null, status };

            let dirty = null;
            if (status === 'pending' || status === 'saving' || status === 'error') {
                dirty = true;
            } else if (status === 'saved' && payload.dirty !== true && !options.hasPendingDeletes?.()) {
                dirty = false;
            }
            setStatus(status, payload.message || '');
            return { dirty, status };
        }

        return {
            waitForService, saveWithService, canChangeDrawing, deferNavigation, cancelNavigation,
            hasPendingNavigation: () => navigationSave !== null, setStatus, handleStatus
        };
    }

    return { create };
});
