<script>
    import { untrack } from 'svelte';
    import { router } from '@inertiajs/svelte';
    import { csrfFetch } from '../Utils/csrfFetch.js';
    import CurrencyInput from './CurrencyInput.svelte';
    import QuickCreateModal from './QuickCreateModal.svelte';
    import OrderDateSelector from './OrderDateSelector.svelte';
    import ProductFormModal from './ProductFormModal.svelte';
    import OrderPaymentsManager from './OrderPaymentsManager.svelte';
    import PurchaseOrderModal from './PurchaseOrderModal.svelte';

    /**
     * Componente reutilizable para creación y edición de pedidos (Sprint 6 & 7).
     * Usa exclusivamente Runes de Svelte 5.
     */
    let {
        isOpen = $bindable(false),
        isEditing = false,
        editingOrder = null,
        initialDate = '',
        customers = [],
        products = [],
        workflows = [],
        productTypes = [],
        rawMaterials = [],
        orthogonalAttributes = [],
        attributes = [],
        unitsOfMeasure = [],
        allOrdersByDate = {},
        ordersCountByDate = {},
        allScheduledOrders = [],
        hasFinancialAccess = true,
        errors = {},
        onSuccess = () => {},
        onPaymentsUpdated = () => {},
        onClose = () => {},
        onCustomerCreated = () => {},
        onProductCreated = () => {},
    } = $props();

    // Sincronización local de clientes y productos para creaciones rápidas en contexto
    let localCustomers = $state([]);
    $effect(() => {
        const incoming = customers;
        untrack(() => {
            localCustomers = [...(incoming || [])];
        });
    });

    let localProducts = $state([]);
    $effect(() => {
        const incoming = products;
        untrack(() => {
            localProducts = [...(incoming || [])];
        });
    });

    // Modales secundarios
    let quickCustomerModalOpen = $state(false);
    let productModalOpen = $state(false);
    let showPurchaseOrderModal = $state(false);
    let processing = $state(false);
    let formErrorMessage = $state('');

    // Estado del formulario
    let orderForm = $state({
        id: null,
        customer_id: '',
        promised_date: '',
        committed_delivery_at: '',
        shipping_type: 'contraentrega',
        notes: '',
        items: [],
        has_initial_deposit: false,
        initial_deposit: '',
        payment_method: 'transfer',
        voucher: null,
    });

    // Estado del constructor ágil de ítems (Just-in-Time)
    let builderProductId = $state('');
    let builderSelectedOptions = $state({}); // { [attribute_id]: option_id (string) }
    let builderQuantity = $state(1);
    let builderUnitPrice = $state(0);
    let builderDiscount = $state(0);
    let builderIsManualPrice = $state(false);
    let builderError = $state('');
    let editingItemIndex = $state(null);

    let builderProduct = $derived.by(() => {
        if (!builderProductId) return null;
        return localProducts.find((p) => Number(p.id) === Number(builderProductId)) || null;
    });

    let builderConfiguredAttributes = $derived.by(() => {
        if (!builderProduct) return [];
        return builderProduct.configured_attributes || builderProduct.configuredAttributes || [];
    });

    let builderSuggestedPrice = $derived.by(() => {
        if (!builderProduct) return 0;
        let total = Number(builderProduct.base_price || 0);
        for (const attr of builderConfiguredAttributes) {
            const chosenOptId = Number(builderSelectedOptions[attr.id] || 0);
            if (!chosenOptId) continue;
            const optObj = (attr.enabled_options || []).find((o) => Number(o.id) === chosenOptId);
            if (optObj) {
                total += Number(optObj.price_adjustment || 0);
            }
        }
        return Math.max(0, Math.round(total));
    });

    function resetBuilder(keepProduct = false) {
        if (!keepProduct) {
            builderProductId = localProducts[0]?.id ? String(localProducts[0].id) : '';
        }
        builderSelectedOptions = {};
        builderQuantity = 1;
        builderDiscount = 0;
        builderIsManualPrice = false;
        builderError = '';
        editingItemIndex = null;

        const prod = localProducts.find((p) => Number(p.id) === Number(builderProductId));
        builderUnitPrice = Math.round(Number(prod?.base_price || 0));
    }

    function handleBuilderProductChange(newProductId) {
        builderProductId = String(newProductId || '');
        builderSelectedOptions = {};
        builderIsManualPrice = false;
        builderError = '';
        const prod = localProducts.find((p) => Number(p.id) === Number(builderProductId));
        builderUnitPrice = Math.round(Number(prod?.base_price || 0));
    }

    function handleBuilderOptionChange(attrId, optionId) {
        builderSelectedOptions = {
            ...builderSelectedOptions,
            [attrId]: String(optionId || ''),
        };
        builderError = '';
        if (!builderIsManualPrice) {
            // Recalcular precio sugerido con los ajustes de las opciones seleccionadas
            let total = Number(builderProduct?.base_price || 0);
            for (const attr of builderConfiguredAttributes) {
                const chosenId = Number(
                    Number(attr.id) === Number(attrId)
                        ? optionId
                        : (builderSelectedOptions[attr.id] || 0)
                );
                if (!chosenId) continue;
                const optObj = (attr.enabled_options || []).find((o) => Number(o.id) === chosenId);
                if (optObj) {
                    total += Number(optObj.price_adjustment || 0);
                }
            }
            builderUnitPrice = Math.max(0, Math.round(total));
        }
    }

    function handleBuilderPriceInput(rawVal) {
        builderUnitPrice = rawVal;
        builderIsManualPrice = true;
        builderError = '';
    }

    function restoreSuggestedPrice() {
        builderUnitPrice = builderSuggestedPrice;
        builderIsManualPrice = false;
        builderError = '';
    }

    function addOrUpdateBuilderItem() {
        builderError = '';
        if (!builderProduct) {
            builderError = 'Selecciona un producto base primero.';
            return;
        }

        const chosenAttributes = [];
        for (const attr of builderConfiguredAttributes) {
            const chosenOptId = Number(builderSelectedOptions[attr.id] || 0);
            if (!chosenOptId && attr.is_required !== false) {
                builderError = `Selecciona una opción para "${attr.name}".`;
                return;
            }
            if (chosenOptId) {
                const optObj = (attr.enabled_options || []).find((o) => Number(o.id) === chosenOptId);
                if (optObj) {
                    chosenAttributes.push({
                        attribute_id: Number(attr.id),
                        attribute_name: attr.name,
                        option_id: Number(optObj.id),
                        option_value: optObj.value,
                        price_adjustment: Number(optObj.price_adjustment || 0),
                    });
                }
            }
        }

        const parsedQty = builderQuantity === '' || builderQuantity === null || builderQuantity === undefined
            ? NaN
            : Number(builderQuantity);
        if (isNaN(parsedQty) || parsedQty < 1) {
            builderError = 'La cantidad debe ser un número entero mayor o igual a 1.';
            return;
        }

        const parsedPrice = builderUnitPrice === '' || builderUnitPrice === null || builderUnitPrice === undefined
            ? NaN
            : Number(builderUnitPrice);
        if (hasFinancialAccess && (isNaN(parsedPrice) || parsedPrice < 0)) {
            builderError = 'El precio unitario debe ser un valor mayor o igual a 0.';
            return;
        }

        const parsedDiscount = builderDiscount === '' || builderDiscount === null || builderDiscount === undefined
            ? 0
            : Number(builderDiscount);
        if (hasFinancialAccess && (isNaN(parsedDiscount) || parsedDiscount < 0 || parsedDiscount > 100)) {
            builderError = 'El descuento debe estar entre 0% y 100%.';
            return;
        }

        const variantSummary = chosenAttributes.length > 0
            ? chosenAttributes.map((a) => `${a.attribute_name}: ${a.option_value}`).join(' · ')
            : null;

        const qty = Math.max(1, Math.round(parsedQty));
        const unitPrice = hasFinancialAccess ? Math.max(0, Math.round(parsedPrice)) : Math.max(0, Math.round(builderSuggestedPrice));
        const discount = hasFinancialAccess ? Math.min(100, Math.max(0, parsedDiscount)) : 0;

        if (editingItemIndex !== null && orderForm.items[editingItemIndex]) {
            const existing = orderForm.items[editingItemIndex];
            orderForm.items = orderForm.items.map((item, idx) =>
                idx === editingItemIndex
                    ? {
                        ...existing,
                        product_id: Number(builderProduct.id),
                        product_name: builderProduct.name,
                        product_variant_id: null,
                        selected_attributes: chosenAttributes,
                        variant_summary: variantSummary,
                        quantity: qty,
                        unit_price: unitPrice,
                        discount_percentage: discount,
                    }
                    : item
            );
            resetBuilder(true);
            return;
        }

        orderForm.items = [
            ...orderForm.items,
            {
                id: null,
                product_id: Number(builderProduct.id),
                product_name: builderProduct.name,
                product_variant_id: null,
                selected_attributes: chosenAttributes,
                variant_summary: variantSummary,
                quantity: qty,
                unit_price: unitPrice,
                discount_percentage: discount,
            },
        ];

        // Flujo rápido multi-talla: conserva el Producto Base y limpia solo los selectores de atributos
        resetBuilder(true);
    }

    function startEditingItem(idx) {
        const item = orderForm.items[idx];
        if (!item) return;
        editingItemIndex = idx;
        builderProductId = String(item.product_id || '');
        const nextSel = {};
        for (const a of item.selected_attributes || []) {
            if (a.attribute_id && a.option_id) {
                nextSel[a.attribute_id] = String(a.option_id);
            }
        }
        builderSelectedOptions = nextSel;
        builderQuantity = Math.max(1, Math.round(Number(item.quantity) || 1));
        builderUnitPrice = Number(item.unit_price || 0);
        builderDiscount = Number(item.discount_percentage || 0);
        builderIsManualPrice = true;
        builderError = '';
    }

    function cancelEditingItem() {
        resetBuilder(true);
    }

    // Gestión de abonos y cobros programados adentro del modal en modo edición
    let localPayments = $state([]);
    let localPaymentSchedules = $state([]);

    let prevIsOpen = false;
    let prevEditingOrder = null;

    // Inicializar o resetear formulario exclusivamente cuando cambia el estado de apertura o el pedido a editar
    $effect(() => {
        const currentlyOpen = isOpen;
        const currentOrder = editingOrder;

        if (currentlyOpen && (!prevIsOpen || currentOrder !== prevEditingOrder)) {
            prevIsOpen = currentlyOpen;
            prevEditingOrder = currentOrder;

            untrack(() => {
                formErrorMessage = '';

                if ((isEditing || currentOrder?.id) && currentOrder) {
                    orderForm.id = currentOrder.id;
                    orderForm.customer_id = currentOrder.customer_id || currentOrder.customer?.id || '';
                    orderForm.shipping_type = currentOrder.shipping_type || 'contraentrega';
                    orderForm.notes = currentOrder.notes || '';

                    // Normalizar fecha al formato YYYY-MM-DD de 10 caracteres
                    const rawDate = currentOrder.promised_date || currentOrder.delivery_date_key || currentOrder.committed_delivery_at || currentOrder.predicted_delivery_at || '';
                    const dateStr = rawDate ? String(rawDate).trim().slice(0, 10) : '';
                    let timeStr = '17:00';
                    if (String(rawDate).includes('T')) {
                        timeStr = String(rawDate).split('T')[1].slice(0, 5) || '17:00';
                    } else if (String(rawDate).includes(' ')) {
                        timeStr = String(rawDate).split(' ')[1].slice(0, 5) || '17:00';
                    }
                    orderForm.promised_date = dateStr;
                    orderForm.committed_delivery_at = dateStr ? `${dateStr}T${timeStr}` : '';

                    localPayments = [...(currentOrder.payments || [])];
                    localPaymentSchedules = [...(currentOrder.payment_schedules || currentOrder.paymentSchedules || [])];

                    // Cargar todas las líneas del pedido (compatibles con nuevo modelo y legacy)
                    const tasks = currentOrder.production_tasks || currentOrder.productionTasks || currentOrder.tasks || [];
                    orderForm.items = tasks.map((task) => {
                        const variant = task.product_variant || task.productVariant || null;
                        const taskProduct = task.product || variant?.product || null;
                        const resolvedProductId = task.product_id || variant?.product_id || taskProduct?.id || '';

                        let existingProd = localProducts.find((p) => Number(p.id) === Number(resolvedProductId));
                        if (!existingProd && taskProduct) {
                            existingProd = { ...taskProduct };
                            localProducts = [...localProducts, existingProd];
                        }

                        const selectedAttrs = Array.isArray(task.selected_attributes) ? task.selected_attributes : [];
                        let variantSummary = task.variant_summary || null;
                        if (!variantSummary && selectedAttrs.length > 0) {
                            variantSummary = selectedAttrs.map((a) => `${a.attribute_name}: ${a.option_value}`).join(' · ');
                        } else if (!variantSummary && variant?.name_label && variant.name_label.toLowerCase() !== 'estándar' && variant.name_label.toLowerCase() !== 'estandar') {
                            variantSummary = variant.name_label;
                        }

                        const baseUnitPrice = task.unit_price !== null && task.unit_price !== undefined && Number(task.unit_price) >= 0
                            ? Number(task.unit_price)
                            : Number(variant?.price_override ?? existingProd?.base_price ?? 0);

                        return {
                            id: task.id,
                            product_id: resolvedProductId ? Number(resolvedProductId) : '',
                            product_name: existingProd?.name || taskProduct?.name || task.item_name_snapshot || 'Producto',
                            product_variant_id: task.product_variant_id || variant?.id || null,
                            selected_attributes: selectedAttrs,
                            variant_summary: variantSummary,
                            quantity: Math.max(1, Math.round(Number(task.quantity)) || 1),
                            unit_price: baseUnitPrice,
                            discount_percentage: Number(task.discount_percentage) || 0,
                        };
                    });

                    orderForm.has_initial_deposit = false;
                    orderForm.initial_deposit = '';
                    orderForm.payment_method = 'transfer';
                    orderForm.voucher = null;
                    resetBuilder(false);
                } else {
                    orderForm.id = null;
                    orderForm.customer_id = localCustomers[0]?.id ?? '';
                    const dateStr = initialDate ? String(initialDate).trim().slice(0, 10) : '';
                    orderForm.promised_date = dateStr;
                    orderForm.committed_delivery_at = dateStr ? `${dateStr}T17:00` : '';
                    orderForm.shipping_type = 'contraentrega';
                    orderForm.notes = '';
                    orderForm.items = [];
                    localPayments = [];
                    localPaymentSchedules = [];
                    orderForm.has_initial_deposit = false;
                    orderForm.initial_deposit = '';
                    orderForm.payment_method = 'transfer';
                    orderForm.voucher = null;
                    resetBuilder(false);
                }
            });
        } else if (!currentlyOpen) {
            prevIsOpen = false;
            prevEditingOrder = null;
        }
    });

    function handleQuickCustomerSuccess(created) {
        if (!created) return;
        localCustomers = [...localCustomers, created];
        orderForm.customer_id = created.id;
        onCustomerCreated(created);
    }

    function removeItem(index) {
        if (editingItemIndex === index) {
            cancelEditingItem();
        } else if (editingItemIndex !== null && index < editingItemIndex) {
            editingItemIndex -= 1;
        }
        orderForm.items = orderForm.items.filter((_, i) => i !== index);
    }

    function openCreateProductModal() {
        productModalOpen = true;
    }

    function handleProductCreated(newProduct) {
        if (!newProduct) return;
        if (!localProducts.some((p) => Number(p.id) === Number(newProduct.id))) {
            localProducts = [...localProducts, newProduct];
        }
        handleBuilderProductChange(newProduct.id);
        onProductCreated(newProduct);
    }

    function onInitialVoucherChange(e) {
        const file = e.target.files?.[0] ?? null;
        orderForm.voucher = file;
    }

    function calculateItemSubtotal(item) {
        const qty = Number(item.quantity) || 0;
        const price = Number(item.unit_price) || 0;
        const disc = Math.min(100, Math.max(0, Number(item.discount_percentage) || 0));
        return Math.round(qty * price * (1 - disc / 100));
    }

    let totalAmount = $derived.by(() => {
        let sum = 0;
        for (const item of orderForm.items) {
            if ((!item.product_id && !item.product_variant_id) || !item.quantity) continue;
            sum += calculateItemSubtotal(item);
        }
        return sum;
    });

    let initialPendingBalance = $derived.by(() => {
        if (!orderForm.has_initial_deposit || !orderForm.initial_deposit) {
            return totalAmount;
        }
        const deposit = Number(orderForm.initial_deposit) || 0;
        return Math.max(0, totalAmount - deposit);
    });

    function handlePaymentsManagerUpdated({ payments: updatedPayments, paymentSchedules: updatedSchedules }) {
        localPayments = [...(updatedPayments || [])];
        localPaymentSchedules = [...(updatedSchedules || [])];
        if (editingOrder) {
            editingOrder.payments = localPayments;
            editingOrder.payment_schedules = localPaymentSchedules;
        }
        onPaymentsUpdated({ payments: localPayments, paymentSchedules: localPaymentSchedules });
        router.reload({ preserveScroll: true });
    }

    function formatCurrency(val) {
        return new Intl.NumberFormat('es-CO', {
            style: 'currency',
            currency: 'COP',
            maximumFractionDigits: 0,
        }).format(val || 0);
    }

    function formatDate(dateStr) {
        if (!dateStr) return '—';
        const d = new Date(dateStr);
        if (isNaN(d.getTime())) return String(dateStr).slice(0, 10);
        return d.toLocaleDateString('es-CO', {
            day: 'numeric',
            month: 'short',
            year: 'numeric',
        });
    }

    function getDerivedStatusBadge(status) {
        switch (status) {
            case 'pending':
                return { text: 'Pendiente', color: 'bg-amber-500/10 text-amber-400 border-amber-500/20' };
            case 'in_progress':
                return { text: 'En Fabricación', color: 'bg-sky-500/10 text-sky-400 border-sky-500/20' };
            case 'blocked':
                return { text: 'Bloqueado', color: 'bg-rose-500/10 text-rose-400 border-rose-500/20' };
            case 'ready':
                return { text: 'Listo', color: 'bg-emerald-500/10 text-emerald-400 border-emerald-500/20' };
            case 'delivered':
                return { text: 'Entregado', color: 'bg-purple-500/10 text-purple-400 border-purple-500/20' };
            default:
                return { text: status, color: 'bg-slate-800 text-slate-300 border-slate-700' };
        }
    }

    function closeModal() {
        isOpen = false;
        onClose();
    }

    function handleSubmit(e) {
        e.preventDefault();
        formErrorMessage = '';

        if (!orderForm.customer_id) {
            formErrorMessage = 'Por favor selecciona un cliente para el pedido.';
            return;
        }

        if (!orderForm.committed_delivery_at) {
            formErrorMessage = 'Por favor selecciona un día en el calendario para comprometer la entrega.';
            return;
        }

        if (orderForm.items.length === 0) {
            if (builderProductId) {
                formErrorMessage = "Tienes un producto seleccionado pendiente por agregar. Haz clic en '+ Agregar al Pedido' antes de crear el pedido.";
            } else {
                formErrorMessage = 'Agrega al menos un producto al pedido.';
            }
            return;
        }

        for (let i = 0; i < orderForm.items.length; i++) {
            const line = orderForm.items[i];
            if (Number(line.quantity) < 1 || isNaN(Number(line.quantity))) {
                formErrorMessage = `La cantidad de la línea #${i + 1} debe ser al menos 1.`;
                return;
            }
            if (hasFinancialAccess && (Number(line.unit_price) < 0 || isNaN(Number(line.unit_price)))) {
                formErrorMessage = `El precio unitario de la línea #${i + 1} debe ser mayor o igual a 0.`;
                return;
            }
        }

        if (hasFinancialAccess && !isEditing && orderForm.has_initial_deposit && (!orderForm.initial_deposit || Number(orderForm.initial_deposit) <= 0)) {
            formErrorMessage = 'Ingresa un monto válido mayor a 0 para el abono inicial.';
            return;
        }

        const orderId = orderForm.id || editingOrder?.id;

        if (orderId) {
            processing = true;
            router.put(`/orders/${orderId}`, {
                customer_id: Number(orderForm.customer_id),
                committed_delivery_at: orderForm.committed_delivery_at,
                shipping_type: orderForm.shipping_type,
                notes: orderForm.notes ?? '',
                items: orderForm.items.map((item) => ({
                    id: item.id ? Number(item.id) : null,
                    product_id: item.product_id ? Number(item.product_id) : null,
                    product_variant_id: item.product_variant_id ? Number(item.product_variant_id) : null,
                    quantity: Math.max(1, Math.round(Number(item.quantity)) || 1),
                    unit_price: Number(item.unit_price || 0),
                    discount_percentage: Number(item.discount_percentage || 0),
                    selected_attributes: (item.selected_attributes || []).map((a) => ({
                        attribute_id: Number(a.attribute_id),
                        option_id: Number(a.option_id),
                    })),
                })),
            }, {
                preserveScroll: true,
                onStart: () => { processing = true; },
                onFinish: () => { processing = false; },
                onSuccess: () => {
                    closeModal();
                    onSuccess();
                },
                onError: (errs) => {
                    formErrorMessage = Object.values(errs || {}).flat().join(', ') || 'Error al actualizar el pedido.';
                },
            });
            return;
        }

        const formData = new FormData();
        formData.append('customer_id', String(orderForm.customer_id));
        formData.append('committed_delivery_at', orderForm.committed_delivery_at);
        formData.append('shipping_type', orderForm.shipping_type);
        formData.append('notes', orderForm.notes ?? '');
        formData.append('has_initial_deposit', orderForm.has_initial_deposit ? '1' : '0');

        if (orderForm.has_initial_deposit && orderForm.initial_deposit) {
            formData.append('initial_deposit', String(orderForm.initial_deposit));
            formData.append('payment_method', orderForm.payment_method);
            if (orderForm.voucher) {
                formData.append('voucher', orderForm.voucher);
            }
        }

        orderForm.items.forEach((item, index) => {
            if (item.product_id) {
                formData.append(`items[${index}][product_id]`, String(item.product_id));
            }
            if (item.product_variant_id) {
                formData.append(`items[${index}][product_variant_id]`, String(item.product_variant_id));
            }
            formData.append(`items[${index}][quantity]`, String(item.quantity));
            formData.append(`items[${index}][unit_price]`, String(item.unit_price || 0));
            formData.append(`items[${index}][discount_percentage]`, String(item.discount_percentage || 0));
            (item.selected_attributes || []).forEach((attr, aIdx) => {
                formData.append(`items[${index}][selected_attributes][${aIdx}][attribute_id]`, String(attr.attribute_id));
                formData.append(`items[${index}][selected_attributes][${aIdx}][option_id]`, String(attr.option_id));
            });
        });

        router.post('/orders', formData, {
            preserveScroll: true,
            onStart: () => { processing = true; },
            onFinish: () => { processing = false; },
            onSuccess: () => {
                closeModal();
                onSuccess();
            },
        });
    }
