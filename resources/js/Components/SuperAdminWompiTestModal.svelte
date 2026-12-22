<script>
    import { untrack } from 'svelte';
    import { csrfFetch } from '../Utils/csrfFetch.js';
    import { tokenizeCardWithWompi } from '../Utils/wompiClient.js';

    let {
        open = false,
        initialTransactionId = null,
        onClose = () => {},
    } = $props();

    let activeTab = $state('card');
    let loadingConfig = $state(false);
    let configError = $state('');

    let mode = $state('sandbox');
    let testAmountCop = $state(1500);
    let acceptance = $state(null);
    let acceptanceError = $state('');
    let banks = $state([]);
    let banksError = $state('');
    let recentTests = $state([]);

    // Formulario de Tarjeta (NUNCA se envía número ni CVC al backend)
    let cardForm = $state({
        card_holder: '',
        number: '',
        exp_month: '',
        exp_year: '',
        cvc: '',
        accept_terms: false,
        accept_personal_data: false,
    });

    // Formulario de PSE
    let pseForm = $state({
        financial_institution_code: '',
        user_type: '0',
        user_legal_id_type: 'CC',
        user_legal_id: '',
        full_name: '',
        phone_number: '',
        accept_terms: false,
        accept_personal_data: false,
    });

    let submittingCard = $state(false);
    let cardError = $state('');

    let submittingPse = $state(false);
    let pseError = $state('');

    // Resultado en vivo (Tarjeta o retorno desde PSE)
    let activeResult = $state(null);
    let activePaymentSourceId = $state(null);
    let pollingActive = $state(false);
    let verifyingId = $state(null);
    let verifyFeedback = $state('');

    let pollingRunId = 0;

    let isProduction = $derived(mode === 'production');
    let formattedTestAmount = $derived(Number(testAmountCop || 1500).toLocaleString('es-CO'));

    $effect(() => {
        const isOpen = open;
        const targetTxId = initialTransactionId;

        if (isOpen) {
            untrack(() => {
                loadConfig(targetTxId);
            });
        } else {
            untrack(() => {
                pollingRunId++;
                pollingActive = false;
            });
        }
    });

    async function loadConfig(highlightTxId = null) {
        loadingConfig = true;
        configError = '';
        acceptanceError = '';
        banksError = '';

        try {
            const res = await csrfFetch('/super-admin/wompi-test/config', { method: 'GET' });
            const data = await res.json().catch(() => ({}));

            if (!res.ok) {
                configError = data?.message || 'No fue posible cargar la configuración de diagnóstico Wompi.';
                return;
            }

            mode = data.mode ?? 'sandbox';
            testAmountCop = Number(data.test_amount_cop) > 0 ? Number(data.test_amount_cop) : 1500;
            acceptance = data.acceptance ?? null;
            acceptanceError = data.acceptance_error ?? '';
            banks = Array.isArray(data.banks) ? data.banks : [];
            banksError = data.banks_error ?? '';
            recentTests = Array.isArray(data.recent_tests) ? data.recent_tests : [];

            if (banks.length > 0 && !pseForm.financial_institution_code) {
                pseForm.financial_institution_code = banks[0].code;
            }

            if (highlightTxId) {
                await inspectTransaction(highlightTxId, true);
            }
        } catch {
            configError = 'Error de conexión al consultar la configuración de Wompi.';
        } finally {
            loadingConfig = false;
        }
    }

    function upsertRecentTest(tx) {
        if (!tx || !tx.id) return;
        const idx = recentTests.findIndex((item) => item.id === tx.id);
        if (idx >= 0) {
            recentTests = recentTests.map((item) => (item.id === tx.id ? tx : item));
        } else {
            recentTests = [tx, ...recentTests].slice(0, 8);
        }
    }

    function sleep(ms) {
        return new Promise((resolve) => setTimeout(resolve, ms));
    }

    async function pollDiagnosticTransaction(txId, { maxAttempts = 15, intervalMs = 2000 } = {}) {
        const runId = ++pollingRunId;
        pollingActive = true;

        try {
            for (let attempt = 1; attempt <= maxAttempts; attempt++) {
                if (!open || runId !== pollingRunId) {
                    return;
                }

                try {
                    const res = await csrfFetch(`/super-admin/wompi-test/transactions/${txId}/status`, {
                        method: 'GET',
                    });
                    const data = await res.json().catch(() => ({}));

                    if (res.ok && data?.transaction) {
                        activeResult = data.transaction;
                        upsertRecentTest(data.transaction);

                        if (data.transaction.status !== 'PENDING') {
                            return;
                        }
                    }
                } catch {
                    // Reintentar en el siguiente ciclo
                }

                if (attempt < maxAttempts) {
                    await sleep(intervalMs);
                }
            }
        } finally {
            if (runId === pollingRunId) {
                pollingActive = false;
            }
        }
    }

    async function inspectTransaction(txId, pollIfPending = false) {
        verifyingId = txId;
        verifyFeedback = '';

        try {
            const res = await csrfFetch(`/super-admin/wompi-test/transactions/${txId}/status`, {
                method: 'GET',
            });
            const data = await res.json().catch(() => ({}));

            if (!res.ok || !data?.transaction) {
                verifyFeedback = data?.message || 'No fue posible verificar la transacción en Wompi.';
                return;
            }

            activeResult = data.transaction;
            upsertRecentTest(data.transaction);

            if (pollIfPending && data.transaction.status === 'PENDING') {
                await pollDiagnosticTransaction(txId);
            }
        } catch {
            verifyFeedback = 'Error de red al verificar la transacción en Wompi.';
        } finally {
            verifyingId = null;
        }
    }

    async function submitCardTest(e) {
        e.preventDefault();
        cardError = '';
        verifyFeedback = '';

        if (!acceptance?.acceptance_token || !acceptance?.personal_auth_token) {
            cardError = 'No hay tokens de aceptación legal de Wompi cargados. Recarga la configuración.';
            return;
        }

        if (!cardForm.accept_terms || !cardForm.accept_personal_data) {
            cardError = 'Debes aceptar los Términos y Condiciones y la Autorización de Datos Personales de Wompi.';
            return;
        }

        submittingCard = true;
        activePaymentSourceId = null;

        try {
            // 1. Tokenizar tarjeta directamente contra Wompi desde el navegador (PCI-DSS)
            const tokenized = await tokenizeCardWithWompi({
                baseUrl: acceptance.base_url,
                publicKey: acceptance.public_key,
                number: cardForm.number,
                cvc: cardForm.cvc,
                expMonth: cardForm.exp_month,
                expYear: cardForm.exp_year,
                cardHolder: cardForm.card_holder,
            });

            // 2. Enviar únicamente el token al backend Laravel
            const res = await csrfFetch('/super-admin/wompi-test/card', {
                method: 'POST',
                body: JSON.stringify({
                    card_token: tokenized.card_token,
                    card_brand: tokenized.card_brand ?? null,
                    card_last_four: tokenized.card_last_four ?? null,
                    acceptance_token: acceptance.acceptance_token,
                    accept_personal_auth: acceptance.personal_auth_token,
                }),
            });

            const data = await res.json().catch(() => ({}));

            if (!res.ok || !data?.success) {
                cardError = data?.message || 'No fue posible ejecutar el cobro de prueba con tarjeta.';
                return;
            }

            // Limpiar datos sensibles de tarjeta en memoria inmediatamente
            cardForm.number = '';
            cardForm.cvc = '';

            activePaymentSourceId = data.payment_source_id ?? null;
            activeResult = data.transaction ?? null;
            if (activeResult) {
                upsertRecentTest(activeResult);
                if (activeResult.status === 'PENDING') {
                    await pollDiagnosticTransaction(activeResult.id);
                }
            }
        } catch (err) {
            cardError = err?.message || 'Error al tokenizar o cobrar la tarjeta de prueba.';
        } finally {
            submittingCard = false;
        }
    }

    async function submitPseTest(e) {
        e.preventDefault();
        pseError = '';
        verifyFeedback = '';

        if (!acceptance?.acceptance_token || !acceptance?.personal_auth_token) {
            pseError = 'No hay tokens de aceptación legal de Wompi cargados. Recarga la configuración.';
            return;
        }

        if (!pseForm.accept_terms || !pseForm.accept_personal_data) {
            pseError = 'Debes aceptar los Términos y Condiciones y la Autorización de Datos Personales de Wompi.';
            return;
        }

        if (!pseForm.financial_institution_code) {
            pseError = 'Selecciona un banco para iniciar la prueba PSE.';
            return;
        }

        submittingPse = true;

        try {
            const res = await csrfFetch('/super-admin/wompi-test/pse', {
                method: 'POST',
                body: JSON.stringify({
                    user_type: pseForm.user_type,
                    user_legal_id_type: pseForm.user_legal_id_type,
                    user_legal_id: pseForm.user_legal_id,
                    financial_institution_code: pseForm.financial_institution_code,
                    phone_number: pseForm.phone_number,
                    full_name: pseForm.full_name,
                    acceptance_token: acceptance.acceptance_token,
                    accept_personal_auth: acceptance.personal_auth_token,
                }),
            });

            const data = await res.json().catch(() => ({}));

            if (!res.ok || !data?.success || !data?.async_payment_url) {
                pseError = data?.message || 'No fue posible iniciar la transacción de prueba PSE en Wompi.';
                return;
            }

            window.location.href = data.async_payment_url;
        } catch (err) {
            pseError = err?.message || 'Error de conexión al iniciar el pago PSE de prueba.';
        } finally {
            submittingPse = false;
        }
    }

    function statusBadgeClass(status) {
        switch (String(status ?? '').toUpperCase()) {
            case 'APPROVED':
                return 'bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-500/30';
            case 'PENDING':
                return 'bg-amber-50 dark:bg-amber-500/15 text-amber-700 dark:text-amber-300 border-amber-200 dark:border-amber-500/30';
            case 'DECLINED':
            case 'ERROR':
            case 'VOIDED':
                return 'bg-rose-50 dark:bg-rose-500/15 text-rose-700 dark:text-rose-300 border-rose-200 dark:border-rose-500/30';
            default:
                return 'bg-slate-100 dark:bg-slate-800 text-slate-700 dark:text-slate-300 border-slate-200 dark:border-slate-700';
        }
    }

    function handleClose() {
        pollingRunId++;
        pollingActive = false;
        onClose();
    }
