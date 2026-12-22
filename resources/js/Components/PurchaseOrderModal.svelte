<script>
    import { untrack } from 'svelte';
    import { page } from '@inertiajs/svelte';

    let {
        open = false,
        order = null,
        onClose = () => {},
    } = $props();

    let tenantHasLogo = $derived(
        Boolean(
            page.props.auth?.tenant?.has_logo ||
            page.props.auth?.tenant?.logo_url ||
            page.props.senderProfile?.has_logo ||
            page.props.senderProfile?.logo_url
        )
    );

    let showLogo = $state(true);
    let showPayments = $state(true);
    let iframeLoading = $state(true);

    $effect(() => {
        if (open && order?.id) {
            const hasLogo = tenantHasLogo;
            untrack(() => {
                showLogo = hasLogo;
                showPayments = true;
                iframeLoading = true;
            });
        }
    });

    let orderNumber = $derived(order?.order_number || order?.id || '');
    let customerName = $derived(order?.customer?.name || 'Cliente');

    let queryParams = $derived.by(() => {
        const params = new URLSearchParams();
        params.set('show_logo', showLogo ? '1' : '0');
        params.set('show_payments', showPayments ? '1' : '0');
        return params.toString();
    });

    let previewUrl = $derived(
        order?.id ? `/orders/${order.id}/purchase-order?${queryParams}` : ''
    );

    let downloadUrl = $derived(
        order?.id ? `/orders/${order.id}/purchase-order?download=1&${queryParams}` : ''
    );

    let printUrl = $derived(
        order?.id ? `/orders/${order.id}/purchase-order?format=print&${queryParams}` : ''
    );

    $effect(() => {
        if (open && previewUrl) {
            untrack(() => {
                iframeLoading = true;
            });
        }
    });

    function handlePrint() {
        if (!printUrl) return;
        window.open(printUrl, '_blank', 'noopener');
    }

    function handleKeydown(e) {
        if (open && e.key === 'Escape') {
            onClose();
        }
    }
</script>

<svelte:window onkeydown={handleKeydown} />