</script>

{#if isOpen}
    <div class="fixed inset-0 z-50 bg-slate-900/60 dark:bg-slate-950/80 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-3xl max-w-4xl w-full p-6 shadow-2xl space-y-4 max-h-[92vh] overflow-y-auto text-slate-900 dark:text-slate-100">
            <div class="flex items-center justify-between gap-3 border-b border-slate-200 dark:border-[#26334D] pb-3">
                <div class="min-w-0">
                    <h3 class="text-base font-bold text-slate-900 dark:text-white">
                        {isEditing ? `Editar Pedido #${editingOrder?.order_number || editingOrder?.id}` : 'Registrar Nuevo Pedido'}
                    </h3>
                    <p class="text-[11px] text-[#64748B] dark:text-slate-400">
                        {isEditing ? 'Modifica los productos, entrega y detalles del pedido conservando las etapas en Kanban.' : 'Genera las tarjetas de producción en el Tablero Kanban y programa la entrega.'}
                    </p>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                    {#if isEditing && editingOrder?.id && hasFinancialAccess}
                        <button
                            type="button"
                            onclick={() => (showPurchaseOrderModal = true)}
                            class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-200 border border-slate-200 dark:border-[#26334D] text-xs font-semibold transition"
                            title="Generar, descargar o imprimir Orden de Pedido en PDF"
                        >
                            <span>📄</span>
                            <span>Orden de Pedido</span>
                        </button>
                    {/if}
                    <button type="button" onclick={closeModal} class="text-slate-400 hover:text-slate-600 dark:hover:text-white p-1 rounded-lg">✕</button>
                </div>
            </div>

            {#if formErrorMessage}
                <div class="p-3 bg-rose-50 dark:bg-rose-950/30 border border-rose-500/30 rounded-2xl text-xs text-rose-700 dark:text-rose-300 flex items-center justify-between gap-2">
                    <div class="flex items-center gap-2">
                        <span>⚠️</span>
                        <span>{formErrorMessage}</span>
                    </div>
                    <button type="button" onclick={() => formErrorMessage = ''} class="text-rose-500 hover:text-rose-700 text-xs">✕</button>
                </div>
            {/if}

            <form onsubmit={handleSubmit} novalidate class="space-y-4 text-xs">
                <!-- CLIENTE Y MODALIDAD DE ENVÍO -->
                <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                    <div>
                        <div class="flex items-center justify-between mb-1">
                            <label for="ord-modal-customer" class="font-semibold text-slate-700 dark:text-slate-300">Cliente *</label>
                            <button
                                type="button"
                                onclick={() => quickCustomerModalOpen = true}
                                class="text-[10px] text-[#4F46E5] dark:text-[#06B6D4] hover:underline font-bold"
                            >
                                + Nuevo Cliente
                            </button>
                        </div>
                        <select
                            id="ord-modal-customer"
                            bind:value={orderForm.customer_id}
                            required
                            class="w-full bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white focus:outline-none focus:border-[#4F46E5] text-xs"
                        >
                            <option value="">-- Selecciona un Cliente --</option>
                            {#each localCustomers as c}
                                <option value={c.id}>
                                    {c.name} {c.document_number ? `[Doc: ${c.document_number}]` : (c.tax_id ? `[NIT: ${c.tax_id}]` : '')} {c.city ? `(${c.city}${c.department ? `, ${c.department}` : ''})` : (c.phone ? `(${c.phone})` : '')}
                                </option>
                            {/each}
                        </select>
                        {#if errors?.customer_id}
                            <p class="text-[10px] text-rose-500 mt-1">{errors.customer_id}</p>
                        {/if}
                    </div>

                    <fieldset>
                        <legend class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Modalidad de Envío *</legend>
                        <div class="grid grid-cols-2 gap-2">
                            <label class="flex items-center gap-2 p-2 rounded-xl border cursor-pointer transition-colors {orderForm.shipping_type === 'contraentrega' ? 'bg-[#4F46E5]/10 border-[#4F46E5] text-slate-900 dark:text-white' : 'bg-slate-50 dark:bg-[#0B0F17] border-slate-200 dark:border-[#26334D] text-[#64748B] dark:text-slate-400 hover:border-slate-300 dark:hover:border-slate-700'}">
                                <input
                                    type="radio"
                                    name="order_modal_shipping_type"
                                    value="contraentrega"
                                    bind:group={orderForm.shipping_type}
                                    class="text-[#4F46E5] focus:ring-0"
                                />
                                <span class="font-medium text-[11px] leading-tight">🚚 Contraentrega (Paga cliente)</span>
                            </label>
                            <label class="flex items-center gap-2 p-2 rounded-xl border cursor-pointer transition-colors {orderForm.shipping_type === 'envio_incluido' ? 'bg-sky-50 dark:bg-sky-950/40 border-sky-500 text-slate-900 dark:text-white' : 'bg-slate-50 dark:bg-[#0B0F17] border-slate-200 dark:border-[#26334D] text-[#64748B] dark:text-slate-400 hover:border-slate-300 dark:hover:border-slate-700'}">
                                <input
                                    type="radio"
                                    name="order_modal_shipping_type"
                                    value="envio_incluido"
                                    bind:group={orderForm.shipping_type}
                                    class="text-sky-500 focus:ring-0"
                                />
                                <span class="font-medium text-[11px] leading-tight">📦 Envío Incluido (Paga empresa)</span>
                            </label>
                        </div>
                    </fieldset>
                </div>

                <!-- SELECTOR VISUAL DE CALENDARIO -->
                <div>
                    <OrderDateSelector
                        bind:value={orderForm.committed_delivery_at}
                        {allOrdersByDate}
                        {ordersCountByDate}
                        {allScheduledOrders}
                        {getDerivedStatusBadge}
                    />
                </div>

                <!-- CONSTRUCTOR ÁGIL DE PRODUCTOS DEL PEDIDO (JUST-IN-TIME) -->
                <div class="space-y-3 pt-2 border-t border-slate-200 dark:border-[#26334D]">
                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div>
                            <span class="font-bold text-slate-900 dark:text-white text-xs">Productos del Pedido</span>
                            <p class="text-[11px] text-[#64748B] dark:text-slate-400">
                                Elige un producto base, selecciona sus atributos individuales y agrégalo al pedido en segundos.
                            </p>
                        </div>
                        <button
                            type="button"
                            onclick={openCreateProductModal}
                            class="px-2.5 py-1.5 rounded-xl bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 text-[#4F46E5] dark:text-[#06B6D4] font-semibold text-xs border border-slate-200 dark:border-slate-700 flex items-center gap-1 transition-colors"
                            title="Crear un producto base nuevo"
                        >
                            <span>+</span>
                            <span>Nuevo Producto</span>
                        </button>
                    </div>

                    <!-- Panel Constructor de Línea -->
                    <div class="p-3.5 bg-slate-50 dark:bg-[#0B0F17] rounded-2xl border {editingItemIndex !== null ? 'border-[#4F46E5] ring-2 ring-[#4F46E5]/15' : 'border-slate-200 dark:border-[#26334D]'} space-y-3">
                        {#if editingItemIndex !== null}
                            <div class="flex items-center justify-between text-[11px] font-bold text-[#4F46E5] dark:text-[#06B6D4]">
                                <span>✏️ Editando línea #{editingItemIndex + 1} del pedido</span>
                                <button
                                    type="button"
                                    onclick={cancelEditingItem}
                                    class="text-slate-500 hover:text-slate-800 dark:text-slate-400 dark:hover:text-white underline"
                                >
                                    Cancelar edición
                                </button>
                            </div>
                        {/if}

                        <!-- 1. Selector de Producto Base -->
                        <div>
                            <label for="ord-builder-product" class="block font-semibold text-slate-700 dark:text-slate-300 text-[11px] mb-1">
                                Producto *
                            </label>
                            <select
                                id="ord-builder-product"
                                value={builderProductId}
                                onchange={(e) => handleBuilderProductChange(e.target.value)}
                                class="w-full bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2 text-slate-900 dark:text-white text-xs font-medium focus:outline-none focus:border-[#4F46E5]"
                            >
                                <option value="">-- Selecciona un Producto Base --</option>
                                {#each localProducts as p (p.id)}
                                    <option value={String(p.id)}>
                                        {p.name}{hasFinancialAccess ? ` — ${formatCurrency(p.base_price)}` : ''}
                                    </option>
                                {/each}
                            </select>
                        </div>

                        <!-- 2. Selectores Individuales por Atributo -->
                        {#if builderProduct && builderConfiguredAttributes.length > 0}
                            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-3">
                                {#each builderConfiguredAttributes as attr (attr.id)}
                                    <div>
                                        <label
                                            for="ord-builder-attr-{attr.id}"
                                            class="block font-semibold text-slate-700 dark:text-slate-300 text-[11px] mb-1"
                                        >
                                            {attr.name}{attr.is_required !== false ? ' *' : ''}
                                        </label>
                                        <select
                                            id="ord-builder-attr-{attr.id}"
                                            value={builderSelectedOptions[attr.id] || ''}
                                            onchange={(e) => handleBuilderOptionChange(attr.id, e.target.value)}
                                            class="w-full bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl px-2.5 py-2 text-slate-900 dark:text-white text-xs focus:outline-none focus:border-[#4F46E5]"
                                        >
                                            <option value="">-- Elegir {attr.name} --</option>
                                            {#each attr.enabled_options || [] as opt (opt.id)}
                                                <option value={String(opt.id)}>
                                                    {opt.value}{#if hasFinancialAccess && Number(opt.price_adjustment || 0) !== 0} ({Number(opt.price_adjustment) > 0 ? '+' : ''}{formatCurrency(opt.price_adjustment)}){/if}
                                                </option>
                                            {/each}
                                        </select>
                                    </div>
                                {/each}
                            </div>
                        {/if}

                        <!-- 3. Precio Unitario Editable, Cantidad, Descuento y Botón Agregar -->
                        <div class="grid grid-cols-2 sm:grid-cols-12 gap-2.5 items-end">
                            {#if hasFinancialAccess}
                                <div class="col-span-2 sm:col-span-4">
                                    <div class="flex items-center justify-between gap-1 mb-1">
                                        <label for="ord-builder-price" class="font-semibold text-slate-700 dark:text-slate-300 text-[11px]">
                                            Precio Unitario (COP) *
                                        </label>
                                        {#if builderIsManualPrice && Number(builderUnitPrice) !== Number(builderSuggestedPrice)}
                                            <button
                                                type="button"
                                                onclick={restoreSuggestedPrice}
                                                class="text-[10px] font-bold text-[#4F46E5] dark:text-[#06B6D4] hover:underline"
                                                title="Restaurar precio sugerido ({formatCurrency(builderSuggestedPrice)})"
                                            >
                                                Restaurar sugerido
                                            </button>
                                        {/if}
                                    </div>
                                    <input
                                        id="ord-builder-price"
                                        type="number"
                                        step="1"
                                        value={builderUnitPrice}
                                        oninput={(e) => handleBuilderPriceInput(e.target.value)}
                                        class="w-full bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl px-2.5 py-2 text-slate-900 dark:text-white text-xs font-mono font-semibold focus:outline-none focus:border-[#4F46E5]"
                                    />
                                </div>
                            {/if}

                            <div class="{hasFinancialAccess ? 'col-span-1 sm:col-span-2' : 'col-span-1 sm:col-span-4'}">
                                <label for="ord-builder-qty" class="block font-semibold text-slate-700 dark:text-slate-300 text-[11px] mb-1">
                                    Cantidad *
                                </label>
                                <input
                                    id="ord-builder-qty"
                                    type="number"
                                    step="1"
                                    bind:value={builderQuantity}
                                    oninput={() => { builderError = ''; }}
                                    class="w-full bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl px-2.5 py-2 text-slate-900 dark:text-white text-xs font-mono font-bold text-center focus:outline-none focus:border-[#4F46E5]"
                                />
                            </div>

                            {#if hasFinancialAccess}
                                <div class="col-span-1 sm:col-span-2">
                                    <label for="ord-builder-disc" class="block font-semibold text-slate-700 dark:text-slate-300 text-[11px] mb-1">
                                        Desc. (%)
                                    </label>
                                    <input
                                        id="ord-builder-disc"
                                        type="number"
                                        step="0.5"
                                        bind:value={builderDiscount}
                                        oninput={() => { builderError = ''; }}
                                        class="w-full bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl px-2.5 py-2 text-amber-600 dark:text-amber-300 text-xs font-mono font-semibold focus:outline-none focus:border-[#4F46E5]"
                                    />
                                </div>
                            {/if}

                            <div class="{hasFinancialAccess ? 'col-span-2 sm:col-span-4' : 'col-span-1 sm:col-span-8'}">
                                <button
                                    type="button"
                                    onclick={addOrUpdateBuilderItem}
                                    class="w-full px-3 py-2 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-xs flex items-center justify-center gap-1.5 transition-colors"
                                >
                                    <span>{editingItemIndex !== null ? '✓' : '+'}</span>
                                    <span>{editingItemIndex !== null ? 'Actualizar Línea' : 'Agregar al Pedido'}</span>
                                </button>
                            </div>
                        </div>

                        {#if builderError}
                            <div class="text-[11px] text-rose-600 dark:text-rose-400 font-semibold flex items-center gap-1.5">
                                <span>⚠️</span>
                                <span>{builderError}</span>
                            </div>
                        {/if}
                    </div>

                    <!-- Resumen de Líneas Agregadas al Pedido -->
                    {#if orderForm.items.length === 0}
                        <div class="p-5 text-center border-2 border-dashed border-slate-200 dark:border-slate-800 rounded-2xl text-slate-400 text-xs">
                            Aún no has agregado productos a este pedido. Selecciona un producto arriba y haz clic en <strong>"+ Agregar al Pedido"</strong>.
                        </div>
                    {:else}
                        <div class="space-y-2">
                            <div class="flex items-center justify-between text-[11px] font-bold text-slate-500 dark:text-slate-400 px-1">
                                <span>Líneas del Pedido ({orderForm.items.length})</span>
                                <span>Puedes editar cantidad/precio en línea o pulsar ✏️ para cambiar atributos</span>
                            </div>

                            {#each orderForm.items as item, idx}
                                <div class="p-3 bg-white dark:bg-[#0B0F17] rounded-xl border {editingItemIndex === idx ? 'border-[#4F46E5] bg-indigo-50/30 dark:bg-indigo-950/20' : 'border-slate-200 dark:border-[#26334D]'} grid grid-cols-12 gap-2.5 items-end">
                                    <!-- Producto y Atributos -->
                                    <div class="col-span-12 {hasFinancialAccess ? 'sm:col-span-4' : 'sm:col-span-8'} min-w-0">
                                        <span class="font-bold text-slate-900 dark:text-white text-xs block truncate">
                                            {item.product_name || localProducts.find((p) => Number(p.id) === Number(item.product_id))?.name || 'Producto'}
                                        </span>
                                        {#if item.variant_summary}
                                            <span class="inline-block mt-1 px-2 py-0.5 rounded-md text-[10px] font-semibold bg-indigo-50 dark:bg-indigo-500/15 text-[#4F46E5] dark:text-indigo-300 border border-indigo-200/70 dark:border-indigo-500/30">
                                                {item.variant_summary}
                                            </span>
                                        {:else}
                                            <span class="text-[10px] text-slate-400 italic">Sin atributos</span>
                                        {/if}
                                    </div>

                                    <!-- Cantidad inline -->
                                    <div class="col-span-4 {hasFinancialAccess ? 'sm:col-span-2' : 'sm:col-span-2'}">
                                        <label for="ord-line-qty-{idx}" class="block text-[10px] font-bold uppercase text-[#64748B] dark:text-slate-400 mb-1">Cant.</label>
                                        <input
                                            id="ord-line-qty-{idx}"
                                            type="number"
                                            step="1"
                                            min="1"
                                            bind:value={item.quantity}
                                            oninput={(e) => (item.quantity = Math.max(1, Math.round(Number(e.target.value)) || 1))}
                                            required
                                            class="w-full bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg px-2 py-1.5 text-slate-900 dark:text-white text-xs font-mono font-bold text-center focus:outline-none focus:border-[#4F46E5]"
                                        />
                                    </div>

                                    {#if hasFinancialAccess}
                                        <!-- Precio Unitario inline -->
                                        <div class="col-span-4 sm:col-span-2">
                                            <label for="ord-line-price-{idx}" class="block text-[10px] font-bold uppercase text-[#64748B] dark:text-slate-400 mb-1">Precio Unit.</label>
                                            <input
                                                id="ord-line-price-{idx}"
                                                type="number"
                                                min="0"
                                                step="1"
                                                bind:value={item.unit_price}
                                                class="w-full bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg px-2 py-1.5 text-slate-900 dark:text-slate-200 text-xs font-mono font-medium focus:outline-none focus:border-[#4F46E5]"
                                            />
                                        </div>

                                        <!-- Descuento inline -->
                                        <div class="col-span-4 sm:col-span-1">
                                            <label for="ord-line-disc-{idx}" class="block text-[10px] font-bold uppercase text-[#64748B] dark:text-slate-400 mb-1">Desc%</label>
                                            <input
                                                id="ord-line-disc-{idx}"
                                                type="number"
                                                min="0"
                                                max="100"
                                                step="0.5"
                                                bind:value={item.discount_percentage}
                                                class="w-full bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg px-1.5 py-1.5 text-amber-600 dark:text-amber-300 text-xs font-mono font-medium focus:outline-none focus:border-[#4F46E5]"
                                            />
                                        </div>

                                        <!-- Subtotal + Acciones -->
                                        <div class="col-span-12 sm:col-span-3 flex items-end justify-between gap-1.5">
                                            <div class="flex-1 min-w-0">
                                                <span class="block text-[10px] font-bold uppercase text-[#64748B] dark:text-slate-400 mb-1">Subtotal</span>
                                                <div class="w-full bg-slate-50 dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-lg px-2 py-1.5 text-emerald-600 dark:text-emerald-400 text-xs font-mono font-bold truncate">
                                                    {formatCurrency(calculateItemSubtotal(item))}
                                                </div>
                                            </div>
                                            <div class="flex items-center gap-1 pb-0.5 shrink-0">
                                                <button
                                                    type="button"
                                                    onclick={() => startEditingItem(idx)}
                                                    class="p-1.5 rounded-lg text-slate-500 hover:text-[#4F46E5] dark:hover:text-[#06B6D4] hover:bg-indigo-50 dark:hover:bg-indigo-950/30 transition-colors"
                                                    title="Editar atributos de esta línea"
                                                >
                                                    ✏️
                                                </button>
                                                <button
                                                    type="button"
                                                    onclick={() => removeItem(idx)}
                                                    class="p-1.5 rounded-lg text-slate-400 hover:text-rose-500 dark:hover:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/20 transition-colors"
                                                    title="Quitar producto"
                                                >
                                                    ✕
                                                </button>
                                            </div>
                                        </div>
                                    {:else}
                                        <div class="col-span-8 sm:col-span-2 flex items-center justify-end gap-1 pb-1">
                                            <button
                                                type="button"
                                                onclick={() => startEditingItem(idx)}
                                                class="p-1.5 rounded-lg text-slate-500 hover:text-[#4F46E5] dark:hover:text-[#06B6D4] hover:bg-indigo-50 dark:hover:bg-indigo-950/30 transition-colors"
                                                title="Editar atributos de esta línea"
                                            >
                                                ✏️
                                            </button>
                                            <button
                                                type="button"
                                                onclick={() => removeItem(idx)}
                                                class="p-1.5 rounded-lg text-slate-400 hover:text-rose-500 dark:hover:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/20 transition-colors"
                                                title="Quitar producto"
                                            >
                                                ✕
                                            </button>
                                        </div>
                                    {/if}
                                </div>
                            {/each}
                        </div>
                    {/if}
                </div>

                <!-- NOTAS -->
                <div>
                    <label for="ord-modal-notes" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Notas / Instrucciones Especiales</label>
                    <input
                        id="ord-modal-notes"
                        type="text"
                        bind:value={orderForm.notes}
                        placeholder="Ej. Entregar en portería, medidas especiales..."
                        class="w-full bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5] text-xs"
                    />
                </div>

                <!-- SECCIÓN DE ABONO INICIAL (SOLO AL CREAR Y CON PERMISOS FINANCIEROS) -->
                {#if hasFinancialAccess && !isEditing}
                    <div class="pt-3 border-t border-slate-200 dark:border-[#26334D] space-y-3">
                        <label class="flex items-center gap-2 cursor-pointer select-none">
                            <input
                                type="checkbox"
                                bind:checked={orderForm.has_initial_deposit}
                                class="rounded bg-white dark:bg-slate-950 border-slate-200 dark:border-slate-800 text-[#4F46E5] focus:ring-0"
                            />
                            <span class="font-bold text-slate-900 dark:text-white text-xs">Registrar Abono Inicial en este Pedido</span>
                        </label>

                        {#if orderForm.has_initial_deposit}
                            <div class="p-4 bg-slate-50 dark:bg-[#0B0F17] rounded-2xl border border-emerald-500/30 space-y-3">
                                <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                    <div>
                                        <label for="ord-modal-deposit" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Monto del Abono ($) *</label>
                                        <CurrencyInput bind:value={orderForm.initial_deposit} id="ord-modal-deposit" required placeholder="0" />
                                    </div>

                                    <div>
                                        <label for="ord-modal-method" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Método de Pago *</label>
                                        <select
                                            id="ord-modal-method"
                                            bind:value={orderForm.payment_method}
                                            class="w-full bg-white dark:bg-slate-900 border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-2 text-slate-900 dark:text-white text-xs focus:outline-none focus:border-[#4F46E5]"
                                        >
                                            <option value="transfer">Transferencia / Nequi / Daviplata</option>
                                            <option value="cash">Efectivo</option>
                                            <option value="card">Tarjeta</option>
                                            <option value="other">Otro medio</option>
                                        </select>
                                    </div>
                                </div>

                                <div>
                                    <label for="ord-modal-voucher" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">
                                        Comprobante o Foto del Pago (Opcional, máx 5MB)
                                    </label>
                                    <input
                                        id="ord-modal-voucher"
                                        type="file"
                                        accept="image/*,.pdf"
                                        onchange={onInitialVoucherChange}
                                        class="w-full text-slate-500 dark:text-slate-400 text-xs file:mr-3 file:py-1.5 file:px-3 file:rounded-xl file:border-0 file:text-xs file:font-semibold file:bg-slate-100 dark:file:bg-slate-800 file:text-slate-700 dark:file:text-slate-200 hover:file:bg-slate-200 dark:hover:file:bg-slate-700"
                                    />
                                </div>
                            </div>
                        {/if}
                    </div>
                {/if}

                <!-- SECCIÓN DE GESTIÓN DE ABONOS Y COBROS PROGRAMADOS (MODO EDICIÓN CON ACCESO FINANCIERO) -->
                {#if hasFinancialAccess && (editingOrder?.id || orderForm.id)}
                    <div class="pt-3 border-t border-slate-200 dark:border-[#26334D] space-y-3">
                        <div>
                            <h4 class="font-bold text-slate-900 dark:text-white text-xs flex items-center gap-1.5">
                                <span>💳</span>
                                <span>Abonos del Pedido y Cobros Programados</span>
                            </h4>
                            <p class="text-[11px] text-[#64748B] dark:text-slate-400">
                                Registra pagos recibidos o programa fechas futuras de cobro respetando el total con descuentos.
                            </p>
                        </div>

                        <OrderPaymentsManager
                            orderId={editingOrder?.id || orderForm.id}
                            orderTotal={totalAmount}
                            payments={localPayments}
                            paymentSchedules={localPaymentSchedules}
                            allowVoucher={false}
                            compact={true}
                            onUpdated={handlePaymentsManagerUpdated}
                        />
                    </div>
                {/if}

                <!-- TOTAL, DESGLOSE DE SALDO EN VIVO Y BOTONES -->
                <div class="pt-3 border-t border-slate-200 dark:border-[#26334D] space-y-3">
                    {#if hasFinancialAccess}
                        {#if !isEditing && orderForm.has_initial_deposit && Number(orderForm.initial_deposit) > 0}
                            <div class="p-3.5 bg-slate-50 dark:bg-[#0B0F17] rounded-2xl border border-slate-200 dark:border-[#26334D] space-y-2 text-xs">
                                <div class="flex justify-between items-center text-[#64748B] dark:text-slate-400">
                                    <span>Subtotal / Total del Pedido:</span>
                                    <span class="font-mono font-bold text-slate-900 dark:text-white text-sm">{formatCurrency(totalAmount)}</span>
                                </div>
                                <div class="flex justify-between items-center text-emerald-600 dark:text-emerald-400">
                                    <span>Abono Inicial (-):</span>
                                    <span class="font-mono font-bold">- {formatCurrency(orderForm.initial_deposit)}</span>
                                </div>
                                <div class="flex justify-between items-center pt-2 border-t border-slate-200 dark:border-[#26334D] font-bold">
                                    <span class="text-slate-700 dark:text-slate-300">Saldo Faltante a Cobrar:</span>
                                    <span class="font-mono text-sm {initialPendingBalance > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-emerald-600 dark:text-emerald-400'}">
                                        {initialPendingBalance > 0 ? formatCurrency(initialPendingBalance) : '✓ Total Cubierto ($0)'}
                                    </span>
                                </div>
                            </div>
                        {/if}
                    {/if}

                    <div class="flex items-center justify-between">
                        {#if hasFinancialAccess}
                            <div class="text-xs">
                                <span class="text-[#64748B] dark:text-slate-400">Total del Pedido: </span>
                                <span class="font-mono font-bold text-emerald-600 dark:text-emerald-400 text-base">{formatCurrency(totalAmount)}</span>
                            </div>
                        {:else}
                            <div></div>
                        {/if}

                        <div class="flex items-center gap-2">
                            <button
                                type="button"
                                onclick={closeModal}
                                class="px-4 py-2 rounded-xl bg-slate-100 dark:bg-slate-800 hover:bg-slate-200 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-300 font-semibold"
                            >
                                Cancelar
                            </button>
                            <button
                                type="submit"
                                disabled={processing}
                                class="px-5 py-2 rounded-xl bg-[#4F46E5] hover:bg-[#4338CA] text-white font-medium shadow-sm disabled:opacity-50"
                            >
                                {processing ? (isEditing ? 'Guardando...' : 'Creando...') : (isEditing ? 'Guardar Cambios' : 'Crear Pedido')}
                            </button>
                        </div>
                    </div>
                </div>
            </form>
        </div>
    </div>
{/if}

<!-- MODAL FLOTANTE DE CREACIÓN RÁPIDA DE CLIENTE -->
<QuickCreateModal
    bind:isOpen={quickCustomerModalOpen}
    type="customer"
    onSuccess={handleQuickCustomerSuccess}
/>

<!-- MODAL COMPLETO DE PRODUCTO EN CONTEXTO ASYNC (Nota 7, 8, 9) -->
<ProductFormModal
    bind:isOpen={productModalOpen}
    asyncMode={true}
    {productTypes}
    {workflows}
    {rawMaterials}
    {orthogonalAttributes}
    {attributes}
    {unitsOfMeasure}
    {errors}
    onSuccess={handleProductCreated}
/>

<PurchaseOrderModal
    open={showPurchaseOrderModal}
    order={editingOrder}
    onClose={() => {
        showPurchaseOrderModal = false;
    }}
/>