</script>

{#if open}
    <div class="fixed inset-0 z-50 bg-slate-950/65 backdrop-blur-sm flex items-center justify-center p-4 overflow-y-auto">
        <div class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-2xl max-w-3xl w-full shadow-2xl overflow-hidden my-auto max-h-[92vh] flex flex-col">
            <!-- CABECERA DEL MODAL -->
            <div class="p-5 border-b border-slate-200 dark:border-[#26334D] flex items-start justify-between gap-4 shrink-0">
                <div class="space-y-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <h3 class="text-base font-bold text-slate-900 dark:text-white">
                            🧪 Diagnóstico de Pasarela Wompi (${formattedTestAmount} COP)
                        </h3>
                        {#if !loadingConfig}
                            {#if isProduction}
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-rose-50 dark:bg-rose-500/15 text-rose-700 dark:text-rose-300 border border-rose-300 dark:border-rose-500/40">
                                    🔴 AMBIENTE PRODUCCIÓN — Se cobrarán ${formattedTestAmount} COP reales a tu tarjeta o cuenta bancaria
                                </span>
                            {:else}
                                <span class="inline-flex items-center px-2.5 py-0.5 rounded-full text-[11px] font-bold bg-amber-50 dark:bg-amber-500/15 text-amber-700 dark:text-amber-300 border border-amber-300 dark:border-amber-500/40">
                                    🟡 AMBIENTE SANDBOX (PRUEBAS)
                                </span>
                            {/if}
                        {/if}
                    </div>
                    <p class="text-xs text-slate-500 dark:text-slate-400">
                        Prueba aislada de ${formattedTestAmount} COP (<code class="font-mono text-[11px]">purpose = diagnostic_test</code>). No altera suscripciones, fechas de corte ni cupos de ningún taller.
                    </p>
                </div>
                <button
                    type="button"
                    onclick={handleClose}
                    class="text-slate-400 hover:text-slate-700 dark:hover:text-slate-200 text-base leading-none p-1 shrink-0"
                    aria-label="Cerrar modal"
                >
                    ✕
                </button>
            </div>

            <!-- CUERPO SCROLLABLE -->
            <div class="p-5 overflow-y-auto space-y-5 text-xs">
                {#if loadingConfig}
                    <div class="p-6 rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] text-center text-slate-500 dark:text-slate-400">
                        Cargando configuración de Wompi, tokens legales y bancos PSE...
                    </div>
                {:else}
                    {#if configError}
                        <div class="p-3 rounded-xl bg-rose-50 dark:bg-rose-500/10 border border-rose-200 dark:border-rose-500/30 text-rose-700 dark:text-rose-300">
                            {configError}
                        </div>
                    {/if}

                    {#if acceptanceError}
                        <div class="p-3 rounded-xl bg-rose-50 dark:bg-rose-500/10 border border-rose-200 dark:border-rose-500/30 text-rose-700 dark:text-rose-300">
                            <strong>Error de tokens Wompi:</strong> {acceptanceError}
                        </div>
                    {/if}

                    <!-- PANEL DE RESULTADO EN VIVO -->
                    {#if activeResult}
                        <div class="p-4 rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] space-y-2">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <div class="flex items-center gap-2">
                                    <span class="font-bold text-slate-900 dark:text-white">Resultado de Transacción Diagnóstica</span>
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold border {statusBadgeClass(activeResult.status)}">
                                        {activeResult.status}
                                    </span>
                                    {#if pollingActive}
                                        <span class="text-[11px] text-amber-600 dark:text-amber-400 font-medium animate-pulse">
                                            Consultando Wompi cada 2s...
                                        </span>
                                    {/if}
                                </div>
                                <button
                                    type="button"
                                    onclick={() => inspectTransaction(activeResult.id, false)}
                                    disabled={verifyingId === activeResult.id}
                                    class="px-2.5 py-1 rounded-lg bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] hover:bg-slate-100 dark:hover:bg-slate-800 text-slate-700 dark:text-slate-200 font-semibold text-[11px] disabled:opacity-50"
                                >
                                    {verifyingId === activeResult.id ? 'Verificando...' : '↻ Verificar ahora'}
                                </button>
                            </div>
                            <div class="grid grid-cols-1 sm:grid-cols-3 gap-2 text-[11px] pt-1">
                                <div>
                                    <span class="text-slate-500 dark:text-slate-400 block">Referencia:</span>
                                    <span class="font-mono font-semibold text-slate-900 dark:text-white break-all">{activeResult.reference}</span>
                                </div>
                                <div>
                                    <span class="text-slate-500 dark:text-slate-400 block">ID Wompi:</span>
                                    <span class="font-mono font-semibold text-slate-900 dark:text-white break-all">{activeResult.wompi_transaction_id || '—'}</span>
                                </div>
                                {#if activePaymentSourceId}
                                    <div>
                                        <span class="text-slate-500 dark:text-slate-400 block">Payment Source ID:</span>
                                        <span class="font-mono font-semibold text-indigo-600 dark:text-indigo-400">{activePaymentSourceId}</span>
                                    </div>
                                {:else}
                                    <div>
                                        <span class="text-slate-500 dark:text-slate-400 block">Medio de Pago:</span>
                                        <span class="font-semibold text-slate-900 dark:text-white">{activeResult.payment_method_type === 'PSE' ? '🏦 PSE' : '💳 Tarjeta'}</span>
                                    </div>
                                {/if}
                            </div>
                            {#if activeResult.status_message}
                                <p class="text-[11px] text-slate-600 dark:text-slate-300 pt-1 border-t border-slate-200 dark:border-[#26334D]">
                                    <strong>Mensaje Wompi:</strong> {activeResult.status_message}
                                </p>
                            {/if}
                        </div>
                    {/if}

                    <!-- PESTAÑAS TARJETA / PSE -->
                    <div class="flex items-center gap-2 border-b border-slate-200 dark:border-[#26334D]">
                        <button
                            type="button"
                            onclick={() => { activeTab = 'card'; }}
                            class="px-4 py-2.5 text-xs font-bold border-b-2 transition-colors {activeTab === 'card'
                                ? 'border-[#4F46E5] text-[#4F46E5] dark:text-indigo-400'
                                : 'border-transparent text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-200'}"
                        >
                            💳 Probar Tarjeta (${formattedTestAmount} COP)
                        </button>
                        <button
                            type="button"
                            onclick={() => { activeTab = 'pse'; }}
                            class="px-4 py-2.5 text-xs font-bold border-b-2 transition-colors {activeTab === 'pse'
                                ? 'border-[#4F46E5] text-[#4F46E5] dark:text-indigo-400'
                                : 'border-transparent text-slate-500 dark:text-slate-400 hover:text-slate-800 dark:hover:text-slate-200'}"
                        >
                            🏦 Probar PSE (${formattedTestAmount} COP)
                        </button>
                    </div>

                    <!-- CONTENIDO PESTAÑA TARJETA -->
                    {#if activeTab === 'card'}
                        <form onsubmit={submitCardTest} class="space-y-4">
                            {#if cardError}
                                <div class="p-3 rounded-xl bg-rose-50 dark:bg-rose-500/10 border border-rose-200 dark:border-rose-500/30 text-rose-700 dark:text-rose-300">
                                    {cardError}
                                </div>
                            {/if}

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div class="sm:col-span-2">
                                    <label for="wtest-card-holder" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">
                                        Nombre del Titular *
                                    </label>
                                    <input
                                        id="wtest-card-holder"
                                        type="text"
                                        bind:value={cardForm.card_holder}
                                        placeholder="Ej. APPROVED o Nombre Completo"
                                        autocomplete="cc-name"
                                        required
                                        class="w-full bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20 text-xs"
                                    />
                                </div>

                                <div class="sm:col-span-2">
                                    <label for="wtest-card-number" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">
                                        Número de Tarjeta *
                                    </label>
                                    <input
                                        id="wtest-card-number"
                                        type="text"
                                        inputmode="numeric"
                                        bind:value={cardForm.number}
                                        placeholder="4242 4242 4242 4242"
                                        autocomplete="cc-number"
                                        required
                                        class="w-full bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 font-mono text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20 text-xs"
                                    />
                                </div>

                                <div class="grid grid-cols-2 gap-3">
                                    <div>
                                        <label for="wtest-exp-month" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">
                                            Mes (MM) *
                                        </label>
                                        <input
                                            id="wtest-exp-month"
                                            type="text"
                                            inputmode="numeric"
                                            maxlength="2"
                                            bind:value={cardForm.exp_month}
                                            placeholder="12"
                                            autocomplete="cc-exp-month"
                                            required
                                            class="w-full bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 font-mono text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20 text-xs"
                                        />
                                    </div>
                                    <div>
                                        <label for="wtest-exp-year" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">
                                            Año (AA) *
                                        </label>
                                        <input
                                            id="wtest-exp-year"
                                            type="text"
                                            inputmode="numeric"
                                            maxlength="2"
                                            bind:value={cardForm.exp_year}
                                            placeholder="29"
                                            autocomplete="cc-exp-year"
                                            required
                                            class="w-full bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 font-mono text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20 text-xs"
                                        />
                                    </div>
                                </div>

                                <div>
                                    <label for="wtest-cvc" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">
                                        CVC *
                                    </label>
                                    <input
                                        id="wtest-cvc"
                                        type="password"
                                        inputmode="numeric"
                                        maxlength="4"
                                        bind:value={cardForm.cvc}
                                        placeholder="123"
                                        autocomplete="cc-csc"
                                        required
                                        class="w-full bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 font-mono text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20 text-xs"
                                    />
                                </div>
                            </div>

                            <!-- CHECKBOXES LEGALES WOMPI -->
                            <div class="p-3 rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] space-y-2.5 text-[11px]">
                                <div>
                                    <label for="wtest-card-terms" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">
                                        Reglamento de Usuarios Wompi *
                                    </label>
                                    <div class="flex items-start gap-2">
                                        <input
                                            id="wtest-card-terms"
                                            type="checkbox"
                                            bind:checked={cardForm.accept_terms}
                                            class="mt-0.5 rounded border-slate-300 dark:border-slate-600 text-[#4F46E5] focus:ring-[#4F46E5]"
                                        />
                                        <span class="text-slate-600 dark:text-slate-300">
                                            Acepto haber leído los
                                            {#if acceptance?.acceptance_permalink}
                                                <a href={acceptance.acceptance_permalink} target="_blank" rel="noopener noreferrer" class="text-[#4F46E5] dark:text-indigo-400 underline font-semibold">
                                                    Términos y Condiciones de Wompi
                                                </a>
                                            {:else}
                                                <strong>Términos y Condiciones de Wompi</strong>
                                            {/if}.
                                        </span>
                                    </div>
                                </div>
                                <div>
                                    <label for="wtest-card-personal" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">
                                        Autorización de Datos Personales *
                                    </label>
                                    <div class="flex items-start gap-2">
                                        <input
                                            id="wtest-card-personal"
                                            type="checkbox"
                                            bind:checked={cardForm.accept_personal_data}
                                            class="mt-0.5 rounded border-slate-300 dark:border-slate-600 text-[#4F46E5] focus:ring-[#4F46E5]"
                                        />
                                        <span class="text-slate-600 dark:text-slate-300">
                                            Acepto la
                                            {#if acceptance?.personal_auth_permalink}
                                                <a href={acceptance.personal_auth_permalink} target="_blank" rel="noopener noreferrer" class="text-[#4F46E5] dark:text-indigo-400 underline font-semibold">
                                                    Autorización de Tratamiento de Datos Personales
                                                </a>
                                            {:else}
                                                <strong>Autorización de Tratamiento de Datos Personales</strong>
                                            {/if}.
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <div class="flex items-center justify-between gap-3 pt-1">
                                <span class="text-[11px] text-slate-500 dark:text-slate-400">
                                    🔒 Tokenización PCI-DSS directa desde tu navegador hacia Wompi.
                                </span>
                                <button
                                    type="submit"
                                    disabled={submittingCard || !acceptance}
                                    class="px-4 py-2.5 rounded-xl bg-[#4F46E5] hover:bg-[#4338CA] text-white font-bold text-xs shadow-sm transition disabled:opacity-50 shrink-0"
                                >
                                    {submittingCard ? 'Procesando cobro...' : '💳 Ejecutar Cobro de Prueba ($' + formattedTestAmount + ' COP)'}
                                </button>
                            </div>
                        </form>
                    {/if}

                    <!-- CONTENIDO PESTAÑA PSE -->
                    {#if activeTab === 'pse'}
                        <form onsubmit={submitPseTest} class="space-y-4">
                            {#if banksError}
                                <div class="p-3 rounded-xl bg-amber-50 dark:bg-amber-500/10 border border-amber-200 dark:border-amber-500/30 text-amber-800 dark:text-amber-300">
                                    <strong>Error cargando bancos PSE:</strong> {banksError}
                                </div>
                            {/if}

                            {#if pseError}
                                <div class="p-3 rounded-xl bg-rose-50 dark:bg-rose-500/10 border border-rose-200 dark:border-rose-500/30 text-rose-700 dark:text-rose-300">
                                    {pseError}
                                </div>
                            {/if}

                            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                                <div class="sm:col-span-2">
                                    <label for="wtest-pse-bank" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">
                                        Banco (PSE) *
                                    </label>
                                    <select
                                        id="wtest-pse-bank"
                                        bind:value={pseForm.financial_institution_code}
                                        required
                                        class="w-full bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20 text-xs"
                                    >
                                        {#if banks.length === 0}
                                            <option value="">Sin bancos disponibles</option>
                                        {:else}
                                            {#each banks as bank (bank.code)}
                                                <option value={bank.code}>{bank.name}</option>
                                            {/each}
                                        {/if}
                                    </select>
                                </div>

                                <div>
                                    <label for="wtest-pse-user-type" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">
                                        Tipo de Persona *
                                    </label>
                                    <select
                                        id="wtest-pse-user-type"
                                        bind:value={pseForm.user_type}
                                        required
                                        class="w-full bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20 text-xs"
                                    >
                                        <option value="0">Persona Natural (0)</option>
                                        <option value="1">Persona Jurídica (1)</option>
                                    </select>
                                </div>

                                <div class="grid grid-cols-3 gap-2">
                                    <div>
                                        <label for="wtest-pse-doc-type" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">
                                            Tipo Doc. *
                                        </label>
                                        <select
                                            id="wtest-pse-doc-type"
                                            bind:value={pseForm.user_legal_id_type}
                                            required
                                            class="w-full bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-2.5 py-2 text-slate-900 dark:text-white focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20 text-xs"
                                        >
                                            <option value="CC">CC</option>
                                            <option value="NIT">NIT</option>
                                            <option value="CE">CE</option>
                                        </select>
                                    </div>
                                    <div class="col-span-2">
                                        <label for="wtest-pse-doc-num" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">
                                            Número de Documento *
                                        </label>
                                        <input
                                            id="wtest-pse-doc-num"
                                            type="text"
                                            bind:value={pseForm.user_legal_id}
                                            placeholder="Ej. 1020304050"
                                            required
                                            class="w-full bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 font-mono text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20 text-xs"
                                        />
                                    </div>
                                </div>

                                <div>
                                    <label for="wtest-pse-fullname" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">
                                        Nombre Completo *
                                    </label>
                                    <input
                                        id="wtest-pse-fullname"
                                        type="text"
                                        bind:value={pseForm.full_name}
                                        placeholder="Ej. Juan Pérez"
                                        required
                                        class="w-full bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20 text-xs"
                                    />
                                </div>

                                <div>
                                    <label for="wtest-pse-phone" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">
                                        Celular *
                                    </label>
                                    <input
                                        id="wtest-pse-phone"
                                        type="tel"
                                        bind:value={pseForm.phone_number}
                                        placeholder="Ej. 3001234567"
                                        required
                                        class="w-full bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 font-mono text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/20 text-xs"
                                    />
                                </div>
                            </div>

                            <!-- CHECKBOXES LEGALES WOMPI PSE -->
                            <div class="p-3 rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] space-y-2.5 text-[11px]">
                                <div>
                                    <label for="wtest-pse-terms" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">
                                        Reglamento de Usuarios Wompi *
                                    </label>
                                    <div class="flex items-start gap-2">
                                        <input
                                            id="wtest-pse-terms"
                                            type="checkbox"
                                            bind:checked={pseForm.accept_terms}
                                            class="mt-0.5 rounded border-slate-300 dark:border-slate-600 text-[#4F46E5] focus:ring-[#4F46E5]"
                                        />
                                        <span class="text-slate-600 dark:text-slate-300">
                                            Acepto haber leído los
                                            {#if acceptance?.acceptance_permalink}
                                                <a href={acceptance.acceptance_permalink} target="_blank" rel="noopener noreferrer" class="text-[#4F46E5] dark:text-indigo-400 underline font-semibold">
                                                    Términos y Condiciones de Wompi
                                                </a>
                                            {:else}
                                                <strong>Términos y Condiciones de Wompi</strong>
                                            {/if}.
                                        </span>
                                    </div>
                                </div>
                                <div>
                                    <label for="wtest-pse-personal" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">
                                        Autorización de Datos Personales *
                                    </label>
                                    <div class="flex items-start gap-2">
                                        <input
                                            id="wtest-pse-personal"
                                            type="checkbox"
                                            bind:checked={pseForm.accept_personal_data}
                                            class="mt-0.5 rounded border-slate-300 dark:border-slate-600 text-[#4F46E5] focus:ring-[#4F46E5]"
                                        />
                                        <span class="text-slate-600 dark:text-slate-300">
                                            Acepto la
                                            {#if acceptance?.personal_auth_permalink}
                                                <a href={acceptance.personal_auth_permalink} target="_blank" rel="noopener noreferrer" class="text-[#4F46E5] dark:text-indigo-400 underline font-semibold">
                                                    Autorización de Tratamiento de Datos Personales
                                                </a>
                                            {:else}
                                                <strong>Autorización de Tratamiento de Datos Personales</strong>
                                            {/if}.
                                        </span>
                                    </div>
                                </div>
                            </div>

                            <div class="flex justify-end pt-1">
                                <button
                                    type="submit"
                                    disabled={submittingPse || !acceptance || banks.length === 0}
                                    class="px-4 py-2.5 rounded-xl bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-xs shadow-sm transition disabled:opacity-50"
                                >
                                    {submittingPse ? 'Conectando con PSE...' : '🏦 Ir al Banco y Pagar $' + formattedTestAmount + ' COP por PSE →'}
                                </button>
                            </div>
                        </form>
                    {/if}

                    <!-- TABLA DE ÚLTIMAS PRUEBAS REALIZADAS -->
                    <div class="pt-4 border-t border-slate-200 dark:border-[#26334D] space-y-2.5">
                        <div class="flex items-center justify-between">
                            <h4 class="text-xs font-bold uppercase tracking-wider text-slate-700 dark:text-slate-300">
                                Últimas Pruebas Realizadas ({recentTests.length})
                            </h4>
                            <button
                                type="button"
                                onclick={() => loadConfig(null)}
                                class="text-[11px] font-semibold text-[#4F46E5] dark:text-indigo-400 hover:underline"
                            >
                                ↻ Recargar historial
                            </button>
                        </div>

                        {#if verifyFeedback}
                            <div class="p-2.5 rounded-lg bg-rose-50 dark:bg-rose-500/10 border border-rose-200 dark:border-rose-500/30 text-rose-700 dark:text-rose-300 text-[11px]">
                                {verifyFeedback}
                            </div>
                        {/if}

                        <div class="overflow-x-auto rounded-xl border border-slate-200 dark:border-[#26334D]">
                            <table class="w-full text-left text-[11px]">
                                <thead class="bg-slate-50 dark:bg-[#0B0F17] text-slate-500 dark:text-slate-400 uppercase text-[10px] border-b border-slate-200 dark:border-[#26334D]">
                                    <tr>
                                        <th class="p-2.5">Referencia</th>
                                        <th class="p-2.5">Medio</th>
                                        <th class="p-2.5">ID Wompi</th>
                                        <th class="p-2.5">Estado</th>
                                        <th class="p-2.5">Mensaje Wompi</th>
                                        <th class="p-2.5 text-right">Acción</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100 dark:divide-[#26334D]/60 text-slate-700 dark:text-slate-300">
                                    {#each recentTests as tx (tx.id)}
                                        <tr class="hover:bg-slate-50/70 dark:hover:bg-slate-800/30 {activeResult?.id === tx.id ? 'bg-indigo-50/60 dark:bg-indigo-500/10' : ''}">
                                            <td class="p-2.5 font-mono text-[10px] text-slate-900 dark:text-white whitespace-nowrap">
                                                {tx.reference}
                                            </td>
                                            <td class="p-2.5 whitespace-nowrap font-semibold">
                                                {tx.payment_method_type === 'PSE' ? '🏦 PSE' : '💳 Tarjeta'}
                                            </td>
                                            <td class="p-2.5 font-mono text-[10px] text-slate-600 dark:text-slate-400 whitespace-nowrap">
                                                {tx.wompi_transaction_id || '—'}
                                            </td>
                                            <td class="p-2.5 whitespace-nowrap">
                                                <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[10px] font-bold border {statusBadgeClass(tx.status)}">
                                                    {tx.status}
                                                </span>
                                            </td>
                                            <td class="p-2.5 text-slate-600 dark:text-slate-400 max-w-[180px] truncate" title={tx.status_message || ''}>
                                                {tx.status_message || '—'}
                                            </td>
                                            <td class="p-2.5 text-right whitespace-nowrap">
                                                <button
                                                    type="button"
                                                    onclick={() => inspectTransaction(tx.id, false)}
                                                    disabled={verifyingId === tx.id}
                                                    class="px-2 py-1 rounded-lg bg-slate-100 hover:bg-slate-200 dark:bg-slate-800 dark:hover:bg-slate-700 text-slate-700 dark:text-slate-200 border border-slate-200 dark:border-slate-700 font-semibold text-[10px] disabled:opacity-50"
                                                >
                                                    {verifyingId === tx.id ? '...' : '↻ Verificar'}
                                                </button>
                                            </td>
                                        </tr>
                                    {:else}
                                        <tr>
                                            <td colspan="6" class="p-4 text-center text-slate-400 dark:text-slate-500 italic">
                                                Aún no se han ejecutado pruebas diagnósticas de Wompi.
                                            </td>
                                        </tr>
                                    {/each}
                                </tbody>
                            </table>
                        </div>
                    </div>
                {/if}
            </div>
        </div>
    </div>
{/if}
