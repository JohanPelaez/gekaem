<script>
    import { untrack } from 'svelte';
    import { csrfFetch } from '../Utils/csrfFetch.js';
    import { fetchWompiAcceptance } from '../Utils/wompiClient.js';

    let {
        purpose = 'subscription',
        planType = null,
        billingCycle = 'monthly',
        addonType = null,
        addonQuantity = 1,
        amountCop = 0,
        description = '',
        defaultFullName = '',
        defaultPhone = '',
        onError = null,
    } = $props();

    const uid = Math.random().toString(36).slice(2, 8);

    let loadingInit = $state(true);
    let loadError = $state('');
    let banks = $state([]);
    let wompiAcceptance = $state({
        acceptance_token: '',
        acceptance_permalink: '',
        personal_auth_token: '',
        personal_auth_permalink: '',
    });

    let form = $state({
        financial_institution_code: '',
        user_type: '0',
        user_legal_id_type: 'CC',
        user_legal_id: '',
        full_name: '',
        phone_number: '',
    });

    let acceptedTerms = $state(false);
    let acceptedPersonalData = $state(false);
    let submitting = $state(false);
    let submitError = $state('');

    let prefilledOnce = false;
    $effect(() => {
        const name = String(defaultFullName ?? '').trim();
        const phone = String(defaultPhone ?? '').trim();
        if (!prefilledOnce && (name || phone)) {
            prefilledOnce = true;
            untrack(() => {
                if (!form.full_name && name) form.full_name = name;
                if (!form.phone_number && phone) form.phone_number = phone;
            });
        }
    });

    async function loadPseDependencies() {
        loadingInit = true;
        loadError = '';
        try {
            const [acceptanceData, banksRes] = await Promise.all([
                fetchWompiAcceptance('/billing/wompi/acceptance'),
                csrfFetch('/billing/wompi/pse-banks', { method: 'GET' }),
            ]);

            const banksJson = await banksRes.json().catch(() => ({}));
            if (!banksRes.ok || !Array.isArray(banksJson?.banks)) {
                throw new Error(
                    banksJson?.message || 'No fue posible cargar la lista de bancos PSE desde Wompi.'
                );
            }

            wompiAcceptance = acceptanceData;
            banks = banksJson.banks;
        } catch (err) {
            const msg = err?.message || 'No fue posible conectar con Wompi PSE. Intenta nuevamente.';
            loadError = msg;
            if (typeof onError === 'function') {
                onError(msg);
            }
        } finally {
            loadingInit = false;
        }
    }

    let loadedOnce = false;
    $effect(() => {
        if (!loadedOnce) {
            loadedOnce = true;
            untrack(() => {
                loadPseDependencies();
            });
        }
    });

    let formattedAmount = $derived(
        '$' + new Intl.NumberFormat('es-CO', { maximumFractionDigits: 0 }).format(Number(amountCop ?? 0))
    );

    let canSubmit = $derived(
        !loadingInit &&
        !loadError &&
        !submitting &&
        Boolean(wompiAcceptance.acceptance_token) &&
        Boolean(wompiAcceptance.personal_auth_token) &&
        String(form.financial_institution_code).trim() !== '' &&
        String(form.user_legal_id).trim().length >= 4 &&
        String(form.full_name).trim().length >= 3 &&
        String(form.phone_number).replace(/\D/g, '').length >= 7 &&
        acceptedTerms &&
        acceptedPersonalData
    );

    async function handleSubmit(e) {
        e.preventDefault();
        if (!canSubmit) return;

        submitting = true;
        submitError = '';

        try {
            const res = await csrfFetch('/billing/pse/init', {
                method: 'POST',
                body: JSON.stringify({
                    purpose,
                    plan_type: planType,
                    billing_cycle: billingCycle,
                    addon_type: addonType,
                    addon_quantity: Number(addonQuantity ?? 1),
                    user_type: Number(form.user_type),
                    user_legal_id_type: form.user_legal_id_type,
                    user_legal_id: String(form.user_legal_id).trim(),
                    financial_institution_code: String(form.financial_institution_code),
                    phone_number: String(form.phone_number).trim(),
                    full_name: String(form.full_name).trim(),
                    acceptance_token: wompiAcceptance.acceptance_token,
                    accept_personal_auth: wompiAcceptance.personal_auth_token,
                }),
            });

            const data = await res.json().catch(() => ({}));

            if (!res.ok || data?.success === false || !data?.async_payment_url) {
                let msg = data?.message || 'No fue posible iniciar el pago PSE. Intenta nuevamente.';
                if (data?.errors && typeof data.errors === 'object') {
                    const firstErr = Object.values(data.errors)[0];
                    msg = Array.isArray(firstErr) ? firstErr[0] : String(firstErr);
                }
                submitError = msg;
                if (typeof onError === 'function') {
                    onError(msg);
                }
                submitting = false;
                return;
            }

            window.location.href = data.async_payment_url;
        } catch (err) {
            const msg = err?.message || 'Error de conexión al iniciar el pago PSE con Wompi.';
            submitError = msg;
            if (typeof onError === 'function') {
                onError(msg);
            }
            submitting = false;
        }
    }
