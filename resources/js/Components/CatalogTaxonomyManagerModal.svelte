<script>
    import { untrack } from 'svelte';
    import { csrfFetch } from '../Utils/csrfFetch.js';

    let {
        isOpen = $bindable(false),
        initialTab = 'types',
        productTypes = [],
        orthogonalAttributes = [],
        onTypeUpdated = () => {},
        onTypeDeleted = () => {},
        onAttributeUpdated = () => {},
        onAttributeDeleted = () => {},
        onNotify = () => {},
    } = $props();

    let activeTab = $state('types');
    let feedbackError = $state('');

    // Edición inline de Tipo de Producto
    let editingTypeId = $state(null);
    let editTypeName = $state('');
    let editTypeLoading = $state(false);
    let editTypeError = $state('');

    // Edición inline de Atributo Ortogonal y sus Opciones
    let editingAttrId = $state(null);
    let editAttrName = $state('');
    let editAttrOptions = $state([]);
    let editAttrLoading = $state(false);
    let editAttrError = $state('');

    // Modal de confirmación propio (PROHIBIDO window.confirm)
    let confirmTarget = $state(null); // { kind: 'type' | 'attribute', item: object }
    let deleteLoading = $state(false);

    let sortedTypes = $derived(
        (productTypes || []).toSorted((a, b) =>
            (a.name || '').localeCompare(b.name || '', 'es'),
        ),
    );

    let sortedAttributes = $derived(
        (orthogonalAttributes || []).toSorted((a, b) =>
            (a.name || '').localeCompare(b.name || '', 'es'),
        ),
    );

    let prevIsOpen = false;
    $effect(() => {
        const currentlyOpen = isOpen;
        const tabProp = initialTab;
        if (currentlyOpen && !prevIsOpen) {
            prevIsOpen = true;
            untrack(() => {
                activeTab = tabProp === 'attributes' ? 'attributes' : 'types';
                resetEditingStates();
            });
        } else if (!currentlyOpen) {
            prevIsOpen = false;
        }
    });

    function resetEditingStates() {
        feedbackError = '';
        editingTypeId = null;
        editTypeName = '';
        editTypeError = '';
        editingAttrId = null;
        editAttrName = '';
        editAttrOptions = [];
        editAttrError = '';
        confirmTarget = null;
    }

    function closeModal() {
        if (editTypeLoading || editAttrLoading || deleteLoading) return;
        isOpen = false;
        resetEditingStates();
    }

    function formatProductsCount(count) {
        const n = Number(count ?? 0);
        return n === 1 ? '1 producto' : `${n} productos`;
    }

    function getAttributeUsageCount(attr) {
        return Number(attr?.usage_count ?? attr?.products_count ?? 0);
    }

    function extractApiError(data, fallback) {
        if (data?.message) return data.message;
        if (data?.errors && typeof data.errors === 'object') {
            const firstKey = Object.keys(data.errors)[0];
            if (firstKey && Array.isArray(data.errors[firstKey]) && data.errors[firstKey][0]) {
                return data.errors[firstKey][0];
            }
        }
        return fallback;
    }

    // --- TIPOS DE PRODUCTO ---
    function startEditType(pt) {
        feedbackError = '';
        editTypeError = '';
        editingTypeId = pt.id;
        editTypeName = pt.name ?? '';
    }

    function cancelEditType() {
        editingTypeId = null;
        editTypeName = '';
        editTypeError = '';
    }

    async function saveEditType(e) {
        e?.preventDefault();
        if (!editingTypeId || !editTypeName.trim() || editTypeLoading) return;

        editTypeLoading = true;
        editTypeError = '';
        feedbackError = '';

        try {
            const res = await csrfFetch(`/product-types/${editingTypeId}`, {
                method: 'PUT',
                body: JSON.stringify({ name: editTypeName.trim() }),
            });
            const data = await res.json().catch(() => ({}));

            if (res.ok && data.success && data.product_type) {
                const msg = data.message || 'Tipo de producto actualizado.';
                onTypeUpdated(data.product_type, msg);
                onNotify('success', msg);
                cancelEditType();
            } else {
                editTypeError = extractApiError(data, 'No se pudo actualizar el tipo de producto.');
            }
        } catch (err) {
            console.error('Error updating product type:', err);
            editTypeError = 'Error de conexión al actualizar el tipo de producto.';
        } finally {
            editTypeLoading = false;
        }
    }

    // --- ATRIBUTOS Y OPCIONES ---
    function startEditAttribute(attr) {
        feedbackError = '';
        editAttrError = '';
        editingAttrId = attr.id;
        editAttrName = attr.name ?? '';
        editAttrOptions = (attr.options || []).map((opt) => ({
            id: opt.id,
            value: opt.value ?? '',
            sku_suffix: opt.sku_suffix ?? '',
            variants_count: Number(opt.variants_count ?? 0),
        }));
    }

    function cancelEditAttribute() {
        editingAttrId = null;
        editAttrName = '';
        editAttrOptions = [];
        editAttrError = '';
    }

    function addDraftOptionRow() {
        editAttrOptions = [
            ...editAttrOptions,
            {
                id: null,
                value: '',
                sku_suffix: '',
                variants_count: 0,
            },
        ];
    }

    function removeDraftOptionRow(index) {
        const row = editAttrOptions[index];
        if (row && Number(row.variants_count ?? 0) > 0) return;
        editAttrOptions = editAttrOptions.filter((_, idx) => idx !== index);
    }

    async function saveEditAttribute(e) {
        e?.preventDefault();
        if (!editingAttrId || !editAttrName.trim() || editAttrLoading) return;

        const cleanedOptions = editAttrOptions
            .map((opt) => ({
                id: opt.id || null,
                value: (opt.value || '').trim(),
                sku_suffix: (opt.sku_suffix || '').trim() || null,
            }))
            .filter((opt) => opt.value !== '');

        editAttrLoading = true;
        editAttrError = '';
        feedbackError = '';

        try {
            const res = await csrfFetch(`/orthogonal-attributes/${editingAttrId}`, {
                method: 'PUT',
                body: JSON.stringify({
                    name: editAttrName.trim(),
                    options: cleanedOptions,
                }),
            });
            const data = await res.json().catch(() => ({}));

            if (res.ok && data.success && data.attribute) {
                const msg = data.message || 'Atributo actualizado correctamente.';
                onAttributeUpdated(data.attribute, msg);
                onNotify('success', msg);
                cancelEditAttribute();
            } else {
                editAttrError = extractApiError(data, 'No se pudo actualizar el atributo.');
            }
        } catch (err) {
            console.error('Error updating attribute:', err);
            editAttrError = 'Error de conexión al actualizar el atributo.';
        } finally {
            editAttrLoading = false;
        }
    }

    // --- ELIMINACIÓN CON MODAL DE CONFIRMACIÓN PROPIO ---
    function requestDelete(kind, item) {
        feedbackError = '';
        confirmTarget = { kind, item };
    }

    async function executeDelete() {
        if (!confirmTarget || deleteLoading) return;

        const { kind, item } = confirmTarget;
        deleteLoading = true;
        feedbackError = '';

        const endpoint = kind === 'type'
            ? `/product-types/${item.id}`
            : `/orthogonal-attributes/${item.id}`;

        try {
            const res = await csrfFetch(endpoint, { method: 'DELETE' });
            const data = await res.json().catch(() => ({}));

            if (res.ok && data.success) {
                const msg = data.message || (kind === 'type' ? 'Tipo de producto eliminado.' : 'Atributo eliminado correctamente.');
                if (kind === 'type') {
                    if (editingTypeId === item.id) cancelEditType();
                    onTypeDeleted(item.id, msg);
                } else {
                    if (editingAttrId === item.id) cancelEditAttribute();
                    onAttributeDeleted(item.id, msg);
                }
                onNotify('success', msg);
                confirmTarget = null;
            } else {
                const errMsg = extractApiError(data, 'No se pudo eliminar el elemento.');
                feedbackError = errMsg;
                onNotify('error', errMsg);
                confirmTarget = null;
            }
        } catch (err) {
            console.error('Error deleting taxonomy item:', err);
            feedbackError = 'Error de conexión al intentar eliminar.';
            onNotify('error', feedbackError);
            confirmTarget = null;
        } finally {
            deleteLoading = false;
        }
    }
