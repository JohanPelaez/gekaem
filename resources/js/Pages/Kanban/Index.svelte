<script>
    import { untrack } from "svelte";
    import { router, Link, page } from "@inertiajs/svelte";
    import AppLayout from "../../Layouts/AppLayout.svelte";
    import { csrfFetch } from "../../Utils/csrfFetch";
    import { canViewPrices } from "../../Utils/permissions";
    import {
        kanbanBoardScroll,
        fitKanbanViewport,
    } from "../../Utils/kanbanBoardScroll";
    import OrderFormModal from "../../Components/OrderFormModal.svelte";
    import {
        getTaskProductName,
        getTaskVariantSummary,
        getTaskFullLabel,
    } from "../../Utils/taskDisplay.js";
    import OrderStatusModal from "./OrderStatusModal.svelte";
    import OrderDetailModal from "./OrderDetailModal.svelte";
    import ProductionTaskDetailModal from "./ProductionTaskDetailModal.svelte";
    import ProductFormModal from "../../Components/ProductFormModal.svelte";
    import PurchaseOrderModal from "../../Components/PurchaseOrderModal.svelte";

    let {
        workflows = [],
        orders = [],
        orderStatuses = [],
        shippedOrdersCount = 0,
        allScheduledOrders = [],
        ordersCountByDate = {},
        customers = [],
        products = [],
        productTypes = [],
        rawMaterials = [],
        orthogonalAttributes = [],
        attributes = [],
        unitsOfMeasure = [],
        selectedOrderId = null,
        currentView = null,
        errors = {},
    } = $props();

    let authUser = $derived(page.props.auth?.user);
    let hasFinancialAccess = $derived(canViewPrices(authUser));
    let isOwnerOrAdmin = $derived(
        Boolean(
            authUser?.is_super_admin ||
                authUser?.role === "owner" ||
                authUser?.role === "admin",
        ),
    );
    let isCeo = $derived(
        Boolean(authUser?.is_super_admin || authUser?.role === "owner"),
    );

    let showPurchaseOrderModal = $state(false);
    let purchaseOrderTarget = $state(null);

    function openPurchaseOrderModal(order) {
        if (!order?.id) return;
        purchaseOrderTarget = order;
        showPurchaseOrderModal = true;
    }

    let localShippedCount = $state(0);
    $effect(() => {
        const incoming = shippedOrdersCount;
        untrack(() => {
            localShippedCount = Number(incoming || 0);
        });
    });

    // Toast de confirmación al enviar pedido al Historial
    let historyToast = $state({ visible: false, message: "" });
    let historyToastTimer = null;
    function showHistoryToast(message) {
        if (historyToastTimer) clearTimeout(historyToastTimer);
        historyToast = { visible: true, message };
        historyToastTimer = setTimeout(() => {
            historyToast = { visible: false, message: "" };
        }, 6000);
    }

    // Copia local de pedidos para optimismo reactivo
    let localOrders = $state([]);
    $effect(() => {
        const incoming = orders;
        untrack(() => {
            localOrders = JSON.parse(JSON.stringify(incoming || []));
        });
    });

    // Copia local de estados de pedido ordenados por posición
    let localStatuses = $state([]);
    $effect(() => {
        const incoming = orderStatuses;
        untrack(() => {
            localStatuses = JSON.parse(JSON.stringify(incoming || [])).toSorted(
                (a, b) => (a.position || 0) - (b.position || 0),
            );
        });
    });

    // ID del pedido actualmente abierto en vista aislada
    let activeOrderId = $state(null);
    // Vista general: 'kanban' (Tablero de Pedidos) | 'workflows' (Tablero de Trabajo) | 'table' (Tabla de Producción)
    let generalViewMode = $state("kanban");

    // Estados reactivos dedicados para el Tablero de Trabajo (Punto 2)
    let defaultWorkflowId = $derived(
        workflows.find((w) => w.is_default)?.id || workflows[0]?.id || null,
    );
    let selectedWorkflowId = $state(null);
    let selectedCustomerId = $state("all");
    let selectedOrderIdFilter = $state("all");
    let selectedStageFilter = $state("all");
    let selectedDateFilter = $state("all");
    let workflowSearchQuery = $state("");

    $effect(() => {
        if (!selectedWorkflowId && defaultWorkflowId) {
            selectedWorkflowId = defaultWorkflowId;
        }
    });

    function handleWorkflowFilterChange() {
        selectedStageFilter = "all";
    }

    $effect(() => {
        const incomingId = selectedOrderId;
        const incomingView = currentView;
        untrack(() => {
            if (incomingId) {
                activeOrderId = Number(incomingId);
            } else if (typeof window !== "undefined") {
                const params = new URLSearchParams(window.location.search);
                const ordId = params.get("order_id");
                if (ordId) {
                    activeOrderId = Number(ordId);
                }
            }
            if (incomingView === "workflows") {
                generalViewMode = "workflows";
            } else if (typeof window !== "undefined") {
                const params = new URLSearchParams(window.location.search);
                if (params.get("view") === "workflows") {
                    generalViewMode = "workflows";
                }
            }
        });
    });

    // Filtros progresivos reactivos
    let filters = $state({
        customerId: "",
        status: "all",
        dateRange: "all", // 'all' | 'late' | 'today' | 'week'
        workflowId: "",
        productId: "",
        productTypeId: "",
        search: "",
    });

    // Drag & Drop para Pedidos Macro y Tareas de Flujo
    let draggedOrderId = $state(null);
    let dragOverMacroStatusId = $state(null);
    let draggedTaskId = $state(null);
    let dragOverStageId = $state(null);
    let isMoving = $state(false);
    let isDraggingCard = $derived(Boolean(draggedOrderId || draggedTaskId));

    // Referencias y estado de scroll horizontal para los 3 modos de tablero Kanban
    let macroBoardEl = $state(null);
    let workflowBoardEl = $state(null);
    let isolatedBoardEl = $state(null);

    let macroScrollState = $state({
        canScrollLeft: false,
        canScrollRight: false,
        isDraggingNearEdge: null,
    });
    let workflowScrollState = $state({
        canScrollLeft: false,
        canScrollRight: false,
        isDraggingNearEdge: null,
    });
    let isolatedScrollState = $state({
        canScrollLeft: false,
        canScrollRight: false,
        isDraggingNearEdge: null,
    });

    function scrollBoardBy(boardEl, deltaX) {
        if (!boardEl) return;
        boardEl.scrollBy({ left: deltaX, behavior: "smooth" });
    }

    // Modales
    let isStatusModalOpen = $state(false);
    let isOrderFormOpen = $state(false);
    let isEditingOrder = $state(false);
    let editingOrder = $state(null);

    $effect(() => {
        if (generalViewMode !== "kanban" || activeOrderId !== null) {
            isStatusModalOpen = false;
        }
    });

    // Modal de Detalle Completo de Pedido (reactivo por ID contra localOrders)
    let isDetailModalOpen = $state(false);
    let selectedDetailOrderId = $state(null);
    let selectedDetailOrder = $derived(
        selectedDetailOrderId !== null
            ? (localOrders.find(
                  (o) => Number(o.id) === Number(selectedDetailOrderId),
              ) ?? null)
            : null,
    );
    let highlightedTaskId = $state(null);

    // Modal de Ficha Técnica de Producción al tocar una card de Producto (Punto 2)
    let selectedTaskDetail = $state(null);
    let isTaskDetailModalOpen = $state(false);

    // Modal de Edición de Receta / Producto
    let editingProductForBOM = $state(null);
    let isProductFormOpen = $state(false);

    // --- FUNCIONES HELPER SEGURAS ---
    function getOrderTasks(order) {
        return (
            order?.production_tasks ??
            order?.productionTasks ??
            order?.tasks ??
            []
        );
    }

    function getTaskVariant(task) {
        return task?.product_variant ?? task?.productVariant ?? null;
    }

    function getTaskProduct(task) {
        return getTaskVariant(task)?.product ?? task?.product ?? null;
    }

    function getTaskStage(task) {
        return task?.current_stage ?? task?.currentStage ?? null;
    }

    function getTaskWorkflowId(task) {
        return Number(
            task?.workflow_id ??
                task?.workflow?.id ??
                getTaskProduct(task)?.workflow_id ??
                0,
        );
    }

    function formatLocalDateKey(date) {
        const y = date.getFullYear();
        const m = String(date.getMonth() + 1).padStart(2, "0");
        const d = String(date.getDate()).padStart(2, "0");
        return `${y}-${m}-${d}`;
    }

    function getOrderDateKey(ord) {
        if (!ord) return "";
        if (
            ord.promised_date &&
            /^\d{4}-\d{2}-\d{2}/.test(String(ord.promised_date).trim())
        ) {
            return String(ord.promised_date).trim().slice(0, 10);
        }
        if (
            ord.delivery_date_key &&
            /^\d{4}-\d{2}-\d{2}$/.test(ord.delivery_date_key)
        ) {
            return ord.delivery_date_key;
        }
        const raw =
            ord.committed_delivery_at ||
            ord.predicted_delivery_at ||
            ord.delivery_date ||
            "";
        if (!raw) return "";
        const match = String(raw)
            .trim()
            .match(/^(\d{4}-\d{2}-\d{2})/);
        return match ? match[1] : "";
    }

    function matchesWorkflowDateFilter(order, dateFilter) {
        if (!dateFilter || dateFilter === "all") return true;
        const dateKey = getOrderDateKey(order);
        if (!dateKey) return false;

        const now = new Date();
        const todayKey = formatLocalDateKey(now);

        if (dateFilter === "overdue") {
            return dateKey < todayKey;
        }
        if (dateFilter === "today") {
            return dateKey === todayKey;
        }
        if (dateFilter === "week") {
            const next7 = new Date(
                now.getFullYear(),
                now.getMonth(),
                now.getDate() + 7,
            );
            const next7Key = formatLocalDateKey(next7);
            return dateKey >= todayKey && dateKey <= next7Key;
        }
        if (dateFilter === "month") {
            const currentMonthPrefix = todayKey.slice(0, 7);
            return dateKey.startsWith(currentMonthPrefix);
        }
        return true;
    }

    // Mapa reactivo de pedidos por fecha para el mini-calendario
    let allOrdersByDate = $derived.by(() => {
        const map = {};
        const combined = [
            ...(Array.isArray(allScheduledOrders) ? allScheduledOrders : []),
            ...(Array.isArray(localOrders) ? localOrders : []),
        ];

        const seenIds = new Set();
        for (const ord of combined) {
            if (!ord || seenIds.has(ord.id)) continue;
            seenIds.add(ord.id);
            const key = getOrderDateKey(ord);
            if (!key) continue;
            if (!map[key]) {
                map[key] = [];
            }
            map[key].push(ord);
        }
        return map;
    });

    // Pedido actualmente seleccionado en el Nivel 2
    let activeOrder = $derived(
        activeOrderId
            ? (localOrders.find(
                  (o) => Number(o.id) === Number(activeOrderId),
              ) ?? null)
            : null,
    );

    // Flujos únicos presentes en las tareas del pedido activo
    let orderWorkflows = $derived.by(() => {
        if (!activeOrder) return [];
        const tasks = getOrderTasks(activeOrder);
        const map = new Map();

        for (const task of tasks) {
            const wfId = getTaskWorkflowId(task);
            const fullWf =
                workflows.find((w) => Number(w.id) === wfId) ?? task.workflow;
            if (fullWf && fullWf.id) {
                const id = Number(fullWf.id);
                if (!map.has(id)) {
                    map.set(id, {
                        ...fullWf,
                        stages: fullWf.stages ?? fullWf.workflow_stages ?? [],
                        tasksCount: 0,
                    });
                }
                map.get(id).tasksCount++;
            }
        }

        if (map.size === 0 && workflows.length > 0) {
            const fallbackWf =
                workflows.find((w) => w.is_default) ?? workflows[0];
            map.set(Number(fallbackWf.id), {
                ...fallbackWf,
                stages: fallbackWf.stages ?? fallbackWf.workflow_stages ?? [],
                tasksCount: tasks.length,
            });
        }

        return Array.from(map.values());
    });

    // ID del flujo seleccionado dentro del pedido
    let selectedOrderWorkflowId = $state(null);

    // Flujo activo en el pedido con fallback automático al primero
    let activeOrderWorkflow = $derived.by(() => {
        if (orderWorkflows.length === 0) return null;
        if (selectedOrderWorkflowId) {
            const found = orderWorkflows.find(
                (w) => Number(w.id) === Number(selectedOrderWorkflowId),
            );
            if (found) return found;
        }
        return orderWorkflows[0];
    });

    // Etapas ordenadas del flujo activo del pedido
    let activeOrderStages = $derived.by(() => {
        if (!activeOrderWorkflow) return [];
        const stages = activeOrderWorkflow.stages ?? [];
        return [...stages].sort(
            (a, b) => (a.position || 0) - (b.position || 0),
        );
    });

    // Flujo activo para la vista Tablero de Trabajo (Kanban de Flujos)
    let currentSelectedWorkflow = $derived.by(() => {
        if (!workflows || workflows.length === 0) return null;
        if (selectedWorkflowId) {
            const found = workflows.find(
                (w) => Number(w.id) === Number(selectedWorkflowId),
            );
            if (found) return found;
        }
        return workflows.find((w) => w.is_default) || workflows[0];
    });

    // Etapas ordenadas del flujo seleccionado en modo Tablero de Trabajo
    let currentWorkflowStages = $derived.by(() => {
        if (!currentSelectedWorkflow) return [];
        const stages =
            currentSelectedWorkflow.stages ??
            currentSelectedWorkflow.workflow_stages ??
            [];
        return [...stages].sort(
            (a, b) => (a.position || 0) - (b.position || 0),
        );
    });

    // Etapas visibles en el Tablero de Trabajo (todas o únicamente la etapa filtrada)
    let visibleWorkflowStages = $derived.by(() => {
        if (
            selectedStageFilter === "all" ||
            String(selectedStageFilter).trim() === ""
        ) {
            return currentWorkflowStages;
        }
        const targetId = Number(selectedStageFilter);
        const filtered = currentWorkflowStages.filter(
            (s) => Number(s.id) === targetId,
        );
        return filtered.length > 0 ? filtered : currentWorkflowStages;
    });

    // Único $derived del Tablero de Trabajo: aplica todos los filtros y agrupa tareas por etapa efectiva
    let workflowBoardState = $derived.by(() => {
        const map = new Map();
        const filteredTasks = [];

        if (!currentSelectedWorkflow || currentWorkflowStages.length === 0) {
            return { tasksByStageId: map, filteredTasks };
        }

        const validStageIds = new Set();
        for (const stage of currentWorkflowStages) {
            const stageId = Number(stage.id);
            validStageIds.add(stageId);
            map.set(stageId, []);
        }

        const firstStageId = Number(currentWorkflowStages[0].id);
        const activeWfId = Number(currentSelectedWorkflow.id);
        const search = workflowSearchQuery.trim().toLowerCase();
        const hasCustomerFilter =
            selectedCustomerId !== "all" &&
            String(selectedCustomerId).trim() !== "";
        const hasOrderFilter =
            selectedOrderIdFilter !== "all" &&
            String(selectedOrderIdFilter).trim() !== "";
        const hasStageFilter =
            selectedStageFilter !== "all" &&
            String(selectedStageFilter).trim() !== "";

        for (const order of localOrders) {
            if (order.derived_status === "delivered") continue;

            // Filtro por Cliente
            if (
                hasCustomerFilter &&
                Number(order.customer_id) !== Number(selectedCustomerId)
            ) {
                continue;
            }

            // Filtro por Pedido específico
            if (
                hasOrderFilter &&
                Number(order.id) !== Number(selectedOrderIdFilter)
            ) {
                continue;
            }

            // Filtro por Fecha de Entrega (promised_date local YYYY-MM-DD)
            if (!matchesWorkflowDateFilter(order, selectedDateFilter)) {
                continue;
            }

            const ordTasks = getOrderTasks(order);
            for (const task of ordTasks) {
                const variant = getTaskVariant(task);
                const product = getTaskProduct(task);
                const taskWfId = getTaskWorkflowId(task);

                // Determinar si la tarea pertenece a este flujo de trabajo
                const belongsToWorkflow =
                    Number(product?.workflow_id) === activeWfId ||
                    taskWfId === activeWfId ||
                    (task.current_stage_id &&
                        validStageIds.has(Number(task.current_stage_id)));

                if (!belongsToWorkflow) {
                    continue;
                }

                // Resolución de effectiveStageId (coincide con etapa del flujo o cae en la primera etapa)
                const rawStageId = Number(task.current_stage_id);
                const effectiveStageId =
                    rawStageId && validStageIds.has(rawStageId)
                        ? rawStageId
                        : firstStageId;

                // Filtro por Etapa / Columna del flujo
                if (
                    hasStageFilter &&
                    Number(effectiveStageId) !== Number(selectedStageFilter)
                ) {
                    continue;
                }

                // Búsqueda textual por producto, variante, SKU, # de pedido o cliente
                if (search) {
                    const prodName = (
                        product?.name ||
                        task.item_name_snapshot ||
                        ""
                    ).toLowerCase();
                    const itemSnap = (
                        task.item_name_snapshot || ""
                    ).toLowerCase();
                    const varName = (
                        variant?.name ||
                        variant?.name_label ||
                        ""
                    ).toLowerCase();
                    const varLabel = (variant?.name_label || "").toLowerCase();
                    const sku = (
                        variant?.sku ||
                        product?.barcode ||
                        ""
                    ).toLowerCase();
                    const custName = (order.customer?.name || "").toLowerCase();
                    const orderIdStr = String(order.id || "");
                    const orderIdHash = `#${orderIdStr}`;
                    const orderNumStr = String(order.order_number || "");
                    const orderNumHash = orderNumStr ? `#${orderNumStr}` : "";

                    const matchesSearch =
                        prodName.includes(search) ||
                        itemSnap.includes(search) ||
                        varName.includes(search) ||
                        varLabel.includes(search) ||
                        sku.includes(search) ||
                        custName.includes(search) ||
                        orderIdStr.includes(search) ||
                        orderIdHash.includes(search) ||
                        orderNumStr.includes(search) ||
                        orderNumHash.includes(search);

                    if (!matchesSearch) {
                        continue;
                    }
                }

                const enrichedTask = {
                    ...task,
                    order_id: order.id,
                    order_number: order.order_number,
                    customer_name: order.customer?.name ?? "Cliente",
                    order_status_name:
                        order.order_status?.name ?? order.derived_status,
                    committed_delivery_at: order.committed_delivery_at,
                    promised_date: order.promised_date,
                    effective_stage_id: effectiveStageId,
                    order,
                    workflow: currentSelectedWorkflow,
                };

                map.get(effectiveStageId).push(enrichedTask);
                filteredTasks.push(enrichedTask);
            }
        }

        return { tasksByStageId: map, filteredTasks };
    });

    let tasksByStageId = $derived(workflowBoardState.tasksByStageId);
    let globalWorkflowTasks = $derived(workflowBoardState.filteredTasks);

    // Tareas del pedido que corresponden al flujo seleccionado
    let activeOrderTasks = $derived.by(() => {
        if (!activeOrder || !activeOrderWorkflow) return [];
        const tasks = getOrderTasks(activeOrder);
        const activeWfId = Number(activeOrderWorkflow.id);

        return tasks.filter((t) => {
            const taskWfId = getTaskWorkflowId(t);
            return (
                taskWfId === activeWfId ||
                (!taskWfId && activeOrderWorkflowsCount === 1)
            );
        });
    });

    let activeOrderWorkflowsCount = $derived(orderWorkflows.length);

    // Evalúa si una tarea individual coincide con los filtros específicos de producto
    function taskMatchesSpecificFilters(task) {
        if (
            filters.workflowId &&
            getTaskWorkflowId(task) !== Number(filters.workflowId)
        ) {
            return false;
        }

        const variant = getTaskVariant(task);
        const product = getTaskProduct(task);

        if (filters.productTypeId) {
            const pType =
                product?.product_type_id ??
                product?.productType?.id ??
                variant?.product?.product_type_id;
            if (Number(pType) !== Number(filters.productTypeId)) {
                return false;
            }
        }

        if (filters.productId) {
            const prodId = product?.id ?? variant?.product_id;
            if (Number(prodId) !== Number(filters.productId)) {
                return false;
            }
        }

        return true;
    }

    // Filtrado reactivo de pedidos para el Tablero General
    let filteredOrders = $derived.by(() => {
        const now = new Date();
        now.setHours(0, 0, 0, 0);

        const endOfWeek = new Date(now);
        endOfWeek.setDate(
            now.getDate() + (7 - (now.getDay() === 0 ? 7 : now.getDay())),
        );
        endOfWeek.setHours(23, 59, 59, 999);

        return localOrders.filter((order) => {
            const tasks = getOrderTasks(order);

            // Búsqueda textual por número de pedido o nombre de cliente
            if (filters.search.trim()) {
                const term = filters.search.toLowerCase().trim();
                const numStr = String(order.order_number || "");
                const clientName = (order.customer?.name || "").toLowerCase();
                if (!numStr.includes(term) && !clientName.includes(term)) {
                    return false;
                }
            }

            // Filtro por Cliente
            if (
                filters.customerId &&
                Number(order.customer_id) !== Number(filters.customerId)
            ) {
                return false;
            }

            // Filtro por Estado (por ID o por derived_status legacy)
            if (filters.status !== "all") {
                const matches =
                    Number(order.order_status_id) === Number(filters.status) ||
                    order.derived_status === filters.status;
                if (!matches) return false;
            }

            // Filtro por Fecha de Entrega
            if (filters.dateRange !== "all" && order.committed_delivery_at) {
                const deliveryDate = new Date(order.committed_delivery_at);
                deliveryDate.setHours(0, 0, 0, 0);

                if (filters.dateRange === "late") {
                    if (deliveryDate >= now || order.derived_status === "ready")
                        return false;
                } else if (filters.dateRange === "today") {
                    if (deliveryDate.getTime() !== now.getTime()) return false;
                } else if (filters.dateRange === "week") {
                    if (deliveryDate < now || deliveryDate > endOfWeek)
                        return false;
                }
            }

            if (generalViewMode === "table") {
                const hasSpecificFilters = Boolean(
                    filters.workflowId ||
                        filters.productTypeId ||
                        filters.productId,
                );
                if (hasSpecificFilters) {
                    const hasMatchingTask = tasks.some(
                        taskMatchesSpecificFilters,
                    );
                    if (!hasMatchingTask) return false;
                }
            }

            return true;
        });
    });

    // Pedidos agrupados dinámicamente por order_status_id (Punto 1)
    let ordersByStatusId = $derived.by(() => {
        const map = new Map();
        for (const st of localStatuses) {
            map.set(st.id, []);
        }

        const firstStatusId = localStatuses[0]?.id;

        for (const order of filteredOrders) {
            let targetId = order.order_status_id;
            if (!targetId || !map.has(targetId)) {
                const found = localStatuses.find(
                    (s) => s.system_key === order.derived_status,
                );
                targetId = found ? found.id : firstStatusId;
            }

            if (targetId && map.has(targetId)) {
                map.get(targetId).push(order);
            } else if (firstStatusId && map.has(firstStatusId)) {
                map.get(firstStatusId).push(order);
            }
        }

        return map;
    });

    // Tareas individuales para la vista de tabla con filtrado directo sobre productos
    let filteredTableTasks = $derived.by(() => {
        const list = [];
        for (const order of filteredOrders) {
            const tasks = getOrderTasks(order);
            for (const task of tasks) {
                if (!taskMatchesSpecificFilters(task)) {
                    continue;
                }

                const stage = getTaskStage(task);
                const wfId = getTaskWorkflowId(task);
                const wf =
                    workflows.find((w) => Number(w.id) === wfId) ??
                    task.workflow;
                list.push({
                    ...task,
                    order_id: order.id,
                    order_number: order.order_number,
                    customer_name: order.customer?.name ?? "Cliente",
                    order_status: order.derived_status,
                    committed_delivery_at: order.committed_delivery_at,
                    current_stage: stage,
                    workflow: wf,
                    rawOrder: order,
                });
            }
        }
        return list;
    });

    function setGeneralViewMode(mode) {
        generalViewMode = mode;
        if (mode !== "kanban") {
            isStatusModalOpen = false;
        }
        if (mode === "kanban") {
            filters.workflowId = "";
            filters.productTypeId = "";
            filters.productId = "";
        }
    }

    function resetWorkflowFilters() {
        workflowSearchQuery = "";
        selectedCustomerId = "all";
        selectedOrderIdFilter = "all";
        selectedStageFilter = "all";
        selectedDateFilter = "all";
    }

    function resetFilters() {
        if (generalViewMode === "workflows") {
            resetWorkflowFilters();
            return;
        }
        filters.search = "";
        filters.customerId = "";
        filters.status = "all";
        filters.dateRange = "all";
        filters.workflowId = "";
        filters.productId = "";
        filters.productTypeId = "";
    }

    let hasActiveWorkflowFilters = $derived(
        Boolean(
            workflowSearchQuery.trim() ||
                selectedCustomerId !== "all" ||
                selectedOrderIdFilter !== "all" ||
                selectedStageFilter !== "all" ||
                selectedDateFilter !== "all",
        ),
    );

    let hasActiveFilters = $derived.by(() => {
        if (generalViewMode === "workflows") {
            return hasActiveWorkflowFilters;
        }
        const generalActive = Boolean(
            filters.search.trim() ||
                filters.customerId ||
                filters.status !== "all" ||
                filters.dateRange !== "all",
        );
        if (generalViewMode === "table") {
            return (
                generalActive ||
                Boolean(
                    filters.workflowId ||
                        filters.productId ||
                        filters.productTypeId,
                )
            );
        }
        return generalActive;
    });

    function openOrderBoard(orderId) {
        if (!orderId) return;
        isStatusModalOpen = false;
        activeOrderId = Number(orderId);
        selectedOrderWorkflowId = null;
        router.visit(`/kanban?order_id=${orderId}`, {
            preserveState: true,
            preserveScroll: true,
        });
    }

    function closeOrderBoard() {
        activeOrderId = null;
        selectedOrderWorkflowId = null;
        router.visit("/kanban", {
            preserveState: true,
            preserveScroll: true,
        });
    }

    // --- MODALES ---
    function openNewOrderModal() {
        isEditingOrder = false;
        editingOrder = null;
        isOrderFormOpen = true;
    }

    function openEditOrderModal(order) {
        const rawDate =
            order?.promised_date ||
            order?.delivery_date_key ||
            order?.committed_delivery_at ||
            order?.predicted_delivery_at ||
            "";
        const normalizedDate = rawDate
            ? String(rawDate).trim().slice(0, 10)
            : "";
        isEditingOrder = true;
        editingOrder = {
            ...order,
            promised_date: normalizedDate,
        };
        isOrderFormOpen = true;
    }

    function openDetailModal(order, taskId = null) {
        selectedDetailOrderId = order?.id ?? null;
        highlightedTaskId = taskId;
        isDetailModalOpen = true;
    }

    function syncOrderFinancials(orderId, payload) {
        localOrders = localOrders.map((o) => {
            if (Number(o.id) !== Number(orderId)) return o;
            const nextPayments = payload?.payments ?? o.payments ?? [];
            const nextSchedules =
                payload?.payment_schedules ??
                payload?.paymentSchedules ??
                o.payment_schedules ??
                [];
            const paidSum =
                Math.round(
                    nextPayments.reduce(
                        (sum, p) => sum + Number(p?.amount || 0),
                        0,
                    ) * 100,
                ) / 100;
            const totalOrder = Number(
                payload?.total_amount ?? o.total_amount ?? 0,
            );
            const pendingBalance = Math.max(
                0,
                Math.round((totalOrder - paidSum) * 100) / 100,
            );
            const paymentStatus =
                paidSum <= 0
                    ? "unpaid"
                    : paidSum >= totalOrder
                      ? "paid"
                      : "partial";
            return {
                ...o,
                payments: [...nextPayments],
                payment_schedules: [...nextSchedules],
                paid_amount: paidSum,
                pending_balance: pendingBalance,
                payment_status: paymentStatus,
            };
        });
    }

    function openTaskDetailModal(task) {
        selectedTaskDetail = task;
        isTaskDetailModalOpen = true;
    }

    function closeTaskDetailModal() {
        isTaskDetailModalOpen = false;
        selectedTaskDetail = null;
    }

    function handleEditProductRecipe(productToEdit) {
        editingProductForBOM = productToEdit;
        isProductFormOpen = true;
    }

    // --- ACCIONES MACRO PARA PEDIDOS (DRAG & DROP DINÁMICO) ---
    function handleMacroDragStart(e, orderId) {
        draggedOrderId = orderId;
        e.dataTransfer.effectAllowed = "move";
        e.dataTransfer.setData("text/plain", String(orderId));
    }

    function handleMacroDragOver(e, statusId) {
        e.preventDefault();
        e.dataTransfer.dropEffect = "move";
        dragOverMacroStatusId = statusId;
    }

    function handleMacroDrop(e, targetStatusId) {
        e.preventDefault();
        dragOverMacroStatusId = null;
        if (!draggedOrderId) return;

        updateOrderStatus(draggedOrderId, targetStatusId);
        draggedOrderId = null;
    }

    function handleMacroDragEnd() {
        draggedOrderId = null;
        dragOverMacroStatusId = null;
    }

    function syncOrderStatusFromServer(orderId, serverOrder) {
        if (!serverOrder) return;
        const localOrder = localOrders.find(
            (o) => Number(o.id) === Number(orderId),
        );
        if (!localOrder) return;

        if (
            serverOrder.order_status_id !== undefined &&
            serverOrder.order_status_id !== null
        ) {
            localOrder.order_status_id = Number(serverOrder.order_status_id);
        }

        const resolvedStatus =
            serverOrder.order_status ??
            serverOrder.orderStatus ??
            localStatuses.find(
                (s) => Number(s.id) === Number(serverOrder.order_status_id),
            ) ??
            null;

        if (resolvedStatus) {
            localOrder.order_status = resolvedStatus;
            localOrder.orderStatus = resolvedStatus;
        }

        if (serverOrder.derived_status) {
            localOrder.derived_status = serverOrder.derived_status;
        }
    }

    async function updateOrderStatus(orderId, newStatusId) {
        const order = localOrders.find((o) => o.id === orderId);
        if (!order) return;

        const targetStatus = localStatuses.find(
            (s) => s.id === Number(newStatusId),
        );
        if (!targetStatus) return;

        const movingToHistory = Boolean(targetStatus.is_history_status);
        const orderNumberSnapshot = order.order_number;

        if (movingToHistory) {
            // Remover inmediatamente del tablero activo y notificar
            localOrders = localOrders.filter((o) => o.id !== orderId);
            localShippedCount = localShippedCount + 1;
            if (
                selectedDetailOrderId !== null &&
                Number(selectedDetailOrderId) === Number(orderId)
            ) {
                isDetailModalOpen = false;
                selectedDetailOrderId = null;
            }
            if (activeOrderId && Number(activeOrderId) === Number(orderId)) {
                activeOrderId = null;
                selectedOrderWorkflowId = null;
            }
            showHistoryToast(
                `📦 Pedido #${orderNumberSnapshot} enviado al Historial de Pedidos`,
            );
        } else {
            // Actualización optimista solo del pedido (sin alterar production_tasks)
            order.order_status_id = targetStatus.id;
            order.order_status = targetStatus;
            order.orderStatus = targetStatus;
            if (
                targetStatus.system_key &&
                targetStatus.system_key !== "custom"
            ) {
                order.derived_status = targetStatus.system_key;
            }
        }

        isMoving = true;
        try {
            const res = await csrfFetch(`/kanban/orders/${orderId}/status`, {
                method: "PATCH",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({ order_status_id: targetStatus.id }),
            });

            if (!res.ok) {
                throw new Error("Error al actualizar estado del pedido");
            }

            const data = await res.json().catch(() => null);
            if (!movingToHistory && data?.order) {
                const idx = localOrders.findIndex((o) => o.id === orderId);
                if (idx !== -1) {
                    localOrders[idx] = { ...localOrders[idx], ...data.order };
                }
            }
        } catch (err) {
            console.error("Error al actualizar estado de pedido:", err);
            router.reload({ preserveScroll: true });
        } finally {
            isMoving = false;
        }
    }

    // --- ACCIONES DE MOVIMIENTO DE TAREAS DENTRO DE UN FLUJO ---
    function handleTaskDragStart(e, taskId) {
        draggedTaskId = taskId;
        e.dataTransfer.effectAllowed = "move";
        e.dataTransfer.setData("text/plain", String(taskId));
    }

    function handleTaskDragOver(e, stageId) {
        e.preventDefault();
        e.dataTransfer.dropEffect = "move";
        dragOverStageId = stageId;
    }

    function handleTaskDrop(e, targetStageId) {
        e.preventDefault();
        dragOverStageId = null;
        if (!draggedTaskId) return;

        moveTask(draggedTaskId, targetStageId);
        draggedTaskId = null;
    }

    function handleTaskDragEnd() {
        draggedTaskId = null;
        dragOverStageId = null;
    }

    async function moveTask(taskId, targetStageId) {
        const allStages = [
            ...(activeOrderStages || []),
            ...(currentWorkflowStages || []),
            ...workflows.flatMap((w) => w.stages || w.workflow_stages || []),
        ];
        const targetStage = allStages.find(
            (s) => Number(s.id) === Number(targetStageId),
        );
        if (!targetStage) return;

        let targetOrderId = null;
        let previousStageId = null;
        let previousStage = null;

        // Actualizar en todas las instancias de localOrders
        for (const ord of localOrders) {
            const tasks = getOrderTasks(ord);
            for (const task of tasks) {
                if (task.id === taskId) {
                    targetOrderId = ord.id;
                    previousStageId = task.current_stage_id;
                    previousStage =
                        task.current_stage ?? task.currentStage ?? null;
                    task.current_stage_id = targetStageId;
                    task.current_stage = targetStage;
                    task.currentStage = targetStage;
                    if (
                        ["in_progress", "done"].includes(
                            targetStage.stage_category,
                        )
                    ) {
                        task.materials_consumed = true;
                    }
                    break;
                }
            }
        }

        if (selectedTaskDetail && selectedTaskDetail.id === taskId) {
            selectedTaskDetail.current_stage_id = targetStageId;
            selectedTaskDetail.current_stage = targetStage;
            selectedTaskDetail.currentStage = targetStage;
            if (["in_progress", "done"].includes(targetStage.stage_category)) {
                selectedTaskDetail.materials_consumed = true;
            }
        }

        isMoving = true;
        try {
            const response = await csrfFetch(`/kanban/tasks/${taskId}/move`, {
                method: "PATCH",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({
                    target_stage_id: targetStageId,
                    column_position: 0,
                }),
            });

            if (!response.ok) {
                throw new Error("Error al mover la tarea en el tablero.");
            }

            const data = await response.json().catch(() => null);
            if (data?.order) {
                syncOrderStatusFromServer(
                    targetOrderId ?? data.order.id,
                    data.order,
                );
            }
        } catch (err) {
            console.error("Error moving task:", err);
            if (previousStageId !== null) {
                for (const ord of localOrders) {
                    const tasks = getOrderTasks(ord);
                    const foundTask = tasks.find((t) => t.id === taskId);
                    if (foundTask) {
                        foundTask.current_stage_id = previousStageId;
                        foundTask.current_stage = previousStage;
                        foundTask.currentStage = previousStage;
                        break;
                    }
                }
                if (selectedTaskDetail && selectedTaskDetail.id === taskId) {
                    selectedTaskDetail.current_stage_id = previousStageId;
                    selectedTaskDetail.current_stage = previousStage;
                    selectedTaskDetail.currentStage = previousStage;
                }
            } else {
                router.reload({ preserveScroll: true });
            }
        } finally {
            isMoving = false;
        }
    }

    // Modificación directa e inmediata de etapa en la tabla de producción o modal de detalle
    async function handleTableTaskStageChange(task, newStageId) {
        const stageId = Number(newStageId);
        if (!stageId) return;

        const wfId = getTaskWorkflowId(task);
        const wf =
            workflows.find((w) => Number(w.id) === wfId) ?? task.workflow;
        const stages = wf?.stages ?? wf?.workflow_stages ?? [];
        const targetStage = stages.find((s) => Number(s.id) === stageId);
        if (!targetStage) return;

        const previousStage = task.current_stage;
        const previousStageId = task.current_stage_id;

        for (const order of localOrders) {
            if (order.id === task.order_id) {
                const tasks = getOrderTasks(order);
                const foundTask = tasks.find((t) => t.id === task.id);
                if (foundTask) {
                    foundTask.current_stage_id = stageId;
                    foundTask.current_stage = targetStage;
                    foundTask.currentStage = targetStage;
                    if (
                        ["in_progress", "done"].includes(
                            targetStage.stage_category,
                        )
                    ) {
                        foundTask.materials_consumed = true;
                    }
                }
                break;
            }
        }

        try {
            const response = await csrfFetch(`/kanban/tasks/${task.id}/stage`, {
                method: "PATCH",
                headers: { "Content-Type": "application/json" },
                body: JSON.stringify({
                    stage_id: stageId,
                }),
            });

            if (!response.ok) {
                throw new Error("Error al actualizar la etapa de la tarea.");
            }

            const data = await response.json().catch(() => null);
            if (data?.order) {
                syncOrderStatusFromServer(
                    task.order_id ?? data.order.id,
                    data.order,
                );
            }
        } catch (err) {
            console.error("Error updating task stage:", err);
            for (const order of localOrders) {
                if (order.id === task.order_id) {
                    const tasks = getOrderTasks(order);
                    const foundTask = tasks.find((t) => t.id === task.id);
                    if (foundTask) {
                        foundTask.current_stage_id = previousStageId;
                        foundTask.current_stage = previousStage;
                        foundTask.currentStage = previousStage;
                    }
                    break;
                }
            }
        }
    }

    function formatCurrency(val) {
        return new Intl.NumberFormat("es-CO", {
            style: "currency",
            currency: "COP",
            maximumFractionDigits: 0,
        }).format(val || 0);
    }

    function formatDate(dateStr) {
        if (!dateStr) return "Sin fecha";
        const d = new Date(dateStr);
        return d.toLocaleDateString("es-CO", {
            day: "2-digit",
            month: "short",
        });
    }

    function getDeliveryBadge(dateStr, status) {
        if (!dateStr) return null;
        if (status === "ready" || status === "delivered") return null;

        const now = new Date();
        now.setHours(0, 0, 0, 0);

        const d = new Date(dateStr);
        d.setHours(0, 0, 0, 0);

        const diffDays = Math.round(
            (d.getTime() - now.getTime()) / (1000 * 60 * 60 * 24),
        );

        if (diffDays < 0) {
            return {
                text: `Atrasado (${Math.abs(diffDays)}d)`,
                color: "#ef4444",
            };
        }
        if (diffDays === 0) {
            return { text: "Entrega Hoy", color: "#f59e0b" };
        }
        if (diffDays === 1) {
            return { text: "Mañana", color: "#38bdf8" };
        }
        return null;
    }