</script>

<div class="space-y-4">
    <!-- Caja informativa superior -->
    <div class="p-3.5 rounded-xl bg-indigo-500/10 dark:bg-indigo-500/15 border border-indigo-500/30 text-xs text-slate-700 dark:text-slate-200 leading-relaxed">
        🏦 <strong class="text-slate-900 dark:text-white">Pago Seguro con PSE (Wompi):</strong>
        Serás redirigido al portal de tu banco para autorizar el pago inmediato de
        <strong class="font-mono text-[#4F46E5] dark:text-indigo-300">{formattedAmount} COP</strong>.
        {#if description}
            <span class="font-semibold">({description})</span>
        {/if}
        PSE funciona bajo modalidad prepago (sin débito automático); te avisaremos antes de tu próximo vencimiento.
    </div>

    {#if loadingInit}
        <div class="p-6 rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] text-center space-y-2">
            <div class="text-lg animate-pulse">🏦</div>
            <p class="text-xs font-semibold text-slate-600 dark:text-slate-300">
                Cargando entidades bancarias PSE y términos de Wompi...
            </p>
        </div>
    {:else if loadError}
        <div class="p-4 rounded-xl bg-rose-500/10 border border-rose-500/30 text-rose-700 dark:text-rose-300 text-xs space-y-2.5">
            <p class="font-semibold">⚠️ {loadError}</p>
            <button
                type="button"
                onclick={loadPseDependencies}
                class="px-3 py-1.5 rounded-lg bg-rose-600 hover:bg-rose-700 text-white text-xs font-bold transition-colors cursor-pointer"
            >
                Reintentar conexión con PSE
            </button>
        </div>
    {:else}
        <form onsubmit={handleSubmit} class="space-y-4">
            {#if submitError}
                <div class="p-3 rounded-xl bg-rose-500/10 border border-rose-500/30 text-rose-700 dark:text-rose-300 text-xs font-semibold">
                    ⚠️ {submitError}
                </div>
            {/if}

            <!-- Banco / Entidad Financiera -->
            <div>
                <label
                    for={`pse-bank-${uid}`}
                    class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5"
                >
                    Banco / Entidad Financiera *
                </label>
                <select
                    id={`pse-bank-${uid}`}
                    bind:value={form.financial_institution_code}
                    required
                    disabled={submitting}
                    class="w-full px-3.5 py-2.5 rounded-xl text-xs sm:text-sm bg-white dark:bg-[#0B0F17] border border-slate-300 dark:border-[#26334D] text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-[#4F46E5]"
                >
                    <option value="">Selecciona tu banco...</option>
                    {#each banks as bank}
                        <option value={bank.code}>{bank.name}</option>
                    {/each}
                </select>
            </div>

            <!-- Tipo de Persona + Tipo de Documento + Número -->
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3">
                <div>
                    <label
                        for={`pse-user-type-${uid}`}
                        class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5"
                    >
                        Tipo de Persona *
                    </label>
                    <select
                        id={`pse-user-type-${uid}`}
                        bind:value={form.user_type}
                        required
                        disabled={submitting}
                        class="w-full px-3 py-2.5 rounded-xl text-xs sm:text-sm bg-white dark:bg-[#0B0F17] border border-slate-300 dark:border-[#26334D] text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-[#4F46E5]"
                    >
                        <option value="0">Persona Natural</option>
                        <option value="1">Persona Jurídica</option>
                    </select>
                </div>

                <div>
                    <label
                        for={`pse-doc-type-${uid}`}
                        class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5"
                    >
                        Tipo de Documento *
                    </label>
                    <select
                        id={`pse-doc-type-${uid}`}
                        bind:value={form.user_legal_id_type}
                        required
                        disabled={submitting}
                        class="w-full px-3 py-2.5 rounded-xl text-xs sm:text-sm bg-white dark:bg-[#0B0F17] border border-slate-300 dark:border-[#26334D] text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-[#4F46E5]"
                    >
                        <option value="CC">CC</option>
                        <option value="NIT">NIT</option>
                        <option value="CE">CE</option>
                    </select>
                </div>

                <div>
                    <label
                        for={`pse-doc-number-${uid}`}
                        class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5"
                    >
                        Número de Documento *
                    </label>
                    <input
                        id={`pse-doc-number-${uid}`}
                        type="text"
                        bind:value={form.user_legal_id}
                        placeholder="Ej. 1020304050"
                        required
                        minlength="4"
                        maxlength="20"
                        disabled={submitting}
                        class="w-full px-3 py-2.5 rounded-xl text-xs sm:text-sm bg-white dark:bg-[#0B0F17] border border-slate-300 dark:border-[#26334D] text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-[#4F46E5]"
                    />
                </div>
            </div>

            <!-- Nombre Completo + Celular -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                <div>
                    <label
                        for={`pse-full-name-${uid}`}
                        class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5"
                    >
                        Nombre Completo del Pagador *
                    </label>
                    <input
                        id={`pse-full-name-${uid}`}
                        type="text"
                        bind:value={form.full_name}
                        placeholder="Nombre y apellidos"
                        required
                        minlength="3"
                        maxlength="120"
                        disabled={submitting}
                        class="w-full px-3.5 py-2.5 rounded-xl text-xs sm:text-sm bg-white dark:bg-[#0B0F17] border border-slate-300 dark:border-[#26334D] text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-[#4F46E5]"
                    />
                </div>

                <div>
                    <label
                        for={`pse-phone-${uid}`}
                        class="block text-xs font-bold text-slate-700 dark:text-slate-300 mb-1.5"
                    >
                        Celular de Contacto *
                    </label>
                    <input
                        id={`pse-phone-${uid}`}
                        type="tel"
                        bind:value={form.phone_number}
                        placeholder="Ej. 3001234567"
                        required
                        minlength="7"
                        maxlength="15"
                        disabled={submitting}
                        class="w-full px-3.5 py-2.5 rounded-xl text-xs sm:text-sm bg-white dark:bg-[#0B0F17] border border-slate-300 dark:border-[#26334D] text-slate-900 dark:text-white focus:outline-none focus:ring-2 focus:ring-[#4F46E5]"
                    />
                </div>
            </div>

            <!-- 2 Checkboxes Legales Obligatorios de Wompi -->
            <div class="space-y-2.5 p-3.5 rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D]">
                <label class="flex items-start gap-2.5 text-xs text-slate-700 dark:text-slate-300 cursor-pointer">
                    <input
                        type="checkbox"
                        bind:checked={acceptedTerms}
                        disabled={submitting}
                        class="mt-0.5 rounded border-slate-300 dark:border-slate-600 text-[#4F46E5] focus:ring-[#4F46E5]"
                    />
                    <span>
                        Acepto haber leído los
                        <a
                            href={wompiAcceptance.acceptance_permalink || 'https://wompi.com/es/co/reglamento-usuarios/'}
                            target="_blank"
                            rel="noopener noreferrer"
                            class="text-[#4F46E5] dark:text-indigo-400 underline font-semibold hover:opacity-80"
                        >
                            Términos y Condiciones de Wompi
                        </a>
                        para realizar este pago con PSE. *
                    </span>
                </label>

                <label class="flex items-start gap-2.5 text-xs text-slate-700 dark:text-slate-300 cursor-pointer">
                    <input
                        type="checkbox"
                        bind:checked={acceptedPersonalData}
                        disabled={submitting}
                        class="mt-0.5 rounded border-slate-300 dark:border-slate-600 text-[#4F46E5] focus:ring-[#4F46E5]"
                    />
                    <span>
                        Acepto la
                        <a
                            href={wompiAcceptance.personal_auth_permalink || 'https://wompi.com/es/co/politica-de-privacidad/'}
                            target="_blank"
                            rel="noopener noreferrer"
                            class="text-[#4F46E5] dark:text-indigo-400 underline font-semibold hover:opacity-80"
                        >
                            Autorización de Tratamiento de Datos Personales
                        </a>
                        de Wompi. *
                    </span>
                </label>
            </div>

            <!-- Botón CTA Primario -->
            <button
                type="submit"
                disabled={!canSubmit}
                class="w-full py-3 px-5 rounded-xl font-extrabold text-xs sm:text-sm text-white bg-[#4F46E5] hover:bg-[#4338CA] shadow-md shadow-[#4F46E5]/25 transition-all disabled:opacity-45 disabled:cursor-not-allowed cursor-pointer flex items-center justify-center gap-2"
            >
                {#if submitting}
                    <span class="animate-spin">⏳</span>
                    <span>Conectando con tu banco vía PSE...</span>
                {:else}
                    <span>🏦 Pagar {formattedAmount} COP con PSE →</span>
                {/if}
            </button>
        </form>
    {/if}
</div>
