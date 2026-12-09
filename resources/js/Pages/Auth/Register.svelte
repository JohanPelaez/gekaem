<script>
    import { router, Link } from '@inertiajs/svelte';
    import BrandLogo from '../../Components/BrandLogo.svelte';
    import { fetchWompiAcceptance, tokenizeCardWithWompi } from '../../Utils/wompiClient.js';

    let {
        initialPlan = 'basic',
        initialCycle = 'monthly',
        plansCatalog = null,
        errors = {},
    } = $props();

    let processing = $state(false);
    let submitStageText = $state('');
    let registerCardNow = $state(false);
    let cardError = $state('');

    // Tokens y enlaces legales de Wompi (cargados desde GET /wompi/acceptance)
    let loadingAcceptance = $state(false);
    let acceptanceError = $state('');
    let wompiAcceptance = $state({
        public_key: '',
        base_url: '',
        acceptance_token: '',
        acceptance_permalink: '',
        personal_auth_token: '',
        personal_auth_permalink: '',
    });
    let acceptedTerms = $state(false);
    let acceptedPersonalData = $state(false);

    // Datos de cuenta y taller (sin campos crudos de tarjeta)
    let form = $state({
        owner_name: '',
        workshop_name: '',
        email: '',
        password: '',
        password_confirmation: '',
        plan_type: 'basic',
        billing_cycle: 'monthly',
    });

    // Datos locales de tarjeta (NUNCA se envían al backend de Laravel — PCI-DSS)
    let cardInputs = $state({
        card_number: '',
        cardholder_name: '',
        expiration_month: '',
        expiration_year: '',
        cvc: '',
    });

    const FALLBACK_PLANS = {
        basic: {
            key: 'basic',
            name: 'Plan Básico',
            monthly_price: 30000,
            annual_price: 288000,
            limits: { ceo: 1, worker: 0, workflows: 2 },
        },
        pro: {
            key: 'pro',
            name: 'Plan Profesional',
            monthly_price: 65000,
            annual_price: 624000,
            limits: { ceo: 1, worker: 3, workflows: 3 },
        },
    };

    let basicPlan = $derived(plansCatalog?.plans?.basic ?? FALLBACK_PLANS.basic);
    let proPlan = $derived(plansCatalog?.plans?.pro ?? FALLBACK_PLANS.pro);
    let isAnnual = $derived(form.billing_cycle === 'annual');

    function formatCOP(amount) {
        return (
            '$' +
            new Intl.NumberFormat('es-CO', {
                maximumFractionDigits: 0,
            }).format(Number(amount ?? 0))
        );
    }

    $effect(() => {
        if (typeof window !== 'undefined') {
            const savedTheme = localStorage.getItem('gip_theme') || localStorage.getItem('theme');
            if (savedTheme === 'dark') {
                document.documentElement.classList.add('dark');
            } else {
                document.documentElement.classList.remove('dark');
            }
        }
    });

    // Detectar si el backend devolvió error en card_token para mantener abierta la sección de tarjeta
    $effect(() => {
        if (errors.card_token || errors.acceptance_token || errors.accept_personal_auth) {
            registerCardNow = true;
            if (errors.card_token) {
                cardError = errors.card_token;
            }
        }
    });

    async function loadWompiAcceptance() {
        loadingAcceptance = true;
        acceptanceError = '';
        try {
            wompiAcceptance = await fetchWompiAcceptance('/wompi/acceptance');
        } catch (err) {
            acceptanceError = err?.message || 'No fue posible cargar los términos legales de Wompi. Intenta nuevamente.';
        } finally {
            loadingAcceptance = false;
        }
    }

    function handleToggleRegisterCard(checked) {
        registerCardNow = checked;
        cardError = '';
        if (checked && !wompiAcceptance.public_key && !loadingAcceptance) {
            loadWompiAcceptance();
        }
    }

    let detectedBrand = $derived.by(() => {
        const num = cardInputs.card_number.replace(/\D/g, '');
        if (/^4/.test(num)) return 'Visa';
        if (/^(5[1-5]|2[2-7])/.test(num)) return 'Mastercard';
        if (/^3[47]/.test(num)) return 'Amex';
        return null;
    });

    function formatCardNumber(e) {
        let value = e.target.value.replace(/\D/g, '').substring(0, 19);
        let formatted = value.match(/.{1,4}/g)?.join(' ') ?? value;
        cardInputs.card_number = formatted;
    }

    // Detectar props initialPlan / initialCycle o parámetros ?plan y ?cycle en la URL
    $effect(() => {
        let planToUse = initialPlan === 'pro' ? 'pro' : 'basic';
        let cycleToUse = initialCycle === 'annual' ? 'annual' : 'monthly';

        if (typeof window !== 'undefined') {
            const params = new URLSearchParams(window.location.search);
            const p = params.get('plan');
            const c = params.get('cycle');
            if (p === 'pro') {
                planToUse = 'pro';
            } else if (p === 'basic' || p === 'standard') {
                planToUse = 'basic';
            }
            if (c === 'annual') {
                cycleToUse = 'annual';
            } else if (c === 'monthly') {
                cycleToUse = 'monthly';
            }
        }

        form.plan_type = planToUse;
        form.billing_cycle = cycleToUse;
    });

    function selectPlan(plan) {
        form.plan_type = plan === 'pro' ? 'pro' : 'basic';
    }

    function selectCycle(cycle) {
        form.billing_cycle = cycle === 'annual' ? 'annual' : 'monthly';
    }

    async function submit(e) {
        e.preventDefault();
        if (processing) return;

        cardError = '';
        let payload = {
            owner_name: form.owner_name,
            workshop_name: form.workshop_name,
            email: form.email,
            password: form.password,
            password_confirmation: form.password_confirmation,
            plan_type: form.plan_type,
            billing_cycle: form.billing_cycle,
        };

        if (registerCardNow) {
            if (loadingAcceptance || !wompiAcceptance.public_key || !wompiAcceptance.acceptance_token) {
                cardError = 'Espera a que carguen los términos legales de Wompi o pulsa Reintentar.';
                return;
            }
            if (!acceptedTerms || !acceptedPersonalData) {
                cardError = 'Debes aceptar los Términos y Condiciones y la Autorización de Datos Personales de Wompi.';
                return;
            }

            processing = true;
            submitStageText = 'Tokenizando tarjeta de forma segura con Wompi...';

            try {
                const tokenized = await tokenizeCardWithWompi({
                    baseUrl: wompiAcceptance.base_url,
                    publicKey: wompiAcceptance.public_key,
                    number: cardInputs.card_number,
                    cvc: cardInputs.cvc,
                    expMonth: cardInputs.expiration_month,
                    expYear: cardInputs.expiration_year,
                    cardHolder: cardInputs.cardholder_name,
                });

                payload = {
                    ...payload,
                    card_token: tokenized.card_token,
                    acceptance_token: wompiAcceptance.acceptance_token,
                    accept_personal_auth: wompiAcceptance.personal_auth_token,
                    card_brand: tokenized.card_brand,
                    card_last_four: tokenized.card_last_four,
                    card_exp_month: tokenized.card_exp_month,
                    card_exp_year: tokenized.card_exp_year,
                };
            } catch (err) {
                cardError = err?.message || 'No fue posible tokenizar tu tarjeta en Wompi. Verifica los datos e intenta nuevamente.';
                processing = false;
                submitStageText = '';
                return;
            }
        }

        processing = true;
        submitStageText = 'Activando tu taller y prueba gratis...';

        router.post('/register', payload, {
            preserveScroll: true,
            onStart: () => {
                processing = true;
            },
            onFinish: () => {
                processing = false;
                submitStageText = '';
            },
        });
    }