</script>

<AppLayout
    title={generalViewMode === "workflows"
        ? "Flujo de Trabajo"
        : generalViewMode === "table"
          ? "Tabla de Producción"
          : "Tablero de Pedidos"}
>
    {#snippet boardScrollOverlays(boardEl, scrollState)}
        <!-- Degradados sutiles de señal visual de auto-scroll al arrastrar una tarjeta -->
        {#if isDraggingCard && scrollState.canScrollLeft}
            <div
                class="pointer-events-none absolute inset-y-0 left-0 w-16 z-10 rounded-l-2xl bg-gradient-to-r transition-opacity duration-150 {scrollState.isDraggingNearEdge ===
                'left'
                    ? 'from-[#4F46E5]/35 via-[#4F46E5]/15 to-transparent dark:from-[#4F46E5]/45 dark:via-[#4F46E5]/20'
                    : 'from-[#4F46E5]/20 via-[#4F46E5]/5 to-transparent dark:from-[#4F46E5]/25 dark:via-[#4F46E5]/10'}"
                aria-hidden="true"
            ></div>
        {/if}

        {#if isDraggingCard && scrollState.canScrollRight}
            <div
                class="pointer-events-none absolute inset-y-0 right-0 w-16 z-10 rounded-r-2xl bg-gradient-to-l transition-opacity duration-150 {scrollState.isDraggingNearEdge ===
                'right'
                    ? 'from-[#4F46E5]/35 via-[#4F46E5]/15 to-transparent dark:from-[#4F46E5]/45 dark:via-[#4F46E5]/20'
                    : 'from-[#4F46E5]/20 via-[#4F46E5]/5 to-transparent dark:from-[#4F46E5]/25 dark:via-[#4F46E5]/10'}"
                aria-hidden="true"
            ></div>
        {/if}

        <!-- Botón flotante de navegación izquierda -->
        {#if scrollState.canScrollLeft}
            <button
                type="button"
                onclick={() => scrollBoardBy(boardEl, -340)}
                class="absolute left-2 top-1/2 -translate-y-1/2 z-20 w-9 h-9 rounded-full bg-white/95 dark:bg-[#151D2C]/95 hover:bg-white dark:hover:bg-[#1E293B] text-slate-700 dark:text-slate-200 hover:text-[#4F46E5] dark:hover:text-indigo-400 border border-slate-200/90 dark:border-[#26334D] shadow-lg backdrop-blur-xs flex items-center justify-center text-xl font-bold leading-none transition-all {isDraggingCard
                    ? 'pointer-events-none opacity-40'
                    : 'cursor-pointer'}"
                title="Desplazar tablero a la izquierda"
                aria-label="Desplazar tablero a la izquierda"
            >
                ‹
            </button>
        {/if}

        <!-- Botón flotante de navegación derecha -->
        {#if scrollState.canScrollRight}
            <button
                type="button"
                onclick={() => scrollBoardBy(boardEl, 340)}
                class="absolute right-2 top-1/2 -translate-y-1/2 z-20 w-9 h-9 rounded-full bg-white/95 dark:bg-[#151D2C]/95 hover:bg-white dark:hover:bg-[#1E293B] text-slate-700 dark:text-slate-200 hover:text-[#4F46E5] dark:hover:text-indigo-400 border border-slate-200/90 dark:border-[#26334D] shadow-lg backdrop-blur-xs flex items-center justify-center text-xl font-bold leading-none transition-all {isDraggingCard
                    ? 'pointer-events-none opacity-40'
                    : 'cursor-pointer'}"
                title="Desplazar tablero a la derecha"
                aria-label="Desplazar tablero a la derecha"
            >
                ›
            </button>
        {/if}
    {/snippet}

    <div class="space-y-3 w-full max-w-none min-w-0">
        <!-- ========================================== -->
        <!-- MODO 1: TABLERO GENERAL CENTRADO EN PEDIDOS -->
        <!-- ========================================== -->
        {#if !activeOrder}
            <!-- ENCABEZADO Y CONTROLES GENERALES -->
            <div
                class="flex flex-wrap items-center justify-between gap-3 min-w-0"
            >
                <div class="min-w-0">
                    <h1
                        class="text-xl sm:text-2xl font-bold tracking-tight text-slate-900 dark:text-white"
                    >
                        {generalViewMode === "workflows"
                            ? "Flujo de Trabajo"
                            : generalViewMode === "table"
                              ? "Tabla de Producción"
                              : "Tablero de Pedidos"}
                    </h1>
                    <p
                        class="text-xs text-[#64748B] dark:text-slate-400 mt-0.5"
                    >
                        {generalViewMode === "workflows"
                            ? "Supervisa el avance de los productos en cada etapa del flujo de trabajo."
                            : generalViewMode === "table"
                              ? "Listado detallado de todas las tareas y productos de producción."
                              : "Monitorea el avance integral de cada pedido con columnas dinámicas personalizables."}
                    </p>
                </div>

                <!-- ACCIONES DE CABECERA: ESTADOS DE PEDIDOS (SOLO TABLERO DE PEDIDOS) + NUEVO PEDIDO + SELECTOR DE VISTA -->
                <div
                    class="flex flex-wrap items-center gap-2 min-w-0 max-w-full"
                >
                    <!-- Botón Configuración de Estados (Exclusivo de Tablero de Pedidos para Dueño y Admin) -->
                    {#if isOwnerOrAdmin && generalViewMode === "kanban" && !activeOrder}
                        <button
                            type="button"
                            onclick={() => (isStatusModalOpen = true)}
                            class="px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-slate-200 border border-slate-200 dark:border-[#26334D] text-xs sm:text-sm font-semibold transition flex items-center gap-1.5 whitespace-nowrap"
                            title="Gestionar y reordenar estados de pedidos con Drag & Drop"
                        >
                            <span>⚙️</span>
                            <span>Estados de Pedidos</span>
                        </button>
                    {/if}

                    <!-- Botón Crear Nuevo Pedido directamente en Kanban (Solo Dueño o Admin) -->
                    {#if isOwnerOrAdmin}
                        <button
                            type="button"
                            onclick={openNewOrderModal}
                            class="px-3.5 py-1.5 rounded-xl bg-[#4F46E5] hover:bg-[#4338CA] text-white text-xs sm:text-sm font-semibold shadow-sm transition flex items-center gap-1.5 whitespace-nowrap"
                        >
                            <span>➕</span>
                            <span>Nuevo Pedido</span>
                        </button>
                    {/if}

                    <!-- SELECTOR DE VISTA: TABLERO DE PEDIDOS / TABLERO DE TRABAJO / TABLA DE PRODUCCIÓN -->
                    <div
                        class="bg-slate-100 dark:bg-[#0B0F17] p-1 rounded-xl border border-slate-200 dark:border-[#26334D] flex flex-wrap items-center gap-1 shadow-sm max-w-full"
                    >
                        <button
                            type="button"
                            onclick={() => setGeneralViewMode("kanban")}
                            class="px-2.5 py-1.5 rounded-lg text-xs sm:text-sm font-semibold flex items-center gap-1.5 transition-all whitespace-nowrap {generalViewMode ===
                            'kanban'
                                ? 'bg-white dark:bg-[#4F46E5]/15 text-[#4F46E5] dark:text-indigo-400 font-bold shadow-sm border border-slate-200 dark:border-[#4F46E5]/30'
                                : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white'}"
                            title="Tablero de Pedidos agrupados por estados"
                        >
                            <span>🗂️</span>
                            <span>Tablero de Pedidos</span>
                        </button>
                        <button
                            type="button"
                            onclick={() => setGeneralViewMode("workflows")}
                            class="px-2.5 py-1.5 rounded-lg text-xs sm:text-sm font-semibold flex items-center gap-1.5 transition-all whitespace-nowrap {generalViewMode ===
                            'workflows'
                                ? 'bg-white dark:bg-[#4F46E5]/15 text-[#4F46E5] dark:text-indigo-400 font-bold shadow-sm border border-slate-200 dark:border-[#4F46E5]/30'
                                : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white'}"
                            title="Tablero de Trabajo por etapas con todos los productos"
                        >
                            <span>🔧</span>
                            <span>Tablero de Trabajo</span>
                        </button>
                        <button
                            type="button"
                            onclick={() => setGeneralViewMode("table")}
                            class="px-2.5 py-1.5 rounded-lg text-xs sm:text-sm font-semibold flex items-center gap-1.5 transition-all whitespace-nowrap {generalViewMode ===
                            'table'
                                ? 'bg-white dark:bg-[#4F46E5]/15 text-[#4F46E5] dark:text-indigo-400 font-bold shadow-sm border border-slate-200 dark:border-[#4F46E5]/30'
                                : 'text-slate-600 hover:text-slate-900 dark:text-slate-400 dark:hover:text-white'}"
                            title="Listado detallado de todas las tareas de producción"
                        >
                            <span>📋</span>
                            <span>Tabla de Producción</span>
                        </button>
                    </div>

                    <Link
                        href="/orders"
                        class="px-2.5 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-slate-300 border border-slate-200 dark:border-[#26334D] text-xs sm:text-sm font-semibold transition whitespace-nowrap"
                    >
                        Gestionar Pedidos ➔
                    </Link>
                </div>
            </div>

            <!-- BARRA DE FILTROS PROGRESIVOS -->
            <div
                class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] p-3.5 rounded-2xl space-y-2.5 shadow-sm min-w-0 max-w-full"
            >
                {#if generalViewMode === "workflows"}
                    <!-- BARRA UNIFICADA DEL TABLERO DE TRABAJO -->
                    <div
                        class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-6 gap-2.5"
                    >
                        <!-- 1. Flujo de Trabajo -->
                        <div class="min-w-0">
                            <label
                                for="wf-filter-workflow"
                                class="block text-[11px] font-semibold text-[#64748B] dark:text-slate-400 mb-1"
                            >
                                Flujo de Trabajo
                            </label>
                            <select
                                id="wf-filter-workflow"
                                bind:value={selectedWorkflowId}
                                onchange={handleWorkflowFilterChange}
                                class="w-full min-w-0 bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-slate-100 text-xs font-semibold focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20"
                            >
                                {#each workflows as wf (wf.id)}
                                    <option value={wf.id}>
                                        {wf.name}{wf.is_default
                                            ? " (Predeterminado)"
                                            : ""}
                                    </option>
                                {/each}
                            </select>
                        </div>

                        <!-- 2. Buscar -->
                        <div class="min-w-0">
                            <label
                                for="wf-filter-search"
                                class="block text-[11px] font-semibold text-[#64748B] dark:text-slate-400 mb-1"
                            >
                                Buscar
                            </label>
                            <div class="relative">
                                <input
                                    id="wf-filter-search"
                                    type="text"
                                    bind:value={workflowSearchQuery}
                                    placeholder="Producto, SKU, # o cliente..."
                                    class="w-full min-w-0 bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl pl-3 pr-7 py-2 text-slate-900 dark:text-slate-100 text-xs placeholder:text-slate-400 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20"
                                />
                                {#if workflowSearchQuery}
                                    <button
                                        type="button"
                                        onclick={() =>
                                            (workflowSearchQuery = "")}
                                        class="absolute inset-y-0 right-0 pr-2.5 flex items-center text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 text-xs"
                                        title="Borrar búsqueda"
                                    >
                                        ✕
                                    </button>
                                {/if}
                            </div>
                        </div>

                        <!-- 3. Cliente -->
                        <div class="min-w-0">
                            <label
                                for="wf-filter-customer"
                                class="block text-[11px] font-semibold text-[#64748B] dark:text-slate-400 mb-1"
                            >
                                Cliente
                            </label>
                            <select
                                id="wf-filter-customer"
                                bind:value={selectedCustomerId}
                                class="w-full min-w-0 bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-slate-100 text-xs focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20"
                            >
                                <option value="all">Todos los Clientes</option>
                                {#each customers as cust (cust.id)}
                                    <option value={cust.id}>{cust.name}</option>
                                {/each}
                            </select>
                        </div>

                        <!-- 4. Pedido -->
                        <div class="min-w-0">
                            <label
                                for="wf-filter-order"
                                class="block text-[11px] font-semibold text-[#64748B] dark:text-slate-400 mb-1"
                            >
                                Pedido
                            </label>
                            <select
                                id="wf-filter-order"
                                bind:value={selectedOrderIdFilter}
                                class="w-full min-w-0 bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-slate-100 text-xs focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20"
                            >
                                <option value="all">Todos los Pedidos</option>
                                {#each localOrders.filter((o) => o.derived_status !== "delivered") as ord (ord.id)}
                                    <option value={ord.id}>
                                        #{ord.order_number ?? ord.id} — {ord
                                            .customer?.name || "Cliente"}
                                    </option>
                                {/each}
                            </select>
                        </div>

                        <!-- 5. Etapa del Flujo (Dinámico con currentWorkflowStages) -->
                        <div class="min-w-0">
                            <label
                                for="wf-filter-stage"
                                class="block text-[11px] font-semibold text-[#64748B] dark:text-slate-400 mb-1"
                            >
                                Etapa del Flujo
                            </label>
                            <select
                                id="wf-filter-stage"
                                bind:value={selectedStageFilter}
                                class="w-full min-w-0 bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-slate-100 text-xs focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20"
                            >
                                <option value="all">Todas las Etapas</option>
                                {#each currentWorkflowStages as stage (stage.id)}
                                    <option value={stage.id}>
                                        {stage.name}
                                    </option>
                                {/each}
                            </select>
                        </div>

                        <!-- 6. Fecha de Entrega -->
                        <div class="min-w-0">
                            <label
                                for="wf-filter-date"
                                class="block text-[11px] font-semibold text-[#64748B] dark:text-slate-400 mb-1"
                            >
                                Fecha de Entrega
                            </label>
                            <select
                                id="wf-filter-date"
                                bind:value={selectedDateFilter}
                                class="w-full min-w-0 bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-slate-100 text-xs focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20"
                            >
                                <option value="all">Todas las Fechas</option>
                                <option value="overdue">⚠️ Atrasados</option>
                                <option value="today">⚡ Entrega Hoy</option>
                                <option value="week">📅 Próximos 7 días</option>
                                <option value="month">🗓️ Este Mes</option>
                            </select>
                        </div>
                    </div>
                {:else}
                    <div
                        class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 gap-2.5"
                    >
                        <!-- Buscador rápido -->
                        <div class="min-w-0">
                            <label
                                for="filter-search"
                                class="block text-[11px] font-semibold text-[#64748B] dark:text-slate-400 mb-1"
                            >
                                Buscar Pedido o Cliente
                            </label>
                            <input
                                id="filter-search"
                                type="text"
                                bind:value={filters.search}
                                placeholder="Ej. #104 o 'Camila'..."
                                class="w-full min-w-0 bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-slate-100 text-xs placeholder:text-slate-400 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20"
                            />
                        </div>

                        <!-- Selector de Cliente -->
                        <div class="min-w-0">
                            <label
                                for="filter-cust"
                                class="block text-[11px] font-semibold text-[#64748B] dark:text-slate-400 mb-1"
                            >
                                Cliente
                            </label>
                            <select
                                id="filter-cust"
                                bind:value={filters.customerId}
                                class="w-full min-w-0 bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-slate-100 text-xs focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20"
                            >
                                <option value="">Todos los Clientes</option>
                                {#each customers as cust (cust.id)}
                                    <option value={cust.id}>{cust.name}</option>
                                {/each}
                            </select>
                        </div>

                        <!-- Estado del Pedido (Dinámico con localStatuses) -->
                        <div class="min-w-0">
                            <label
                                for="filter-status"
                                class="block text-[11px] font-semibold text-[#64748B] dark:text-slate-400 mb-1"
                            >
                                Estado del Pedido
                            </label>
                            <select
                                id="filter-status"
                                bind:value={filters.status}
                                class="w-full min-w-0 bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-slate-100 text-xs focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20"
                            >
                                <option value="all">Todos los Estados</option>
                                {#each localStatuses as st (st.id)}
                                    <option value={st.id}>{st.name}</option>
                                {/each}
                            </select>
                        </div>

                        <!-- Fecha de Entrega -->
                        <div class="min-w-0">
                            <label
                                for="filter-date"
                                class="block text-[11px] font-semibold text-[#64748B] dark:text-slate-400 mb-1"
                            >
                                Fecha de Entrega
                            </label>
                            <select
                                id="filter-date"
                                bind:value={filters.dateRange}
                                class="w-full min-w-0 bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-slate-100 text-xs focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20"
                            >
                                <option value="all">Todas las Fechas</option>
                                <option value="late">⚠️ Atrasados</option>
                                <option value="today">⚡ Entrega Hoy</option>
                                <option value="week">📅 Esta Semana</option>
                            </select>
                        </div>
                    </div>

                    <!-- Nivel 2: Filtros Específicos para Tabla de Producción (Solo visible en 'table') -->
                    {#if generalViewMode === "table"}
                        <div
                            class="pt-2.5 border-t border-slate-200 dark:border-[#26334D] grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-2.5 text-xs"
                        >
                            <div class="min-w-0">
                                <label
                                    for="filter-kb-workflow"
                                    class="block text-[#64748B] dark:text-slate-400 font-semibold text-[11px] mb-1"
                                >
                                    Flujo de Trabajo
                                </label>
                                <select
                                    id="filter-kb-workflow"
                                    bind:value={filters.workflowId}
                                    class="w-full min-w-0 bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-slate-100 text-xs focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20"
                                >
                                    <option value="">Todos los Flujos</option>
                                    {#each workflows as wf (wf.id)}
                                        <option value={wf.id}>{wf.name}</option>
                                    {/each}
                                </select>
                            </div>

                            <div class="min-w-0">
                                <label
                                    for="filter-kb-type"
                                    class="block text-[#64748B] dark:text-slate-400 font-semibold text-[11px] mb-1"
                                >
                                    Tipo de Producto
                                </label>
                                <select
                                    id="filter-kb-type"
                                    bind:value={filters.productTypeId}
                                    class="w-full min-w-0 bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-slate-100 text-xs focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20"
                                >
                                    <option value="">Todos los Tipos</option>
                                    {#each productTypes as pt (pt.id)}
                                        <option value={pt.id}>{pt.name}</option>
                                    {/each}
                                </select>
                            </div>

                            <div class="min-w-0">
                                <label
                                    for="filter-kb-product"
                                    class="block text-[#64748B] dark:text-slate-400 font-semibold text-[11px] mb-1"
                                >
                                    Producto
                                </label>
                                <select
                                    id="filter-kb-product"
                                    bind:value={filters.productId}
                                    class="w-full min-w-0 bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-slate-100 text-xs focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20"
                                >
                                    <option value="">
                                        Todos los Productos
                                    </option>
                                    {#each products as prod (prod.id)}
                                        <option value={prod.id}>
                                            {prod.name}
                                        </option>
                                    {/each}
                                </select>
                            </div>
                        </div>
                    {/if}
                {/if}

                <!-- Barra Inferior de Conteo y Limpieza de Filtros -->
                <div
                    class="pt-2 border-t border-slate-100 dark:border-[#26334D]/60 flex items-center justify-between gap-3 text-xs"
                >
                    <span
                        class="text-[#64748B] dark:text-slate-400 text-[11px]"
                    >
                        {#if generalViewMode === "table"}
                            {filteredTableTasks.length} producto(s) en {filteredOrders.length}
                            pedido(s)
                        {:else if generalViewMode === "workflows"}
                            {globalWorkflowTasks.length} producto(s) en {visibleWorkflowStages.length}
                            {visibleWorkflowStages.length === 1
                                ? "etapa"
                                : "etapas"} del flujo
                        {:else}
                            {filteredOrders.length} pedido(s) encontrado(s) en {localStatuses.length}
                            columnas
                        {/if}
                    </span>
                    {#if hasActiveFilters}
                        <button
                            type="button"
                            onclick={resetFilters}
                            class="text-rose-600 dark:text-rose-400 hover:underline text-[11px] font-semibold px-2 py-0.5"
                        >
                            Limpiar Filtros
                        </button>
                    {/if}
                </div>
            </div>

            <!-- VISTA A: TABLERO KANBAN MACRO (COLUMNAS DINÁMICAS POR ESTADOS DE PEDIDO) -->
            {#if generalViewMode === "kanban"}
                <div
                    use:fitKanbanViewport={{ bottomGap: 20 }}
                    class="relative w-full min-w-0"
                >
                    {@render boardScrollOverlays(
                        macroBoardEl,
                        macroScrollState,
                    )}
                    <div
                        bind:this={macroBoardEl}
                        use:kanbanBoardScroll={{
                            onScrollStateChange: (state) => {
                                macroScrollState = state;
                            },
                        }}
                        class="flex gap-4 overflow-x-auto overflow-y-hidden h-full pb-2 px-1 items-stretch kanban-horizontal-scroll {macroScrollState.canScrollLeft ||
                        macroScrollState.canScrollRight
                            ? 'cursor-grab'
                            : ''}"
                    >
                        {#each localStatuses as col (col.id)}
                            {@const colOrders = col.is_history_status
                                ? []
                                : ordersByStatusId.get(col.id) || []}
                            {@const isDragOverCol =
                                dragOverMacroStatusId === col.id}
                            <div
                                class="flex flex-col h-full max-h-full w-80 sm:w-[320px] shrink-0 bg-slate-100/80 dark:bg-[#151D2C]/80 border border-slate-200/80 dark:border-[#26334D] rounded-2xl shadow-sm transition-colors {isDragOverCol
                                    ? 'ring-2 ring-[#4F46E5] bg-indigo-50/50 dark:bg-[#151D2C]'
                                    : ''}"
                                style="border-top: 4px solid {col.color ||
                                    '#64748b'};"
                                ondragover={(e) =>
                                    handleMacroDragOver(e, col.id)}
                                ondragleave={() => {
                                    if (dragOverMacroStatusId === col.id)
                                        dragOverMacroStatusId = null;
                                }}
                                ondrop={(e) => handleMacroDrop(e, col.id)}
                                role="region"
                                aria-label={`Columna ${col.name}`}
                            >
                                <!-- Cabecera de la Columna Dinámica -->
                                <div
                                    class="p-4 border-b border-slate-200 dark:border-[#26334D] flex items-center justify-between gap-2 shrink-0"
                                >
                                    <div
                                        class="flex items-center gap-2 min-w-0"
                                    >
                                        <div
                                            class="w-2.5 h-2.5 rounded-full shrink-0 shadow-sm"
                                            style="background-color: {col.color ||
                                                '#64748b'};"
                                        ></div>
                                        <h3
                                            class="text-sm font-bold text-slate-900 dark:text-white tracking-wide truncate"
                                            title={col.name}
                                        >
                                            {col.name}
                                        </h3>
                                    </div>
                                    {#if col.is_history_status}
                                        <span
                                            class="px-2.5 py-0.5 rounded-full text-[11px] font-mono font-bold shrink-0 shadow-sm"
                                            style="background-color: {col.color ||
                                                '#64748b'}18; color: {col.color ||
                                                '#64748b'}; border: 1px solid {col.color ||
                                                '#64748b'}35;"
                                            title="Pedidos archivados en el Historial de Pedidos"
                                        >
                                            📦 {localShippedCount}
                                        </span>
                                    {:else}
                                        <span
                                            class="px-2.5 py-0.5 rounded-full text-xs font-mono font-bold shrink-0 shadow-sm"
                                            style="background-color: {col.color ||
                                                '#64748b'}18; color: {col.color ||
                                                '#64748b'}; border: 1px solid {col.color ||
                                                '#64748b'}35;"
                                        >
                                            {colOrders.length}
                                        </span>
                                    {/if}
                                </div>

                                <!-- Lista de Tarjetas o Zona de Envío (Drop Zone) para Historial -->
                                <div
                                    data-kanban-column-body
                                    class="p-3 flex-1 overflow-y-auto min-h-0 space-y-3 pr-1 pb-2 kanban-column-scroll {col.is_history_status
                                        ? 'flex flex-col'
                                        : ''}"
                                >
                                    {#if col.is_history_status}
                                        <div
                                            class="flex-1 rounded-2xl border-2 border-dashed p-6 flex flex-col items-center justify-center text-center gap-3 transition-all {isDragOverCol
                                                ? 'border-[#4F46E5] bg-indigo-50/80 dark:bg-[#4F46E5]/15 scale-[1.01]'
                                                : 'border-slate-300 dark:border-[#26334D] bg-white/60 dark:bg-[#0B0F17]/50'}"
                                        >
                                            <div
                                                class="w-14 h-14 rounded-2xl flex items-center justify-center shadow-sm transition-transform {isDragOverCol
                                                    ? 'scale-110'
                                                    : ''}"
                                                style="background-color: {col.color ||
                                                    '#10b981'}18; color: {col.color ||
                                                    '#10b981'}; border: 1px solid {col.color ||
                                                    '#10b981'}35;"
                                            >
                                                <svg
                                                    class="w-7 h-7"
                                                    fill="none"
                                                    stroke="currentColor"
                                                    stroke-width="1.8"
                                                    viewBox="0 0 24 24"
                                                >
                                                    <path
                                                        stroke-linecap="round"
                                                        stroke-linejoin="round"
                                                        d="M20.25 7.5l-.625 10.632a2.25 2.25 0 01-2.247 2.118H6.622a2.25 2.25 0 01-2.247-2.118L3.75 7.5m8.25 3v6.75m0 0l-3-3m3 3l3-3M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125z"
                                                    />
                                                </svg>
                                            </div>
                                            <div
                                                class="space-y-1.5 max-w-[220px]"
                                            >
                                                <p
                                                    class="text-xs font-bold text-slate-800 dark:text-slate-100"
                                                >
                                                    Zona de Envío / Archivo
                                                </p>
                                                <p
                                                    class="text-[11px] text-[#64748B] dark:text-slate-400 leading-relaxed"
                                                >
                                                    Arrastra aquí un pedido para
                                                    marcarlo como Enviado y
                                                    moverlo al Historial de
                                                    Pedidos
                                                </p>
                                            </div>
                                            {#if isCeo}
                                                <Link
                                                    href="/orders/history"
                                                    class="mt-2 inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl text-[11px] font-bold bg-white dark:bg-[#151D2C] text-[#4F46E5] dark:text-indigo-300 border border-slate-200 dark:border-[#26334D] hover:border-[#4F46E5] shadow-xs transition"
                                                >
                                                    <span>
                                                        Ver Historial ({localShippedCount})
                                                    </span>
                                                    <span>➔</span>
                                                </Link>
                                            {/if}
                                        </div>
                                    {:else if colOrders.length === 0}
                                        <div
                                            class="py-12 text-center text-[#64748B] dark:text-slate-500 text-xs italic"
                                        >
                                            No hay pedidos en este estado.
                                        </div>
                                    {:else}
                                        {#each colOrders as order (order.id)}
                                            {@const tasks =
                                                getOrderTasks(order)}
                                            {@const completedCount =
                                                tasks.filter(
                                                    (t) =>
                                                        (getTaskStage(t)
                                                            ?.stage_category ??
                                                            t.stage_category) ===
                                                        "done",
                                                ).length}
                                            {@const progressPercent =
                                                tasks.length > 0
                                                    ? Math.round(
                                                          (completedCount /
                                                              tasks.length) *
                                                              100,
                                                      )
                                                    : 0}
                                            {@const delivBadge =
                                                getDeliveryBadge(
                                                    order.committed_delivery_at,
                                                    order.derived_status,
                                                )}

                                            <div
                                                class="bg-white dark:bg-[#0B0F17]/90 border border-slate-200/90 dark:border-[#26334D] hover:border-[#4F46E5] dark:hover:border-[#06B6D4] rounded-xl p-3.5 space-y-3 shadow-sm transition-all cursor-pointer group"
                                                draggable="true"
                                                ondragstart={(e) =>
                                                    handleMacroDragStart(
                                                        e,
                                                        order.id,
                                                    )}
                                                ondragend={handleMacroDragEnd}
                                                onclick={() =>
                                                    openDetailModal(order)}
                                                onkeydown={(e) => {
                                                    if (
                                                        e.key === "Enter" ||
                                                        e.key === " "
                                                    )
                                                        openDetailModal(order);
                                                }}
                                                role="button"
                                                tabindex="0"
                                                title="Toca para ver el detalle completo del pedido"
                                            >
                                                <!-- Encabezado de la Tarjeta del Pedido -->
                                                <div
                                                    class="flex items-start justify-between gap-2"
                                                >
                                                    <div>
                                                        <span
                                                            class="font-mono text-xs font-black text-[#4F46E5] dark:text-sky-400"
                                                        >
                                                            #{order.order_number}
                                                        </span>
                                                        <h4
                                                            class="text-sm font-bold text-slate-900 dark:text-white group-hover:text-[#4F46E5] dark:group-hover:text-sky-300 transition-colors line-clamp-1"
                                                        >
                                                            {order.customer
                                                                ?.name ??
                                                                "Cliente"}
                                                        </h4>
                                                    </div>

                                                    {#if hasFinancialAccess}
                                                        <span
                                                            class="font-mono text-xs font-extrabold text-emerald-600 dark:text-emerald-400 shrink-0"
                                                        >
                                                            {formatCurrency(
                                                                order.total_amount,
                                                            )}
                                                        </span>
                                                    {/if}
                                                </div>

                                                <!-- Fechas y Alertas de Entrega -->
                                                <div
                                                    class="flex items-center justify-between text-[11px] text-[#64748B] dark:text-slate-400"
                                                >
                                                    <div
                                                        class="flex items-center gap-1"
                                                    >
                                                        <span>📅 Entrega:</span>
                                                        <span
                                                            class="font-medium text-slate-700 dark:text-slate-300"
                                                        >
                                                            {formatDate(
                                                                order.committed_delivery_at,
                                                            )}
                                                        </span>
                                                    </div>
                                                    {#if delivBadge}
                                                        <span
                                                            class="px-2 py-0.5 rounded-full text-[10px] font-bold"
                                                            style="background-color: {delivBadge.color}18; color: {delivBadge.color}; border: 1px solid {delivBadge.color}40;"
                                                        >
                                                            {delivBadge.text}
                                                        </span>
                                                    {/if}
                                                </div>

                                                <!-- Barra de Progreso de Tareas -->
                                                <div class="space-y-1">
                                                    <div
                                                        class="flex justify-between items-center text-[10px] text-[#64748B] dark:text-slate-400 font-mono"
                                                    >
                                                        <span>
                                                            Progreso: {completedCount}
                                                            de {tasks.length} tareas
                                                        </span>
                                                        <span
                                                            class="font-bold text-slate-700 dark:text-slate-200"
                                                        >
                                                            {progressPercent}%
                                                        </span>
                                                    </div>
                                                    <div
                                                        class="w-full h-1.5 bg-slate-100 dark:bg-slate-800 rounded-full overflow-hidden border border-slate-200 dark:border-slate-700"
                                                    >
                                                        <div
                                                            class="h-full rounded-full transition-all duration-300 bg-gradient-to-r from-[#4F46E5] to-[#06B6D4]"
                                                            style="width: {progressPercent}%;"
                                                        ></div>
                                                    </div>
                                                </div>

                                                <!-- Resumen de Productos con sus Etapas Coloreadas -->
                                                <div
                                                    class="space-y-1.5 pt-2 border-t border-slate-100 dark:border-[#26334D]/60"
                                                >
                                                    {#each tasks.slice(0, 3) as task}
                                                        {@const stage =
                                                            getTaskStage(task)}
                                                        {@const taskName =
                                                            getTaskProductName(
                                                                task,
                                                            )}
                                                        {@const taskSummary =
                                                            getTaskVariantSummary(
                                                                task,
                                                            )}
                                                        <div
                                                            class="flex items-center justify-between text-[11px] gap-2"
                                                        >
                                                            <div
                                                                class="min-w-0 flex-1"
                                                            >
                                                                <span
                                                                    class="text-slate-700 dark:text-slate-300 truncate font-medium block"
                                                                    title={getTaskFullLabel(
                                                                        task,
                                                                    )}
                                                                >
                                                                    {Math.round(
                                                                        Number(
                                                                            task.quantity,
                                                                        ),
                                                                    ) > 1
                                                                        ? `${Math.round(Number(task.quantity))}x `
                                                                        : ""}{taskName}
                                                                </span>
                                                                {#if taskSummary}
                                                                    <span
                                                                        class="inline-block mt-0.5 px-1.5 py-0.2 rounded text-[9px] font-semibold bg-indigo-50 dark:bg-indigo-500/15 text-[#4F46E5] dark:text-indigo-300 border border-indigo-200/70 dark:border-indigo-500/30 truncate max-w-full"
                                                                    >
                                                                        {taskSummary}
                                                                    </span>
                                                                {/if}
                                                            </div>
                                                            {#if stage}
                                                                <span
                                                                    class="px-2 py-0.5 rounded-full text-[9px] font-bold shrink-0 truncate max-w-[110px]"
                                                                    style="background-color: {stage.color ||
                                                                        '#64748b'}18; color: {stage.color ||
                                                                        '#64748b'}; border: 1px solid {stage.color ||
                                                                        '#64748b'}40;"
                                                                    title={stage.name}
                                                                >
                                                                    {stage.name}
                                                                </span>
                                                            {/if}
                                                        </div>
                                                    {/each}
                                                    {#if tasks.length > 3}
                                                        <span
                                                            class="text-[10px] text-[#64748B] dark:text-slate-500 font-medium block"
                                                        >
                                                            +{tasks.length - 3} producto(s)
                                                            más...
                                                        </span>
                                                    {/if}
                                                </div>

                                                <!-- Pie de la Tarjeta: Acciones rápidas (Orden PDF + Flujo Aislado) -->
                                                <div
                                                    class="flex items-center justify-between gap-2 pt-2 border-t border-slate-100 dark:border-[#26334D]/60"
                                                >
                                                    {#if hasFinancialAccess && authUser?.role !== "worker"}
                                                        <button
                                                            type="button"
                                                            onclick={(e) => {
                                                                e.stopPropagation();
                                                                openPurchaseOrderModal(
                                                                    order,
                                                                );
                                                            }}
                                                            class="py-1 px-2 rounded-lg bg-slate-50 hover:bg-slate-100 dark:bg-slate-900 dark:hover:bg-slate-800 border border-slate-200 dark:border-slate-800 text-slate-700 dark:text-slate-300 text-[10px] font-bold transition-all flex items-center gap-1"
                                                            title="Generar, descargar o imprimir Orden de Pedido (PDF)"
                                                        >
                                                            <span>📄</span>
                                                            <span>
                                                                Orden PDF
                                                            </span>
                                                        </button>
                                                    {:else}
                                                        <span></span>
                                                    {/if}

                                                    <button
                                                        type="button"
                                                        onclick={(e) => {
                                                            e.stopPropagation();
                                                            openOrderBoard(
                                                                order.id,
                                                            );
                                                        }}
                                                        class="py-1 px-2.5 rounded-lg bg-slate-50 hover:bg-indigo-50 dark:bg-slate-900 dark:hover:bg-sky-950/60 border border-slate-200 hover:border-[#4F46E5]/40 dark:border-slate-800 dark:hover:border-sky-500/50 text-[#4F46E5] dark:text-sky-400 text-[10px] font-bold transition-all flex items-center gap-1"
                                                        title="Ver tareas y flujos exclusivos de este pedido"
                                                    >
                                                        <span>Flujo</span>
                                                        <span>➔</span>
                                                    </button>
                                                </div>
                                            </div>
                                        {/each}
                                    {/if}
                                </div>
                            </div>
                        {/each}
                    </div>
                </div>

                <!-- VISTA B: KANBAN DE FLUJOS (TODOS LOS PRODUCTOS DE TODOS LOS PEDIDOS ACTIVOS) -->
            {:else if generalViewMode === "workflows"}
                <div
                    use:fitKanbanViewport={{ bottomGap: 20 }}
                    class="relative w-full min-w-0"
                >
                    {@render boardScrollOverlays(
                        workflowBoardEl,
                        workflowScrollState,
                    )}
                    <!-- COLUMNAS DEL FLUJO DE TRABAJO -->
                    <div
                        bind:this={workflowBoardEl}
                        use:kanbanBoardScroll={{
                            onScrollStateChange: (state) => {
                                workflowScrollState = state;
                            },
                        }}
                        class="flex gap-4 overflow-x-auto overflow-y-hidden h-full pb-2 px-1 items-stretch kanban-horizontal-scroll {workflowScrollState.canScrollLeft ||
                        workflowScrollState.canScrollRight
                            ? 'cursor-grab'
                            : ''}"
                    >
                        {#each visibleWorkflowStages as stage (stage.id)}
                            {@const stageTasks =
                                tasksByStageId.get(Number(stage.id)) || []}
                            {@const isOverThisStage =
                                Number(dragOverStageId) === Number(stage.id)}
                            <div
                                class="flex flex-col h-full max-h-full w-80 sm:w-[320px] shrink-0 bg-slate-100/80 dark:bg-[#151D2C]/80 border border-slate-200/80 dark:border-[#26334D] rounded-2xl shadow-sm transition-colors {isOverThisStage
                                    ? 'ring-2 ring-[#4F46E5] bg-indigo-50/50 dark:bg-[#151D2C]'
                                    : ''}"
                                style="border-top: 4px solid {stage.color ||
                                    '#64748b'};"
                                ondragover={(e) =>
                                    handleTaskDragOver(e, stage.id)}
                                ondrop={(e) => handleTaskDrop(e, stage.id)}
                                role="region"
                                aria-label={`Etapa ${stage.name}`}
                            >
                                <!-- Cabecera de la Etapa -->
                                <div
                                    class="p-3.5 border-b border-slate-200 dark:border-[#26334D] flex items-center justify-between shrink-0"
                                >
                                    <div
                                        class="flex items-center gap-2 min-w-0"
                                    >
                                        <div
                                            class="w-2.5 h-2.5 rounded-full shrink-0 shadow-sm"
                                            style="background-color: {stage.color ||
                                                '#64748b'};"
                                        ></div>
                                        <h3
                                            class="text-sm font-bold text-slate-900 dark:text-white tracking-wide truncate"
                                            title={stage.name}
                                        >
                                            {stage.name}
                                        </h3>
                                    </div>
                                    <span
                                        class="px-2.5 py-0.5 rounded-full text-xs font-mono font-bold shrink-0 shadow-sm"
                                        style="background-color: {stage.color ||
                                            '#64748b'}18; color: {stage.color ||
                                            '#64748b'}; border: 1px solid {stage.color ||
                                            '#64748b'}35;"
                                    >
                                        {stageTasks.length}
                                    </span>
                                </div>

                                <!-- Lista de Tarjetas de Producto / Tarea -->
                                <div
                                    data-kanban-column-body
                                    class="p-2.5 flex-1 overflow-y-auto min-h-0 space-y-3 pr-1 pb-2 kanban-column-scroll"
                                >
                                    {#if stageTasks.length === 0}
                                        <div
                                            class="h-28 border border-dashed border-slate-300 dark:border-slate-700/60 rounded-xl flex items-center justify-center text-[11px] text-slate-400 dark:text-slate-500 italic"
                                        >
                                            Sin productos en esta etapa
                                        </div>
                                    {:else}
                                        {#each stageTasks as task (task.id)}
                                            {@const isBeingDragged =
                                                Number(draggedTaskId) ===
                                                Number(task.id)}
                                            <div
                                                draggable="true"
                                                ondragstart={(e) =>
                                                    handleTaskDragStart(
                                                        e,
                                                        task.id,
                                                    )}
                                                ondragend={handleTaskDragEnd}
                                                onclick={() =>
                                                    openTaskDetailModal(task)}
                                                onkeydown={(e) => {
                                                    if (e.key === "Enter")
                                                        openTaskDetailModal(
                                                            task,
                                                        );
                                                }}
                                                tabindex="0"
                                                role="button"
                                                class="bg-white dark:bg-[#0B0F17] p-3 rounded-xl border border-slate-200 dark:border-[#26334D] shadow-xs hover:border-[#4F46E5] hover:shadow-md transition-all cursor-grab active:cursor-grabbing space-y-2 group {isBeingDragged
                                                    ? 'opacity-40 scale-95'
                                                    : ''}"
                                            >
                                                <!-- Fila 1: # Pedido y Cliente -->
                                                <div
                                                    class="flex items-center justify-between gap-2 text-xs"
                                                >
                                                    <span
                                                        class="font-mono font-bold text-[#4F46E5] dark:text-indigo-400 bg-indigo-50 dark:bg-indigo-950/50 px-2 py-0.5 rounded-md border border-indigo-200 dark:border-indigo-800/40 text-[11px]"
                                                    >
                                                        #{task.order_number}
                                                    </span>
                                                    <span
                                                        class="text-[11px] font-semibold text-slate-700 dark:text-slate-300 truncate max-w-[150px]"
                                                        title={task.customer_name}
                                                    >
                                                        👤 {task.customer_name}
                                                    </span>
                                                </div>

                                                <!-- Fila 2: Nombre del Producto + Variante y Cantidad Entera -->
                                                <div class="space-y-1">
                                                    <div
                                                        class="flex items-start justify-between gap-2"
                                                    >
                                                        <h4
                                                            class="font-bold text-xs text-slate-900 dark:text-white leading-snug line-clamp-2 group-hover:text-[#4F46E5] dark:group-hover:text-sky-300 transition-colors"
                                                        >
                                                            {getTaskProductName(
                                                                task,
                                                            )}
                                                        </h4>
                                                        <span
                                                            class="font-mono text-xs font-black text-slate-900 dark:text-white bg-slate-100 dark:bg-slate-800 px-1.5 py-0.5 rounded shrink-0"
                                                        >
                                                            {Math.round(
                                                                Number(
                                                                    task.quantity,
                                                                ),
                                                            )}x
                                                        </span>
                                                    </div>
                                                    {#if getTaskVariantSummary(task)}
                                                        <span
                                                            class="inline-block px-2 py-0.5 rounded-md text-[10px] font-semibold bg-indigo-50 dark:bg-indigo-500/15 text-[#4F46E5] dark:text-indigo-300 border border-indigo-200/70 dark:border-indigo-500/30"
                                                        >
                                                            {getTaskVariantSummary(
                                                                task,
                                                            )}
                                                        </span>
                                                    {/if}
                                                </div>

                                                <!-- Fila 3: Tiempo estimado y Consumo de Insumos -->
                                                <div
                                                    class="flex items-center justify-between text-[11px] text-[#64748B] dark:text-slate-400 pt-1.5 border-t border-slate-100 dark:border-slate-800/80"
                                                >
                                                    <span
                                                        class="font-mono text-amber-600 dark:text-amber-300 font-medium flex items-center gap-1"
                                                    >
                                                        <span>⏱</span>
                                                        <span>
                                                            {task.estimated_minutes}
                                                            min
                                                        </span>
                                                    </span>
                                                    {#if task.materials_consumed}
                                                        <span
                                                            class="text-[10px] text-emerald-600 dark:text-emerald-400 font-semibold flex items-center gap-0.5"
                                                            title="Materia prima consumida"
                                                        >
                                                            ✓ Insumos
                                                        </span>
                                                    {/if}
                                                </div>
                                            </div>
                                        {/each}
                                    {/if}
                                </div>
                            </div>
                        {/each}
                    </div>
                </div>

                <!-- VISTA C: TABLA DE PRODUCCIÓN -->
            {:else}
                <div
                    class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-2xl overflow-hidden shadow-sm"
                >
                    <div class="overflow-x-auto">
                        <table class="w-full text-left text-xs">
                            <thead
                                class="bg-slate-50/80 dark:bg-[#0B0F17]/60 border-b border-slate-200 dark:border-[#26334D] text-[10px] font-bold text-[#64748B] dark:text-slate-400 uppercase tracking-wider"
                            >
                                <tr>
                                    <th class="p-3.5"># Pedido</th>
                                    <th class="p-3.5">Cliente</th>
                                    <th class="p-3.5">Producto Solicitado</th>
                                    <th class="p-3.5">Flujo Asignado</th>
                                    <th class="p-3.5">
                                        Etapa Actual (Modificar)
                                    </th>
                                    <th class="p-3.5">Tiempo Est.</th>
                                    <th class="p-3.5">Entrega</th>
                                    <th class="p-3.5 text-right">Acción</th>
                                </tr>
                            </thead>
                            <tbody
                                class="divide-y divide-slate-100 dark:divide-[#26334D]/60 text-slate-900 dark:text-slate-100"
                            >
                                {#if filteredTableTasks.length === 0}
                                    <tr>
                                        <td
                                            colspan="8"
                                            class="p-8 text-center text-[#64748B] dark:text-slate-500 text-xs italic"
                                        >
                                            No se encontraron tareas de
                                            producción con los filtros
                                            seleccionados.
                                        </td>
                                    </tr>
                                {:else}
                                    {#each filteredTableTasks as task (task.id)}
                                        {@const currentStage =
                                            task.current_stage}
                                        {@const targetWorkflowStages =
                                            task.workflow?.stages ?? []}
                                        {@const delivBadge = getDeliveryBadge(
                                            task.committed_delivery_at,
                                            task.order_status,
                                        )}

                                        <tr
                                            class="hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition-colors cursor-pointer"
                                            onclick={() =>
                                                openDetailModal(
                                                    task.rawOrder,
                                                    task.id,
                                                )}
                                        >
                                            <td
                                                class="p-3.5 font-mono font-bold text-[#4F46E5] dark:text-sky-400"
                                            >
                                                #{task.order_number}
                                            </td>
                                            <td
                                                class="p-3.5 text-slate-900 dark:text-white font-medium"
                                            >
                                                {task.customer_name}
                                            </td>
                                            <td
                                                class="p-3.5 text-slate-800 dark:text-slate-200"
                                            >
                                                <div
                                                    class="flex flex-wrap items-center gap-1.5"
                                                >
                                                    <span
                                                        class="font-bold text-slate-900 dark:text-white"
                                                    >
                                                        {Math.round(
                                                            Number(
                                                                task.quantity,
                                                            ),
                                                        )}x
                                                    </span>
                                                    <span class="font-medium">
                                                        {getTaskProductName(
                                                            task,
                                                        )}
                                                    </span>
                                                    {#if getTaskVariantSummary(task)}
                                                        <span
                                                            class="px-2 py-0.5 rounded-md text-[10px] font-semibold bg-indigo-50 dark:bg-indigo-500/15 text-[#4F46E5] dark:text-indigo-300 border border-indigo-200/70 dark:border-indigo-500/30"
                                                        >
                                                            {getTaskVariantSummary(
                                                                task,
                                                            )}
                                                        </span>
                                                    {/if}
                                                </div>
                                            </td>
                                            <td
                                                class="p-3.5 text-[#64748B] dark:text-slate-400"
                                            >
                                                {task.workflow?.name ??
                                                    "Sin Flujo"}
                                            </td>
                                            <td
                                                class="p-3.5"
                                                onclick={(e) =>
                                                    e.stopPropagation()}
                                            >
                                                <label
                                                    for="table-stage-sel-{task.id}"
                                                    class="sr-only"
                                                >
                                                    Etapa de la tarea
                                                </label>
                                                <select
                                                    id="table-stage-sel-{task.id}"
                                                    value={task.current_stage_id}
                                                    onchange={(e) =>
                                                        handleTableTaskStageChange(
                                                            task,
                                                            e.target.value,
                                                        )}
                                                    class="bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-slate-700 rounded-lg px-2.5 py-1 text-slate-900 dark:text-white text-xs font-semibold focus:outline-none focus:border-[#4F46E5]"
                                                    style="border-left: 4px solid {currentStage?.color ||
                                                        '#64748b'};"
                                                >
                                                    {#each targetWorkflowStages as stage}
                                                        <option
                                                            value={stage.id}
                                                        >
                                                            {stage.name}
                                                        </option>
                                                    {/each}
                                                </select>
                                            </td>
                                            <td
                                                class="p-3.5 font-mono text-amber-600 dark:text-amber-300"
                                            >
                                                ⏱ {task.estimated_minutes} min
                                            </td>
                                            <td class="p-3.5">
                                                <div
                                                    class="flex items-center gap-1.5"
                                                >
                                                    <span
                                                        class="text-slate-700 dark:text-slate-300"
                                                    >
                                                        {formatDate(
                                                            task.committed_delivery_at,
                                                        )}
                                                    </span>
                                                    {#if delivBadge}
                                                        <span
                                                            class="px-2 py-0.5 rounded-full text-[9px] font-bold"
                                                            style="background-color: {delivBadge.color}18; color: {delivBadge.color}; border: 1px solid {delivBadge.color}40;"
                                                        >
                                                            {delivBadge.text}
                                                        </span>
                                                    {/if}
                                                </div>
                                            </td>
                                            <td
                                                class="p-3.5 text-right"
                                                onclick={(e) =>
                                                    e.stopPropagation()}
                                            >
                                                <button
                                                    type="button"
                                                    onclick={() =>
                                                        openOrderBoard(
                                                            task.order_id,
                                                        )}
                                                    class="px-3 py-1 rounded-lg bg-indigo-50 hover:bg-indigo-100 text-[#4F46E5] dark:bg-sky-950/70 dark:hover:bg-sky-900/70 dark:text-sky-400 text-xs font-bold border border-indigo-200 dark:border-sky-800/70 transition-colors"
                                                >
                                                    Abrir Pedido
                                                </button>
                                            </td>
                                        </tr>
                                    {/each}
                                {/if}
                            </tbody>
                        </table>
                    </div>
                </div>
            {/if}

            <!-- ============================================================== -->
            <!-- MODO 2: VISTA EXCLUSIVA Y AISLADA DE UN SOLO PEDIDO (MULTI-FLUJO) -->
            <!-- ============================================================== -->
        {:else}
            <!-- BARRA DE NAVEGACIÓN Y RETORNO -->
            <div class="flex flex-wrap items-center justify-between gap-3">
                <button
                    type="button"
                    onclick={closeOrderBoard}
                    class="px-4 py-2 rounded-xl bg-white dark:bg-slate-900 hover:bg-slate-50 dark:hover:bg-slate-800 border border-slate-200 dark:border-slate-800 text-slate-700 dark:text-slate-300 hover:text-slate-900 dark:hover:text-white text-xs font-bold transition-colors flex items-center gap-2 shadow-sm"
                >
                    <span>←</span>
                    <span>Volver al Tablero General de Pedidos</span>
                </button>

                <div class="flex items-center gap-2">
                    <button
                        type="button"
                        onclick={() => openDetailModal(activeOrder)}
                        class="px-3.5 py-2 rounded-xl bg-white dark:bg-slate-900 hover:bg-slate-50 dark:hover:bg-slate-800 border border-slate-200 dark:border-slate-700 text-slate-700 dark:text-slate-200 text-xs font-semibold transition-colors flex items-center gap-1.5 shadow-sm"
                    >
                        <span>👁️</span>
                        <span>Ver Ficha Completa</span>
                    </button>
                    <span class="text-[#64748B] dark:text-slate-500 text-xs">
                        Tablero Aislado del Pedido:
                    </span>
                    <span
                        class="font-mono text-sm font-black text-[#4F46E5] dark:text-sky-400"
                    >
                        #{activeOrder.order_number}
                    </span>
                </div>
            </div>

            <!-- FICHA PRINCIPAL DEL PEDIDO AISLADO -->
            <div
                class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-2xl p-3.5 shadow-sm space-y-3"
            >
                <div
                    class="flex flex-col lg:flex-row lg:items-center justify-between gap-4"
                >
                    <div>
                        <div class="flex items-center gap-2 flex-wrap">
                            <h2
                                class="text-xl font-bold text-slate-900 dark:text-white"
                            >
                                Pedido #{activeOrder.order_number} — {activeOrder
                                    .customer?.name ?? "Cliente"}
                            </h2>
                            <span
                                class="px-2.5 py-1 rounded-xl text-xs font-bold bg-[#4F46E5]/15 text-[#4F46E5] dark:text-indigo-300 border border-[#4F46E5]/30 flex items-center gap-1.5 shadow-xs"
                            >
                                <span>🔧</span>
                                <span>
                                    Flujo de Trabajo: {activeOrderWorkflow?.name ||
                                        "Flujo de Taller"}
                                </span>
                            </span>
                            {#if hasFinancialAccess}
                                <span
                                    class="font-mono text-sm font-bold text-emerald-600 dark:text-emerald-400 bg-emerald-50 dark:bg-emerald-950/50 px-2.5 py-0.5 rounded-lg border border-emerald-200 dark:border-emerald-800/40"
                                >
                                    {formatCurrency(activeOrder.total_amount)}
                                </span>
                            {/if}
                        </div>
                        <div
                            class="flex items-center gap-4 text-xs text-[#64748B] dark:text-slate-400 mt-1 flex-wrap"
                        >
                            <span>
                                📅 Entrega Comprometida: <strong
                                    class="text-slate-800 dark:text-slate-200"
                                >
                                    {formatDate(
                                        activeOrder.committed_delivery_at,
                                    )}
                                </strong>
                            </span>
                            <span>
                                ⏱ Tiempo Total: <strong
                                    class="text-amber-600 dark:text-amber-300 font-mono"
                                >
                                    {activeOrder.formatted_time}
                                </strong>
                            </span>
                            {#if hasFinancialAccess && activeOrder.pending_balance > 0}
                                <span>
                                    Saldo Pendiente: <strong
                                        class="text-rose-600 dark:text-rose-400 font-mono"
                                    >
                                        {formatCurrency(
                                            activeOrder.pending_balance,
                                        )}
                                    </strong>
                                </span>
                            {/if}
                        </div>
                    </div>

                    <!-- SELECTOR RÁPIDO DE ESTADO DEL PEDIDO Y ORDEN DE PEDIDO PDF -->
                    <div
                        class="flex flex-wrap items-center gap-2 self-start lg:self-auto"
                    >
                        {#if hasFinancialAccess && authUser?.role !== "worker"}
                            <button
                                type="button"
                                onclick={() =>
                                    openPurchaseOrderModal(activeOrder)}
                                class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-800 dark:text-slate-100 border border-slate-200 dark:border-[#26334D] text-xs font-semibold transition"
                                title="Generar, descargar o imprimir Orden de Pedido en PDF"
                            >
                                <span>📄</span>
                                <span>Orden de Pedido</span>
                            </button>
                        {/if}

                        <label
                            for="isolated-order-st"
                            class="text-xs text-[#64748B] dark:text-slate-400 font-semibold"
                        >
                            Estado del Pedido:
                        </label>
                        <select
                            id="isolated-order-st"
                            value={activeOrder.order_status_id}
                            onchange={(e) =>
                                updateOrderStatus(
                                    activeOrder.id,
                                    Number(e.target.value),
                                )}
                            class="bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-slate-700 rounded-xl px-3 py-1.5 text-slate-900 dark:text-white text-xs font-semibold focus:outline-none focus:border-[#4F46E5]"
                        >
                            {#each localStatuses as st}
                                <option value={st.id}>{st.name}</option>
                            {/each}
                        </select>
                    </div>
                </div>

                <!-- PESTAÑAS DE FLUJO AISLADAS -->
                {#if orderWorkflows.length > 1}
                    <div
                        class="pt-3 border-t border-slate-200 dark:border-[#26334D] flex items-center gap-2 overflow-x-auto"
                    >
                        <span
                            class="text-xs text-[#64748B] dark:text-slate-400 font-semibold shrink-0"
                        >
                            Flujos en este Pedido:
                        </span>
                        {#each orderWorkflows as wf (wf.id)}
                            {@const isActive =
                                Number(activeOrderWorkflow?.id) ===
                                Number(wf.id)}
                            <button
                                type="button"
                                onclick={() =>
                                    (selectedOrderWorkflowId = wf.id)}
                                class="px-3.5 py-1.5 rounded-xl text-xs font-bold transition-all flex items-center gap-1.5 shrink-0 {isActive
                                    ? 'bg-[#4F46E5] text-white shadow-md shadow-indigo-600/20'
                                    : 'bg-slate-100 dark:bg-slate-950 text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-white border border-slate-200 dark:border-slate-800'}"
                            >
                                <span>{wf.name}</span>
                                <span
                                    class="px-1.5 py-0.2 rounded-full text-[10px] {isActive
                                        ? 'bg-[#4338CA] text-white'
                                        : 'bg-slate-200 dark:bg-slate-800 text-slate-600 dark:text-slate-400'}"
                                >
                                    {wf.tasksCount}
                                </span>
                            </button>
                        {/each}
                    </div>
                {/if}
            </div>

            <!-- TABLERO KANBAN DE ETAPAS PARA EL FLUJO ACTIVO DEL PEDIDO -->
            {#if activeOrderStages.length === 0}
                <div
                    class="p-12 text-center bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-2xl text-[#64748B] dark:text-slate-400 text-sm"
                >
                    Este flujo no tiene etapas configuradas. Ve a Tipos de
                    Flujos para agregar etapas.
                </div>
            {:else}
                <div
                    use:fitKanbanViewport={{ bottomGap: 20 }}
                    class="relative w-full min-w-0"
                >
                    {@render boardScrollOverlays(
                        isolatedBoardEl,
                        isolatedScrollState,
                    )}
                    <div
                        bind:this={isolatedBoardEl}
                        use:kanbanBoardScroll={{
                            onScrollStateChange: (state) => {
                                isolatedScrollState = state;
                            },
                        }}
                        class="flex gap-4 overflow-x-auto overflow-y-hidden h-full pb-2 px-1 items-stretch kanban-horizontal-scroll {isolatedScrollState.canScrollLeft ||
                        isolatedScrollState.canScrollRight
                            ? 'cursor-grab'
                            : ''}"
                    >
                        {#each activeOrderStages as stage (stage.id)}
                            {@const stageTasks = activeOrderTasks.filter(
                                (t) =>
                                    Number(
                                        t.current_stage_id ??
                                            getTaskStage(t)?.id,
                                    ) === Number(stage.id),
                            )}
                            <div
                                class="flex flex-col h-full max-h-full w-80 sm:w-[320px] shrink-0 bg-slate-100/80 dark:bg-[#151D2C]/80 border border-slate-200/80 dark:border-[#26334D] rounded-2xl shadow-sm transition-colors {dragOverStageId ===
                                stage.id
                                    ? 'ring-2 ring-[#4F46E5] bg-indigo-50/50 dark:bg-[#151D2C]'
                                    : ''}"
                                style="border-top: 4px solid {stage.color ||
                                    '#64748b'};"
                                ondragover={(e) =>
                                    handleTaskDragOver(e, stage.id)}
                                ondrop={(e) => handleTaskDrop(e, stage.id)}
                                role="region"
                                aria-label={`Etapa ${stage.name}`}
                            >
                                <!-- Cabecera de la Etapa / Columna -->
                                <div
                                    class="p-3.5 border-b border-slate-200 dark:border-[#26334D] flex items-center justify-between shrink-0"
                                >
                                    <div class="flex items-center gap-2">
                                        <div
                                            class="w-2.5 h-2.5 rounded-full shadow-sm"
                                            style="background-color: {stage.color ||
                                                '#64748b'};"
                                        ></div>
                                        <h3
                                            class="text-xs font-bold text-slate-900 dark:text-white tracking-wide truncate max-w-[130px]"
                                            title={stage.name}
                                        >
                                            {stage.name}
                                        </h3>
                                    </div>
                                    <span
                                        class="px-2 py-0.5 rounded-full text-[10px] font-mono font-bold shadow-sm"
                                        style="background-color: {stage.color ||
                                            '#64748b'}18; color: {stage.color ||
                                            '#64748b'}; border: 1px solid {stage.color ||
                                            '#64748b'}35;"
                                    >
                                        {stageTasks.length}
                                    </span>
                                </div>

                                <!-- Lista de Tareas en esta Etapa -->
                                <div
                                    data-kanban-column-body
                                    class="p-3 flex-1 overflow-y-auto min-h-0 space-y-3 pr-1 pb-2 kanban-column-scroll"
                                >
                                    {#if stageTasks.length === 0}
                                        <div
                                            class="py-12 text-center text-[#64748B] dark:text-slate-500 text-xs italic"
                                        >
                                            Sin productos en esta columna.
                                        </div>
                                    {:else}
                                        {#each stageTasks as task (task.id)}
                                            <div
                                                class="bg-white dark:bg-[#0B0F17]/90 border border-slate-200/90 dark:border-[#26334D] hover:border-[#4F46E5] dark:hover:border-[#06B6D4] rounded-xl p-3 space-y-2.5 shadow-sm transition-all cursor-pointer group"
                                                draggable="true"
                                                ondragstart={(e) =>
                                                    handleTaskDragStart(
                                                        e,
                                                        task.id,
                                                    )}
                                                ondragend={handleTaskDragEnd}
                                                onclick={() =>
                                                    openTaskDetailModal(task)}
                                                onkeydown={(e) => {
                                                    if (
                                                        e.key === "Enter" ||
                                                        e.key === " "
                                                    )
                                                        openTaskDetailModal(
                                                            task,
                                                        );
                                                }}
                                                role="button"
                                                tabindex="0"
                                                title="Toca para ver la ficha técnica y receta del producto"
                                            >
                                                <div class="space-y-1">
                                                    <div
                                                        class="flex items-start justify-between gap-1.5"
                                                    >
                                                        <h4
                                                            class="text-xs font-bold text-slate-900 dark:text-white group-hover:text-[#4F46E5] dark:group-hover:text-sky-300 transition-colors"
                                                        >
                                                            {getTaskProductName(
                                                                task,
                                                            )}
                                                        </h4>
                                                        <span
                                                            class="font-mono text-[10px] font-bold text-slate-600 dark:text-slate-400 bg-slate-100 dark:bg-slate-900 px-1.5 py-0.5 rounded shrink-0"
                                                        >
                                                            {Math.round(
                                                                Number(
                                                                    task.quantity,
                                                                ),
                                                            )}x
                                                        </span>
                                                    </div>
                                                    {#if getTaskVariantSummary(task)}
                                                        <span
                                                            class="inline-block px-2 py-0.5 rounded-md text-[10px] font-semibold bg-indigo-50 dark:bg-indigo-500/15 text-[#4F46E5] dark:text-indigo-300 border border-indigo-200/70 dark:border-indigo-500/30"
                                                        >
                                                            {getTaskVariantSummary(
                                                                task,
                                                            )}
                                                        </span>
                                                    {/if}
                                                </div>

                                                <div
                                                    class="flex items-center justify-between text-[10px] text-[#64748B] dark:text-slate-400"
                                                >
                                                    <span
                                                        class="font-mono text-amber-600 dark:text-amber-300 font-medium"
                                                    >
                                                        ⏱ {task.estimated_minutes}
                                                        min
                                                    </span>
                                                    {#if task.materials_consumed}
                                                        <span
                                                            class="text-emerald-600 dark:text-emerald-400 flex items-center gap-0.5 font-semibold"
                                                            title="Materias primas descontadas del inventario"
                                                        >
                                                            <span>✓</span>
                                                            <span>BOM Ok</span>
                                                        </span>
                                                    {/if}
                                                </div>
                                            </div>
                                        {/each}
                                    {/if}
                                </div>
                            </div>
                        {/each}
                    </div>
                </div>
            {/if}
        {/if}
    </div>
</AppLayout>

<!-- MODAL DE CREACIÓN / EDICIÓN DE PEDIDO DIRECTAMENTE DESDE KANBAN (PUNTO 2) -->
<OrderFormModal
    bind:isOpen={isOrderFormOpen}
    isEditing={isEditingOrder}
    {editingOrder}
    {customers}
    {products}
    {workflows}
    {productTypes}
    {rawMaterials}
    {orthogonalAttributes}
    {attributes}
    {unitsOfMeasure}
    {allOrdersByDate}
    {ordersCountByDate}
    {allScheduledOrders}
    {hasFinancialAccess}
    {errors}
    onSuccess={() => {
        isOrderFormOpen = false;
        router.reload({ preserveScroll: true });
    }}
    onPaymentsUpdated={(payload) => {
        if (editingOrder?.id) {
            syncOrderFinancials(editingOrder.id, payload);
        }
    }}
    onClose={() => {
        isOrderFormOpen = false;
        editingOrder = null;
        isEditingOrder = false;
    }}
/>

<!-- MODAL DE CONFIGURACIÓN DE ESTADOS DE PEDIDO (PUNTO 1) -->
<OrderStatusModal
    bind:isOpen={isStatusModalOpen}
    {orderStatuses}
    onStatusesChanged={() => {
        router.reload({
            preserveScroll: true,
            only: ["orderStatuses", "orders", "shippedOrdersCount"],
        });
    }}
/>

<!-- TOAST FLOTANTE AL ENVIAR PEDIDO AL HISTORIAL -->
{#if historyToast.visible}
    <div
        class="fixed bottom-5 right-5 z-50 max-w-md bg-slate-900 dark:bg-[#151D2C] text-white border border-slate-700 dark:border-[#26334D] rounded-2xl px-4 py-3 shadow-2xl flex items-center gap-3 animate-in fade-in slide-in-from-bottom-3 duration-150"
    >
        <span class="text-xs font-semibold leading-snug flex-1">
            {historyToast.message}
        </span>
        {#if isCeo}
            <Link
                href="/orders/history"
                class="px-2.5 py-1 rounded-lg bg-[#4F46E5] hover:bg-[#4338CA] text-white text-[11px] font-bold shrink-0 transition"
            >
                Ver Historial
            </Link>
        {/if}
        <button
            type="button"
            onclick={() => (historyToast = { visible: false, message: "" })}
            class="text-slate-400 hover:text-white text-xs font-bold px-1 shrink-0"
            aria-label="Cerrar notificación"
        >
            ✕
        </button>
    </div>
{/if}

<!-- MODAL DE DETALLE COMPLETO AL TOCAR CUALQUIER CARD EN EL TABLERO (PUNTO 18) -->
<OrderDetailModal
    bind:isOpen={isDetailModalOpen}
    order={selectedDetailOrder}
    {highlightedTaskId}
    {orderStatuses}
    {workflows}
    {hasFinancialAccess}
    isIsolatedView={Boolean(activeOrder)}
    onStatusChange={(ordId, newStatusId) =>
        updateOrderStatus(ordId, newStatusId)}
    onTaskStageChange={(taskId, newStageId) => {
        const t = filteredTableTasks.find((item) => item.id === taskId) || {
            id: taskId,
            order_id: selectedDetailOrder?.id,
        };
        handleTableTaskStageChange(t, newStageId);
    }}
    onPaymentsUpdated={(payload) => {
        if (selectedDetailOrder) {
            syncOrderFinancials(selectedDetailOrder.id, payload);
        }
    }}
    onEditOrder={(ord) => openEditOrderModal(ord)}
    onOpenIsolatedBoard={(ordId) => openOrderBoard(ordId)}
    onClose={() => {
        selectedDetailOrderId = null;
        highlightedTaskId = null;
    }}
/>

<!-- MODAL DE FICHA TÉCNICA DEL PRODUCTO / RECETA BOM (PUNTO 2) -->
<ProductionTaskDetailModal
    isOpen={isTaskDetailModalOpen}
    task={selectedTaskDetail}
    order={activeOrder ?? selectedTaskDetail?.order}
    stages={selectedTaskDetail?.workflow?.stages ?? activeOrderStages}
    {rawMaterials}
    canManageCatalog={isOwnerOrAdmin}
    onStageChange={(taskId, newStageId) => moveTask(taskId, newStageId)}
    onEditProduct={(prod) => handleEditProductRecipe(prod)}
    onClose={closeTaskDetailModal}
/>

<!-- MODAL DE EDICIÓN RÁPIDA DE RECETA / PRODUCTO -->
<ProductFormModal
    bind:isOpen={isProductFormOpen}
    product={editingProductForBOM}
    {productTypes}
    {workflows}
    {rawMaterials}
    {orthogonalAttributes}
    {attributes}
    {unitsOfMeasure}
    {errors}
    onSuccess={() => {
        isProductFormOpen = false;
        editingProductForBOM = null;
        router.reload({ preserveScroll: true });
    }}
    onClose={() => {
        isProductFormOpen = false;
        editingProductForBOM = null;
    }}
/>

<PurchaseOrderModal
    open={showPurchaseOrderModal}
    order={purchaseOrderTarget}
    onClose={() => {
        showPurchaseOrderModal = false;
    }}
/>
