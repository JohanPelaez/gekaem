<script>
    import { untrack } from 'svelte';
    import { router, page } from '@inertiajs/svelte';
    import BarcodeViewer from './BarcodeViewer.svelte';
    import CurrencyInput from './CurrencyInput.svelte';
    import QuickCreateModal from './QuickCreateModal.svelte';
    import AddonPurchaseModal from './AddonPurchaseModal.svelte';
    import CatalogTaxonomyManagerModal from './CatalogTaxonomyManagerModal.svelte';
    import { csrfFetch } from '../Utils/csrfFetch.js';
    import { canViewPrices } from '../Utils/permissions.js';
    import {
        BARCODE_FORMATS,
        generateSequentialBarcode,
        validateBarcodeForFormat,
        downloadBarcodeAsPng,
    } from '../Utils/barcodeHelper.js';

    /**
     * ProductFormModal Component (Svelte 5 Runes)
     * Reusable full-featured modal for creating and editing products with barcode generator,
     * BOM raw material recipe, orthogonal variant axes, and quick creation in context.
     */
    let {
        isOpen = $bindable(false),
        product = null,
        productTypes = [],
        workflows = [],
        rawMaterials = [],
        orthogonalAttributes = [],
        attributes = [],
        unitsOfMeasure = [],
        asyncMode = false,
        errors = {},
        onSuccess = () => {},
        onClose = () => {},
        onTypeUpdated = () => {},
        onTypeDeleted = () => {},
        onAttributeUpdated = () => {},
        onAttributeDeleted = () => {},
        onNotify = null,
    } = $props();

    let authUser = $derived(page.props.auth?.user);
    let hasFinancialAccess = $derived(canViewPrices(authUser));
    let pageErrors = $derived(page.props.errors || {});
    let formErrors = $derived(errors && Object.keys(errors).length > 0 ? errors : pageErrors);

    // Listas locales sincronizadas para permitir creación rápida en contexto sin resetear
    let localProductTypes = $state([]);
    let localWorkflows = $state([]);
    let localRawMaterials = $state([]);
    let localAttributes = $state([]);

    $effect(() => {
        const incomingTypes = productTypes;
        untrack(() => {
            localProductTypes = [...(incomingTypes || [])];
        });
    });
    $effect(() => {
        const incomingWfs = workflows;
        untrack(() => {
            localWorkflows = [...(incomingWfs || [])];
            if (!productForm.workflow_id && localWorkflows.length > 0) {
                productForm.workflow_id = localWorkflows[0].id;
            }
        });
    });
    $effect(() => {
        const incomingMats = rawMaterials;
        untrack(() => {
            localRawMaterials = [...(incomingMats || [])];
        });
    });
    $effect(() => {
        const incomingAttrs = (Array.isArray(orthogonalAttributes) && orthogonalAttributes.length > 0)
            ? orthogonalAttributes
            : (Array.isArray(attributes) ? attributes : []);
        untrack(() => {
            localAttributes = [...incomingAttrs];
        });
    });

    // Listas ordenadas alfabéticamente (A-Z)
    let sortedRawMaterials = $derived(
        localRawMaterials.toSorted((a, b) => (a.name || '').localeCompare(b.name || '', 'es'))
    );
    let sortedUnitsOfMeasure = $derived(
        unitsOfMeasure.toSorted((a, b) => {
            const nameA = typeof a === 'object' && a !== null ? (a.name || '') : String(a || '');
            const nameB = typeof b === 'object' && b !== null ? (b.name || '') : String(b || '');
            return nameA.localeCompare(nameB, 'es');
        })
    );
    let sortedWorkflows = $derived(
        localWorkflows.toSorted((a, b) => (a.name || '').localeCompare(b.name || '', 'es'))
    );

    // Formulario principal de Producto en Svelte 5 Rune
    let productForm = $state({
        name: '',
        product_type_id: '',
        workflow_id: '',
        barcode: '',
        barcode_format: 'CODE128',
        time_value: 45,
        production_time_unit: 'minutes',
        buffer_percentage: 20,
        base_price: 0,
        is_active: true,
        materials: [],
        // Cada elemento: { attribute_id, sort_order, is_required, options: [{ option_id, price_adjustment }] }
        attribute_configs: [],
    });

    let attrSelectorId = $state('');

    let availableAttributesToAdd = $derived.by(() => {
        const assignedIds = new Set(productForm.attribute_configs.map((c) => Number(c.attribute_id)));
        return localAttributes.filter((a) => !assignedIds.has(Number(a.id)));
    });

    let currentFormatObj = $derived(
        BARCODE_FORMATS.find((f) => f.value === productForm.barcode_format) || BARCODE_FORMATS[0]
    );

    let barcodeValidation = $derived(
        productForm.barcode
            ? validateBarcodeForFormat(productForm.barcode, productForm.barcode_format)
            : { valid: false, message: '' }
    );

    let prevIsOpen = false;
    let prevProduct = null;

    // Sincronización al abrir el modal para creación o edición
    $effect(() => {
        const currentlyOpen = isOpen;
        const currentProd = product;

        if (currentlyOpen && (!prevIsOpen || currentProd !== prevProduct)) {
            prevIsOpen = currentlyOpen;
            prevProduct = currentProd;

            untrack(() => {
                if (currentProd) {
                    productForm.name = currentProd.name ?? '';
                    productForm.product_type_id = currentProd.product_type_id ?? '';
                    productForm.workflow_id = currentProd.workflow_id ?? (localWorkflows[0]?.id ?? '');
                    productForm.barcode = currentProd.barcode ?? '';
                    productForm.barcode_format = currentProd.barcode_format || (currentProd.barcode && /^\d{13}$/.test(currentProd.barcode) ? 'EAN13' : 'CODE128');
                    productForm.production_time_unit = currentProd.production_time_unit ?? 'minutes';

                    const unit = currentProd.production_time_unit ?? 'minutes';
                    const mins = currentProd.base_production_minutes ?? 0;
                    if (unit === 'days') {
                        productForm.time_value = Number((mins / 480).toFixed(2));
                    } else if (unit === 'hours') {
                        productForm.time_value = Number((mins / 60).toFixed(2));
                    } else {
                        productForm.time_value = mins;
                    }

                    productForm.buffer_percentage = currentProd.buffer_percentage ?? 20;
                    productForm.base_price = Number(currentProd.base_price ?? 0);
                    productForm.is_active = Boolean(currentProd.is_active);

                    // Cargar receta BOM
                    const reqs = currentProd.material_requirements || currentProd.materialRequirements || [];
                    productForm.materials = reqs.map((m) => ({
                        raw_material_id: m.raw_material_id,
                        quantity_required: Number(m.quantity_required),
                        waste_percent: Number(m.waste_percent ?? 0),
                    }));

                    // Cargar atributos configurados del producto base
                    const configured = currentProd.configured_attributes || currentProd.configuredAttributes || [];
                    productForm.attribute_configs = configured.map((cfg, idx) => ({
                        attribute_id: Number(cfg.id ?? cfg.attribute_id),
                        sort_order: Number(cfg.sort_order ?? idx),
                        is_required: cfg.is_required !== undefined ? Boolean(cfg.is_required) : true,
                        options: (cfg.enabled_options || cfg.options || []).map((opt) => ({
                            option_id: Number(opt.id ?? opt.option_id),
                            price_adjustment: Number(opt.price_adjustment ?? 0),
                        })),
                    }));
                    attrSelectorId = '';
                } else {
                    resetProductForm();
                }
            });
        } else if (!currentlyOpen) {
            prevIsOpen = false;
            prevProduct = null;
        }
    });

    function resetProductForm() {
        productForm.name = '';
        productForm.product_type_id = localProductTypes[0]?.id ?? '';
        productForm.workflow_id = localWorkflows[0]?.id ?? '';
        productForm.barcode = '';
        productForm.barcode_format = 'CODE128';
        productForm.time_value = 45;
        productForm.production_time_unit = 'minutes';
        productForm.buffer_percentage = 20;
        productForm.base_price = 0;
        productForm.is_active = true;
        productForm.materials = [];
        productForm.attribute_configs = [];
        attrSelectorId = '';
    }

    function generateConsecutiveBarcode() {
        const nextSeq = Math.floor(100000 + Math.random() * 900000);
        productForm.barcode = generateSequentialBarcode(
            productForm.barcode_format || 'CODE128',
            nextSeq,
            1
        );
    }

    // Modal de gestión de Tipos y Atributos en contexto (sin perder datos del formulario)
    let taxonomyManagerOpen = $state(false);
    let taxonomyManagerTab = $state('types');
    let localToast = $state(null);
    let localToastTimer = null;

    function openTaxonomyManager(tab = 'types') {
        taxonomyManagerTab = tab;
        taxonomyManagerOpen = true;
    }

    function emitNotify(type, message) {
        if (typeof onNotify === 'function') {
            onNotify(type, message);
            return;
        }
        localToast = { type, message };
        clearTimeout(localToastTimer);
        localToastTimer = setTimeout(() => {
            localToast = null;
        }, 3800);
    }

    function handleManagerTypeUpdated(updatedType, msg) {
        localProductTypes = localProductTypes.map((pt) =>
            Number(pt.id) === Number(updatedType.id) ? { ...pt, ...updatedType } : pt
        );
        onTypeUpdated(updatedType, msg);
    }

    function handleManagerTypeDeleted(deletedId, msg) {
        localProductTypes = localProductTypes.filter((pt) => Number(pt.id) !== Number(deletedId));
        if (Number(productForm.product_type_id) === Number(deletedId)) {
            productForm.product_type_id = '';
        }
        onTypeDeleted(deletedId, msg);
    }

    function handleManagerAttributeUpdated(updatedAttr, msg) {
        localAttributes = localAttributes.map((a) =>
            Number(a.id) === Number(updatedAttr.id) ? { ...a, ...updatedAttr } : a
        );
        const validIds = new Set((updatedAttr.options || []).map((o) => Number(o.id)));
        productForm.attribute_configs = productForm.attribute_configs.map((cfg) => {
            if (Number(cfg.attribute_id) !== Number(updatedAttr.id)) return cfg;
            return {
                ...cfg,
                options: (cfg.options || []).filter((o) => validIds.has(Number(o.option_id))),
            };
        });
        onAttributeUpdated(updatedAttr, msg);
    }

    function handleManagerAttributeDeleted(deletedId, msg) {
        localAttributes = localAttributes.filter((a) => Number(a.id) !== Number(deletedId));
        productForm.attribute_configs = productForm.attribute_configs.filter(
            (cfg) => Number(cfg.attribute_id) !== Number(deletedId)
        );
        onAttributeDeleted(deletedId, msg);
    }

    // Modal secundario de Quick Create en contexto
    let quickModalOpen = $state(false);
    let quickModalType = $state('product-type');
    let quickTargetBOMIndex = $state(null);

    // Control de cupo para creación rápida de Flujo de Trabajo
    let localPlanQuotas = $state(null);
    $effect(() => {
        const incomingQuotas = page.props.planQuotas;
        untrack(() => {
            if (incomingQuotas) {
                localPlanQuotas = incomingQuotas;
            }
        });
    });
    let activePlanQuotas = $derived(localPlanQuotas ?? page.props.planQuotas ?? null);
    let addonModalOpen = $state(false);

    function openQuickCreate(type, targetIdx = null) {
        if (type === 'workflow' && activePlanQuotas && !activePlanQuotas.quotas?.workflow?.can_add) {
            addonModalOpen = true;
            return;
        }
        quickModalType = type;
        quickTargetBOMIndex = targetIdx;
        quickModalOpen = true;
    }

    function handleQuickLimitReached(addonType) {
        if (addonType === 'workflow') {
            addonModalOpen = true;
        }
    }

    function handleWorkflowAddonPurchased(data) {
        if (data?.planQuotas) {
            localPlanQuotas = data.planQuotas;
        }
        addonModalOpen = false;
        quickModalType = 'workflow';
        quickModalOpen = true;
    }

    function handleQuickSuccess(created) {
        if (quickModalType === 'product-type') {
            localProductTypes = [...localProductTypes, created];
            productForm.product_type_id = created.id;
        } else if (quickModalType === 'workflow') {
            localWorkflows = [...localWorkflows, created];
            productForm.workflow_id = created.id;
        } else if (quickModalType === 'raw-material') {
            localRawMaterials = [...localRawMaterials, created];
            if (quickTargetBOMIndex !== null && productForm.materials[quickTargetBOMIndex]) {
                productForm.materials[quickTargetBOMIndex].raw_material_id = created.id;
            } else {
                productForm.materials = [
                    ...productForm.materials,
                    {
                        raw_material_id: created.id,
                        quantity_required: 1,
                        waste_percent: 0,
                    },
                ];
            }
            quickTargetBOMIndex = null;
        } else if (quickModalType === 'attribute') {
            localAttributes = [...localAttributes, created];
            addAttributeConfigToProduct(created.id, created.options || []);
        }
    }

    // Estado para agregar opciones inline a atributos
    let activeAddOptionAttrId = $state(null);
    let newOptionValue = $state('');
    let optionInlineLoading = $state(false);

    async function handleSaveOptionInline(attr) {
        if (!newOptionValue.trim()) return;
        optionInlineLoading = true;
        try {
            const rawOptions = newOptionValue.split(',').map((opt) => opt.trim()).filter(Boolean);
            if (rawOptions.length === 0) return;

            for (const val of rawOptions) {
                const res = await csrfFetch(`/quick/attributes/${attr.id}/options`, {
                    method: 'POST',
                    body: JSON.stringify({ value: val }),
                });
                const created = await res.json().catch(() => ({}));
                if (res.ok && created.id) {
                    localAttributes = localAttributes.map((a) => {
                        if (a.id === attr.id) {
                            return {
                                ...a,
                                options: [...(a.options || []), created],
                            };
                        }
                        return a;
                    });
                    productForm.attribute_configs = productForm.attribute_configs.map((cfg) => {
                        if (Number(cfg.attribute_id) !== Number(attr.id)) return cfg;
                        const exists = (cfg.options || []).some((o) => Number(o.option_id) === Number(created.id));
                        if (exists) return cfg;
                        return {
                            ...cfg,
                            options: [...(cfg.options || []), { option_id: Number(created.id), price_adjustment: 0 }],
                        };
                    });
                }
            }
            newOptionValue = '';
            activeAddOptionAttrId = null;
        } catch (e) {
            console.error('Error creating inline option:', e);
        } finally {
            optionInlineLoading = false;
        }
    }

    let showEditTypeModal = $state(false);
    let editTypeName = $state('');
    let editingTypeId = $state(null);
    let editTypeErrorMessage = $state('');
    let editTypeProcessing = $state(false);

    function handleEditSelectedProductType() {
        const currentType = localProductTypes.find((pt) => Number(pt.id) === Number(productForm.product_type_id));
        if (!currentType) return;
        editingTypeId = currentType.id;
        editTypeName = currentType.name;
        editTypeErrorMessage = '';
        showEditTypeModal = true;
    }

    async function handleSaveEditedProductType() {
        if (!editTypeName.trim() || !editingTypeId) return;
        editTypeProcessing = true;
        editTypeErrorMessage = '';

        try {
            const res = await csrfFetch(`/product-types/${editingTypeId}`, {
                method: 'PUT',
                body: JSON.stringify({ name: editTypeName.trim() }),
            });
            const data = await res.json().catch(() => ({}));
            const updatedType = data.product_type || (data.id ? data : null);
            if (res.ok && updatedType?.id) {
                const msg = data.message || 'Tipo de producto actualizado.';
                handleManagerTypeUpdated(updatedType, msg);
                emitNotify('success', msg);
                showEditTypeModal = false;
                editingTypeId = null;
                editTypeName = '';
            } else {
                editTypeErrorMessage = data.message || 'Error al actualizar el tipo de producto.';
            }
        } catch (e) {
            console.error('Error updating product type:', e);
            editTypeErrorMessage = 'Error al actualizar el tipo de producto.';
        } finally {
            editTypeProcessing = false;
        }
    }

    function addAttributeConfigToProduct(attrIdToAdd, explicitOptions = null) {
        const numericId = Number(attrIdToAdd);
        if (!numericId) return;
        if (productForm.attribute_configs.some((c) => Number(c.attribute_id) === numericId)) {
            attrSelectorId = '';
            return;
        }
        const attrObj = localAttributes.find((a) => Number(a.id) === numericId);
        const opts = explicitOptions ?? (attrObj?.options || []);
        productForm.attribute_configs = [
            ...productForm.attribute_configs,
            {
                attribute_id: numericId,
                sort_order: productForm.attribute_configs.length,
                is_required: true,
                options: opts.map((o) => ({
                    option_id: Number(o.id),
                    price_adjustment: 0,
                })),
            },
        ];
        attrSelectorId = '';
    }

    function removeAttributeConfigFromProduct(attrId) {
        productForm.attribute_configs = productForm.attribute_configs
            .filter((c) => Number(c.attribute_id) !== Number(attrId))
            .map((c, idx) => ({ ...c, sort_order: idx }));
    }

    function toggleAttributeOption(attrId, optionId) {
        const numAttrId = Number(attrId);
        const numOptId = Number(optionId);
        productForm.attribute_configs = productForm.attribute_configs.map((cfg) => {
            if (Number(cfg.attribute_id) !== numAttrId) return cfg;
            const exists = (cfg.options || []).some((o) => Number(o.option_id) === numOptId);
            if (exists) {
                return {
                    ...cfg,
                    options: cfg.options.filter((o) => Number(o.option_id) !== numOptId),
                };
            }
            return {
                ...cfg,
                options: [...(cfg.options || []), { option_id: numOptId, price_adjustment: 0 }],
            };
        });
    }

    function selectAllOptionsForAttribute(attr) {
        const numAttrId = Number(attr.id);
        const allOptions = attr.options || [];
        productForm.attribute_configs = productForm.attribute_configs.map((cfg) => {
            if (Number(cfg.attribute_id) !== numAttrId) return cfg;
            const existingMap = new Map((cfg.options || []).map((o) => [Number(o.option_id), Number(o.price_adjustment ?? 0)]));
            const allSelected = allOptions.length > 0 && allOptions.every((o) => existingMap.has(Number(o.id)));
            if (allSelected) {
                return { ...cfg, options: [] };
            }
            return {
                ...cfg,
                options: allOptions.map((o) => ({
                    option_id: Number(o.id),
                    price_adjustment: existingMap.get(Number(o.id)) ?? 0,
                })),
            };
        });
    }

    function updateOptionPriceAdjustment(attrId, optionId, rawVal) {
        const numAttrId = Number(attrId);
        const numOptId = Number(optionId);
        const parsed = rawVal === '' || rawVal === null || rawVal === undefined ? 0 : Math.round(Number(rawVal) || 0);
        productForm.attribute_configs = productForm.attribute_configs.map((cfg) => {
            if (Number(cfg.attribute_id) !== numAttrId) return cfg;
            return {
                ...cfg,
                options: (cfg.options || []).map((o) =>
                    Number(o.option_id) === numOptId ? { ...o, price_adjustment: parsed } : o
                ),
            };
        });
    }

    function getAttributeDefinition(attrId) {
        return localAttributes.find((a) => Number(a.id) === Number(attrId)) || null;
    }

    function addMaterialRow() {
        if (sortedRawMaterials.length === 0) {
            openQuickCreate('raw-material');
            return;
        }
        productForm.materials = [
            ...productForm.materials,
            {
                raw_material_id: sortedRawMaterials[0].id,
                quantity_required: 1,
                waste_percent: 0,
            },
        ];
    }

    function removeMaterialRow(index) {
        productForm.materials = productForm.materials.filter((_, i) => i !== index);
    }

    let processing = $state(false);

    async function handleSubmit(e) {
        e.preventDefault();
        processing = true;

        const payload = {
            name: productForm.name?.trim(),
            product_type_id: productForm.product_type_id ? Number(productForm.product_type_id) : null,
            workflow_id: Number(productForm.workflow_id),
            barcode: productForm.barcode?.trim() || null,
            barcode_format: productForm.barcode_format || 'CODE128',
            time_value: Number(productForm.time_value || 0),
            production_time_unit: productForm.production_time_unit || 'minutes',
            buffer_percentage: Number(productForm.buffer_percentage || 0),
            base_price: Number(productForm.base_price || 0),
            is_active: Boolean(productForm.is_active),
            materials: productForm.materials,
            attribute_configs: productForm.attribute_configs
                .filter((cfg) => (cfg.options || []).length > 0)
                .map((cfg, idx) => ({
                    attribute_id: Number(cfg.attribute_id),
                    sort_order: idx,
                    is_required: Boolean(cfg.is_required ?? true),
                    options: (cfg.options || []).map((opt) => ({
                        option_id: Number(opt.option_id),
                        price_adjustment: Math.round(Number(opt.price_adjustment ?? 0)),
                    })),
                })),
        };

        if (asyncMode) {
            try {
                const res = await csrfFetch('/products', {
                    method: 'POST',
                    body: JSON.stringify(payload),
                });
                if (res.ok) {
                    const data = await res.json();
                    const createdProduct = data.product;
                    isOpen = false;
                    resetProductForm();
                    onSuccess(createdProduct);
                } else {
                    const errData = await res.json().catch(() => ({}));
                    emitNotify('error', errData.message || 'Error al guardar el producto.');
                }
            } catch (err) {
                console.error('Error saving product in async mode:', err);
                emitNotify('error', 'Error de conexión al guardar el producto.');
            } finally {
                processing = false;
            }
            return;
        }

        // Modo estándar con Inertia (Products/Index)
        if (product?.id) {
            router.patch(`/products/${product.id}`, payload, {
                preserveScroll: true,
                onStart: () => { processing = true; },
                onFinish: () => { processing = false; },
                onSuccess: () => {
                    isOpen = false;
                    resetProductForm();
                    onSuccess(payload);
                },
            });
        } else {
            router.post('/products', payload, {
                preserveScroll: true,
                onStart: () => { processing = true; },
                onFinish: () => { processing = false; },
                onSuccess: () => {
                    isOpen = false;
                    resetProductForm();
                    onSuccess(payload);
                },
            });
        }
    }

    function handleClose() {
        isOpen = false;
        onClose();
    }