</script>

<svelte:head>
    <title>Crear mi Taller · 15 Días de Prueba Gratis · gipPyme</title>
</svelte:head>

<div class="min-h-screen bg-slate-900 text-slate-100 flex flex-col selection:bg-[#4F46E5] selection:text-white">
    <div class="grid grid-cols-1 lg:grid-cols-12 min-h-screen">
        
        <!-- ========================================================================= -->
        <!-- COLUMNA IZQUIERDA: INSPIRACIÓN, BENEFICIOS Y MARCA (SPLIT SCREEN)        -->
        <!-- ========================================================================= -->
        <aside class="lg:col-span-5 bg-[#0B0F17] p-8 sm:p-12 lg:p-14 flex flex-col justify-between relative overflow-hidden border-b lg:border-b-0 lg:border-r border-slate-800/80">
            <!-- Luces difusas atmosféricas de marca -->
            <div class="absolute -top-32 -left-32 w-80 h-80 bg-[#4F46E5]/20 rounded-full blur-3xl pointer-events-none"></div>
            <div class="absolute bottom-10 right-0 w-80 h-80 bg-[#06B6D4]/15 rounded-full blur-3xl pointer-events-none"></div>
            <div class="absolute inset-0 bg-[radial-gradient(#1E293B_1px,transparent_1px)] [background-size:24px_24px] opacity-25 pointer-events-none"></div>

            <div class="relative z-10 space-y-8">
                <!-- Logotipo gipPyme con enlace a Inicio -->
                <div class="flex items-center justify-between">
                    <Link
                        href="/"
                        class="focus:outline-none focus-visible:ring-2 focus-visible:ring-[#4F46E5] rounded-xl transition-transform active:scale-95 inline-block"
                        title="Ir a inicio gipPyme"
                    >
                        <BrandLogo layout="horizontal" size="md" showSubtitle={true} />
                    </Link>

                    <Link
                        href="/"
                        class="text-xs font-semibold text-slate-400 hover:text-white flex items-center gap-1.5 transition-colors"
                    >
                        <span>← Volver</span>
                    </Link>
                </div>

                <!-- Titular potente y propuesta de valor -->
                <div class="space-y-4 pt-4">
                    <div class="inline-flex items-center gap-2 px-3 py-1 rounded-full text-xs font-bold bg-[#4F46E5]/20 text-[#818CF8] border border-[#4F46E5]/40 shadow-sm">
                        <span>✨</span>
                        <span>15 días de prueba total sin costo</span>
                    </div>

                    <h1 class="text-3xl sm:text-4xl font-extrabold text-white tracking-tight leading-tight">
                        Empieza tus 15 días de prueba gratis hoy mismo
                    </h1>

                    <p class="text-sm text-slate-300 leading-relaxed">
                        La plataforma Make-to-Order diseñada para talleres creativos y productivos que quieren entregar siempre a tiempo y sin caos.
                    </p>
                </div>

                <!-- Lista de beneficios destacados con checkmarks -->
                <div class="space-y-4 pt-2">
                    <div class="flex items-start gap-3.5 p-3.5 rounded-2xl bg-white/[0.03] border border-white/5 backdrop-blur-sm">
                        <div class="w-7 h-7 rounded-full bg-emerald-500/20 border border-emerald-500/40 text-emerald-400 flex items-center justify-center font-bold text-sm shrink-0">
                            ✓
                        </div>
                        <div>
                            <h2 class="text-sm font-bold text-white leading-snug">Sin tarjeta de crédito</h2>
                            <p class="text-xs text-slate-400 mt-0.5">
                                Empieza sin ataduras ni compromisos bancarios. Pruébalo libremente en tu taller.
                            </p>
                        </div>
                    </div>

                    <div class="flex items-start gap-3.5 p-3.5 rounded-2xl bg-white/[0.03] border border-white/5 backdrop-blur-sm">
                        <div class="w-7 h-7 rounded-full bg-[#4F46E5]/20 border border-[#4F46E5]/40 text-[#818CF8] flex items-center justify-center font-bold text-sm shrink-0">
                            ✓
                        </div>
                        <div>
                            <h2 class="text-sm font-bold text-white leading-snug">Acceso instantáneo a los 5 módulos</h2>
                            <p class="text-xs text-slate-400 mt-0.5">
                                Pedidos con abonos, Recetas BOM, Inventario de Materia Prima, Clientes y Proveedores.
                            </p>
                        </div>
                    </div>

                    <div class="flex items-start gap-3.5 p-3.5 rounded-2xl bg-white/[0.03] border border-white/5 backdrop-blur-sm">
                        <div class="w-7 h-7 rounded-full bg-[#06B6D4]/20 border border-[#06B6D4]/40 text-[#06B6D4] flex items-center justify-center font-bold text-sm shrink-0">
                            ✓
                        </div>
                        <div>
                            <h2 class="text-sm font-bold text-white leading-snug">Soporte dedicado</h2>
                            <p class="text-xs text-slate-400 mt-0.5">
                                Acompañamiento personalizado por WhatsApp para ayudarte a configurar tu primer flujo Kanban.
                            </p>
                        </div>
                    </div>
                </div>
            </div>

            <!-- Testimonio / Social Proof inferior -->
            <div class="relative z-10 pt-10 mt-8 border-t border-slate-800/80">
                <div class="p-4 rounded-2xl bg-gradient-to-br from-white/[0.05] to-transparent border border-white/10 space-y-2">
                    <div class="flex items-center gap-1 text-amber-400 text-xs">
                        ★★★★★
                    </div>
                    <p class="text-xs text-slate-300 italic leading-relaxed">
                        “Con gipPyme eliminamos los pedidos perdidos en libretas y ahora sabemos exactamente qué día entregar cada producto.”
                    </p>
                    <div class="text-[11px] font-semibold text-slate-400">
                        — Taller de Marroquinería & Confección Creativa
                    </div>
                </div>
            </div>
        </aside>

        <!-- ========================================================================= -->
        <!-- COLUMNA DERECHA: FORMULARIO DE ALTA Y CONFIGURACIÓN DEL TALLER            -->
        <!-- ========================================================================= -->
        <main class="lg:col-span-7 bg-slate-950 flex flex-col justify-center px-6 py-10 sm:px-12 sm:py-14 lg:px-16 xl:px-20 relative">
            <div class="max-w-xl w-full mx-auto space-y-8">
                
                <!-- Encabezado del Formulario -->
                <div class="space-y-2">
                    <span class="text-xs font-bold uppercase tracking-wider text-[#06B6D4]">
                        Alta Inmediata de Taller
                    </span>
                    <h2 class="text-2xl sm:text-3xl font-extrabold text-white tracking-tight">
                        Crea la cuenta de tu taller
                    </h2>
                    <p class="text-xs sm:text-sm text-slate-400">
                        Configura los datos del propietario y taller para ingresar al instante a tu nuevo espacio de trabajo.
                    </p>
                </div>

                <!-- Formulario -->
                <form onsubmit={submit} class="space-y-5">
                    
                    <!-- 1. Nombre del Propietario / Dueño -->
                    <div>
                        <label for="owner_name" class="block text-xs font-bold text-slate-200 mb-1.5">
                            Nombre del Propietario / Dueño <span class="text-rose-500">*</span>
                        </label>
                        <div class="relative">
                            <input
                                id="owner_name"
                                type="text"
                                bind:value={form.owner_name}
                                placeholder="ej. Carlos Rodríguez"
                                required
                                class="w-full bg-[#0B0F17] border border-slate-700/80 rounded-xl px-4 py-3 text-sm text-white placeholder-slate-500 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/25 transition-all"
                            />
                        </div>
                        {#if errors.owner_name}
                            <p class="text-[11px] text-rose-400 font-semibold mt-1.5 flex items-center gap-1">
                                <span>⚠️</span> {errors.owner_name}
                            </p>
                        {/if}
                    </div>

                    <!-- 2. Nombre del Taller o Negocio -->
                    <div>
                        <label for="workshop_name" class="block text-xs font-bold text-slate-200 mb-1.5">
                            Nombre del Taller o Negocio <span class="text-rose-500">*</span>
                        </label>
                        <div class="relative">
                            <input
                                id="workshop_name"
                                type="text"
                                bind:value={form.workshop_name}
                                placeholder="ej. Taller Creativo Gekaem"
                                required
                                class="w-full bg-[#0B0F17] border border-slate-700/80 rounded-xl px-4 py-3 text-sm text-white placeholder-slate-500 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/25 transition-all"
                            />
                        </div>
                        <p class="text-[11px] text-slate-500 mt-1">
                            Este nombre aparecerá en tus remisiones, órdenes de producción y tableros Kanban.
                        </p>
                        {#if errors.workshop_name}
                            <p class="text-[11px] text-rose-400 font-semibold mt-1.5 flex items-center gap-1">
                                <span>⚠️</span> {errors.workshop_name}
                            </p>
                        {/if}
                    </div>

                    <!-- 3. Correo Electrónico -->
                    <div>
                        <label for="email" class="block text-xs font-bold text-slate-200 mb-1.5">
                            Correo Electrónico <span class="text-rose-500">*</span>
                        </label>
                        <div class="relative">
                            <input
                                id="email"
                                type="email"
                                bind:value={form.email}
                                placeholder="ej. contacto@tallercreativo.com"
                                required
                                class="w-full bg-[#0B0F17] border border-slate-700/80 rounded-xl px-4 py-3 text-sm text-white placeholder-slate-500 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/25 transition-all"
                            />
                        </div>
                        {#if errors.email}
                            <p class="text-[11px] text-rose-400 font-semibold mt-1.5 flex items-center gap-1">
                                <span>⚠️</span> {errors.email}
                            </p>
                        {/if}
                    </div>

                    <!-- 4. Contraseña y Confirmar Contraseña (2 columnas en sm:) -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label for="password" class="block text-xs font-bold text-slate-200 mb-1.5">
                                Contraseña <span class="text-rose-500">*</span>
                            </label>
                            <input
                                id="password"
                                type="password"
                                bind:value={form.password}
                                placeholder="Mínimo 8 caracteres"
                                required
                                class="w-full bg-[#0B0F17] border border-slate-700/80 rounded-xl px-4 py-3 text-sm text-white placeholder-slate-500 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/25 transition-all"
                            />
                            {#if errors.password}
                                <p class="text-[11px] text-rose-400 font-semibold mt-1.5 flex items-center gap-1">
                                    <span>⚠️</span> {errors.password}
                                </p>
                            {/if}
                        </div>

                        <div>
                            <label for="password_confirmation" class="block text-xs font-bold text-slate-200 mb-1.5">
                                Confirmar Contraseña <span class="text-rose-500">*</span>
                            </label>
                            <input
                                id="password_confirmation"
                                type="password"
                                bind:value={form.password_confirmation}
                                placeholder="Repite tu contraseña"
                                required
                                class="w-full bg-[#0B0F17] border border-slate-700/80 rounded-xl px-4 py-3 text-sm text-white placeholder-slate-500 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/25 transition-all"
                            />
                            {#if errors.password_confirmation}
                                <p class="text-[11px] text-rose-400 font-semibold mt-1.5 flex items-center gap-1">
                                    <span>⚠️</span> {errors.password_confirmation}
                                </p>
                            {/if}
                        </div>
                    </div>

                    <!-- 5. Selector de Ciclo de Facturación y Plan Inicial -->
                    <div class="pt-2 space-y-3">
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <span class="block text-xs font-bold text-slate-200">
                                Plan y Ciclo de Facturación <span class="text-rose-500">*</span>
                            </span>
                            <span class="text-[11px] text-emerald-400 font-bold">
                                Ambos con 15 días gratis
                            </span>
                        </div>

                        <!-- Toggle Ciclo Mensual vs Anual (20% OFF) -->
                        <div class="grid grid-cols-2 gap-1.5 p-1 rounded-xl bg-[#0B0F17] border border-slate-800">
                            <button
                                type="button"
                                onclick={() => selectCycle('monthly')}
                                class="py-2 px-3 rounded-lg text-xs font-bold transition-all cursor-pointer {!isAnnual
                                    ? 'bg-[#4F46E5] text-white shadow-md'
                                    : 'text-slate-400 hover:text-white'}"
                            >
                                Mensual
                            </button>
                            <button
                                type="button"
                                onclick={() => selectCycle('annual')}
                                class="py-2 px-3 rounded-lg text-xs font-bold transition-all cursor-pointer flex items-center justify-center gap-1.5 {isAnnual
                                    ? 'bg-[#4F46E5] text-white shadow-md'
                                    : 'text-slate-400 hover:text-white'}"
                            >
                                <span>Anual</span>
                                <span class="px-1.5 py-0.5 rounded-full text-[9px] font-extrabold uppercase {isAnnual ? 'bg-emerald-500 text-white' : 'bg-emerald-500/20 text-emerald-400'}">
                                    20% OFF
                                </span>
                            </button>
                        </div>

                        <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
                            <!-- Opción 1: Plan Básico -->
                            <button
                                type="button"
                                onclick={() => selectPlan('basic')}
                                class="relative text-left p-4 rounded-2xl border transition-all duration-200 cursor-pointer {form.plan_type === 'basic' ? 'bg-[#151D2C] border-[#4F46E5] ring-2 ring-[#4F46E5]/40 shadow-lg shadow-[#4F46E5]/10' : 'bg-[#0B0F17] border-slate-800 hover:border-slate-700'}"
                            >
                                <div class="flex items-center justify-between">
                                    <span class="text-xs font-extrabold text-white">{basicPlan.name}</span>
                                    <span class="w-4 h-4 rounded-full border flex items-center justify-center text-[10px] {form.plan_type === 'basic' ? 'bg-[#4F46E5] border-[#4F46E5] text-white' : 'border-slate-600'}">
                                        {#if form.plan_type === 'basic'}✓{/if}
                                    </span>
                                </div>

                                <div class="mt-2">
                                    <div class="text-lg font-black text-white leading-tight font-mono">
                                        {formatCOP(isAnnual ? basicPlan.annual_price : basicPlan.monthly_price)} COP
                                    </div>
                                    <div class="text-[11px] font-medium {isAnnual ? 'text-emerald-400' : 'text-slate-400'}">
                                        {isAnnual ? '/ año ($24.000/mes · Ahorras $72.000)' : '/ mes'}
                                    </div>
                                </div>

                                <ul class="mt-2.5 space-y-1 text-[11px] text-slate-300">
                                    <li>✓ <strong>1 Usuario CEO</strong> - Administrador</li>
                                    <li>✓ <strong>2 Flujos de trabajo</strong> y 2 tableros Kanban</li>
                                    <li>✓ Pedidos, clientes, BOM, inventario y proveedores</li>
                                </ul>
                            </button>

                            <!-- Opción 2: Plan Profesional -->
                            <button
                                type="button"
                                onclick={() => selectPlan('pro')}
                                class="relative text-left p-4 rounded-2xl border transition-all duration-200 cursor-pointer {form.plan_type === 'pro' ? 'bg-[#151D2C] border-[#4F46E5] ring-2 ring-[#4F46E5]/40 shadow-xl shadow-[#4F46E5]/20' : 'bg-[#0B0F17] border-slate-800 hover:border-slate-700'}"
                            >
                                <div class="absolute -top-2.5 right-3 px-2 py-0.5 rounded-full text-[9px] font-extrabold bg-gradient-to-r from-[#4F46E5] to-[#06B6D4] text-white uppercase tracking-wider shadow">
                                    ⭐ Más Popular
                                </div>

                                <div class="flex items-center justify-between">
                                    <span class="text-xs font-extrabold text-white">{proPlan.name}</span>
                                    <span class="w-4 h-4 rounded-full border flex items-center justify-center text-[10px] {form.plan_type === 'pro' ? 'bg-[#4F46E5] border-[#4F46E5] text-white' : 'border-slate-600'}">
                                        {#if form.plan_type === 'pro'}✓{/if}
                                    </span>
                                </div>

                                <div class="mt-2">
                                    <div class="text-lg font-black text-white leading-tight font-mono">
                                        {formatCOP(isAnnual ? proPlan.annual_price : proPlan.monthly_price)} COP
                                    </div>
                                    <div class="text-[11px] font-bold {isAnnual ? 'text-emerald-400' : 'text-[#06B6D4]'}">
                                        {isAnnual ? '/ año ($52.000/mes · Ahorras $156.000)' : '/ mes'}
                                    </div>
                                </div>

                                <ul class="mt-2.5 space-y-1 text-[11px] text-slate-300">
                                    <li>✓ <strong>1 Usuario CEO</strong> + <strong>3 Usuarios Operario</strong></li>
                                    <li>✓ <strong>3 Flujos de trabajo</strong> y 3 tableros Kanban</li>
                                    <li>✓ Todos los módulos y recetas BOM incluidos</li>
                                </ul>
                            </button>
                        </div>
                    </div>

                    <!-- 6. Opción Opcional: Registrar Tarjeta con Wompi (Tokenización PCI-DSS en Navegador) -->
                    <div class="pt-2">
                        <div class="rounded-2xl border {registerCardNow ? 'border-[#4F46E5]/60 bg-[#121927]' : 'border-slate-800 bg-[#0B0F17]'} transition-all duration-200 overflow-hidden">
                            <label
                                for="register_card_now"
                                class="w-full flex items-start gap-3 p-4 text-left transition-colors hover:bg-white/[0.02] cursor-pointer"
                            >
                                <input
                                    id="register_card_now"
                                    type="checkbox"
                                    checked={registerCardNow}
                                    onchange={(e) => handleToggleRegisterCard(e.currentTarget.checked)}
                                    disabled={processing}
                                    class="mt-1 rounded border-slate-600 bg-[#0B0F17] text-[#4F46E5] focus:ring-[#4F46E5]"
                                />
                                <div class="flex-1">
                                    <div class="text-xs sm:text-sm font-bold text-white flex items-center gap-2 flex-wrap">
                                        <span>Registrar tarjeta ahora para renovación automática al finalizar los 15 días gratis (opcional)</span>
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-extrabold bg-emerald-500/20 text-emerald-400 border border-emerald-500/30">
                                            Opcional
                                        </span>
                                    </div>
                                    <p class="text-[11px] text-slate-400 mt-1">
                                        También puedes dejarlo sin marcar y registrar tu tarjeta o pagar con PSE después desde Facturación.
                                    </p>
                                </div>
                            </label>

                            {#if registerCardNow}
                                <div class="px-4 pb-5 pt-2 space-y-4 border-t border-slate-800/80">
                                    <!-- Aviso de Cobro $0 Hoy -->
                                    <div class="p-3.5 rounded-xl bg-gradient-to-r from-[#4F46E5]/15 to-[#06B6D4]/10 border border-[#4F46E5]/30 flex items-start gap-3">
                                        <span class="text-base shrink-0">🛡️</span>
                                        <div class="text-xs text-slate-300 space-y-1">
                                            <p class="font-bold text-white">
                                                No se te hará ningún cobro hoy. Tus primeros 15 días son 100% gratis.
                                            </p>
                                            <p class="text-slate-400 text-[11px]">
                                                Tokenización directa PCI-DSS con Wompi: los datos de tu tarjeta nunca pasan por nuestros servidores.
                                            </p>
                                        </div>
                                    </div>

                                    <!-- Error de tokenización o registro de tarjeta -->
                                    {#if cardError || errors.card_token}
                                        <div class="p-3 rounded-xl bg-rose-500/10 border border-rose-500/40 text-rose-300 text-xs font-semibold flex items-start gap-2">
                                            <span class="shrink-0">⚠️</span>
                                            <span>{cardError || errors.card_token}</span>
                                        </div>
                                    {/if}

                                    <!-- Marcas Aceptadas para pagos recurrentes -->
                                    <div class="flex items-center justify-between text-[11px] text-slate-400 px-1">
                                        <span>Franquicias habilitadas en Wompi:</span>
                                        <div class="flex items-center gap-1.5 font-bold">
                                            <span class="px-1.5 py-0.5 rounded bg-slate-800 border border-slate-700 text-slate-200">Visa</span>
                                            <span class="px-1.5 py-0.5 rounded bg-slate-800 border border-slate-700 text-slate-200">Mastercard</span>
                                            <span class="px-1.5 py-0.5 rounded bg-slate-800 border border-slate-700 text-slate-200">Amex</span>
                                        </div>
                                    </div>

                                    <!-- Número de Tarjeta y Marca Detectada -->
                                    <div>
                                        <div class="flex items-center justify-between mb-1.5">
                                            <label for="card_number" class="text-xs font-bold text-slate-200">
                                                Número de Tarjeta (Crédito o Débito) <span class="text-rose-500">*</span>
                                            </label>
                                            {#if detectedBrand}
                                                <span class="text-[11px] font-extrabold text-[#06B6D4] flex items-center gap-1">
                                                    <span>💳</span> {detectedBrand}
                                                </span>
                                            {/if}
                                        </div>
                                        <input
                                            id="card_number"
                                            type="text"
                                            inputmode="numeric"
                                            autocomplete="cc-number"
                                            maxlength="23"
                                            value={cardInputs.card_number}
                                            oninput={formatCardNumber}
                                            disabled={processing}
                                            required={registerCardNow}
                                            placeholder="4000 1234 5678 9010"
                                            class="w-full bg-[#0B0F17] border border-slate-700 rounded-xl px-4 py-3 text-sm text-white font-mono placeholder-slate-500 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/25 transition-all"
                                        />
                                    </div>

                                    <!-- Nombre del Titular -->
                                    <div>
                                        <label for="cardholder_name" class="block text-xs font-bold text-slate-200 mb-1.5">
                                            Nombre del Titular (Como aparece en la tarjeta) <span class="text-rose-500">*</span>
                                        </label>
                                        <input
                                            id="cardholder_name"
                                            type="text"
                                            autocomplete="cc-name"
                                            bind:value={cardInputs.cardholder_name}
                                            disabled={processing}
                                            required={registerCardNow}
                                            placeholder="ej. CARLOS MENDOZA"
                                            class="w-full bg-[#0B0F17] border border-slate-700 rounded-xl px-4 py-3 text-sm text-white placeholder-slate-500 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/25 transition-all"
                                        />
                                    </div>

                                    <!-- Expiración y CVC -->
                                    <div class="grid grid-cols-3 gap-3">
                                        <div>
                                            <label for="exp_month" class="block text-xs font-bold text-slate-200 mb-1.5">
                                                Mes (MM) <span class="text-rose-500">*</span>
                                            </label>
                                            <input
                                                id="exp_month"
                                                type="text"
                                                inputmode="numeric"
                                                autocomplete="cc-exp-month"
                                                maxlength="2"
                                                bind:value={cardInputs.expiration_month}
                                                disabled={processing}
                                                required={registerCardNow}
                                                placeholder="12"
                                                class="w-full bg-[#0B0F17] border border-slate-700 rounded-xl px-3 py-3 text-sm text-center text-white font-mono placeholder-slate-500 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/25 transition-all"
                                            />
                                        </div>

                                        <div>
                                            <label for="exp_year" class="block text-xs font-bold text-slate-200 mb-1.5">
                                                Año (AA o AAAA) <span class="text-rose-500">*</span>
                                            </label>
                                            <input
                                                id="exp_year"
                                                type="text"
                                                inputmode="numeric"
                                                autocomplete="cc-exp-year"
                                                maxlength="4"
                                                bind:value={cardInputs.expiration_year}
                                                disabled={processing}
                                                required={registerCardNow}
                                                placeholder="2028"
                                                class="w-full bg-[#0B0F17] border border-slate-700 rounded-xl px-3 py-3 text-sm text-center text-white font-mono placeholder-slate-500 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/25 transition-all"
                                            />
                                        </div>

                                        <div>
                                            <label for="cvc" class="block text-xs font-bold text-slate-200 mb-1.5">
                                                CVC <span class="text-rose-500">*</span>
                                            </label>
                                            <input
                                                id="cvc"
                                                type="password"
                                                inputmode="numeric"
                                                autocomplete="cc-csc"
                                                maxlength="4"
                                                bind:value={cardInputs.cvc}
                                                disabled={processing}
                                                required={registerCardNow}
                                                placeholder="•••"
                                                class="w-full bg-[#0B0F17] border border-slate-700 rounded-xl px-3 py-3 text-sm text-center text-white font-mono placeholder-slate-500 focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/25 transition-all"
                                            />
                                        </div>
                                    </div>

                                    <!-- 2 Checkboxes Legales Obligatorios de Wompi -->
                                    <div class="p-3.5 rounded-xl bg-[#0B0F17] border border-slate-800 space-y-2.5">
                                        {#if loadingAcceptance}
                                            <div class="flex items-center gap-2 text-xs text-slate-400">
                                                <span class="animate-spin">⏳</span>
                                                <span>Cargando términos legales de Wompi...</span>
                                            </div>
                                        {:else if acceptanceError}
                                            <div class="flex items-center justify-between gap-2 text-xs text-rose-400">
                                                <span>⚠️ {acceptanceError}</span>
                                                <button
                                                    type="button"
                                                    onclick={loadWompiAcceptance}
                                                    class="px-2.5 py-1 rounded-lg bg-rose-500/15 hover:bg-rose-500/25 font-bold cursor-pointer shrink-0"
                                                >
                                                    Reintentar
                                                </button>
                                            </div>
                                        {:else}
                                            <label for="reg_wompi_terms" class="flex items-start gap-2.5 text-xs text-slate-300 cursor-pointer">
                                                <input
                                                    id="reg_wompi_terms"
                                                    type="checkbox"
                                                    bind:checked={acceptedTerms}
                                                    disabled={processing}
                                                    class="mt-0.5 rounded border-slate-600 bg-[#0B0F17] text-[#4F46E5] focus:ring-[#4F46E5]"
                                                />
                                                <span class="leading-relaxed">
                                                    Acepto haber leído los
                                                    <a
                                                        href={wompiAcceptance.acceptance_permalink}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        class="text-[#818CF8] underline font-semibold hover:text-white"
                                                    >
                                                        Términos y Condiciones de Uso de Wompi
                                                    </a>.
                                                </span>
                                            </label>

                                            <label for="reg_wompi_personal" class="flex items-start gap-2.5 text-xs text-slate-300 cursor-pointer">
                                                <input
                                                    id="reg_wompi_personal"
                                                    type="checkbox"
                                                    bind:checked={acceptedPersonalData}
                                                    disabled={processing}
                                                    class="mt-0.5 rounded border-slate-600 bg-[#0B0F17] text-[#4F46E5] focus:ring-[#4F46E5]"
                                                />
                                                <span class="leading-relaxed">
                                                    Acepto la
                                                    <a
                                                        href={wompiAcceptance.personal_auth_permalink}
                                                        target="_blank"
                                                        rel="noopener noreferrer"
                                                        class="text-[#818CF8] underline font-semibold hover:text-white"
                                                    >
                                                        Autorización para el Tratamiento de Datos Personales
                                                    </a>.
                                                </span>
                                            </label>
                                        {/if}
                                    </div>
                                </div>
                            {/if}
                        </div>
                    </div>

                    <!-- Botón Principal de Envío con Gradiente en #4F46E5 -->
                    <div class="pt-3">
                        <button
                            type="submit"
                            disabled={processing || (registerCardNow && (loadingAcceptance || !acceptedTerms || !acceptedPersonalData || !wompiAcceptance.public_key))}
                            class="w-full py-4 px-6 rounded-2xl font-bold text-sm text-white bg-gradient-to-r from-[#4F46E5] via-[#4338CA] to-[#06B6D4] hover:from-[#4338CA] hover:to-[#0891B2] shadow-xl shadow-[#4F46E5]/25 hover:shadow-[#4F46E5]/40 transition-all duration-200 hover:-translate-y-0.5 active:translate-y-0 disabled:opacity-50 disabled:pointer-events-none flex items-center justify-center gap-2 cursor-pointer"
                        >
                            {#if processing}
                                <span class="animate-spin text-base">⏳</span>
                                <span>{submitStageText || 'Activando tu taller y prueba gratis...'}</span>
                            {:else}
                                <span>Crear mi Taller y Activar Prueba de 15 Días</span>
                                <span class="text-base font-mono">→</span>
                            {/if}
                        </button>
                    </div>

                    <!-- Garantías y Términos -->
                    <div class="text-center pt-1">
                        <p class="text-[11px] text-slate-500">
                            Al registrarte aceptas los Términos de Servicio. No requerimos tarjeta de crédito para iniciar la prueba.
                        </p>
                    </div>

                    <!-- Enlace Inferior a Login -->
                    <div class="pt-4 border-t border-slate-800 text-center">
                        <p class="text-xs text-slate-400">
                            ¿Ya tienes una cuenta activa?
                            <Link
                                href="/login"
                                class="font-bold text-[#818CF8] hover:text-white underline underline-offset-4 ml-1 transition-colors"
                            >
                                Inicia Sesión
                            </Link>
                        </p>
                    </div>
                </form>
            </div>
        </main>
    </div>
</div>