</script>

{#if isOpen}
    <div
        class="fixed inset-0 z-[60] bg-slate-900/60 dark:bg-slate-950/80 backdrop-blur-sm flex items-center justify-center p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="taxonomy-manager-title"
    >
        <div
            class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-3xl max-w-2xl w-full shadow-2xl overflow-hidden flex flex-col max-h-[88vh] text-slate-900 dark:text-slate-100 animate-in fade-in zoom-in-95 duration-100"
        >
            <!-- Cabecera -->
            <div class="px-6 py-4 border-b border-slate-200 dark:border-[#26334D] flex items-center justify-between gap-3 shrink-0">
                <div>
                    <h3 id="taxonomy-manager-title" class="text-base font-bold text-slate-900 dark:text-white flex items-center gap-2">
                        <span>⚙️</span>
                        <span>Gestionar Tipos y Atributos</span>
                    </h3>
                    <p class="text-[11px] text-slate-500 dark:text-slate-400 mt-0.5">
                        Edita nombres, administra opciones ortogonales o elimina categorías que no estén en uso.
                    </p>
                </div>
                <button
                    type="button"
                    onclick={closeModal}
                    class="w-8 h-8 rounded-xl bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-500 dark:text-slate-300 flex items-center justify-center text-sm transition-colors cursor-pointer"
                    aria-label="Cerrar modal"
                >
                    ✕
                </button>
            </div>

            <!-- Pestañas -->
            <div class="px-6 pt-3 pb-2 border-b border-slate-100 dark:border-[#26334D] flex items-center gap-2 text-xs font-semibold shrink-0 bg-slate-50/60 dark:bg-[#0B0F17]/40">
                <button
                    type="button"
                    onclick={() => {
                        activeTab = 'types';
                        feedbackError = '';
                    }}
                    class="px-3.5 py-2 rounded-xl transition-all cursor-pointer {activeTab === 'types'
                        ? 'bg-[#4F46E5] text-white shadow-sm'
                        : 'text-slate-600 dark:text-slate-400 hover:bg-slate-200/70 dark:hover:bg-slate-800'}"
                >
                    Tipos de Producto ({sortedTypes.length})
                </button>
                <button
                    type="button"
                    onclick={() => {
                        activeTab = 'attributes';
                        feedbackError = '';
                    }}
                    class="px-3.5 py-2 rounded-xl transition-all cursor-pointer {activeTab === 'attributes'
                        ? 'bg-[#4F46E5] text-white shadow-sm'
                        : 'text-slate-600 dark:text-slate-400 hover:bg-slate-200/70 dark:hover:bg-slate-800'}"
                >
                    Atributos ({sortedAttributes.length})
                </button>
            </div>

            <!-- Cuerpo scrollable -->
            <div class="p-6 overflow-y-auto space-y-3 flex-1">
                {#if feedbackError}
                    <div class="p-3 rounded-xl bg-rose-50 dark:bg-rose-950/30 border border-rose-200 dark:border-rose-500/35 text-rose-700 dark:text-rose-300 text-xs flex items-start justify-between gap-2">
                        <span>{feedbackError}</span>
                        <button
                            type="button"
                            onclick={() => (feedbackError = '')}
                            class="text-rose-500 hover:text-rose-700 dark:hover:text-rose-200 font-bold leading-none"
                            aria-label="Cerrar alerta"
                        >
                            ×
                        </button>
                    </div>
                {/if}

                <!-- PESTAÑA 1: TIPOS DE PRODUCTO -->
                {#if activeTab === 'types'}
                    {#if sortedTypes.length === 0}
                        <div class="p-8 text-center rounded-2xl bg-slate-50 dark:bg-[#0B0F17] border border-dashed border-slate-200 dark:border-[#26334D] text-xs text-slate-500 dark:text-slate-400">
                            No hay tipos de producto creados aún.
                        </div>
                    {:else}
                        <div class="space-y-2.5">
                            {#each sortedTypes as pt (pt.id)}
                                {@const count = Number(pt.products_count ?? 0)}
                                {@const inUse = count > 0}
                                <div class="p-3.5 rounded-2xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] transition-colors">
                                    {#if editingTypeId === pt.id}
                                        <form onsubmit={saveEditType} class="space-y-3">
                                            <div>
                                                <label
                                                    for="mgr-type-name-{pt.id}"
                                                    class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1"
                                                >
                                                    Nombre del Tipo *
                                                </label>
                                                <input
                                                    id="mgr-type-name-{pt.id}"
                                                    type="text"
                                                    bind:value={editTypeName}
                                                    required
                                                    maxlength="100"
                                                    placeholder="Ej. Camisetas, Calzado..."
                                                    class="w-full bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-xs text-slate-900 dark:text-white focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20"
                                                />
                                                {#if editTypeError}
                                                    <p class="text-[11px] text-rose-600 dark:text-rose-400 mt-1">{editTypeError}</p>
                                                {/if}
                                            </div>
                                            <div class="flex items-center justify-end gap-2">
                                                <button
                                                    type="button"
                                                    onclick={cancelEditType}
                                                    disabled={editTypeLoading}
                                                    class="px-3 py-1.5 rounded-xl bg-white dark:bg-slate-800 hover:bg-slate-100 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 border border-slate-200 dark:border-[#26334D] text-xs font-semibold cursor-pointer"
                                                >
                                                    Cancelar
                                                </button>
                                                <button
                                                    type="submit"
                                                    disabled={editTypeLoading || !editTypeName.trim()}
                                                    class="px-3.5 py-1.5 rounded-xl bg-[#4F46E5] hover:bg-[#4338CA] text-white text-xs font-semibold shadow-sm disabled:opacity-50 cursor-pointer"
                                                >
                                                    {editTypeLoading ? 'Guardando...' : 'Guardar'}
                                                </button>
                                            </div>
                                        </form>
                                    {:else}
                                        <div class="flex items-center justify-between gap-3">
                                            <div class="flex items-center gap-2.5 min-w-0">
                                                <span class="font-bold text-sm text-slate-900 dark:text-white truncate">
                                                    {pt.name}
                                                </span>
                                                <span
                                                    class="px-2 py-0.5 rounded-full text-[10px] font-semibold shrink-0 border {inUse
                                                        ? 'bg-indigo-50 dark:bg-indigo-950/40 text-indigo-700 dark:text-indigo-300 border-indigo-200 dark:border-indigo-800/40'
                                                        : 'bg-slate-100 dark:bg-slate-800 text-slate-500 dark:text-slate-400 border-slate-200 dark:border-slate-700'}"
                                                >
                                                    {formatProductsCount(count)}
                                                </span>
                                            </div>
                                            <div class="flex items-center gap-1.5 shrink-0">
                                                <button
                                                    type="button"
                                                    onclick={() => startEditType(pt)}
                                                    class="px-2.5 py-1.5 rounded-xl bg-white dark:bg-[#151D2C] hover:bg-amber-50 dark:hover:bg-amber-950/30 text-slate-700 dark:text-slate-200 hover:text-amber-700 dark:hover:text-amber-300 border border-slate-200 dark:border-[#26334D] text-xs font-semibold transition-colors cursor-pointer"
                                                    title="Editar tipo de producto"
                                                >
                                                    ✏️ Editar
                                                </button>
                                                <button
                                                    type="button"
                                                    disabled={inUse}
                                                    onclick={() => requestDelete('type', pt)}
                                                    class="px-2.5 py-1.5 rounded-xl text-xs font-semibold border transition-colors {inUse
                                                        ? 'bg-slate-100 dark:bg-slate-800/60 text-slate-400 dark:text-slate-600 border-slate-200 dark:border-slate-800 cursor-not-allowed opacity-60'
                                                        : 'bg-white dark:bg-[#151D2C] hover:bg-rose-50 dark:hover:bg-rose-950/30 text-rose-600 dark:text-rose-400 border-slate-200 dark:border-[#26334D] hover:border-rose-300 dark:hover:border-rose-500/40 cursor-pointer'}"
                                                    title={inUse ? `En uso por ${formatProductsCount(count)}` : 'Eliminar tipo de producto'}
                                                >
                                                    🗑️
                                                </button>
                                            </div>
                                        </div>
                                    {/if}
                                </div>
                            {/each}
                        </div>
                    {/if}

                <!-- PESTAÑA 2: ATRIBUTOS (OPCIONES ORTOGONALES) -->
                {:else}
                    {#if sortedAttributes.length === 0}
                        <div class="p-8 text-center rounded-2xl bg-slate-50 dark:bg-[#0B0F17] border border-dashed border-slate-200 dark:border-[#26334D] text-xs text-slate-500 dark:text-slate-400">
                            No hay atributos ortogonales creados aún.
                        </div>
                    {:else}
                        <div class="space-y-3">
                            {#each sortedAttributes as attr (attr.id)}
                                {@const usageCount = getAttributeUsageCount(attr)}
                                {@const attrInUse = usageCount > 0}
                                <div class="p-4 rounded-2xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] space-y-3">
                                    {#if editingAttrId === attr.id}
                                        <form onsubmit={saveEditAttribute} class="space-y-3.5">
                                            <div>
                                                <label
                                                    for="mgr-attr-name-{attr.id}"
                                                    class="block text-xs font-semibold text-slate-700 dark:text-slate-300 mb-1"
                                                >
                                                    Nombre del Atributo *
                                                </label>
                                                <input
                                                    id="mgr-attr-name-{attr.id}"
                                                    type="text"
                                                    bind:value={editAttrName}
                                                    required
                                                    maxlength="100"
                                                    placeholder="Ej. Talla, Color, Material..."
                                                    class="w-full bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-xs text-slate-900 dark:text-white focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20"
                                                />
                                            </div>

                                            <div class="space-y-2">
                                                <div class="flex items-center justify-between">
                                                    <span class="text-xs font-semibold text-slate-700 dark:text-slate-300">
                                                        Opciones / Valores ({editAttrOptions.length})
                                                    </span>
                                                    <button
                                                        type="button"
                                                        onclick={addDraftOptionRow}
                                                        class="px-2.5 py-1 rounded-lg bg-indigo-50 dark:bg-indigo-950/40 hover:bg-indigo-100 dark:hover:bg-indigo-900/50 text-[#4F46E5] dark:text-[#06B6D4] border border-indigo-200 dark:border-indigo-800/40 text-[11px] font-bold transition-colors cursor-pointer"
                                                    >
                                                        + Agregar opción
                                                    </button>
                                                </div>

                                                {#if editAttrOptions.length === 0}
                                                    <p class="text-[11px] text-slate-400 dark:text-slate-500 italic py-1">
                                                        Sin opciones. Haz clic en "+ Agregar opción" para añadir valores.
                                                    </p>
                                                {:else}
                                                    <div class="space-y-2 max-h-56 overflow-y-auto pr-1">
                                                        {#each editAttrOptions as optRow, idx}
                                                            {@const optInUse = Number(optRow.variants_count ?? 0) > 0}
                                                            <div class="grid grid-cols-12 gap-2 items-end p-2.5 rounded-xl bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D]">
                                                                <div class="col-span-6">
                                                                    <label
                                                                        for="mgr-opt-val-{attr.id}-{idx}"
                                                                        class="block text-[10px] font-semibold text-slate-600 dark:text-slate-400 mb-1"
                                                                    >
                                                                        Valor de la opción *
                                                                    </label>
                                                                    <input
                                                                        id="mgr-opt-val-{attr.id}-{idx}"
                                                                        type="text"
                                                                        bind:value={optRow.value}
                                                                        required
                                                                        maxlength="100"
                                                                        placeholder="Ej. S, M, Azul..."
                                                                        class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-lg px-2.5 py-1.5 text-xs text-slate-900 dark:text-white focus:outline-none focus:border-[#4F46E5]"
                                                                    />
                                                                </div>
                                                                <div class="col-span-4">
                                                                    <label
                                                                        for="mgr-opt-sku-{attr.id}-{idx}"
                                                                        class="block text-[10px] font-semibold text-slate-600 dark:text-slate-400 mb-1"
                                                                    >
                                                                        Sufijo SKU
                                                                    </label>
                                                                    <input
                                                                        id="mgr-opt-sku-{attr.id}-{idx}"
                                                                        type="text"
                                                                        bind:value={optRow.sku_suffix}
                                                                        maxlength="20"
                                                                        placeholder="Auto"
                                                                        class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-lg px-2.5 py-1.5 text-xs font-mono uppercase text-slate-700 dark:text-slate-200 focus:outline-none focus:border-[#4F46E5]"
                                                                    />
                                                                </div>
                                                                <div class="col-span-2 flex justify-end">
                                                                    <button
                                                                        type="button"
                                                                        disabled={optInUse}
                                                                        onclick={() => removeDraftOptionRow(idx)}
                                                                        class="px-2 py-1.5 rounded-lg text-xs font-bold border transition-colors {optInUse
                                                                            ? 'bg-slate-100 dark:bg-slate-800 text-slate-400 dark:text-slate-600 border-slate-200 dark:border-slate-700 cursor-not-allowed opacity-60'
                                                                            : 'bg-rose-50 dark:bg-rose-950/30 hover:bg-rose-100 dark:hover:bg-rose-900/50 text-rose-600 dark:text-rose-400 border-rose-200 dark:border-rose-900/40 cursor-pointer'}"
                                                                        title={optInUse ? 'Opción en uso por variantes existentes' : 'Quitar opción'}
                                                                        aria-label={optInUse ? 'Opción en uso' : 'Quitar opción'}
                                                                    >
                                                                        {optInUse ? '🔒' : '✕'}
                                                                    </button>
                                                                </div>
                                                            </div>
                                                        {/each}
                                                    </div>
                                                {/if}
                                            </div>

                                            {#if editAttrError}
                                                <div class="p-2.5 rounded-xl bg-rose-50 dark:bg-rose-950/30 border border-rose-200 dark:border-rose-500/35 text-xs text-rose-600 dark:text-rose-400">
                                                    {editAttrError}
                                                </div>
                                            {/if}

                                            <div class="flex items-center justify-end gap-2 pt-2 border-t border-slate-200 dark:border-[#26334D]">
                                                <button
                                                    type="button"
                                                    onclick={cancelEditAttribute}
                                                    disabled={editAttrLoading}
                                                    class="px-3 py-1.5 rounded-xl bg-white dark:bg-slate-800 hover:bg-slate-100 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 border border-slate-200 dark:border-[#26334D] text-xs font-semibold cursor-pointer"
                                                >
                                                    Cancelar
                                                </button>
                                                <button
                                                    type="submit"
                                                    disabled={editAttrLoading || !editAttrName.trim()}
                                                    class="px-3.5 py-1.5 rounded-xl bg-[#4F46E5] hover:bg-[#4338CA] text-white text-xs font-semibold shadow-sm disabled:opacity-50 cursor-pointer"
                                                >
                                                    {editAttrLoading ? 'Guardando...' : 'Guardar Cambios'}
                                                </button>
                                            </div>
                                        </form>
                                    {:else}
                                        <div class="flex items-start justify-between gap-3">
                                            <div class="space-y-1.5 min-w-0">
                                                <div class="flex flex-wrap items-center gap-2">
                                                    <span class="font-bold text-sm text-slate-900 dark:text-white">
                                                        {attr.name}
                                                    </span>
                                                    <span
                                                        class="px-2 py-0.5 rounded-full text-[10px] font-semibold border {attrInUse
                                                            ? 'bg-indigo-50 dark:bg-indigo-950/40 text-indigo-700 dark:text-indigo-300 border-indigo-200 dark:border-indigo-800/40'
                                                            : 'bg-slate-100 dark:bg-slate-800 text-slate-500 dark:text-slate-400 border-slate-200 dark:border-slate-700'}"
                                                    >
                                                        {formatProductsCount(usageCount)}
                                                    </span>
                                                </div>
                                                <div class="flex flex-wrap gap-1.5">
                                                    {#each attr.options ?? [] as opt (opt.id)}
                                                        <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] text-[11px] text-slate-700 dark:text-slate-300 font-medium">
                                                            <span>{opt.value}</span>
                                                            {#if opt.sku_suffix}
                                                                <span class="text-[9px] font-mono text-slate-400 dark:text-slate-500">({opt.sku_suffix})</span>
                                                            {/if}
                                                        </span>
                                                    {:else}
                                                        <span class="text-[11px] text-slate-400 dark:text-slate-500 italic">
                                                            Sin opciones registradas
                                                        </span>
                                                    {/each}
                                                </div>
                                            </div>
                                            <div class="flex items-center gap-1.5 shrink-0">
                                                <button
                                                    type="button"
                                                    onclick={() => startEditAttribute(attr)}
                                                    class="px-2.5 py-1.5 rounded-xl bg-white dark:bg-[#151D2C] hover:bg-amber-50 dark:hover:bg-amber-950/30 text-slate-700 dark:text-slate-200 hover:text-amber-700 dark:hover:text-amber-300 border border-slate-200 dark:border-[#26334D] text-xs font-semibold transition-colors cursor-pointer"
                                                    title="Editar atributo y opciones"
                                                >
                                                    ✏️ Editar
                                                </button>
                                                <button
                                                    type="button"
                                                    disabled={attrInUse}
                                                    onclick={() => requestDelete('attribute', attr)}
                                                    class="px-2.5 py-1.5 rounded-xl text-xs font-semibold border transition-colors {attrInUse
                                                        ? 'bg-slate-100 dark:bg-slate-800/60 text-slate-400 dark:text-slate-600 border-slate-200 dark:border-slate-800 cursor-not-allowed opacity-60'
                                                        : 'bg-white dark:bg-[#151D2C] hover:bg-rose-50 dark:hover:bg-rose-950/30 text-rose-600 dark:text-rose-400 border-slate-200 dark:border-[#26334D] hover:border-rose-300 dark:hover:border-rose-500/40 cursor-pointer'}"
                                                    title={attrInUse ? `En uso por ${formatProductsCount(usageCount)}` : 'Eliminar atributo'}
                                                >
                                                    🗑️
                                                </button>
                                            </div>
                                        </div>
                                    {/if}
                                </div>
                            {/each}
                        </div>
                    {/if}
                {/if}
            </div>

            <!-- Pie del Modal -->
            <div class="px-6 py-3.5 border-t border-slate-200 dark:border-[#26334D] flex items-center justify-end shrink-0 bg-slate-50/50 dark:bg-[#0B0F17]/40">
                <button
                    type="button"
                    onclick={closeModal}
                    class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-200 border border-slate-200 dark:border-[#26334D] text-xs font-semibold transition-colors cursor-pointer"
                >
                    Cerrar
                </button>
            </div>
        </div>
    </div>
{/if}

<!-- MODAL PROPIO DE CONFIRMACIÓN DE ELIMINACIÓN (SIN WINDOW.CONFIRM) -->
{#if confirmTarget}
    <div
        class="fixed inset-0 z-[70] bg-slate-900/70 dark:bg-slate-950/85 backdrop-blur-xs flex items-center justify-center p-4"
        role="alertdialog"
        aria-modal="true"
        aria-labelledby="confirm-taxonomy-delete-title"
    >
        <div class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-2xl shadow-2xl max-w-md w-full p-6 space-y-4">
            <div class="flex items-start gap-3">
                <div class="w-10 h-10 rounded-xl bg-rose-500/15 border border-rose-500/30 text-rose-600 dark:text-rose-400 flex items-center justify-center text-lg shrink-0">
                    🗑️
                </div>
                <div class="min-w-0">
                    <h4 id="confirm-taxonomy-delete-title" class="text-base font-bold text-slate-900 dark:text-white">
                        {confirmTarget.kind === 'type' ? 'Eliminar Tipo de Producto' : 'Eliminar Atributo'}
                    </h4>
                    <p class="text-xs text-slate-600 dark:text-slate-300 mt-1">
                        ¿Estás seguro de eliminar permanentemente <strong class="text-slate-900 dark:text-white">"{confirmTarget.item?.name}"</strong>?
                        {#if confirmTarget.kind === 'attribute'}
                            También se eliminarán sus opciones no utilizadas.
                        {/if}
                    </p>
                </div>
            </div>

            <div class="flex items-center justify-end gap-2.5 pt-2 border-t border-slate-100 dark:border-[#26334D]">
                <button
                    type="button"
                    onclick={() => {
                        if (!deleteLoading) confirmTarget = null;
                    }}
                    disabled={deleteLoading}
                    class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 dark:bg-[#0B0F17] dark:hover:bg-slate-800 text-slate-700 dark:text-slate-300 border border-slate-200 dark:border-[#26334D] text-xs font-semibold transition-colors cursor-pointer"
                >
                    Cancelar
                </button>
                <button
                    type="button"
                    onclick={executeDelete}
                    disabled={deleteLoading}
                    class="px-4 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold shadow-xs transition-colors disabled:opacity-50 cursor-pointer"
                >
                    {deleteLoading ? 'Eliminando...' : 'Sí, eliminar'}
                </button>
            </div>
        </div>
    </div>
{/if}