{#if open && order?.id}
    <div
        class="fixed inset-0 z-[70] bg-slate-900/65 dark:bg-slate-950/85 backdrop-blur-sm flex items-center justify-center p-3 sm:p-4"
        role="dialog"
        aria-modal="true"
        aria-labelledby="purchase-order-modal-title"
    >
        <div class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-3xl max-w-5xl w-full shadow-2xl flex flex-col max-h-[94vh] overflow-hidden text-slate-900 dark:text-slate-100">
            <!-- Cabecera -->
            <div class="px-5 py-4 border-b border-slate-200 dark:border-[#26334D] flex flex-col gap-3">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h2
                            id="purchase-order-modal-title"
                            class="text-base sm:text-lg font-extrabold text-slate-900 dark:text-white truncate"
                        >
                            📄 Orden de Pedido #{orderNumber}
                        </h2>
                        <p class="text-xs text-[#64748B] dark:text-slate-400 truncate mt-0.5">
                            Cliente: <strong class="text-slate-700 dark:text-slate-200">{customerName}</strong>
                        </p>
                    </div>

                    <button
                        type="button"
                        onclick={onClose}
                        class="text-slate-400 hover:text-slate-700 dark:hover:text-white p-1.5 rounded-xl hover:bg-slate-100 dark:hover:bg-slate-800 transition shrink-0"
                        aria-label="Cerrar modal de orden de pedido"
                    >
                        ✕
                    </button>
                </div>

                <!-- Controles rápidos y acciones principales -->
                <div class="flex flex-col lg:flex-row lg:items-center justify-between gap-3 pt-1">
                    <!-- Opciones de documento -->
                    <div class="flex flex-wrap items-center gap-4">
                        <div class="flex flex-col">
                            <label
                                for="po-toggle-logo"
                                class="text-[11px] font-semibold text-slate-600 dark:text-slate-300 mb-1"
                            >
                                Logo del taller
                            </label>
                            <label
                                for="po-toggle-logo"
                                class="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl border border-slate-200 dark:border-[#26334D] bg-slate-50 dark:bg-[#0B0F17] text-xs font-semibold text-slate-800 dark:text-slate-200 cursor-pointer select-none {!tenantHasLogo ? 'opacity-60' : ''}"
                            >
                                <input
                                    id="po-toggle-logo"
                                    type="checkbox"
                                    bind:checked={showLogo}
                                    disabled={!tenantHasLogo}
                                    class="rounded border-slate-300 dark:border-slate-600 text-[#4F46E5] focus:ring-[#4F46E5]"
                                />
                                <span>Incluir logo</span>
                            </label>
                        </div>

                        <div class="flex flex-col">
                            <label
                                for="po-toggle-payments"
                                class="text-[11px] font-semibold text-slate-600 dark:text-slate-300 mb-1"
                            >
                                Resumen de pagos
                            </label>
                            <label
                                for="po-toggle-payments"
                                class="inline-flex items-center gap-2 px-3 py-1.5 rounded-xl border border-slate-200 dark:border-[#26334D] bg-slate-50 dark:bg-[#0B0F17] text-xs font-semibold text-slate-800 dark:text-slate-200 cursor-pointer select-none"
                            >
                                <input
                                    id="po-toggle-payments"
                                    type="checkbox"
                                    bind:checked={showPayments}
                                    class="rounded border-slate-300 dark:border-slate-600 text-[#4F46E5] focus:ring-[#4F46E5]"
                                />
                                <span>Incluir abonos y saldo</span>
                            </label>
                        </div>
                    </div>

                    <!-- Botones de acción -->
                    <div class="flex flex-wrap items-center gap-2 lg:self-end">
                        <a
                            href={downloadUrl}
                            download={`Orden-Pedido-${orderNumber}.pdf`}
                            class="inline-flex items-center gap-1.5 px-4 py-2 rounded-xl bg-[#4F46E5] hover:bg-[#4338CA] text-white text-xs font-bold shadow-sm transition"
                        >
                            <span>⬇️</span>
                            <span>Descargar PDF</span>
                        </a>

                        <button
                            type="button"
                            onclick={handlePrint}
                            class="inline-flex items-center gap-1.5 px-3.5 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-800 dark:text-slate-100 border border-slate-200 dark:border-[#26334D] text-xs font-bold transition"
                        >
                            <span>🖨️</span>
                            <span>Imprimir</span>
                        </button>

                        <a
                            href={previewUrl}
                            target="_blank"
                            rel="noopener noreferrer"
                            class="inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-white dark:bg-[#0B0F17] hover:bg-slate-50 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-300 border border-slate-200 dark:border-[#26334D] text-xs font-semibold transition"
                            title="Abrir PDF a pantalla completa en una nueva pestaña"
                        >
                            <span>↗️</span>
                            <span>Abrir PDF en pestaña</span>
                        </a>
                    </div>
                </div>
            </div>

            <!-- Vista Previa Embebida -->
            <div class="p-4 sm:p-5 bg-slate-50 dark:bg-[#0B0F17] flex-1 overflow-hidden relative">
                {#if iframeLoading}
                    <div class="absolute inset-4 sm:inset-5 rounded-xl bg-white/90 dark:bg-[#151D2C]/90 flex flex-col items-center justify-center gap-2 z-10 pointer-events-none">
                        <div class="w-6 h-6 border-2 border-[#4F46E5] border-t-transparent rounded-full animate-spin"></div>
                        <span class="text-xs font-semibold text-slate-600 dark:text-slate-300">
                            Generando vista previa de la Orden de Pedido...
                        </span>
                    </div>
                {/if}

                <iframe
                    src={previewUrl}
                    title={`Vista previa Orden de Pedido #${orderNumber}`}
                    onload={() => {
                        iframeLoading = false;
                    }}
                    class="w-full h-[68vh] rounded-xl border border-slate-200 dark:border-[#26334D] bg-white shadow-inner"
                ></iframe>
            </div>

            <!-- Pie discreto -->
            <div class="px-5 py-3 border-t border-slate-200 dark:border-[#26334D] bg-white dark:bg-[#151D2C] flex items-center justify-between gap-3">
                <span class="text-[11px] text-[#64748B] dark:text-slate-400">
                    Formato Carta (Letter) · Listo para enviar al cliente o imprimir en taller.
                </span>
                <button
                    type="button"
                    onclick={onClose}
                    class="px-4 py-1.5 rounded-xl bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-200 border border-slate-200 dark:border-[#26334D] text-xs font-semibold transition"
                >
                    Cerrar
                </button>
            </div>
        </div>
    </div>
{/if}