</script>

{#if isOpen}
    <div class="fixed inset-0 z-50 bg-slate-900/60 dark:bg-slate-950/80 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-3xl max-w-3xl w-full p-6 shadow-2xl space-y-4 max-h-[92vh] overflow-y-auto text-slate-900 dark:text-slate-100 animate-in fade-in zoom-in-95 duration-100">
            <div class="flex items-center justify-between border-b border-slate-200 dark:border-[#26334D] pb-3">
                <div>
                    <h3 class="text-base font-bold text-slate-900 dark:text-white">
                        {product ? `Editar Producto Base: ${product.name}` : 'Crear Producto Base'}
                    </h3>
                    <p class="text-[11px] text-[#64748B] dark:text-slate-400">
                        Configura el producto base, tiempos, código de barras, insumos BOM y los atributos disponibles al crear pedidos.
                    </p>
                </div>
                <button type="button" onclick={handleClose} class="text-slate-400 hover:text-slate-600 dark:hover:text-white">✕</button>
            </div>

            <form onsubmit={handleSubmit} class="space-y-4 text-xs">
                <!-- DATOS BASE -->
                <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div class="sm:col-span-2">
                        <label for="pf-name" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Nombre del Producto *</label>
                        <input
                            id="pf-name"
                            type="text"
                            bind:value={productForm.name}
                            placeholder="Ej. Chaqueta Cortavientos Premium"
                            required
                            class="w-full bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5] text-xs"
                        />
                    </div>
                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <label for="pf-type" class="font-semibold text-slate-700 dark:text-slate-300">Tipo de Producto</label>
                            <div class="flex items-center gap-1.5">
                                <button
                                    type="button"
                                    onclick={() => openTaxonomyManager('types')}
                                    class="text-[10px] text-slate-500 dark:text-slate-400 hover:text-[#4F46E5] dark:hover:text-[#06B6D4] hover:underline font-bold"
                                    title="Editar o eliminar tipos de producto"
                                >
                                    ✏️ Gestionar
                                </button>
                                <button
                                    type="button"
                                    onclick={() => openQuickCreate('product-type')}
                                    class="text-[10px] text-[#4F46E5] dark:text-[#06B6D4] hover:underline font-bold"
                                >
                                    + Nuevo
                                </button>
                            </div>
                        </div>
                        <select
                            id="pf-type"
                            bind:value={productForm.product_type_id}
                            class="w-full bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white focus:outline-none focus:border-[#4F46E5] text-xs"
                        >
                            <option value="">(Ninguno)</option>
                            {#each localProductTypes as pt}
                                <option value={pt.id}>{pt.name}</option>
                            {/each}
                        </select>
                    </div>
                </div>

                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <label for="pf-workflow" class="font-semibold text-slate-700 dark:text-slate-300">Flujo Kanban Asignado *</label>
                            <button
                                type="button"
                                onclick={() => openQuickCreate('workflow')}
                                class="text-[10px] text-[#4F46E5] dark:text-[#06B6D4] hover:underline font-bold"
                            >
                                + Nuevo
                            </button>
                        </div>
                        <select
                            id="pf-workflow"
                            bind:value={productForm.workflow_id}
                            required
                            class="w-full bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white focus:outline-none focus:border-[#4F46E5] text-xs"
                        >
                            {#each sortedWorkflows as wf}
                                <option value={wf.id}>{wf.name}</option>
                            {/each}
                        </select>
                    </div>
                    {#if hasFinancialAccess}
                        <div>
                            <label for="pf-price" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Precio Base ($) *</label>
                            <CurrencyInput bind:value={productForm.base_price} id="pf-price" required />
                        </div>
                    {/if}
                </div>

                <!-- CÓDIGO DE BARRAS INTELIGENTE CON PREVISUALIZACIÓN SVG -->
                <div class="p-3.5 bg-slate-50 dark:bg-[#0B0F17] rounded-2xl border border-slate-200 dark:border-[#26334D] space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <span class="font-bold text-slate-900 dark:text-white text-xs">Código de Barras</span>
                            <p class="text-[11px] text-[#64748B] dark:text-slate-400">Genera correlativos automáticos o ingresa un código existente.</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <label for="pf-barcode-fmt" class="text-[11px] font-semibold text-slate-700 dark:text-slate-300">Formato:</label>
                            <select
                                id="pf-barcode-fmt"
                                bind:value={productForm.barcode_format}
                                class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg px-2.5 py-1 text-slate-900 dark:text-white text-[11px] font-mono focus:border-[#4F46E5] focus:outline-none"
                            >
                                {#each BARCODE_FORMATS as fmt}
                                    <option value={fmt.value}>{fmt.label}</option>
                                {/each}
                            </select>
                            <button
                                type="button"
                                onclick={generateConsecutiveBarcode}
                                class="px-3 py-1 bg-white dark:bg-slate-800 hover:bg-slate-100 dark:hover:bg-slate-700 text-[#4F46E5] dark:text-sky-400 border border-slate-200 dark:border-sky-500/30 rounded-lg text-xs font-semibold flex items-center gap-1.5 transition-colors"
                            >
                                <span>⚡ Generar Consecutivo</span>
                            </button>
                        </div>
                    </div>

                    <!-- Indicador y sugerencia del formato actual -->
                    <div class="text-[11px] text-[#64748B] dark:text-slate-400 flex items-center gap-1.5 px-1">
                        <span class="inline-block w-1.5 h-1.5 rounded-full bg-[#06B6D4]"></span>
                        <span class="font-medium text-slate-700 dark:text-slate-300">{currentFormatObj.label}:</span>
                        <span>{currentFormatObj.hint}</span>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3 items-start">
                        <div class="space-y-1">
                            <label for="pf-barcode" class="block font-semibold text-slate-700 dark:text-slate-300 text-xs mb-1">Código / SKU Base</label>
                            <input
                                id="pf-barcode"
                                type="text"
                                bind:value={productForm.barcode}
                                placeholder="Ingresa o genera código de barras"
                                class="w-full bg-white dark:bg-slate-900 border {productForm.barcode && !barcodeValidation.valid ? 'border-amber-500/70 focus:border-amber-500' : 'border-slate-200 dark:border-slate-700 focus:border-[#4F46E5]'} rounded-xl px-3 py-2 text-slate-900 dark:text-white text-xs font-mono font-bold focus:outline-none"
                            />
                            {#if productForm.barcode && !barcodeValidation.valid}
                                <div class="text-[11px] text-amber-600 dark:text-amber-400 font-mono flex items-center gap-1.5 px-1">
                                    <svg class="w-3.5 h-3.5 flex-shrink-0" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                                    </svg>
                                    <span>{barcodeValidation.message}</span>
                                </div>
                            {/if}
                        </div>
                        <div class="flex flex-col items-center justify-center gap-2">
                            {#if productForm.barcode}
                                <BarcodeViewer
                                    value={productForm.barcode}
                                    format={productForm.barcode_format}
                                    height={36}
                                    width={1.5}
                                    productName={productForm.name}
                                />
                                {#if barcodeValidation.valid}
                                    <button
                                        type="button"
                                        onclick={() => downloadBarcodeAsPng(productForm.barcode, productForm.barcode_format, productForm.name)}
                                        class="px-3 py-1 rounded-lg bg-emerald-500/10 hover:bg-emerald-500/20 border border-emerald-500/30 text-emerald-600 dark:text-emerald-300 text-xs font-semibold flex items-center gap-1.5 transition-colors"
                                    >
                                        <svg class="w-3.5 h-3.5 text-emerald-600 dark:text-emerald-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4" />
                                        </svg>
                                        <span>Guardar como Imagen (PNG)</span>
                                    </button>
                                {/if}
                            {:else}
                                <span class="text-slate-400 text-[11px] italic py-2">Previsualización de código aparecerá aquí</span>
                            {/if}
                        </div>
                    </div>
                </div>

                <!-- TIEMPO DE PRODUCCIÓN EN MINUTOS / HORAS / DÍAS Y HOLGURA -->
                <div class="p-3 bg-slate-50 dark:bg-[#0B0F17] rounded-xl border border-slate-200 dark:border-[#26334D] grid grid-cols-1 sm:grid-cols-3 gap-3">
                    <div>
                        <label for="pf-time-val" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Tiempo de Fabricación *</label>
                        <input
                            id="pf-time-val"
                            type="number"
                            step="0.1"
                            min="0.1"
                            bind:value={productForm.time_value}
                            required
                            class="w-full bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2 text-slate-900 dark:text-white text-xs font-mono font-bold"
                        />
                    </div>
                    <div>
                        <label for="pf-time-unit" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Unidad de Tiempo *</label>
                        <select
                            id="pf-time-unit"
                            bind:value={productForm.production_time_unit}
                            required
                            class="w-full bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2 text-slate-900 dark:text-white text-xs"
                        >
                            <option value="minutes">Minutos (ej. 45 min)</option>
                            <option value="hours">Horas (ej. 3.5 h)</option>
                            <option value="days">Días Laborales (ej. 2 días = 960 min)</option>
                        </select>
                    </div>
                    <div>
                        <label for="pf-buffer" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Porcentaje de Holgura (%) *</label>
                        <input
                            id="pf-buffer"
                            type="number"
                            min="0"
                            max="100"
                            bind:value={productForm.buffer_percentage}
                            required
                            class="w-full bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2 text-amber-600 dark:text-amber-300 text-xs font-mono font-bold"
                        />
                    </div>
                </div>

                <!-- RECETA BOM (CONSUMO DE MATERIALES) -->
                <div class="pt-3 border-t border-slate-200 dark:border-[#26334D] space-y-3">
                    <div class="flex items-center justify-between">
                        <div>
                            <span class="font-bold text-slate-900 dark:text-white text-xs">Receta de Materiales Primordiales (BOM)</span>
                            <p class="text-[11px] text-[#64748B] dark:text-slate-400">Insumos que se consumen automáticamente al iniciar la fabricación.</p>
                        </div>
                        <div class="flex items-center gap-2">
                            <button
                                type="button"
                                onclick={() => openQuickCreate('raw-material')}
                                class="text-[11px] text-[#4F46E5] dark:text-[#06B6D4] hover:underline font-bold"
                            >
                                + Nuevo Material
                            </button>
                            <button
                                type="button"
                                onclick={addMaterialRow}
                                class="px-2.5 py-1 rounded-lg bg-white dark:bg-slate-800 hover:bg-slate-100 dark:hover:bg-slate-700 text-emerald-600 dark:text-emerald-400 font-semibold text-xs border border-slate-200 dark:border-slate-700 flex items-center gap-1"
                            >
                                <span>+</span>
                                <span>Agregar Insumo</span>
                            </button>
                        </div>
                    </div>

                    {#if productForm.materials.length === 0}
                        <div class="p-3 text-center bg-slate-50 dark:bg-[#0B0F17] rounded-xl border border-dashed border-slate-200 dark:border-slate-800 text-[#64748B] dark:text-slate-400 text-[11px]">
                            Sin materiales configurados en la receta BOM. Haz clic en "Agregar Insumo" para asociar materia prima.
                        </div>
                    {:else}
                        <div class="space-y-2">
                            <!-- Cabecera de columnas para receta BOM -->
                            <div class="hidden sm:grid sm:grid-cols-12 gap-2 px-3 py-1 text-[11px] font-semibold text-[#64748B] dark:text-slate-400 border-b border-slate-200 dark:border-[#26334D]">
                                <div class="sm:col-span-6">Materia Prima *</div>
                                <div class="sm:col-span-3">Cantidad por unidad *</div>
                                <div class="sm:col-span-2">Merma (%)</div>
                                <div class="sm:col-span-1 text-center">Acción</div>
                            </div>
                            {#each productForm.materials as matRow, idx}
                                <div class="p-2.5 bg-slate-50 dark:bg-[#0B0F17] rounded-xl border border-slate-200 dark:border-[#26334D] grid grid-cols-1 sm:grid-cols-12 gap-2 items-center">
                                    <div class="sm:col-span-6">
                                        <label for="pf-bom-mat-{idx}" class="sm:hidden block font-semibold text-slate-700 dark:text-slate-400 text-[10px] mb-1">Materia Prima *</label>
                                        <select
                                            id="pf-bom-mat-{idx}"
                                            bind:value={matRow.raw_material_id}
                                            class="w-full bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg px-2.5 py-1.5 text-slate-900 dark:text-white text-xs"
                                        >
                                            {#each sortedRawMaterials as m}
                                                <option value={m.id}>{m.name} ({m.unit_of_measure})</option>
                                            {/each}
                                        </select>
                                    </div>
                                    <div class="sm:col-span-3">
                                        <label for="pf-bom-qty-{idx}" class="sm:hidden block font-semibold text-slate-700 dark:text-slate-400 text-[10px] mb-1">Cantidad por unidad *</label>
                                        <input
                                            id="pf-bom-qty-{idx}"
                                            type="number"
                                            step="0.001"
                                            min="0.001"
                                            placeholder="Cantidad"
                                            bind:value={matRow.quantity_required}
                                            required
                                            class="w-full bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg px-2.5 py-1.5 text-slate-900 dark:text-white text-xs font-mono"
                                        />
                                    </div>
                                    <div class="sm:col-span-2">
                                        <label for="pf-bom-waste-{idx}" class="sm:hidden block font-semibold text-slate-700 dark:text-slate-400 text-[10px] mb-1">Merma (%)</label>
                                        <input
                                            id="pf-bom-waste-{idx}"
                                            type="number"
                                            step="0.1"
                                            min="0"
                                            placeholder="Merma %"
                                            bind:value={matRow.waste_percent}
                                            class="w-full bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg px-2.5 py-1.5 text-slate-700 dark:text-slate-300 text-xs font-mono"
                                        />
                                    </div>
                                    <div class="sm:col-span-1 flex justify-center">
                                        <button
                                            type="button"
                                            onclick={() => removeMaterialRow(idx)}
                                            class="p-1.5 rounded-lg text-slate-400 hover:text-rose-500 dark:hover:text-rose-400"
                                            title="Quitar de receta"
                                        >
                                            ✕
                                        </button>
                                    </div>
                                </div>
                            {/each}
                        </div>
                    {/if}
                </div>

                <!-- ATRIBUTOS DISPONIBLES PARA ESTE PRODUCTO -->
                <div class="pt-3 border-t border-slate-200 dark:border-[#26334D] space-y-3">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <span class="font-bold text-slate-900 dark:text-white text-xs">Atributos Disponibles para este Producto</span>
                            <p class="text-[11px] text-[#64748B] dark:text-slate-400">
                                Elige qué atributos (Talla, Color, Tela...) podrá seleccionar el usuario al registrar un pedido. Puedes guardar con 0 atributos si es un producto único.
                            </p>
                        </div>
                        <div class="flex items-center gap-1.5 shrink-0">
                            <button
                                type="button"
                                onclick={() => openTaxonomyManager('attributes')}
                                class="px-2.5 py-1 rounded-lg bg-white dark:bg-slate-800 hover:bg-slate-100 dark:hover:bg-slate-700 text-slate-600 dark:text-slate-300 font-semibold text-xs border border-slate-200 dark:border-slate-700 flex items-center gap-1 transition-colors"
                                title="Editar o eliminar atributos y opciones"
                            >
                                <span>✏️</span>
                                <span>Gestionar</span>
                            </button>
                            <button
                                type="button"
                                onclick={() => openQuickCreate('attribute')}
                                class="px-2.5 py-1 rounded-lg bg-white dark:bg-slate-800 hover:bg-slate-100 dark:hover:bg-slate-700 text-[#4F46E5] dark:text-[#06B6D4] font-semibold text-xs border border-slate-200 dark:border-slate-700 flex items-center gap-1 transition-colors"
                            >
                                <span>+</span>
                                <span>Nuevo Atributo</span>
                            </button>
                        </div>
                    </div>

                    <!-- Selector + Agregar Atributo al Producto -->
                    <div class="p-3 bg-slate-50 dark:bg-[#0B0F17] rounded-xl border border-slate-200 dark:border-[#26334D] flex flex-col sm:flex-row sm:items-end gap-2">
                        <div class="flex-1">
                            <label for="pf-add-attr-select" class="block font-semibold text-slate-700 dark:text-slate-300 text-[11px] mb-1">
                                + Agregar Atributo al Producto
                            </label>
                            <select
                                id="pf-add-attr-select"
                                bind:value={attrSelectorId}
                                onchange={(e) => {
                                    if (e.target.value) {
                                        addAttributeConfigToProduct(e.target.value);
                                    }
                                }}
                                class="w-full bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2 text-slate-900 dark:text-white text-xs focus:outline-none focus:border-[#4F46E5]"
                            >
                                <option value="">
                                    {availableAttributesToAdd.length > 0
                                        ? '-- Selecciona un atributo del taller (ej. Talla, Color, Tela) --'
                                        : 'Todos los atributos del taller ya están agregados'}
                                </option>
                                {#each availableAttributesToAdd as availAttr}
                                    <option value={availAttr.id}>
                                        {availAttr.name} ({(availAttr.options || []).length} opciones)
                                    </option>
                                {/each}
                            </select>
                        </div>
                    </div>

                    {#if productForm.attribute_configs.length === 0}
                        <div class="p-4 text-center bg-slate-50 dark:bg-[#0B0F17] rounded-xl border border-dashed border-slate-200 dark:border-slate-800 text-[#64748B] dark:text-slate-400 text-[11px]">
                            Este producto no tiene atributos configurados (se agregará a pedidos como producto único sin selección de variantes).
                        </div>
                    {:else}
                        <div class="space-y-3">
                            {#each productForm.attribute_configs as cfg (cfg.attribute_id)}
                                {@const attr = getAttributeDefinition(cfg.attribute_id)}
                                {#if attr}
                                    {@const allOpts = attr.options || []}
                                    {@const enabledMap = new Map((cfg.options || []).map((o) => [Number(o.option_id), o]))}
                                    {@const allSelected = allOpts.length > 0 && allOpts.every((o) => enabledMap.has(Number(o.id)))}
                                    <div class="p-3.5 bg-slate-50 dark:bg-[#0B0F17] rounded-2xl border border-slate-200 dark:border-[#26334D] space-y-2.5">
                                        <div class="flex flex-wrap items-center justify-between gap-2 border-b border-slate-200/80 dark:border-[#26334D] pb-2">
                                            <div class="flex items-center gap-2">
                                                <span class="font-bold text-slate-900 dark:text-white text-xs">{attr.name}</span>
                                                <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-indigo-50 dark:bg-indigo-500/15 text-[#4F46E5] dark:text-indigo-300 border border-indigo-200/70 dark:border-indigo-500/30">
                                                    {(cfg.options || []).length} / {allOpts.length} activas
                                                </span>
                                            </div>
                                            <div class="flex items-center gap-2">
                                                <button
                                                    type="button"
                                                    onclick={() => selectAllOptionsForAttribute(attr)}
                                                    class="text-[11px] font-semibold text-slate-600 dark:text-slate-300 hover:text-[#4F46E5] dark:hover:text-[#06B6D4] transition-colors"
                                                >
                                                    {allSelected ? 'Quitar todas' : 'Seleccionar todas'}
                                                </button>
                                                <span class="text-slate-300 dark:text-slate-700">|</span>
                                                <button
                                                    type="button"
                                                    onclick={() => {
                                                        if (activeAddOptionAttrId === attr.id) {
                                                            activeAddOptionAttrId = null;
                                                            newOptionValue = '';
                                                        } else {
                                                            activeAddOptionAttrId = attr.id;
                                                            newOptionValue = '';
                                                        }
                                                    }}
                                                    class="text-[11px] text-[#4F46E5] dark:text-[#06B6D4] hover:underline font-bold transition-colors"
                                                >
                                                    {activeAddOptionAttrId === attr.id ? '✕ Cancelar' : '+ Opción'}
                                                </button>
                                                <span class="text-slate-300 dark:text-slate-700">|</span>
                                                <button
                                                    type="button"
                                                    onclick={() => removeAttributeConfigFromProduct(attr.id)}
                                                    class="text-[11px] text-rose-600 dark:text-rose-400 hover:underline font-semibold"
                                                    title="Quitar atributo de este producto"
                                                >
                                                    Quitar
                                                </button>
                                            </div>
                                        </div>

                                        <!-- Chips interactivos de opciones -->
                                        <div class="flex flex-wrap gap-2">
                                            {#each allOpts as opt (opt.id)}
                                                {@const isEnabled = enabledMap.has(Number(opt.id))}
                                                <button
                                                    type="button"
                                                    onclick={() => toggleAttributeOption(attr.id, opt.id)}
                                                    class="px-2.5 py-1 rounded-lg text-xs font-semibold border transition-colors {isEnabled
                                                        ? 'bg-[#4F46E5] text-white border-[#4F46E5] shadow-xs'
                                                        : 'bg-white dark:bg-slate-900 text-slate-600 dark:text-slate-400 border-slate-200 dark:border-slate-700 hover:border-slate-300 dark:hover:border-slate-500'}"
                                                >
                                                    {isEnabled ? '✓ ' : ''}{opt.value}
                                                </button>
                                            {:else}
                                                <span class="text-[11px] text-slate-400 italic">Este atributo aún no tiene opciones. Usa "+ Opción" para agregarlas.</span>
                                            {/each}
                                        </div>

                                        <!-- Ajuste de precio opcional (+$ COP) para las opciones habilitadas -->
                                        {#if hasFinancialAccess && (cfg.options || []).length > 0}
                                            <div class="pt-2 border-t border-slate-200/70 dark:border-[#26334D]/80">
                                                <p class="text-[10px] font-semibold text-slate-500 dark:text-slate-400 mb-2">
                                                    Ajuste opcional de precio (+$ / -$ COP sobre el precio base, dejar en 0 si no aplica):
                                                </p>
                                                <div class="grid grid-cols-2 sm:grid-cols-3 md:grid-cols-4 gap-2">
                                                    {#each cfg.options as enabledOpt (enabledOpt.option_id)}
                                                        {@const optDef = allOpts.find((o) => Number(o.id) === Number(enabledOpt.option_id))}
                                                        {#if optDef}
                                                            <div class="bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700/80 rounded-xl p-2">
                                                                <label
                                                                    for="pf-opt-adj-{attr.id}-{optDef.id}"
                                                                    class="block text-[10px] font-bold text-slate-700 dark:text-slate-300 truncate mb-1"
                                                                >
                                                                    {optDef.value} (+$ COP)
                                                                </label>
                                                                <input
                                                                    id="pf-opt-adj-{attr.id}-{optDef.id}"
                                                                    type="number"
                                                                    step="500"
                                                                    value={enabledOpt.price_adjustment ?? 0}
                                                                    oninput={(e) => updateOptionPriceAdjustment(attr.id, optDef.id, e.target.value)}
                                                                    class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-slate-700 rounded-lg px-2 py-1 text-xs font-mono text-slate-900 dark:text-white focus:outline-none focus:border-[#4F46E5]"
                                                                />
                                                            </div>
                                                        {/if}
                                                    {/each}
                                                </div>
                                            </div>
                                        {/if}

                                        {#if activeAddOptionAttrId === attr.id}
                                            <div class="space-y-1.5 pt-2 border-t border-slate-200 dark:border-slate-800/80">
                                                <label for="pf-inline-opt-{attr.id}" class="block text-[11px] font-semibold text-slate-700 dark:text-slate-300">Nombre de la nueva opción (puedes separar varias por coma) *</label>
                                                <div class="flex items-center gap-2">
                                                    <input
                                                        id="pf-inline-opt-{attr.id}"
                                                        type="text"
                                                        bind:value={newOptionValue}
                                                        placeholder="Ej. S, M, L, XL ó Rojo, Azul"
                                                        class="flex-1 bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg px-2.5 py-1.5 text-xs text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5]"
                                                        onkeydown={(e) => { if (e.key === 'Enter') { e.preventDefault(); handleSaveOptionInline(attr); } }}
                                                    />
                                                    <button
                                                        type="button"
                                                        onclick={() => handleSaveOptionInline(attr)}
                                                        disabled={optionInlineLoading || !newOptionValue.trim()}
                                                        class="px-3 py-1.5 bg-[#4F46E5] hover:bg-[#4338CA] disabled:opacity-50 text-white rounded-lg text-xs font-bold transition-colors shrink-0"
                                                    >
                                                        {optionInlineLoading ? '...' : 'Guardar'}
                                                    </button>
                                                </div>
                                            </div>
                                        {/if}
                                    </div>
                                {/if}
                            {/each}
                        </div>
                    {/if}
                </div>

                <div class="flex items-center justify-end gap-2 pt-3 border-t border-slate-200 dark:border-[#26334D]">
                    <button
                        type="button"
                        onclick={handleClose}
                        class="px-4 py-2 rounded-xl bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 font-semibold"
                    >
                        Cancelar
                    </button>
                    <button
                        type="submit"
                        disabled={processing}
                        class="px-4 py-2 rounded-xl bg-[#4F46E5] hover:bg-[#4338CA] text-white font-medium shadow-sm disabled:opacity-50"
                    >
                        {processing ? 'Guardando...' : (product ? 'Actualizar Producto' : 'Guardar Producto')}
                    </button>
                </div>
            </form>
        </div>
    </div>
{/if}

<!-- MODAL DE GESTIÓN DE TIPOS Y ATRIBUTOS EN CONTEXTO -->
<CatalogTaxonomyManagerModal
    bind:isOpen={taxonomyManagerOpen}
    initialTab={taxonomyManagerTab}
    productTypes={localProductTypes}
    orthogonalAttributes={localAttributes}
    onTypeUpdated={handleManagerTypeUpdated}
    onTypeDeleted={handleManagerTypeDeleted}
    onAttributeUpdated={handleManagerAttributeUpdated}
    onAttributeDeleted={handleManagerAttributeDeleted}
    onNotify={emitNotify}
/>

{#if localToast}
    <div
        class="fixed top-[72px] right-5 z-[85] max-w-sm shadow-xl rounded-xl border backdrop-blur-sm px-3.5 py-3 flex items-start justify-between gap-2.5 text-xs {localToast.type === 'error'
            ? 'bg-white/95 dark:bg-[#151D2C]/95 border-rose-200 dark:border-rose-500/35 text-rose-800 dark:text-rose-200'
            : 'bg-white/95 dark:bg-[#151D2C]/95 border-emerald-200 dark:border-emerald-500/35 text-emerald-800 dark:text-emerald-200'}"
        role="status"
        aria-live="polite"
    >
        <span class="font-semibold leading-snug">{localToast.message}</span>
        <button
            type="button"
            onclick={() => (localToast = null)}
            class="text-slate-400 hover:text-slate-700 dark:hover:text-white font-bold leading-none"
            aria-label="Cerrar notificación"
        >
            ×
        </button>
    </div>
{/if}

<!-- MODAL FLOTANTE DE CREACIÓN RÁPIDA (QUICK CREATE) -->
<QuickCreateModal
    bind:isOpen={quickModalOpen}
    type={quickModalType}
    unitsOfMeasure={sortedUnitsOfMeasure}
    onSuccess={handleQuickSuccess}
    onLimitReached={handleQuickLimitReached}
/>

<!-- MODAL DE COMPRA DE ADICIONAL: FLUJO DE TRABAJO -->
<AddonPurchaseModal
    open={addonModalOpen}
    addonType="workflow"
    planQuotas={activePlanQuotas}
    onClose={() => addonModalOpen = false}
    onPurchased={handleWorkflowAddonPurchased}
/>

<!-- SUBMODAL ESTILIZADO GIPPYME PARA EDITAR TIPO DE PRODUCTO (SIN WINDOW.PROMPT) -->
{#if showEditTypeModal}
    <div class="fixed inset-0 z-50 bg-slate-900/60 dark:bg-slate-950/80 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-2xl shadow-xl max-w-sm w-full p-5 space-y-4">
            <div>
                <h4 class="text-sm font-bold text-slate-900 dark:text-white">Editar Tipo de Producto</h4>
                <p class="text-[11px] text-slate-500 dark:text-slate-400 mt-0.5">Modifica el nombre para todos los productos de esta categoría.</p>
            </div>

            {#if editTypeErrorMessage}
                <div class="p-2.5 bg-rose-50 dark:bg-rose-950/30 border border-rose-500/30 rounded-xl text-xs text-rose-600 dark:text-rose-400">
                    {editTypeErrorMessage}
                </div>
            {/if}

            <div>
                <label for="edit-type-name-input-modal" class="block font-semibold text-slate-700 dark:text-slate-300 text-xs mb-1.5">
                    Nombre del Tipo de Producto *
                </label>
                <input
                    id="edit-type-name-input-modal"
                    type="text"
                    bind:value={editTypeName}
                    placeholder="Ej. Ropa, Calzado, Accesorio..."
                    class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-xs text-slate-900 dark:text-white focus:outline-none focus:border-[#4F46E5]"
                />
            </div>

            <div class="flex items-center justify-end gap-2 pt-2 border-t border-slate-100 dark:border-[#26334D]">
                <button
                    type="button"
                    onclick={() => { showEditTypeModal = false; editingTypeId = null; }}
                    disabled={editTypeProcessing}
                    class="px-3.5 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 text-xs font-semibold transition"
                >
                    Cancelar
                </button>
                <button
                    type="button"
                    onclick={handleSaveEditedProductType}
                    disabled={!editTypeName.trim() || editTypeProcessing}
                    class="px-3.5 py-1.5 rounded-xl bg-[#4F46E5] hover:bg-[#4338CA] text-white text-xs font-semibold shadow-sm transition disabled:opacity-50"
                >
                    {editTypeProcessing ? 'Guardando...' : 'Guardar Cambios'}
                </button>
            </div>
        </div>
    </div>
{/if}
