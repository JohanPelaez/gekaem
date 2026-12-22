<script>
    import { untrack } from 'svelte';
    import { Link, router } from '@inertiajs/svelte';
    import AppLayout from '../../Layouts/AppLayout.svelte';
    import { csrfFetch } from '../../Utils/csrfFetch.js';

    let {
        tab = 'auth',
        filters = {},
        kpis = {},
        tabCounts = { auth: 0, payments: 0, failures: 0 },
        tenants = [],
        records = { data: [], links: [], from: 0, to: 0, total: 0 },
    } = $props();

    // Estado de filtros locales con Runes de Svelte 5 (sin prefijo $)
    let filterState = $state({
        tenant_id: '',
        date_from: '',
        date_to: '',
        search: '',
        event: '',
        payment_method_type: '',
        payment_status: '',
        include_tests: false,
    });

    // Sincronizar filtros desde props cuando navega Inertia
    $effect(() => {
        const incoming = filters || {};
        untrack(() => {
            filterState.tenant_id = incoming.tenant_id ?? '';
            filterState.date_from = incoming.date_from ?? '';
            filterState.date_to = incoming.date_to ?? '';
            filterState.search = incoming.search ?? '';
            filterState.event = incoming.event ?? '';
            filterState.payment_method_type = incoming.payment_method_type ?? '';
            filterState.payment_status = incoming.payment_status ?? '';
            filterState.include_tests = String(incoming.include_tests ?? '0') === '1';
        });
    });

    // Menú contextual por fila y modal técnico
    let openMenuId = $state(null);
    let selectedTx = $state(null);
    let syncingTxId = $state(null);
    let actionFeedback = $state(null);
    let copiedField = $state('');

    let rows = $derived(Array.isArray(records?.data) ? records.data : []);
    let paginationLinks = $derived(Array.isArray(records?.links) ? records.links : []);

    // Cerrar menú contextual al hacer clic fuera
    $effect(() => {
        if (typeof window === 'undefined' || openMenuId === null) return;
        const handleClickOutside = () => {
            openMenuId = null;
        };
        window.addEventListener('click', handleClickOutside);
        return () => window.removeEventListener('click', handleClickOutside);
    });

    function buildQueryParams(targetTab = tab, overrides = {}) {
        const params = {
            tab: targetTab,
            tenant_id: filterState.tenant_id || '',
            date_from: filterState.date_from || '',
            date_to: filterState.date_to || '',
            search: filterState.search.trim(),
            event: targetTab === 'auth' ? filterState.event : '',
            payment_method_type: targetTab !== 'auth' ? filterState.payment_method_type : '',
            payment_status: targetTab !== 'auth' ? filterState.payment_status : '',
            include_tests: targetTab !== 'auth' && filterState.include_tests ? '1' : '0',
            ...overrides,
        };

        return params;
    }

    function applyFilters(e) {
        if (e) e.preventDefault();
        openMenuId = null;
        router.get('/super-admin/audit', buildQueryParams(tab), {
            preserveState: true,
            preserveScroll: true,
        });
    }

    function clearFilters() {
        openMenuId = null;
        filterState.tenant_id = '';
        filterState.date_from = '';
        filterState.date_to = '';
        filterState.search = '';
        filterState.event = '';
        filterState.payment_method_type = '';
        filterState.payment_status = '';
        filterState.include_tests = false;

        router.get('/super-admin/audit', {
            tab,
            tenant_id: '',
            date_from: '',
            date_to: '',
            search: '',
            event: '',
            payment_method_type: '',
            payment_status: '',
            include_tests: '0',
        }, {
            preserveState: true,
            preserveScroll: true,
        });
    }

    function switchTab(nextTab) {
        if (nextTab === tab) return;
        openMenuId = null;
        filterState.payment_status = '';
        router.get('/super-admin/audit', buildQueryParams(nextTab, { payment_status: '' }), {
            preserveState: true,
            preserveScroll: true,
        });
    }

    function goToPage(url) {
        if (!url) return;
        openMenuId = null;
        router.get(url, {}, {
            preserveState: true,
            preserveScroll: true,
        });
    }

    function toggleMenu(e, id) {
        e.stopPropagation();
        openMenuId = openMenuId === id ? null : id;
    }

    function openDetailModal(tx) {
        openMenuId = null;
        copiedField = '';
        selectedTx = tx;
    }

    function closeDetailModal() {
        selectedTx = null;
        copiedField = '';
    }

    async function syncTransaction(tx) {
        if (!tx?.id || syncingTxId !== null) return;
        openMenuId = null;
        syncingTxId = tx.id;
        actionFeedback = null;

        try {
            const res = await csrfFetch(`/super-admin/audit/transactions/${tx.id}/sync`, {
                method: 'POST',
            });
            const data = await res.json().catch(() => ({}));

            if (!res.ok || !data.success) {
                actionFeedback = {
                    type: 'error',
                    message: data.message || 'No fue posible consultar el estado en Wompi.',
                };
                return;
            }

            const updated = data.transaction;
            if (selectedTx?.id === tx.id && updated) {
                selectedTx = updated;
            }

            actionFeedback = {
                type: 'success',
                message: `Transacción ${updated?.reference || tx.reference} sincronizada con Wompi. Estado actual: ${updated?.status || tx.status}.`,
            };

            router.reload({
                preserveScroll: true,
                preserveState: true,
            });
        } catch {
            actionFeedback = {
                type: 'error',
                message: 'Error de red al consultar la transacción en Wompi.',
            };
        } finally {
            syncingTxId = null;
        }
    }

    async function copyToClipboard(label, value) {
        if (!value || typeof navigator === 'undefined' || !navigator.clipboard) return;
        try {
            await navigator.clipboard.writeText(String(value));
            copiedField = label;
            setTimeout(() => {
                if (copiedField === label) copiedField = '';
            }, 2000);
        } catch {
            // Silenciar si el navegador bloquea portapapeles
        }
    }

    // Formateadores
    function formatCop(amount) {
        const value = Number(amount || 0);
        return '$' + value.toLocaleString('es-CO');
    }

    function formatDateTime(iso) {
        if (!iso) return '—';
        try {
            const d = new Date(iso);
            if (Number.isNaN(d.getTime())) return String(iso);
            return d.toLocaleString('es-CO', {
                year: 'numeric',
                month: '2-digit',
                day: '2-digit',
                hour: '2-digit',
                minute: '2-digit',
                second: '2-digit',
                hour12: false,
            });
        } catch {
            return String(iso);
        }
    }

    function parseUserAgent(ua) {
        if (!ua) return 'Dispositivo desconocido';
        const s = String(ua);

        let browser = 'Navegador';
        if (/Edg\//i.test(s)) browser = 'Edge';
        else if (/OPR\/|Opera/i.test(s)) browser = 'Opera';
        else if (/Chrome\//i.test(s) && !/Chromium/i.test(s)) browser = 'Chrome';
        else if (/Firefox\//i.test(s)) browser = 'Firefox';
        else if (/Safari\//i.test(s) && !/Chrome\//i.test(s)) browser = 'Safari';
        else if (/curl|Postman|Insomnia|Guzzle/i.test(s)) browser = 'Cliente API';

        let os = 'Equipo';
        if (/Windows NT/i.test(s)) os = 'Windows';
        else if (/Android/i.test(s)) os = 'Android';
        else if (/iPhone|iPad|iPod/i.test(s)) os = 'iOS';
        else if (/Mac OS X|Macintosh/i.test(s)) os = 'macOS';
        else if (/Linux/i.test(s)) os = 'Linux';

        const isMobile = /Mobile|Android|iPhone|iPod/i.test(s);
        return `${browser} · ${os}${isMobile ? ' (Móvil)' : ''}`;
    }

    function authEventMeta(event) {
        switch (event) {
            case 'login':
                return {
                    label: 'Inicio de sesión',
                    classes: 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-500/30',
                };
            case 'login_failed':
                return {
                    label: 'Login fallido',
                    classes: 'bg-rose-50 dark:bg-rose-500/15 text-rose-700 dark:text-rose-300 border-rose-200 dark:border-rose-500/30',
                };
            case 'session_replaced':
                return {
                    label: 'Sesión desplazada',
                    classes: 'bg-amber-50 dark:bg-amber-500/15 text-amber-700 dark:text-amber-300 border-amber-200 dark:border-amber-500/30',
                };
            case 'logout':
                return {
                    label: 'Cierre de sesión',
                    classes: 'bg-slate-100 dark:bg-slate-700/40 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-600/40',
                };
            case 'registered':
                return {
                    label: 'Registro',
                    classes: 'bg-blue-50 dark:bg-blue-500/15 text-blue-700 dark:text-blue-300 border-blue-200 dark:border-blue-500/30',
                };
            default:
                return {
                    label: event || 'Evento',
                    classes: 'bg-slate-100 dark:bg-slate-700/40 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-600/40',
                };
        }
    }

    function txStatusMeta(status) {
        switch (String(status || '').toUpperCase()) {
            case 'APPROVED':
                return {
                    label: 'APPROVED',
                    classes: 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-500/30',
                };
            case 'PENDING':
                return {
                    label: 'PENDING',
                    classes: 'bg-amber-50 dark:bg-amber-500/15 text-amber-700 dark:text-amber-300 border-amber-200 dark:border-amber-500/30',
                };
            case 'DECLINED':
                return {
                    label: 'DECLINED',
                    classes: 'bg-rose-50 dark:bg-rose-500/15 text-rose-700 dark:text-rose-300 border-rose-200 dark:border-rose-500/30',
                };
            case 'ERROR':
                return {
                    label: 'ERROR',
                    classes: 'bg-orange-50 dark:bg-orange-500/15 text-orange-700 dark:text-orange-300 border-orange-200 dark:border-orange-500/30',
                };
            case 'VOIDED':
                return {
                    label: 'VOIDED',
                    classes: 'bg-slate-100 dark:bg-slate-700/40 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-600/40',
                };
            default:
                return {
                    label: status || '—',
                    classes: 'bg-slate-100 dark:bg-slate-700/40 text-slate-600 dark:text-slate-300 border-slate-200 dark:border-slate-600/40',
                };
        }
    }

    function tenantStatusMeta(status) {
        switch (status) {
            case 'past_due':
                return {
                    label: 'En Mora',
                    classes: 'bg-amber-50 dark:bg-amber-500/15 text-amber-700 dark:text-amber-300 border-amber-200 dark:border-amber-500/30',
                };
            case 'expired':
            case 'canceled':
            case 'unpaid':
                return {
                    label: 'Vencido',
                    classes: 'bg-rose-50 dark:bg-rose-500/15 text-rose-700 dark:text-rose-300 border-rose-200 dark:border-rose-500/30',
                };
            case 'active':
                return {
                    label: 'Activo',
                    classes: 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-500/30',
                };
            default:
                return {
                    label: 'En Prueba',
                    classes: 'bg-blue-50 dark:bg-blue-500/15 text-blue-700 dark:text-blue-300 border-blue-200 dark:border-blue-500/30',
                };
        }
    }

    function formatConcept(tx) {
        const purposeMap = {
            subscription: 'Suscripción',
            renewal: 'Renovación',
            upgrade: 'Upgrade',
            addon: 'Adicional',
            diagnostic_test: 'Prueba Diagnóstica',
        };
        const prefix = purposeMap[tx?.purpose] || tx?.purpose || 'Pago';

        if (tx?.purpose === 'diagnostic_test') {
            return 'Prueba Diagnóstica ($1.500)';
        }

        if (tx?.purpose === 'addon') {
            const addonMap = {
                ceo: 'Cupo CEO',
                worker: 'Operario',
                workflow: 'Flujo Kanban',
            };
            const addonLabel = addonMap[tx?.addon_type] || tx?.addon_type || 'Recurso';
            const qty = Number(tx?.addon_quantity || 1);
            return `${prefix} · ${addonLabel}${qty > 1 ? ` x${qty}` : ''}`;
        }

        const planLabel = tx?.plan_type === 'pro' ? 'Pro' : (tx?.plan_type ? 'Básico' : '');
        const cycleLabel = tx?.billing_cycle === 'annual' ? 'Anual' : (tx?.billing_cycle ? 'Mensual' : '');
        const detail = [planLabel, cycleLabel].filter(Boolean).join(' ');

        return detail ? `${prefix} · ${detail}` : prefix;
    }

    function extractFailureReason(tx) {
        if (tx?.status_message && String(tx.status_message).trim() !== '') {
            return tx.status_message;
        }
        const payload = tx?.raw_payload;
        if (payload && typeof payload === 'object') {
            const candidates = [
                payload.status_message,
                payload.error?.reason,
                payload.error?.type,
                payload.payment_method?.extra?.async_payment_message,
                payload.payment_method?.extra?.external_identifier,
                payload.data?.transaction?.status_message,
            ];
            for (const c of candidates) {
                if (typeof c === 'string' && c.trim() !== '') {
                    return c.trim();
                }
            }
        }
        return 'Sin detalle reportado por la pasarela';
    }

    function cleanPaginationLabel(label) {
        return String(label || '')
            .replace(/&laquo;/g, '«')
            .replace(/&raquo;/g, '»')
            .replace(/Previous/i, 'Anterior')
            .replace(/Next/i, 'Siguiente');
    }
</script>

<AppLayout title="Movimientos y Auditoría">
    <div class="space-y-5">
        <!-- ENCABEZADO -->
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-4 bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] p-5 rounded-2xl shadow-sm">
            <div>
                <div class="flex flex-wrap items-center gap-2">
                    <span class="px-2 py-0.5 rounded text-[10px] font-bold tracking-wider uppercase bg-cyan-50 dark:bg-cyan-500/15 text-cyan-700 dark:text-cyan-300 border border-cyan-200 dark:border-cyan-500/30">
                        Auditoría SuperAdmin
                    </span>
                    <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-slate-900 dark:text-white">
                        Movimientos y Auditoría de Clientes
                    </h1>
                </div>
                <p class="text-xs text-slate-500 dark:text-slate-400 mt-1">
                    Visibilidad global de accesos, sesiones desplazadas, pagos de suscripciones Wompi y fallos de cobro.
                </p>
            </div>
            <div class="flex items-center gap-2 shrink-0 self-start sm:self-auto">
                <Link
                    href="/admin"
                    class="px-3.5 py-2 rounded-xl bg-slate-100 dark:bg-[#0B0F17] hover:bg-slate-200 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-200 border border-slate-200 dark:border-[#26334D] text-xs font-semibold transition-colors"
                >
                    ← Volver a Panel SuperAdmin
                </Link>
            </div>
        </div>

        <!-- FEEDBACK INLINE DE ACCIONES (SIN window.alert) -->
        {#if actionFeedback}
            <div
                class="p-3.5 rounded-xl border text-xs font-medium flex items-center justify-between gap-3 {actionFeedback.type === 'success'
                    ? 'bg-emerald-50 dark:bg-emerald-500/10 border-emerald-200 dark:border-emerald-500/30 text-emerald-800 dark:text-emerald-300'
                    : 'bg-rose-50 dark:bg-rose-500/10 border-rose-200 dark:border-rose-500/30 text-rose-800 dark:text-rose-300'}"
            >
                <span>{actionFeedback.message}</span>
                <button
                    type="button"
                    onclick={() => (actionFeedback = null)}
                    class="text-xs opacity-70 hover:opacity-100 font-bold px-1.5"
                    aria-label="Cerrar aviso"
                >
                    ✕
                </button>
            </div>
        {/if}

        <!-- 4 TARJETAS KPI COMPACTAS -->
        <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4">
            <!-- 1. Recaudado -->
            <div class="p-4 bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-2xl shadow-sm">
                <span class="text-[11px] font-bold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">
                    Recaudado (Rango)
                </span>
                <div class="text-2xl font-mono font-extrabold text-emerald-600 dark:text-emerald-400 mt-1">
                    {formatCop(kpis.approved_total_cop)}
                </div>
                <span class="text-[11px] text-slate-500 dark:text-slate-400 mt-1 block">
                    <strong class="text-slate-700 dark:text-slate-200">{kpis.approved_count ?? 0}</strong> pagos aprobados
                    <span class="text-amber-600 dark:text-amber-400">({kpis.pending_count ?? 0} pendientes)</span>
                </span>
            </div>

            <!-- 2. Fallos de Pago -->
            <div class="p-4 bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-2xl shadow-sm">
                <span class="text-[11px] font-bold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">
                    Fallos de Pago
                </span>
                <div class="text-2xl font-mono font-extrabold {(kpis.failures_count ?? 0) > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-slate-900 dark:text-white'} mt-1">
                    {kpis.failures_count ?? 0}
                </div>
                <span class="text-[11px] text-slate-500 dark:text-slate-400 mt-1 block">
                    <strong class="{(kpis.tenants_at_risk_count ?? 0) > 0 ? 'text-amber-600 dark:text-amber-400' : 'text-slate-700 dark:text-slate-200'}">
                        {kpis.tenants_at_risk_count ?? 0}
                    </strong> talleres en mora/vencidos
                </span>
            </div>

            <!-- 3. Actividad de Acceso -->
            <div class="p-4 bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-2xl shadow-sm">
                <span class="text-[11px] font-bold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">
                    Actividad de Acceso
                </span>
                <div class="text-2xl font-mono font-extrabold text-[#4F46E5] dark:text-indigo-400 mt-1">
                    {kpis.logins_count ?? 0}
                </div>
                <span class="text-[11px] text-slate-500 dark:text-slate-400 mt-1 block">
                    inicios de sesión · <strong class="text-blue-600 dark:text-blue-400">{kpis.registered_count ?? 0}</strong> registros nuevos
                </span>
            </div>

            <!-- 4. Alertas de Seguridad -->
            <div class="p-4 bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-2xl shadow-sm">
                <span class="text-[11px] font-bold text-slate-500 dark:text-slate-400 uppercase tracking-wider block">
                    Alertas de Seguridad
                </span>
                <div class="flex items-baseline gap-2 mt-1">
                    <span class="text-2xl font-mono font-extrabold {(kpis.failed_logins_count ?? 0) > 0 ? 'text-rose-600 dark:text-rose-400' : 'text-slate-900 dark:text-white'}">
                        {kpis.failed_logins_count ?? 0}
                    </span>
                    <span class="text-xs font-semibold text-slate-500 dark:text-slate-400">logins fallidos</span>
                </div>
                <span class="text-[11px] text-amber-700 dark:text-amber-400 mt-1 block">
                    <strong>{kpis.session_replaced_count ?? 0}</strong> sesiones desplazadas (posible uso compartido)
                </span>
            </div>
        </div>

        <!-- BARRA DE FILTROS RESPONSIVA -->
        <form
            onsubmit={applyFilters}
            class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-2xl p-4 shadow-sm space-y-4"
        >
            <div class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-4 xl:grid-cols-6 gap-3">
                <!-- Taller / Cliente -->
                <div>
                    <label for="audit-tenant" class="block text-[11px] font-bold text-slate-600 dark:text-slate-300 mb-1">
                        Taller / Cliente
                    </label>
                    <select
                        id="audit-tenant"
                        bind:value={filterState.tenant_id}
                        class="w-full rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] px-3 py-2 text-xs text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-[#4F46E5]/40"
                    >
                        <option value="">Todos los talleres</option>
                        {#each tenants as t (t.id)}
                            <option value={String(t.id)}>{t.name}</option>
                        {/each}
                    </select>
                </div>

                <!-- Desde -->
                <div>
                    <label for="audit-date-from" class="block text-[11px] font-bold text-slate-600 dark:text-slate-300 mb-1">
                        Desde
                    </label>
                    <input
                        id="audit-date-from"
                        type="date"
                        bind:value={filterState.date_from}
                        class="w-full rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] px-3 py-2 text-xs text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-[#4F46E5]/40"
                    />
                </div>

                <!-- Hasta -->
                <div>
                    <label for="audit-date-to" class="block text-[11px] font-bold text-slate-600 dark:text-slate-300 mb-1">
                        Hasta
                    </label>
                    <input
                        id="audit-date-to"
                        type="date"
                        bind:value={filterState.date_to}
                        class="w-full rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] px-3 py-2 text-xs text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-[#4F46E5]/40"
                    />
                </div>

                <!-- Buscar -->
                <div class="sm:col-span-2 lg:col-span-1 xl:col-span-2">
                    <label for="audit-search" class="block text-[11px] font-bold text-slate-600 dark:text-slate-300 mb-1">
                        Buscar (correo, IP, referencia, ID Wompi)
                    </label>
                    <input
                        id="audit-search"
                        type="text"
                        bind:value={filterState.search}
                        placeholder="Ej: usuario@correo.com, GIP-..., 190.25..."
                        class="w-full rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] px-3 py-2 text-xs text-slate-900 dark:text-white placeholder:text-slate-400 focus:outline-none focus:ring-2 focus:ring-[#4F46E5]/40"
                    />
                </div>

                <!-- Filtro Contextual según pestaña -->
                {#if tab === 'auth'}
                    <div>
                        <label for="audit-event" class="block text-[11px] font-bold text-slate-600 dark:text-slate-300 mb-1">
                            Tipo de Evento
                        </label>
                        <select
                            id="audit-event"
                            bind:value={filterState.event}
                            class="w-full rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] px-3 py-2 text-xs text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-[#4F46E5]/40"
                        >
                            <option value="">Todos los eventos</option>
                            <option value="login">Inicio de sesión</option>
                            <option value="login_failed">Login fallido</option>
                            <option value="session_replaced">Sesión desplazada</option>
                            <option value="logout">Cierre de sesión</option>
                            <option value="registered">Registro</option>
                        </select>
                    </div>
                {:else}
                    <div>
                        <label for="audit-method" class="block text-[11px] font-bold text-slate-600 dark:text-slate-300 mb-1">
                            Medio de Pago
                        </label>
                        <select
                            id="audit-method"
                            bind:value={filterState.payment_method_type}
                            class="w-full rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] px-3 py-2 text-xs text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-[#4F46E5]/40"
                        >
                            <option value="">Todos</option>
                            <option value="CARD">Tarjeta</option>
                            <option value="PSE">PSE</option>
                        </select>
                    </div>
                {/if}
            </div>

            <!-- Fila secundaria de filtros para pagos/fallos y botones de acción -->
            <div class="flex flex-col sm:flex-row sm:items-end justify-between gap-3 pt-2 border-t border-slate-100 dark:border-[#26334D]">
                <div class="flex flex-wrap items-end gap-4">
                    {#if tab !== 'auth'}
                        <div class="w-44">
                            <label for="audit-status" class="block text-[11px] font-bold text-slate-600 dark:text-slate-300 mb-1">
                                Estado
                            </label>
                            <select
                                id="audit-status"
                                bind:value={filterState.payment_status}
                                class="w-full rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] px-3 py-2 text-xs text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-[#4F46E5]/40"
                            >
                                <option value="">Todos</option>
                                {#if tab === 'payments'}
                                    <option value="APPROVED">APPROVED</option>
                                    <option value="PENDING">PENDING</option>
                                {:else}
                                    <option value="DECLINED">DECLINED</option>
                                    <option value="ERROR">ERROR</option>
                                    <option value="VOIDED">VOIDED</option>
                                {/if}
                            </select>
                        </div>

                        <div class="pb-1">
                            <label for="audit-include-tests" class="block text-[11px] font-bold text-slate-600 dark:text-slate-300 mb-1">
                                Transacciones diagnósticas
                            </label>
                            <label for="audit-include-tests" class="inline-flex items-center gap-2 cursor-pointer text-xs text-slate-700 dark:text-slate-300 select-none">
                                <input
                                    id="audit-include-tests"
                                    type="checkbox"
                                    bind:checked={filterState.include_tests}
                                    class="rounded border-slate-300 dark:border-[#26334D] text-[#4F46E5] focus:ring-[#4F46E5]"
                                />
                                <span>Incluir pruebas diagnósticas ($1.500)</span>
                            </label>
                        </div>
                    {:else}
                        <p class="text-[11px] text-slate-400 dark:text-slate-500">
                            Los registros de autenticación se conservan automáticamente durante 180 días.
                        </p>
                    {/if}
                </div>

                <div class="flex items-center gap-2 shrink-0">
                    <button
                        type="button"
                        onclick={clearFilters}
                        class="px-3.5 py-2 rounded-xl bg-slate-100 dark:bg-[#0B0F17] hover:bg-slate-200 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-300 border border-slate-200 dark:border-[#26334D] text-xs font-semibold transition-colors"
                    >
                        Limpiar filtros
                    </button>
                    <button
                        type="submit"
                        class="px-4 py-2 rounded-xl bg-[#4F46E5] hover:bg-[#4338CA] text-white text-xs font-semibold transition-colors shadow-sm"
                    >
                        Aplicar
                    </button>
                </div>
            </div>
        </form>

        <!-- PESTAÑAS + TABLA PRINCIPAL -->
        <div class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-2xl shadow-sm overflow-hidden">
            <!-- 3 Pestañas con Contadores Visibles -->
            <div class="flex flex-wrap border-b border-slate-200 dark:border-[#26334D] bg-slate-50/70 dark:bg-[#0B0F17]/50 px-3 pt-3 gap-1.5">
                <button
                    type="button"
                    onclick={() => switchTab('auth')}
                    class="px-4 py-2.5 text-xs font-bold rounded-t-xl border-b-2 transition-colors flex items-center gap-2 {tab === 'auth'
                        ? 'border-[#4F46E5] bg-white dark:bg-[#151D2C] text-[#4F46E5] dark:text-indigo-300'
                        : 'border-transparent text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-slate-200'}"
                >
                    <span>🔐 Logs de Autenticación</span>
                    <span class="px-1.5 py-0.5 rounded-full text-[10px] font-mono bg-slate-100 dark:bg-[#0B0F17] text-slate-700 dark:text-slate-300">
                        {tabCounts.auth ?? 0}
                    </span>
                </button>

                <button
                    type="button"
                    onclick={() => switchTab('payments')}
                    class="px-4 py-2.5 text-xs font-bold rounded-t-xl border-b-2 transition-colors flex items-center gap-2 {tab === 'payments'
                        ? 'border-emerald-500 bg-white dark:bg-[#151D2C] text-emerald-700 dark:text-emerald-300'
                        : 'border-transparent text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-slate-200'}"
                >
                    <span>💳 Pagos de Suscripciones</span>
                    <span class="px-1.5 py-0.5 rounded-full text-[10px] font-mono bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300">
                        {tabCounts.payments ?? 0}
                    </span>
                </button>

                <button
                    type="button"
                    onclick={() => switchTab('failures')}
                    class="px-4 py-2.5 text-xs font-bold rounded-t-xl border-b-2 transition-colors flex items-center gap-2 {tab === 'failures'
                        ? 'border-rose-500 bg-white dark:bg-[#151D2C] text-rose-700 dark:text-rose-300'
                        : 'border-transparent text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-slate-200'}"
                >
                    <span>⚠️ Fallos en los Pagos</span>
                    <span class="px-1.5 py-0.5 rounded-full text-[10px] font-mono bg-rose-50 dark:bg-rose-500/15 text-rose-700 dark:text-rose-300">
                        {tabCounts.failures ?? 0}
                    </span>
                </button>
            </div>

            <!-- CONTENIDO DE LA TABLA SEGÚN PESTAÑA -->
            <div class="overflow-x-auto">
                {#if tab === 'auth'}
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50/80 dark:bg-[#0B0F17]/60 text-slate-500 dark:text-slate-400 uppercase font-semibold border-b border-slate-200 dark:border-[#26334D] text-[10px] tracking-wider">
                            <tr>
                                <th class="p-3.5">Fecha y Hora</th>
                                <th class="p-3.5">Taller</th>
                                <th class="p-3.5">Usuario / Correo</th>
                                <th class="p-3.5">Evento</th>
                                <th class="p-3.5">IP</th>
                                <th class="p-3.5">Navegador / Dispositivo</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-[#26334D]/60 text-slate-700 dark:text-slate-300">
                            {#if rows.length === 0}
                                <tr>
                                    <td colspan="6" class="p-8 text-center text-slate-400 dark:text-slate-500">
                                        No hay registros de autenticación para los filtros seleccionados.
                                    </td>
                                </tr>
                            {:else}
                                {#each rows as log (log.id)}
                                    {@const meta = authEventMeta(log.event)}
                                    <tr class="hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition-colors">
                                        <td class="p-3.5 font-mono text-[11px] whitespace-nowrap text-slate-600 dark:text-slate-300">
                                            {formatDateTime(log.created_at)}
                                        </td>
                                        <td class="p-3.5">
                                            {#if log.tenant?.name}
                                                <span class="font-semibold text-slate-900 dark:text-white">{log.tenant.name}</span>
                                            {:else}
                                                <span class="text-slate-400 italic">Sin taller</span>
                                            {/if}
                                        </td>
                                        <td class="p-3.5">
                                            {#if log.user?.name}
                                                <div class="font-semibold text-slate-900 dark:text-white flex items-center gap-1.5">
                                                    <span>{log.user.name}</span>
                                                    {#if log.user.is_super_admin}
                                                        <span class="px-1.5 py-0.2 rounded text-[9px] font-bold uppercase bg-purple-50 dark:bg-purple-500/15 text-purple-700 dark:text-purple-300 border border-purple-200 dark:border-purple-500/30">
                                                            Admin
                                                        </span>
                                                    {/if}
                                                </div>
                                            {/if}
                                            <div class="text-[11px] text-slate-500 dark:text-slate-400 font-mono">
                                                {log.email || log.user?.email || '—'}
                                            </div>
                                        </td>
                                        <td class="p-3.5 whitespace-nowrap">
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold border {meta.classes}">
                                                {meta.label}
                                            </span>
                                        </td>
                                        <td class="p-3.5 font-mono text-[11px] text-slate-600 dark:text-slate-300 whitespace-nowrap">
                                            {log.ip_address || '—'}
                                        </td>
                                        <td class="p-3.5 max-w-xs">
                                            <span
                                                class="text-xs text-slate-700 dark:text-slate-300 truncate block"
                                                title={log.user_agent || 'Sin User-Agent'}
                                            >
                                                {parseUserAgent(log.user_agent)}
                                            </span>
                                        </td>
                                    </tr>
                                {/each}
                            {/if}
                        </tbody>
                    </table>
                {:else if tab === 'payments'}
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50/80 dark:bg-[#0B0F17]/60 text-slate-500 dark:text-slate-400 uppercase font-semibold border-b border-slate-200 dark:border-[#26334D] text-[10px] tracking-wider">
                            <tr>
                                <th class="p-3.5">Fecha y Hora</th>
                                <th class="p-3.5">Taller</th>
                                <th class="p-3.5">Concepto</th>
                                <th class="p-3.5">Medio</th>
                                <th class="p-3.5 text-right">Monto (COP)</th>
                                <th class="p-3.5">Referencia / ID Wompi</th>
                                <th class="p-3.5">Estado</th>
                                <th class="p-3.5 text-right">Acciones</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-[#26334D]/60 text-slate-700 dark:text-slate-300">
                            {#if rows.length === 0}
                                <tr>
                                    <td colspan="8" class="p-8 text-center text-slate-400 dark:text-slate-500">
                                        No se encontraron pagos aprobados o pendientes para los filtros seleccionados.
                                    </td>
                                </tr>
                            {:else}
                                {#each rows as tx (tx.id)}
                                    {@const statusMeta = txStatusMeta(tx.status)}
                                    <tr class="hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition-colors">
                                        <td class="p-3.5 font-mono text-[11px] whitespace-nowrap text-slate-600 dark:text-slate-300">
                                            {formatDateTime(tx.created_at)}
                                        </td>
                                        <td class="p-3.5">
                                            {#if tx.tenant?.name}
                                                <div class="font-semibold text-slate-900 dark:text-white">{tx.tenant.name}</div>
                                            {:else}
                                                <span class="text-slate-400 italic">Sin taller</span>
                                            {/if}
                                        </td>
                                        <td class="p-3.5 font-medium text-slate-800 dark:text-slate-200">
                                            {formatConcept(tx)}
                                        </td>
                                        <td class="p-3.5 whitespace-nowrap">
                                            {#if tx.payment_method_type === 'PSE'}
                                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-indigo-50 dark:bg-indigo-500/15 text-indigo-700 dark:text-indigo-300 text-[11px] font-semibold">
                                                    🏦 PSE
                                                </span>
                                            {:else}
                                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-slate-100 dark:bg-slate-700/40 text-slate-700 dark:text-slate-200 text-[11px] font-semibold">
                                                    💳 Tarjeta
                                                </span>
                                            {/if}
                                        </td>
                                        <td class="p-3.5 text-right font-mono font-bold text-slate-900 dark:text-white whitespace-nowrap">
                                            {formatCop(tx.amount)}
                                        </td>
                                        <td class="p-3.5">
                                            <div class="font-mono text-[11px] text-slate-800 dark:text-slate-200 truncate max-w-[200px]" title={tx.reference}>
                                                {tx.reference || '—'}
                                            </div>
                                            <div class="font-mono text-[10px] text-slate-400 dark:text-slate-500 truncate max-w-[200px]" title={tx.wompi_transaction_id || ''}>
                                                {tx.wompi_transaction_id || 'Sin ID Wompi'}
                                            </div>
                                        </td>
                                        <td class="p-3.5 whitespace-nowrap">
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold border {statusMeta.classes}">
                                                {statusMeta.label}
                                            </span>
                                        </td>
                                        <td class="p-3.5 text-right relative">
                                            <button
                                                type="button"
                                                onclick={(e) => toggleMenu(e, tx.id)}
                                                class="px-2.5 py-1.5 rounded-lg bg-slate-100 dark:bg-[#0B0F17] hover:bg-slate-200 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-200 border border-slate-200 dark:border-[#26334D] text-xs font-bold transition-colors"
                                                aria-label="Abrir menú de acciones"
                                            >
                                                {syncingTxId === tx.id ? '⏳' : '⋮'}
                                            </button>

                                            {#if openMenuId === tx.id}
                                                <div
                                                    role="menu"
                                                    tabindex="-1"
                                                    onclick={(e) => e.stopPropagation()}
                                                    onkeydown={(e) => e.key === 'Escape' && (openMenuId = null)}
                                                    class="absolute right-4 mt-1 w-56 rounded-xl bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] shadow-xl py-1.5 z-40 text-left"
                                                >
                                                    <button
                                                        type="button"
                                                        onclick={() => openDetailModal(tx)}
                                                        class="w-full px-3.5 py-2 text-xs text-slate-700 dark:text-slate-200 hover:bg-slate-100 dark:hover:bg-[#0B0F17] flex items-center gap-2 transition-colors"
                                                    >
                                                        <span>🔍 Ver Detalle Técnico</span>
                                                    </button>
                                                    {#if tx.status === 'PENDING' && tx.wompi_transaction_id}
                                                        <button
                                                            type="button"
                                                            disabled={syncingTxId === tx.id}
                                                            onclick={() => syncTransaction(tx)}
                                                            class="w-full px-3.5 py-2 text-xs text-amber-700 dark:text-amber-300 hover:bg-amber-50 dark:hover:bg-amber-500/10 flex items-center gap-2 transition-colors disabled:opacity-50"
                                                        >
                                                            <span>↻ Consultar estado en Wompi</span>
                                                        </button>
                                                    {/if}
                                                </div>
                                            {/if}
                                        </td>
                                    </tr>
                                {/each}
                            {/if}
                        </tbody>
                    </table>
                {:else}
                    <table class="w-full text-left text-xs">
                        <thead class="bg-slate-50/80 dark:bg-[#0B0F17]/60 text-slate-500 dark:text-slate-400 uppercase font-semibold border-b border-slate-200 dark:border-[#26334D] text-[10px] tracking-wider">
                            <tr>
                                <th class="p-3.5">Fecha y Hora</th>
                                <th class="p-3.5">Taller y Estado</th>
                                <th class="p-3.5">Medio</th>
                                <th class="p-3.5 text-right">Monto (COP)</th>
                                <th class="p-3.5">Estado</th>
                                <th class="p-3.5">Motivo del Fallo</th>
                                <th class="p-3.5 text-right">Acciones</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-100 dark:divide-[#26334D]/60 text-slate-700 dark:text-slate-300">
                            {#if rows.length === 0}
                                <tr>
                                    <td colspan="7" class="p-8 text-center text-slate-400 dark:text-slate-500">
                                        No hay fallos de pago registrados para los filtros seleccionados.
                                    </td>
                                </tr>
                            {:else}
                                {#each rows as tx (tx.id)}
                                    {@const statusMeta = txStatusMeta(tx.status)}
                                    {@const tStatus = tenantStatusMeta(tx.tenant?.subscription_status)}
                                    <tr class="hover:bg-slate-50/80 dark:hover:bg-slate-800/40 transition-colors">
                                        <td class="p-3.5 font-mono text-[11px] whitespace-nowrap text-slate-600 dark:text-slate-300">
                                            {formatDateTime(tx.created_at)}
                                        </td>
                                        <td class="p-3.5">
                                            {#if tx.tenant}
                                                <div class="font-semibold text-slate-900 dark:text-white">{tx.tenant.name}</div>
                                                <div class="flex flex-wrap items-center gap-1.5 mt-1">
                                                    <span class="inline-flex items-center px-2 py-0.2 rounded-full text-[10px] font-bold border {tStatus.classes}">
                                                        {tStatus.label}
                                                    </span>
                                                    <span class="text-[10px] font-mono text-slate-500 dark:text-slate-400">
                                                        Reintento {tx.tenant.payment_retry_count ?? 0}/3
                                                    </span>
                                                </div>
                                            {:else}
                                                <span class="text-slate-400 italic">Sin taller</span>
                                            {/if}
                                        </td>
                                        <td class="p-3.5 whitespace-nowrap">
                                            {#if tx.payment_method_type === 'PSE'}
                                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-indigo-50 dark:bg-indigo-500/15 text-indigo-700 dark:text-indigo-300 text-[11px] font-semibold">
                                                    🏦 PSE
                                                </span>
                                            {:else}
                                                <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-lg bg-slate-100 dark:bg-slate-700/40 text-slate-700 dark:text-slate-200 text-[11px] font-semibold">
                                                    💳 Tarjeta
                                                </span>
                                            {/if}
                                        </td>
                                        <td class="p-3.5 text-right font-mono font-bold text-slate-900 dark:text-white whitespace-nowrap">
                                            {formatCop(tx.amount)}
                                        </td>
                                        <td class="p-3.5 whitespace-nowrap">
                                            <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[10px] font-bold border {statusMeta.classes}">
                                                {statusMeta.label}
                                            </span>
                                        </td>
                                        <td class="p-3.5 max-w-xs">
                                            <p class="text-xs text-rose-700 dark:text-rose-300 line-clamp-2" title={extractFailureReason(tx)}>
                                                {extractFailureReason(tx)}
                                            </p>
                                            <span class="font-mono text-[10px] text-slate-400 dark:text-slate-500 block mt-0.5 truncate">
                                                {tx.reference || '—'}
                                            </span>
                                        </td>
                                        <td class="p-3.5 text-right relative">
                                            <button
                                                type="button"
                                                onclick={(e) => toggleMenu(e, tx.id)}
                                                class="px-2.5 py-1.5 rounded-lg bg-slate-100 dark:bg-[#0B0F17] hover:bg-slate-200 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-200 border border-slate-200 dark:border-[#26334D] text-xs font-bold transition-colors"
                                                aria-label="Abrir menú de acciones"
                                            >
                                                ⋮
                                            </button>

                                            {#if openMenuId === tx.id}
                                                <div
                                                    role="menu"
                                                    tabindex="-1"
                                                    onclick={(e) => e.stopPropagation()}
                                                    onkeydown={(e) => e.key === 'Escape' && (openMenuId = null)}
                                                    class="absolute right-4 mt-1 w-52 rounded-xl bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] shadow-xl py-1.5 z-40 text-left"
                                                >
                                                    <button
                                                        type="button"
                                                        onclick={() => openDetailModal(tx)}
                                                        class="w-full px-3.5 py-2 text-xs text-slate-700 dark:text-slate-200 hover:bg-slate-100 dark:hover:bg-[#0B0F17] flex items-center gap-2 transition-colors"
                                                    >
                                                        <span>🔍 Ver Detalle Técnico</span>
                                                    </button>
                                                </div>
                                            {/if}
                                        </td>
                                    </tr>
                                {/each}
                            {/if}
                        </tbody>
                    </table>
                {/if}
            </div>

            <!-- PAGINACIÓN -->
            <div class="px-4 py-3 border-t border-slate-200 dark:border-[#26334D] bg-slate-50/60 dark:bg-[#0B0F17]/40 flex flex-col sm:flex-row sm:items-center justify-between gap-3">
                <div class="text-[11px] text-slate-500 dark:text-slate-400">
                    {#if (records?.total ?? 0) > 0}
                        Mostrando <strong class="text-slate-700 dark:text-slate-200">{records.from}</strong> a
                        <strong class="text-slate-700 dark:text-slate-200">{records.to}</strong> de
                        <strong class="text-slate-700 dark:text-slate-200">{records.total}</strong> registros
                    {:else}
                        0 registros encontrados
                    {/if}
                </div>

                {#if paginationLinks.length > 3}
                    <div class="flex flex-wrap items-center gap-1">
                        {#each paginationLinks as link, idx (idx)}
                            <button
                                type="button"
                                disabled={!link.url || link.active}
                                onclick={() => goToPage(link.url)}
                                class="px-2.5 py-1.5 rounded-lg text-[11px] font-semibold border transition-colors {link.active
                                    ? 'bg-[#4F46E5] text-white border-[#4F46E5]'
                                    : link.url
                                        ? 'bg-white dark:bg-[#151D2C] text-slate-700 dark:text-slate-300 border-slate-200 dark:border-[#26334D] hover:bg-slate-100 dark:hover:bg-slate-800'
                                        : 'bg-slate-100/70 dark:bg-[#0B0F17]/50 text-slate-400 dark:text-slate-600 border-slate-200/70 dark:border-[#26334D]/50 cursor-not-allowed'}"
                            >
                                {cleanPaginationLabel(link.label)}
                            </button>
                        {/each}
                    </div>
                {/if}
            </div>
        </div>
    </div>

    <!-- MODAL DE DETALLE TÉCNICO DE TRANSACCIÓN -->
    {#if selectedTx}
        <div
            class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/70 backdrop-blur-xs"
            onclick={closeDetailModal}
            onkeydown={(e) => e.key === 'Escape' && closeDetailModal()}
            role="dialog"
            tabindex="-1"
            aria-modal="true"
            aria-label="Detalle técnico de transacción"
        >
            <div
                class="w-full max-w-2xl max-h-[90vh] flex flex-col bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-2xl shadow-2xl overflow-hidden"
                role="document"
                tabindex="-1"
                onclick={(e) => e.stopPropagation()}
                onkeydown={(e) => e.stopPropagation()}
            >
                <!-- Header Modal -->
                <div class="px-5 py-4 border-b border-slate-200 dark:border-[#26334D] flex items-center justify-between gap-3">
                    <div>
                        <h3 class="text-base font-bold text-slate-900 dark:text-white">
                            Detalle Técnico de Transacción
                        </h3>
                        <p class="text-[11px] text-slate-500 dark:text-slate-400">
                            {selectedTx.tenant?.name || 'Transacción de plataforma'} · {formatConcept(selectedTx)}
                        </p>
                    </div>
                    <button
                        type="button"
                        onclick={closeDetailModal}
                        class="p-1.5 rounded-lg text-slate-400 hover:text-slate-700 dark:hover:text-white hover:bg-slate-100 dark:hover:bg-slate-800 transition-colors"
                        aria-label="Cerrar modal"
                    >
                        ✕
                    </button>
                </div>

                <!-- Cuerpo Modal -->
                <div class="p-5 overflow-y-auto space-y-4 text-xs">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                        <div class="p-3 rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D]">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">Referencia</span>
                                {#if selectedTx.reference}
                                    <button
                                        type="button"
                                        onclick={() => copyToClipboard('reference', selectedTx.reference)}
                                        class="text-[10px] font-semibold text-[#4F46E5] dark:text-indigo-400 hover:underline"
                                    >
                                        {copiedField === 'reference' ? '✓ Copiado' : 'Copiar'}
                                    </button>
                                {/if}
                            </div>
                            <div class="font-mono font-bold text-slate-900 dark:text-white mt-1 break-all">
                                {selectedTx.reference || '—'}
                            </div>
                        </div>

                        <div class="p-3 rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D]">
                            <div class="flex items-center justify-between gap-2">
                                <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">ID Wompi</span>
                                {#if selectedTx.wompi_transaction_id}
                                    <button
                                        type="button"
                                        onclick={() => copyToClipboard('wompi_id', selectedTx.wompi_transaction_id)}
                                        class="text-[10px] font-semibold text-[#4F46E5] dark:text-indigo-400 hover:underline"
                                    >
                                        {copiedField === 'wompi_id' ? '✓ Copiado' : 'Copiar'}
                                    </button>
                                {/if}
                            </div>
                            <div class="font-mono font-bold text-slate-900 dark:text-white mt-1 break-all">
                                {selectedTx.wompi_transaction_id || '—'}
                            </div>
                        </div>

                        <div class="p-3 rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D]">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400 block">Propósito y Medio</span>
                            <div class="font-semibold text-slate-900 dark:text-white mt-1">
                                {selectedTx.purpose || '—'} · {selectedTx.payment_method_type || 'CARD'}
                            </div>
                        </div>

                        <div class="p-3 rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D]">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400 block">Estado y Monto</span>
                            <div class="flex items-center gap-2 mt-1">
                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold border {txStatusMeta(selectedTx.status).classes}">
                                    {selectedTx.status}
                                </span>
                                <span class="font-mono font-bold text-slate-900 dark:text-white">
                                    {formatCop(selectedTx.amount)} {selectedTx.currency || 'COP'}
                                </span>
                            </div>
                        </div>

                        <div class="p-3 rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D]">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400 block">Fecha Creación</span>
                            <div class="font-mono text-slate-800 dark:text-slate-200 mt-1">
                                {formatDateTime(selectedTx.created_at)}
                            </div>
                        </div>

                        <div class="p-3 rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D]">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400 block">Fecha Aplicación</span>
                            <div class="font-mono text-slate-800 dark:text-slate-200 mt-1">
                                {formatDateTime(selectedTx.applied_at)}
                            </div>
                        </div>
                    </div>

                    <div class="p-3 rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D]">
                        <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400 block">Mensaje de Wompi</span>
                        <div class="text-slate-800 dark:text-slate-200 mt-1">
                            {selectedTx.status_message || 'Sin mensaje adicional'}
                        </div>
                    </div>

                    <div>
                        <span class="text-[10px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400 block mb-1.5">
                            Payload Crudo de Pasarela (raw_payload)
                        </span>
                        <pre class="p-3.5 rounded-xl bg-slate-900 text-slate-100 border border-slate-700 font-mono text-[11px] overflow-x-auto max-h-64 overflow-y-auto leading-relaxed">{JSON.stringify(selectedTx.raw_payload ?? {}, null, 2)}</pre>
                    </div>
                </div>

                <!-- Footer Modal -->
                <div class="px-5 py-3.5 border-t border-slate-200 dark:border-[#26334D] bg-slate-50/70 dark:bg-[#0B0F17]/50 flex items-center justify-end gap-2">
                    {#if selectedTx.status === 'PENDING' && selectedTx.wompi_transaction_id}
                        <button
                            type="button"
                            disabled={syncingTxId === selectedTx.id}
                            onclick={() => syncTransaction(selectedTx)}
                            class="px-3.5 py-2 rounded-xl bg-amber-500/15 hover:bg-amber-500/25 text-amber-800 dark:text-amber-300 border border-amber-500/35 text-xs font-semibold transition-colors disabled:opacity-50"
                        >
                            {syncingTxId === selectedTx.id ? 'Consultando...' : '↻ Consultar estado en Wompi'}
                        </button>
                    {/if}
                    <button
                        type="button"
                        onclick={closeDetailModal}
                        class="px-4 py-2 rounded-xl bg-slate-200 dark:bg-slate-800 hover:bg-slate-300 dark:hover:bg-slate-700 text-slate-800 dark:text-slate-100 text-xs font-semibold transition-colors"
                    >
                        Cerrar
                    </button>
                </div>
            </div>
        </div>
    {/if}
</AppLayout>
