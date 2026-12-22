<script module>
    let globalSidebarCollapsed = typeof window !== 'undefined' && window.localStorage.getItem('gip_sidebar_collapsed') === 'true';
</script>

<script>
    import { page, Link, router } from '@inertiajs/svelte';
    import BrandLogo from '../Components/BrandLogo.svelte';

    let { title = 'gipPyme', children } = $props();

    // Estados reactivos locales con Runes de Svelte 5
    let mobileMenuOpen = $state(false);
    let userMenuOpen = $state(false);
    let notificationsOpen = $state(false);
    let flashDismissed = $state(false);
    let flashHovered = $state(false);
    let flashEpoch = $state(0);
    let isDark = $state(false);
    let searchQuery = $state('');
    let isSidebarCollapsed = $state(
        typeof window !== 'undefined'
            ? (window.localStorage.getItem('gip_sidebar_collapsed') === 'true' || globalSidebarCollapsed)
            : false
    );
    let animateSidebar = $state(false);

    // Datos derivados desde las props compartidas de Inertia
    let auth = $derived(page.props.auth);
    let flash = $derived(page.props.flash);
    let counts = $derived(page.props.counts);
    let currentUrl = $derived(page.url);
    let impersonating = $derived(Boolean(page.props.impersonating || page.props.auth?.impersonating));
    let stoppingImpersonation = $state(false);
    let impersonatedRoleLabel = $derived(
        auth?.user?.role === 'owner'
            ? 'Dueño'
            : (auth?.user?.role === 'worker' ? 'Operario' : (auth?.user?.role ?? 'Usuario'))
    );

    // Escuchar cada respuesta exitosa de Inertia para detectar incluso mensajes flash consecutivos idénticos
    $effect(() => {
        if (typeof window === 'undefined') return;
        const removeListener = router.on('success', () => {
            flashEpoch += 1;
        });
        return () => {
            if (typeof removeListener === 'function') {
                removeListener();
            }
        };
    });

    // Restablecer estado de descarte cuando llegue un nuevo mensaje flash o navegación
    $effect(() => {
        const successMsg = flash?.success;
        const errorMsg = flash?.error;
        const infoMsg = flash?.info;
        const _epoch = flashEpoch;
        const _url = currentUrl;

        if (successMsg || errorMsg || infoMsg) {
            flashDismissed = false;
        }
    });

    // Auto-cierre automático del toast flotante (pausado al pasar el cursor encima)
    $effect(() => {
        const successMsg = flash?.success;
        const errorMsg = flash?.error;
        const infoMsg = flash?.info;
        const _epoch = flashEpoch;

        if (flashDismissed || flashHovered || (!successMsg && !errorMsg && !infoMsg)) {
            return;
        }

        const hasAction =
            Boolean(errorMsg) ||
            Boolean(infoMsg) ||
            Boolean(flash?.trashed) ||
            String(successMsg || '').includes('Papelera de Reciclaje') ||
            String(successMsg || '').includes('Historial');

        const durationMs = hasAction ? 5500 : 3500;
        const timer = setTimeout(() => {
            flashDismissed = true;
        }, durationMs);

        return () => clearTimeout(timer);
    });

    // Verificación pasiva ligera de sesión única activa (focus, visibilitychange e intervalo de 45s)
    $effect(() => {
        if (typeof window === 'undefined' || !auth?.user?.id || impersonating) return;

        let lastCheckedAt = 0;
        let inFlight = false;
        let redirecting = false;

        async function verifyActiveSession(force = false) {
            if (redirecting || inFlight) return;
            if (document.visibilityState !== 'visible') return;

            const now = Date.now();
            if (!force && now - lastCheckedAt < 10000) {
                return;
            }

            lastCheckedAt = now;
            inFlight = true;

            try {
                const res = await fetch('/session/verify', {
                    method: 'GET',
                    headers: {
                        'Accept': 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                });

                if (res.status === 401) {
                    const data = await res.json().catch(() => null);
                    if (data?.session_replaced === true) {
                        redirecting = true;
                        window.location.href = data.redirect || '/login?reason=session_replaced';
                    }
                }
            } catch {
                // Silenciar errores transitorios de red en verificación pasiva
            } finally {
                inFlight = false;
            }
        }

        const handleFocus = () => {
            verifyActiveSession(false);
        };

        const handleVisibilityChange = () => {
            if (document.visibilityState === 'visible') {
                verifyActiveSession(false);
            }
        };

        window.addEventListener('focus', handleFocus);
        document.addEventListener('visibilitychange', handleVisibilityChange);

        const intervalId = window.setInterval(() => {
            if (document.visibilityState === 'visible') {
                verifyActiveSession(true);
            }
        }, 45000);

        return () => {
            window.removeEventListener('focus', handleFocus);
            document.removeEventListener('visibilitychange', handleVisibilityChange);
            window.clearInterval(intervalId);
        };
    });

    // Inicializar y sincronizar tema Claro / Oscuro con localStorage (Modo Claro por defecto)
    $effect(() => {
        if (typeof window !== 'undefined') {
            const savedTheme = localStorage.getItem('gip_theme') || localStorage.getItem('theme');
            if (savedTheme === 'dark') {
                isDark = true;
                document.documentElement.classList.add('dark');
            } else {
                isDark = false;
                document.documentElement.classList.remove('dark');
            }
        }
    });

    function toggleTheme() {
        isDark = !isDark;
        if (typeof window !== 'undefined') {
            if (isDark) {
                document.documentElement.classList.add('dark');
                localStorage.setItem('gip_theme', 'dark');
                localStorage.setItem('theme', 'dark');
            } else {
                document.documentElement.classList.remove('dark');
                localStorage.setItem('gip_theme', 'light');
                localStorage.setItem('theme', 'light');
            }
        }
    }

    function toggleSidebar() {
        animateSidebar = true;
        isSidebarCollapsed = !isSidebarCollapsed;
        globalSidebarCollapsed = isSidebarCollapsed;
        if (typeof window !== 'undefined') {
            localStorage.setItem('gip_sidebar_collapsed', isSidebarCollapsed ? 'true' : 'false');
        }
    }

    // Elementos de navegación vertical limpia (1 sola línea por ítem)
    let navItems = $derived.by(() => {
        // Vista Exclusiva del Rol Trabajador (Sprint 9)
        if (auth?.user?.role === 'worker') {
            return [
                {
                    name: 'Tablero de Pedidos',
                    href: '/kanban',
                    badge: null,
                    icon: 'kanban',
                },
                {
                    name: 'Tablero de Trabajo',
                    href: '/kanban?view=workflows',
                    badge: null,
                    icon: 'workflows_kanban',
                },
                {
                    name: 'Materia Prima',
                    href: '/raw-materials',
                    badge: counts?.raw_material_alerts > 0 ? `${counts.raw_material_alerts}` : null,
                    badgeColor: 'bg-rose-500/15 text-rose-600 dark:text-rose-400 border border-rose-500/25',
                    icon: 'materials',
                },
            ];
        }

        const items = [
            {
                name: 'Dashboard',
                href: '/dashboard',
                badge: null,
                icon: 'dashboard',
            },
            {
                name: 'Pedidos',
                href: '/orders',
                badge: counts?.active_orders ? `${counts.active_orders}` : null,
                badgeColor: 'bg-[#4F46E5]/15 text-[#4F46E5] dark:text-indigo-300 border border-[#4F46E5]/20',
                icon: 'orders',
            },
            {
                name: 'Tablero de Pedidos',
                href: '/kanban',
                badge: null,
                icon: 'kanban',
            },
            ...(auth?.user?.role === 'owner' || auth?.user?.is_super_admin
                ? [
                      {
                          name: 'Historial de Pedidos',
                          href: '/orders/history',
                          badge: null,
                          icon: 'history',
                      },
                  ]
                : []),
            {
                name: 'Tablero de Trabajo',
                href: '/kanban?view=workflows',
                badge: null,
                icon: 'workflows_kanban',
            },
            {
                name: 'Clientes',
                href: '/customers',
                badge: null,
                icon: 'customers',
            },
            {
                name: 'Catálogo / Productos',
                href: '/products',
                badge: null,
                icon: 'products',
            },
            {
                name: 'Materia Prima',
                href: '/raw-materials',
                badge: counts?.raw_material_alerts > 0 ? `${counts.raw_material_alerts}` : null,
                badgeColor: 'bg-rose-500/15 text-rose-600 dark:text-rose-400 border border-rose-500/25',
                icon: 'materials',
            },
            {
                name: 'Proveedores',
                href: '/suppliers',
                badge: null,
                icon: 'suppliers',
            },
            {
                name: 'Flujos de Trabajo',
                href: '/workflows',
                badge: null,
                icon: 'workflows',
            },
            ...(auth?.user?.role === 'owner' || auth?.user?.is_super_admin
                ? [
                      {
                          name: 'Papelera de Reciclaje',
                          href: '/trash',
                          badge: null,
                          icon: 'trash',
                      },
                  ]
                : []),
            {
                name: 'Ajustes / Configuración',
                href: '/settings',
                badge: null,
                icon: 'settings',
            },
            {
                name: 'Suscripción / Wompi',
                href: '/settings/billing',
                badge: auth?.tenant?.is_trial_expired && !auth?.tenant?.has_payment_method
                    ? 'Bloqueado'
                    : (!auth?.tenant?.has_payment_method ? `${auth?.tenant?.trial_days_remaining ?? 15}d` : null),
                badgeColor: auth?.tenant?.is_trial_expired && !auth?.tenant?.has_payment_method
                    ? 'bg-rose-500/20 text-rose-600 dark:text-rose-400 border border-rose-500/30'
                    : 'bg-amber-500/20 text-amber-600 dark:text-amber-400 border border-amber-500/30',
                icon: 'billing',
            },
        ];

        // Módulo exclusivo SuperAdmin
        if (auth?.user?.is_super_admin) {
            items.push({
                name: 'Panel Admin SaaS',
                href: '/admin',
                badge: 'Admin',
                badgeColor: 'bg-purple-500/20 text-purple-700 dark:text-purple-300 border border-purple-500/30',
                icon: 'admin',
            });
            items.push({
                name: 'Auditoría y Pagos',
                href: '/super-admin/audit',
                badge: 'Logs',
                badgeColor: 'bg-cyan-500/15 text-cyan-700 dark:text-cyan-300 border border-cyan-500/30',
                icon: 'audit',
            });
        }

        return items;
    });

    function isCurrent(href) {
        if (href === '/dashboard' && (currentUrl === '/dashboard' || currentUrl === '/')) {
            return true;
        }
        if (href === '/kanban?view=workflows') {
            return currentUrl.includes('view=workflows');
        }
        if (href === '/kanban') {
            return currentUrl.startsWith('/kanban') && !currentUrl.includes('view=workflows');
        }
        if (href === '/orders/history') {
            return currentUrl.startsWith('/orders/history');
        }
        if (href === '/orders') {
            return currentUrl.startsWith('/orders') && !currentUrl.startsWith('/orders/history');
        }
        if (href !== '/dashboard' && !href.startsWith('/kanban') && currentUrl.startsWith(href)) {
            return true;
        }
        return false;
    }

    function switchTenant(tenantId) {
        if (!tenantId) return;
        router.post(`/admin/switch-tenant/${tenantId}`);
    }

    function stopImpersonating() {
        if (stoppingImpersonation) return;
        router.post('/admin/stop-impersonating', {}, {
            onStart: () => { stoppingImpersonation = true; },
            onFinish: () => { stoppingImpersonation = false; },
        });
    }

    function logout() {
        router.post('/logout');
    }

    function handleGlobalSearch(e) {
        e.preventDefault();
        if (!searchQuery.trim()) return;
        if (auth?.user?.role === 'worker') {
            router.get('/raw-materials', { search: searchQuery.trim() });
        } else {
            router.get('/orders', { search: searchQuery.trim() });
        }
    }

    // Iniciales del usuario para avatar
    let userInitials = $derived.by(() => {
        if (!auth?.user?.name) return 'GP';
        const parts = auth.user.name.trim().split(' ');
        if (parts.length >= 2) {
            return (parts[0][0] + parts[1][0]).toUpperCase();
        }
        return auth.user.name.slice(0, 2).toUpperCase();
    });
</script>

<svelte:head>
    <title>{title ? `${title} · gipPyme` : 'gipPyme · Gestor Inteligente de Pedidos'}</title>
</svelte:head>

<!-- CONTENEDOR RAÍZ FIXED: h-screen w-screen overflow-hidden -->
<div class="h-screen w-screen overflow-hidden flex bg-[#F1F5F9] dark:bg-[#0B0F17] text-slate-800 dark:text-slate-100 antialiased font-sans transition-colors duration-200">
    
    <!-- ========================================================================= -->
    <!-- SIDEBAR IZQUIERDO (ESCRITORIO, FIXED, NUNCA SCROLLEA CON LA PÁGINA) -->
    <!-- ========================================================================= -->
    <aside
        class="hidden md:flex flex-col h-screen shrink-0 border-r border-slate-200 dark:border-[#26334D] bg-white dark:bg-[#151D2C] {animateSidebar ? 'transition-[width] duration-200 ease-in-out' : ''} z-30 {isSidebarCollapsed ? 'w-[72px]' : 'w-60'}"
    >
        <!-- 1. Cabecera con BrandLogo y Botón Colapsar / Expandir -->
        <div class="border-b border-slate-100 dark:border-[#26334D] {isSidebarCollapsed ? 'h-auto pt-6 pb-5 px-3.5 flex flex-col items-center justify-center gap-3' : 'h-auto pt-7 pb-5 px-5 flex justify-between items-start'}">
            <Link href="/dashboard" class="flex items-center group {isSidebarCollapsed ? 'mx-auto' : ''}">
                <BrandLogo collapsed={isSidebarCollapsed} />
            </Link>

            <button
                type="button"
                onclick={toggleSidebar}
                class="p-1.5 rounded-lg text-slate-400 hover:text-slate-600 dark:hover:text-slate-200 hover:bg-slate-100 dark:hover:bg-[#0B0F17] transition-colors shrink-0 {isSidebarCollapsed ? '' : 'mt-1'}"
                title={isSidebarCollapsed ? "Expandir menú lateral" : "Contraer a solo iconos"}
                aria-label="Alternar menú lateral"
            >
                {#if isSidebarCollapsed}
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M13.5 4.5L21 12m0 0l-7.5 7.5M21 12H3" />
                    </svg>
                {:else}
                    <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M18.75 19.5l-7.5-7.5 7.5-7.5m-6 15L5.25 12l7.5-7.5" />
                    </svg>
                {/if}
            </button>
        </div>

        <!-- 2. Información del Taller / Tenant Activo (oculto en modo colapsado) -->
        {#if !isSidebarCollapsed}
            <div class="p-2.5 mx-3 my-2.5 rounded-xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200/80 dark:border-[#26334D]">
                <div class="flex items-center gap-2.5">
                    {#if auth?.tenant?.has_logo && auth?.tenant?.logo_url}
                        <img
                            src={auth.tenant.logo_url}
                            alt={auth?.tenant?.name ?? 'Logo del taller'}
                            class="w-8 h-8 rounded-lg object-contain bg-white p-0.5 border border-slate-200 dark:border-[#26334D] shrink-0"
                        />
                    {/if}
                    <div class="min-w-0 flex-1">
                        <div class="flex items-center justify-between text-xs mb-0.5">
                            <div class="flex items-center gap-1.5">
                                <span class="relative flex h-2 w-2">
                                    <span class="animate-ping absolute inline-flex h-full w-full rounded-full bg-[#06B6D4] opacity-75"></span>
                                    <span class="relative inline-flex rounded-full h-2 w-2 bg-[#06B6D4]"></span>
                                </span>
                                <span class="uppercase tracking-wider font-bold text-[9px] text-slate-400 dark:text-slate-500">Taller Activo</span>
                            </div>
                            {#if auth?.user?.is_super_admin}
                                <span class="text-[8px] px-1 py-0.2 rounded font-extrabold uppercase bg-purple-500/15 text-purple-700 dark:text-purple-300">Admin</span>
                            {/if}
                        </div>
                        <h2 class="font-bold text-xs text-slate-900 dark:text-slate-100 truncate" title={auth?.tenant?.name}>
                            {auth?.tenant?.name ?? 'Mi Taller'}
                        </h2>
                    </div>
                </div>
                {#if auth?.user?.is_super_admin && auth?.all_tenants && auth?.all_tenants.length > 0}
                    <div class="mt-1.5 pt-1.5 border-t border-slate-200/60 dark:border-[#26334D]">
                        <select
                            id="switch-tenant-select"
                            value={auth.tenant?.id}
                            onchange={(e) => switchTenant(e.target.value)}
                            class="w-full bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-lg px-2 py-0.5 text-slate-900 dark:text-white text-[11px] focus:ring-1 focus:ring-[#4F46E5]"
                        >
                            {#each auth.all_tenants as at}
                                <option value={at.id}>{at.name}</option>
                            {/each}
                        </select>
                    </div>
                {/if}
            </div>
        {/if}

        <!-- 3. Navegación vertical estilizada (1 sola línea por ítem) -->
        <nav class="flex-1 px-2 space-y-1 overflow-y-auto py-2">
            {#if !isSidebarCollapsed}
                <div class="px-2.5 pb-1 text-[9px] font-bold text-slate-400 dark:text-slate-500 uppercase tracking-wider">
                    Módulos
                </div>
            {/if}

            {#each navItems as item}
                {@const active = isCurrent(item.href)}
                <Link
                    href={item.href}
                    title={isSidebarCollapsed ? item.name : undefined}
                    class="group flex items-center {isSidebarCollapsed ? 'justify-center px-0 py-2.5' : 'justify-between px-3 py-2'} rounded-xl text-xs font-medium transition-all duration-150 {active
                        ? 'bg-indigo-50 dark:bg-[#4F46E5]/15 border border-[#4F46E5]/30 text-[#4F46E5] dark:text-indigo-300 font-semibold shadow-xs'
                        : 'text-slate-600 dark:text-slate-400 hover:bg-slate-100 dark:hover:bg-[#0B0F17] hover:text-slate-900 dark:hover:text-slate-100 border border-transparent'}"
                >
                    <div class="flex items-center gap-2.5 min-w-0">
                        <!-- Iconos lineales SVG limpios -->
                        <div class="w-5 h-5 flex items-center justify-center shrink-0 {active ? 'text-[#4F46E5] dark:text-[#06B6D4]' : 'text-slate-400 group-hover:text-slate-600 dark:group-hover:text-slate-300'} transition-colors">
                            {#if item.icon === 'dashboard'}
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 016 3.75h2.25A2.25 2.25 0 0110.5 6v2.25a2.25 2.25 0 01-2.25 2.25H6a2.25 2.25 0 01-2.25-2.25V6zM3.75 15.75A2.25 2.25 0 016 13.5h2.25a2.25 2.25 0 012.25 2.25V18a2.25 2.25 0 01-2.25 2.25H6A2.25 2.25 0 013.75 18v-2.25zM13.5 6a2.25 2.25 0 012.25-2.25H18A2.25 2.25 0 0120.25 6v2.25A2.25 2.25 0 0118 10.5h-2.25a2.25 2.25 0 01-2.25-2.25V6zM13.5 15.75a2.25 2.25 0 012.25-2.25H18a2.25 2.25 0 012.25 2.25V18A2.25 2.25 0 0118 20.25h-2.25A2.25 2.25 0 0113.5 18v-2.25z" />
                                </svg>
                            {:else if item.icon === 'orders'}
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 10.5V6a3.75 3.75 0 10-7.5 0v4.5m11.356-1.993l1.263 12c.07.665-.45 1.243-1.119 1.243H4.25a1.125 1.125 0 01-1.12-1.243l1.264-12A1.125 1.125 0 015.513 7.5h12.974c.576 0 1.059.435 1.119 1.007zM8.625 10.5a.375.375 0 11-.75 0 .375.375 0 01.75 0zm7.5 0a.375.375 0 11-.75 0 .375.375 0 01.75 0z" />
                                </svg>
                            {:else if item.icon === 'kanban'}
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 4.5v15m6-15v15m-10.875 0h15.75c.621 0 1.125-.504 1.125-1.125V5.625c0-.621-.504-1.125-1.125-1.125H4.125C3.504 4.5 3 5.004 3 5.625v12.75c0 .621.504 1.125 1.125 1.125z" />
                                </svg>
                            {:else if item.icon === 'history'}
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M20.25 7.5l-.625 10.632a2.25 2.25 0 01-2.247 2.118H6.622a2.25 2.25 0 01-2.247-2.118L3.75 7.5M10 11.25h4M3.375 7.5h17.25c.621 0 1.125-.504 1.125-1.125v-1.5c0-.621-.504-1.125-1.125-1.125H3.375c-.621 0-1.125.504-1.125 1.125v1.5c0 .621.504 1.125 1.125 1.125z" />
                                </svg>
                            {:else if item.icon === 'workflows_kanban'}
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3.75 6A2.25 2.25 0 016 3.75h2.25A2.25 2.25 0 0110.5 6v2.25a2.25 2.25 0 01-2.25 2.25H6a2.25 2.25 0 01-2.25-2.25V6zM3.75 15.75A2.25 2.25 0 016 13.5h2.25a2.25 2.25 0 012.25 2.25V18a2.25 2.25 0 01-2.25 2.25H6A2.25 2.25 0 013.75 18v-2.25zM13.5 6a2.25 2.25 0 012.25-2.25H18A2.25 2.25 0 0120.25 6v2.25A2.25 2.25 0 0118 10.5h-2.25a2.25 2.25 0 01-2.25-2.25V6zM13.5 15.75a2.25 2.25 0 012.25-2.25H18a2.25 2.25 0 012.25 2.25V18A2.25 2.25 0 0118 20.25h-2.25A2.25 2.25 0 0113.5 18v-2.25z" />
                                </svg>
                            {:else if item.icon === 'customers'}
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 19.128a9.38 9.38 0 002.625.372 9.337 9.337 0 004.121-.952 4.125 4.125 0 00-7.533-2.493M15 19.128v-.003c0-1.113-.285-2.16-.786-3.07M15 19.128v.106A12.318 12.318 0 018.624 21c-2.331 0-4.512-.645-6.374-1.766l-.001-.109a6.375 6.375 0 0111.964-3.07M12 6.375a3.375 3.375 0 11-6.75 0 3.375 3.375 0 016.75 0zm8.25 2.25a2.625 2.625 0 11-5.25 0 2.625 2.625 0 015.25 0z" />
                                </svg>
                            {:else if item.icon === 'products'}
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M21 7.5l-9-5.25L3 7.5m18 0l-9 5.25m9-5.25v9l-9 5.25M3 7.5l9 5.25M3 7.5v9l9 5.25m0-9v9" />
                                </svg>
                            {:else if item.icon === 'materials'}
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M6.429 9.75L2.25 12l4.179 2.25m0-4.5l5.571 3 5.571-3m-11.142 0L2.25 7.5 12 2.25l9.75 5.25-4.179 2.25m0 0L21.75 12l-4.179 2.25m0 0l4.179 2.25L12 21.75 2.25 16.5l4.179-2.25m11.142 0l-5.571 3-5.571-3" />
                                </svg>
                            {:else if item.icon === 'suppliers'}
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M8.25 18.75a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m3 0h6m-9 0H3.375a1.125 1.125 0 01-1.125-1.125V14.25m17.25 4.5a1.5 1.5 0 01-3 0m3 0a1.5 1.5 0 00-3 0m3 0h1.125c.621 0 1.129-.504 1.09-1.124a17.902 17.902 0 00-3.213-9.193 2.056 2.056 0 00-1.58-.86H14.25M16.5 18.75h-2.25m0-11.25V3.75A1.125 1.125 0 0013.125 2.625H3.375A1.125 1.125 0 002.25 3.75v10.5m14.25-6.75h-2.25" />
                                </svg>
                            {:else if item.icon === 'workflows'}
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M7.5 21L3 16.5m0 0L7.5 12M3 16.5h13.5m0-13.5L21 7.5m0 0L16.5 12M21 7.5H7.5" />
                                </svg>
                            {:else if item.icon === 'trash'}
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M14.74 9l-.346 9m-4.788 0L9.26 9m9.968-3.21c.342.052.682.107 1.022.166m-1.022-.165L18.16 19.673a2.25 2.25 0 01-2.244 2.077H8.084a2.25 2.25 0 01-2.244-2.077L4.772 5.79m14.456 0a48.108 48.108 0 00-3.478-.397m-12 .562c.34-.059.68-.114 1.022-.165m0 0a48.11 48.11 0 013.478-.397m7.5 0v-.916c0-1.18-.91-2.164-2.09-2.201a51.964 51.964 0 00-3.32 0c-1.18.037-2.09 1.022-2.09 2.201v.916m7.5 0a48.667 48.667 0 00-7.5 0" />
                                </svg>
                            {:else if item.icon === 'settings'}
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M9.594 3.94c.09-.542.56-.94 1.11-.94h2.593c.55 0 1.02.398 1.11.94l.213 1.281c.063.374.313.686.645.87.074.04.147.083.22.127.324.196.72.257 1.075.124l1.217-.456a1.125 1.125 0 011.37.49l1.296 2.247a1.125 1.125 0 01-.26 1.431l-1.003.827c-.293.24-.438.613-.431.992a6.759 6.759 0 010 .255c-.007.378.138.75.43.99l1.005.828c.424.35.534.954.26 1.43l-1.298 2.247a1.125 1.125 0 01-1.369.491l-1.217-.456c-.355-.133-.75-.072-1.076.124a6.57 6.57 0 01-.22.128c-.331.183-.581.495-.644.869l-.213 1.28c-.09.543-.56.941-1.11.941h-2.594c-.55 0-1.02-.398-1.11-.94l-.213-1.281c-.062-.374-.312-.686-.644-.87a6.52 6.52 0 01-.22-.127c-.325-.196-.72-.257-1.076-.124l-1.217.456a1.125 1.125 0 01-1.369-.49l-1.297-2.247a1.125 1.125 0 01.26-1.431l1.004-.827c.292-.24.437-.613.43-.992a6.932 6.932 0 010-.255c.007-.378-.138-.75-.43-.99l-1.004-.828a1.125 1.125 0 01-.26-1.43l1.297-2.247a1.125 1.125 0 011.37-.491l1.216.456c.356.133.751.072 1.076-.124.072-.044.146-.087.22-.128.332-.183.582-.495.644-.869l.214-1.281z" />
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z" />
                                </svg>
                            {:else if item.icon === 'billing'}
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M2.25 8.25h19.5M2.25 9h19.5m-16.5 5.25h6m-6 2.25h3m-3.75 3h15a2.25 2.25 0 002.25-2.25V6.75A2.25 2.25 0 0019.5 4.5h-15a2.25 2.25 0 00-2.25 2.25v10.5A2.25 2.25 0 004.5 19.5z" />
                                </svg>
                            {:else if item.icon === 'admin'}
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285z" />
                                </svg>
                            {:else if item.icon === 'audit'}
                                <svg class="w-5 h-5" fill="none" stroke="currentColor" stroke-width="1.8" viewBox="0 0 24 24">
                                    <path stroke-linecap="round" stroke-linejoin="round" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 013 19.875v-6.75zM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V8.625zM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V4.125z" />
                                </svg>
                            {/if}
                        </div>

                        {#if !isSidebarCollapsed}
                            <span class="truncate text-xs font-semibold">{item.name}</span>
                        {/if}
                    </div>

                    {#if !isSidebarCollapsed && item.badge}
                        <span class="text-[10px] px-1.5 py-0.2 rounded-full font-bold uppercase tracking-wider shrink-0 {item.badgeColor ?? 'bg-slate-200 text-slate-700 dark:bg-slate-700 dark:text-slate-300'}">
                            {item.badge}
                        </span>
                    {/if}
                </Link>
            {/each}
        </nav>

        <!-- 4. Pie de Usuario del Sidebar -->
        <div class="p-2.5 border-t border-slate-200/80 dark:border-[#26334D] bg-slate-50/50 dark:bg-[#151D2C]">
            {#if !isSidebarCollapsed}
                <div class="p-2 rounded-xl bg-white dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] flex items-center justify-between gap-2 shadow-xs">
                    {#if auth?.user?.role !== 'worker'}
                        <Link href="/settings" class="flex items-center gap-2 min-w-0 group hover:opacity-90 transition-opacity">
                            <div class="w-8 h-8 rounded-full bg-gradient-to-tr from-[#4F46E5] to-[#06B6D4] flex items-center justify-center font-bold text-xs text-white shadow-xs shrink-0 ring-2 ring-indigo-500/20">
                                {userInitials}
                            </div>
                            <div class="truncate">
                                <p class="text-xs font-bold text-slate-900 dark:text-slate-100 truncate group-hover:text-[#4F46E5] dark:group-hover:text-[#06B6D4] transition-colors">
                                    {auth?.user?.name ?? 'Usuario'}
                                </p>
                                <span class="text-[10px] text-slate-400 truncate block">
                                    {auth?.user?.is_super_admin ? 'Admin' : (auth?.user?.role === 'owner' ? 'Dueño' : 'Trabajador')}
                                </span>
                            </div>
                        </Link>
                    {:else}
                        <div class="flex items-center gap-2 min-w-0">
                            <div class="w-8 h-8 rounded-full bg-gradient-to-tr from-[#4F46E5] to-[#06B6D4] flex items-center justify-center font-bold text-xs text-white shadow-xs shrink-0 ring-2 ring-indigo-500/20">
                                {userInitials}
                            </div>
                            <div class="truncate">
                                <p class="text-xs font-bold text-slate-900 dark:text-slate-100 truncate">
                                    {auth?.user?.name ?? 'Usuario'}
                                </p>
                                <span class="text-[10px] text-slate-400 truncate block">
                                    Trabajador
                                </span>
                            </div>
                        </div>
                    {/if}

                    <button
                        type="button"
                        onclick={logout}
                        class="p-1.5 rounded-lg text-slate-400 hover:text-rose-600 dark:hover:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/40 transition-colors shrink-0"
                        title="Cerrar Sesión"
                        aria-label="Cerrar Sesión"
                    >
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15M12 9l-3 3m0 0l3 3m-3-3h12.75" />
                        </svg>
                    </button>
                </div>
            {:else}
                <div class="flex flex-col items-center gap-2">
                    {#if auth?.user?.role !== 'worker'}
                        <Link
                            href="/settings"
                            class="w-9 h-9 rounded-full bg-gradient-to-tr from-[#4F46E5] to-[#06B6D4] flex items-center justify-center font-bold text-xs text-white shadow-xs ring-2 ring-indigo-500/20 hover:opacity-90 transition-opacity"
                            title="{auth?.user?.name ?? 'Usuario'} (Ver Perfil)"
                        >
                            {userInitials}
                        </Link>
                    {:else}
                        <div
                            class="w-9 h-9 rounded-full bg-gradient-to-tr from-[#4F46E5] to-[#06B6D4] flex items-center justify-center font-bold text-xs text-white shadow-xs ring-2 ring-indigo-500/20"
                            title="{auth?.user?.name ?? 'Usuario'} (Trabajador)"
                        >
                            {userInitials}
                        </div>
                    {/if}
                    <button
                        type="button"
                        onclick={logout}
                        class="p-1.5 rounded-lg text-slate-400 hover:text-rose-600 dark:hover:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/40 transition-colors"
                        title="Cerrar Sesión"
                    >
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15M12 9l-3 3m0 0l3 3m-3-3h12.75" />
                        </svg>
                    </button>
                </div>
            {/if}
        </div>
    </aside>

    <!-- ========================================================================= -->
    <!-- ÁREA PRINCIPAL DERECHA (HEADER FIXED + MAIN SCROLLABLE SIN MAX-WIDTH) -->
    <!-- ========================================================================= -->
    <div class="flex-1 flex flex-col min-w-0 h-screen overflow-hidden">
        {#if impersonating}
            <div class="shrink-0 px-4 md:px-5 py-1.5 bg-amber-50 dark:bg-indigo-950/90 border-b border-amber-300/80 dark:border-indigo-500/40 text-amber-950 dark:text-indigo-100 flex flex-wrap items-center justify-between gap-2 text-xs z-30">
                <div class="flex items-center gap-2 min-w-0">
                    <span class="font-semibold truncate">
                        👁️ Modo Soporte: navegando como <strong>{auth?.user?.name ?? 'Usuario'}</strong> ({impersonatedRoleLabel}) · Taller: <strong>{auth?.tenant?.name ?? 'Sin taller'}</strong>
                    </span>
                </div>
                <button
                    type="button"
                    onclick={stopImpersonating}
                    disabled={stoppingImpersonation}
                    class="shrink-0 inline-flex items-center gap-1.5 px-2.5 py-1 rounded-lg text-[11px] font-bold bg-amber-500 hover:bg-amber-600 dark:bg-indigo-600 dark:hover:bg-indigo-500 text-white shadow-xs transition-colors disabled:opacity-50"
                >
                    <span>{stoppingImpersonation ? 'Volviendo...' : '↩️ Volver a Super Admin'}</span>
                </button>
            </div>
        {/if}

        <!-- HEADER / TOPBAR SUPERIOR (FIXED shrink-0) -->
        <header class="shrink-0 h-16 px-4 md:px-5 bg-white/80 dark:bg-[#151D2C]/80 backdrop-blur-md border-b border-slate-200 dark:border-[#26334D] flex items-center justify-between gap-4 z-20 shadow-xs">
            
            <!-- Izquierda: Botón menú móvil + Buscador global -->
            <div class="flex items-center gap-3 flex-1 max-w-xl">
                <!-- Botón Menú Móvil -->
                <button
                    type="button"
                    onclick={() => mobileMenuOpen = !mobileMenuOpen}
                    class="md:hidden p-2 rounded-xl border border-slate-200 dark:border-[#26334D] text-slate-600 dark:text-slate-300 hover:bg-slate-100 dark:hover:bg-[#0B0F17]"
                    aria-label="Abrir Menú"
                >
                    <svg class="w-5 h-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 6h16M4 12h16M4 18h16" />
                    </svg>
                </button>

                <!-- Logotipo en Móvil -->
                <div class="md:hidden">
                    <BrandLogo collapsed={true} />
                </div>

                <!-- Barra de búsqueda global integrada -->
                <form onsubmit={handleGlobalSearch} class="hidden sm:flex items-center w-full relative">
                    <div class="absolute inset-y-0 left-0 pl-3 flex items-center pointer-events-none text-slate-400">
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21 21l-5.197-5.197m0 0A7.5 7.5 0 105.196 5.196a7.5 7.5 0 0010.607 10.607z" />
                        </svg>
                    </div>
                    <input
                        type="text"
                        bind:value={searchQuery}
                        placeholder="Búsqueda global... (pedidos, clientes, catálogo)"
                        class="w-full pl-9 pr-14 py-1.5 bg-slate-100 dark:bg-[#0B0F17] text-slate-900 dark:text-slate-100 placeholder-slate-400 dark:placeholder-slate-500 text-xs rounded-xl border border-slate-200 dark:border-[#26334D] focus:outline-none focus:border-[#4F46E5] focus:ring-2 focus:ring-[#4F46E5]/15 transition-all"
                    />
                    <div class="absolute inset-y-0 right-0 pr-2 flex items-center pointer-events-none">
                        <kbd class="px-1.5 py-0.5 text-[9px] font-mono font-semibold text-slate-400 bg-white dark:bg-[#151D2C] rounded border border-slate-200 dark:border-[#26334D]">
                            Ctrl+K
                        </kbd>
                    </div>
                </form>
            </div>

            <!-- Derecha: Selector Claro/Oscuro, Campana y Menú de Cuenta -->
            <div class="flex items-center gap-2 md:gap-3">
                <!-- Selector Claro / Oscuro -->
                <button
                    type="button"
                    onclick={toggleTheme}
                    class="p-2 rounded-xl border border-slate-200 dark:border-[#26334D] bg-slate-50 dark:bg-[#0B0F17] text-slate-600 dark:text-slate-300 hover:text-[#4F46E5] dark:hover:text-[#06B6D4] hover:border-[#4F46E5]/40 transition-all"
                    title={isDark ? "Cambiar a Modo Claro" : "Cambiar a Modo Oscuro"}
                    aria-label="Alternar tema"
                >
                    {#if isDark}
                        <svg class="w-4 h-4 text-amber-400" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M12 3v2.25m6.364.386l-1.591 1.591M21 12h-2.25m-.386 6.364l-1.591-1.591M12 18.75V21m-4.773-4.227l-1.591 1.591M5.25 12H3m4.227-4.773L5.636 5.636M15.75 12a3.75 3.75 0 11-7.5 0 3.75 3.75 0 017.5 0z" />
                        </svg>
                    {:else}
                        <svg class="w-4 h-4 text-slate-600 hover:text-[#4F46E5]" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M21.752 15.002A9.718 9.718 0 0118 15.75c-5.385 0-9.75-4.365-9.75-9.75 0-1.33.266-2.597.748-3.752A9.753 9.753 0 003 11.25C3 16.635 7.365 21 12.75 21a9.753 9.753 0 009.002-5.998z" />
                        </svg>
                    {/if}
                </button>

                <!-- Campana de Notificaciones -->
                <div class="relative">
                    <button
                        type="button"
                        onclick={() => notificationsOpen = !notificationsOpen}
                        class="p-2 rounded-xl border border-slate-200 dark:border-[#26334D] bg-slate-50 dark:bg-[#0B0F17] text-slate-600 dark:text-slate-300 hover:text-[#4F46E5] dark:hover:text-[#06B6D4] transition-all relative"
                        aria-label="Notificaciones"
                    >
                        <svg class="w-4 h-4" fill="none" stroke="currentColor" stroke-width="2" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M14.857 17.082a23.848 23.848 0 005.454-1.31A8.967 8.967 0 0118 9.75v-.7V9A6 6 0 006 9v.75a8.967 8.967 0 01-2.312 6.022c1.733.64 3.56 1.085 5.455 1.31m5.714 0a24.255 24.255 0 01-5.714 0m5.714 0a3 3 0 11-5.714 0" />
                        </svg>
                        {#if (counts?.raw_material_alerts ?? 0) > 0 || (counts?.active_orders ?? 0) > 0 || (auth?.user?.role !== 'worker' && (counts?.pending_material_requests ?? 0) > 0)}
                            <span class="absolute top-1.5 right-1.5 w-2 h-2 rounded-full bg-[#06B6D4]"></span>
                        {/if}
                    </button>

                    {#if notificationsOpen}
                        <div class="absolute right-0 mt-2 w-80 rounded-2xl bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] shadow-xl py-3 z-50">
                            <div class="px-4 pb-2 border-b border-slate-100 dark:border-[#26334D] flex items-center justify-between">
                                <span class="font-bold text-xs text-slate-800 dark:text-slate-200">Notificaciones</span>
                                <span class="text-[10px] text-[#06B6D4] font-bold uppercase tracking-wider">gipPyme</span>
                            </div>
                            <div class="p-3 space-y-2 text-xs">
                                {#if auth?.user?.role !== 'worker' && (counts?.pending_material_requests ?? 0) > 0}
                                    <Link href="/raw-materials" onclick={() => notificationsOpen = false} class="block p-2.5 rounded-xl bg-amber-50 dark:bg-amber-950/30 border border-amber-200/80 dark:border-amber-900/40 text-amber-800 dark:text-amber-200 hover:opacity-90">
                                        <div class="font-bold flex items-center justify-between">
                                            <span>🔔 Solicitudes de Materia Prima</span>
                                            <span class="px-1.5 py-0.2 rounded-full text-[10px] bg-amber-200 dark:bg-amber-800 text-amber-900 dark:text-amber-100 font-extrabold">{counts.pending_material_requests}</span>
                                        </div>
                                        <p class="text-[11px] text-amber-700 dark:text-amber-300 mt-0.5">
                                            {counts.pending_material_requests} {counts.pending_material_requests === 1 ? 'solicitud de insumo enviada' : 'solicitudes de insumos enviadas'} por el equipo.
                                        </p>
                                    </Link>
                                {/if}
                                {#if (counts?.raw_material_alerts ?? 0) > 0}
                                    <Link href="/raw-materials" onclick={() => notificationsOpen = false} class="block p-2.5 rounded-xl bg-rose-50 dark:bg-rose-950/30 border border-rose-200/80 dark:border-rose-900/40 text-rose-800 dark:text-rose-200 hover:opacity-90">
                                        <div class="font-bold">⚠️ Alerta de Stock Mínimo</div>
                                        <p class="text-[11px] text-rose-600 dark:text-rose-300 mt-0.5">
                                            {counts.raw_material_alerts} materiales en umbral de reposición.
                                        </p>
                                    </Link>
                                {/if}
                                {#if (counts?.active_orders ?? 0) > 0}
                                    <Link href="/orders" onclick={() => notificationsOpen = false} class="block p-2.5 rounded-xl bg-indigo-50 dark:bg-indigo-950/30 border border-indigo-200/80 dark:border-indigo-900/40 text-indigo-800 dark:text-indigo-200 hover:opacity-90">
                                        <div class="font-bold">📦 Pedidos Activos</div>
                                        <p class="text-[11px] text-indigo-600 dark:text-indigo-300 mt-0.5">
                                            {counts.active_orders} pedidos activos en producción.
                                        </p>
                                    </Link>
                                {:else if (counts?.raw_material_alerts ?? 0) === 0 && (auth?.user?.role === 'worker' || (counts?.pending_material_requests ?? 0) === 0)}
                                    <p class="text-center text-slate-400 py-2 text-xs">Sin notificaciones pendientes.</p>
                                {/if}
                            </div>
                        </div>
                    {/if}
                </div>

                <!-- Separador vertical -->
                <div class="h-6 w-px bg-slate-200 dark:border-[#26334D] mx-1"></div>

                <!-- Avatar con Menú Desplegable -->
                <div class="relative">
                    <button
                        type="button"
                        onclick={() => userMenuOpen = !userMenuOpen}
                        class="flex items-center gap-2 p-1.5 rounded-xl border border-transparent hover:border-slate-200 dark:hover:border-[#26334D] hover:bg-slate-50 dark:hover:bg-[#151D2C] transition-all"
                    >
                        <div class="w-8 h-8 rounded-full bg-gradient-to-tr from-[#4F46E5] to-[#06B6D4] flex items-center justify-center font-bold text-xs text-white shadow-xs">
                            {userInitials}
                        </div>
                        <span class="hidden lg:block text-xs font-bold text-slate-700 dark:text-slate-200 max-w-[120px] truncate">
                            {auth?.user?.name ?? 'Cuenta'}
                        </span>
                        <svg class="w-3.5 h-3.5 text-slate-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7" />
                        </svg>
                    </button>

                    {#if userMenuOpen}
                        <div class="absolute right-0 mt-2 w-56 rounded-2xl bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] shadow-xl py-2 z-50">
                            <div class="px-4 py-2 border-b border-slate-100 dark:border-[#26334D]">
                                <p class="text-xs font-bold text-slate-900 dark:text-slate-100 truncate">{auth?.user?.name}</p>
                                <p class="text-[11px] text-slate-400 truncate">{auth?.user?.email}</p>
                            </div>
                            <div class="py-1">
                                {#if auth?.user?.role !== 'worker'}
                                    <Link
                                        href="/settings"
                                        onclick={() => userMenuOpen = false}
                                        class="flex items-center gap-2 px-4 py-2 text-xs text-slate-700 dark:text-slate-200 hover:bg-slate-100 dark:hover:bg-[#0B0F17] transition-colors"
                                    >
                                        <svg class="w-4 h-4 text-slate-400" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M16 7a4 4 0 11-8 0 4 4 0 018 0zM12 14a7 7 0 00-7 7h14a7 7 0 00-7-7z" />
                                        </svg>
                                        <span>Mi Perfil y Taller</span>
                                    </Link>
                                {/if}
                                {#if auth?.user?.is_super_admin}
                                    <Link
                                        href="/admin"
                                        onclick={() => userMenuOpen = false}
                                        class="flex items-center gap-2 px-4 py-2 text-xs text-purple-600 dark:text-purple-400 hover:bg-purple-50 dark:hover:bg-purple-950/30 transition-colors"
                                    >
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12.75L11.25 15 15 9.75m-3-7.036A11.959 11.959 0 013.598 6 11.99 11.99 0 003 9.749c0 5.592 3.824 10.29 9 11.623 5.176-1.332 9-6.03 9-11.622 0-1.31-.21-2.571-.598-3.751h-.152c-3.196 0-6.1-1.248-8.25-3.285z" />
                                        </svg>
                                        <span>Panel SuperAdmin</span>
                                    </Link>
                                    <Link
                                        href="/super-admin/audit"
                                        onclick={() => userMenuOpen = false}
                                        class="flex items-center gap-2 px-4 py-2 text-xs text-cyan-600 dark:text-cyan-400 hover:bg-cyan-50 dark:hover:bg-cyan-950/30 transition-colors"
                                    >
                                        <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 13.125C3 12.504 3.504 12 4.125 12h2.25c.621 0 1.125.504 1.125 1.125v6.75C7.5 20.496 6.996 21 6.375 21h-2.25A1.125 1.125 0 013 19.875v-6.75zM9.75 8.625c0-.621.504-1.125 1.125-1.125h2.25c.621 0 1.125.504 1.125 1.125v11.25c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V8.625zM16.5 4.125c0-.621.504-1.125 1.125-1.125h2.25C20.496 3 21 3.504 21 4.125v15.75c0 .621-.504 1.125-1.125 1.125h-2.25a1.125 1.125 0 01-1.125-1.125V4.125z" />
                                        </svg>
                                        <span>Movimientos y Auditoría</span>
                                    </Link>
                                {/if}
                            </div>
                            <div class="border-t border-slate-100 dark:border-[#26334D] pt-1">
                                <button
                                    type="button"
                                    onclick={() => { userMenuOpen = false; logout(); }}
                                    class="w-full flex items-center gap-2 px-4 py-2 text-xs text-rose-600 dark:text-rose-400 hover:bg-rose-50 dark:hover:bg-rose-950/30 transition-colors text-left"
                                >
                                    <svg class="w-4 h-4" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.75 9V5.25A2.25 2.25 0 0013.5 3h-6a2.25 2.25 0 00-2.25 2.25v13.5A2.25 2.25 0 007.5 21h6a2.25 2.25 0 002.25-2.25V15M12 9l-3 3m0 0l3 3m-3-3h12.75" />
                                    </svg>
                                    <span>Cerrar Sesión</span>
                                </button>
                            </div>
                        </div>
                    {/if}
                </div>
            </div>
        </header>

        <!-- DRAWER MÓVIL DESPLEGABLE -->
        {#if mobileMenuOpen}
            <div class="md:hidden fixed inset-0 z-50 bg-slate-950/80 backdrop-blur-sm flex flex-col">
                <div class="bg-white dark:bg-[#151D2C] border-b border-slate-200 dark:border-[#26334D] p-4 flex items-center justify-between">
                    <BrandLogo collapsed={false} />
                    <button
                        type="button"
                        onclick={() => mobileMenuOpen = false}
                        class="p-2 rounded-xl bg-slate-100 dark:bg-[#0B0F17] text-slate-500 hover:text-slate-900 dark:hover:text-white"
                    >
                        ✕
                    </button>
                </div>
                <nav class="p-4 space-y-1 overflow-y-auto flex-1 bg-white dark:bg-[#151D2C]">
                    {#each navItems as item}
                        {@const active = isCurrent(item.href)}
                        <Link
                            href={item.href}
                            onclick={() => mobileMenuOpen = false}
                            class="flex items-center justify-between px-3.5 py-2.5 rounded-xl text-xs font-medium {active
                                ? 'bg-indigo-50 dark:bg-[#4F46E5]/15 text-[#4F46E5] dark:text-indigo-300 font-bold border border-indigo-200 dark:border-[#4F46E5]/30'
                                : 'text-slate-700 dark:text-slate-300 hover:bg-slate-50 dark:hover:bg-[#0B0F17]'}"
                        >
                            <span>{item.name}</span>
                            {#if item.badge}
                                <span class="text-[10px] px-1.5 py-0.2 rounded-full font-bold {item.badgeColor ?? 'bg-slate-200 text-slate-700 dark:bg-slate-700 dark:text-slate-300'}">
                                    {item.badge}
                                </span>
                            {/if}
                        </Link>
                    {/each}

                    <div class="pt-4 border-t border-slate-200 dark:border-[#26334D]">
                        <button
                            type="button"
                            onclick={logout}
                            class="w-full p-2.5 rounded-xl bg-rose-50 dark:bg-rose-950/40 border border-rose-200 dark:border-rose-500/30 text-rose-700 dark:text-rose-300 font-bold text-xs text-center"
                        >
                            Cerrar Sesión
                        </button>
                    </div>
                </nav>
            </div>
        {/if}

        <!-- CONTENEDOR PRINCIPAL: Fixed y Scrollable de Pantalla Completa sin max-w artificial -->
        <main class="flex-1 overflow-y-auto overflow-x-hidden w-full max-w-none p-3 sm:p-4 lg:p-5">
            <!-- CONTENIDO DE LAS VISTAS (Ancho completo) -->
            <div class="w-full max-w-none">
                {@render children?.()}
            </div>
        </main>
    </div>

    <!-- TOAST FLOTANTE DE NOTIFICACIONES FLASH (Sin layout shift) -->
    {#if (flash?.success || flash?.error || flash?.info) && !flashDismissed}
        <div
            class="fixed top-[72px] right-5 z-[80] flex flex-col gap-2 w-[calc(100vw-2.5rem)] max-w-sm pointer-events-none"
            role="status"
            aria-live="polite"
        >
            {#if flash?.info}
                <div
                    role="status"
                    onmouseenter={() => flashHovered = true}
                    onmouseleave={() => flashHovered = false}
                    class="pointer-events-auto shadow-xl rounded-xl border backdrop-blur-sm bg-white/95 dark:bg-[#151D2C]/95 border-amber-200 dark:border-amber-500/35 text-amber-900 dark:text-amber-200 px-3.5 py-3 flex items-start justify-between gap-2.5 text-xs transition-all"
                >
                    <div class="flex items-start gap-2.5 min-w-0">
                        <span class="w-5 h-5 mt-0.5 rounded-full bg-amber-500 text-white flex items-center justify-center font-bold text-[11px] shrink-0 shadow-xs">i</span>
                        <p class="font-semibold leading-snug break-words">{flash.info}</p>
                    </div>
                    <button
                        type="button"
                        onclick={() => { flashDismissed = true; flashHovered = false; }}
                        class="text-slate-400 hover:text-slate-700 dark:text-slate-400 dark:hover:text-white font-bold text-sm leading-none px-1 py-0.5 rounded-md transition-colors shrink-0 cursor-pointer"
                        aria-label="Cerrar notificación"
                    >
                        ×
                    </button>
                </div>
            {/if}
            {#if flash?.success}
                <div
                    role="status"
                    onmouseenter={() => flashHovered = true}
                    onmouseleave={() => flashHovered = false}
                    class="pointer-events-auto shadow-xl rounded-xl border backdrop-blur-sm bg-white/95 dark:bg-[#151D2C]/95 border-emerald-200 dark:border-emerald-500/35 text-emerald-900 dark:text-emerald-200 px-3.5 py-3 flex items-start justify-between gap-2.5 text-xs transition-all"
                >
                    <div class="flex items-start gap-2.5 min-w-0">
                        <span class="w-5 h-5 mt-0.5 rounded-full bg-emerald-500 text-white flex items-center justify-center font-bold text-[11px] shrink-0 shadow-xs">✓</span>
                        <div class="min-w-0 space-y-1.5">
                            <p class="font-semibold leading-snug break-words">{flash.success}</p>
                            {#if (flash?.trashed || String(flash.success).includes('Papelera de Reciclaje')) && (auth?.user?.role === 'owner' || auth?.user?.is_super_admin)}
                                <Link
                                    href="/trash"
                                    class="inline-flex items-center px-2.5 py-1 rounded-lg bg-emerald-600 hover:bg-emerald-700 text-white font-bold text-[11px] transition-colors whitespace-nowrap"
                                >
                                    Ir a la Papelera
                                </Link>
                            {/if}
                        </div>
                    </div>
                    <button
                        type="button"
                        onclick={() => { flashDismissed = true; flashHovered = false; }}
                        class="text-slate-400 hover:text-slate-700 dark:text-slate-400 dark:hover:text-white font-bold text-sm leading-none px-1 py-0.5 rounded-md transition-colors shrink-0 cursor-pointer"
                        aria-label="Cerrar notificación"
                    >
                        ×
                    </button>
                </div>
            {/if}
            {#if flash?.error}
                <div
                    role="alert"
                    onmouseenter={() => flashHovered = true}
                    onmouseleave={() => flashHovered = false}
                    class="pointer-events-auto shadow-xl rounded-xl border backdrop-blur-sm bg-white/95 dark:bg-[#151D2C]/95 border-rose-200 dark:border-rose-500/35 text-rose-900 dark:text-rose-200 px-3.5 py-3 flex items-start justify-between gap-2.5 text-xs transition-all"
                >
                    <div class="flex items-start gap-2.5 min-w-0">
                        <span class="w-5 h-5 mt-0.5 rounded-full bg-rose-500 text-white flex items-center justify-center font-bold text-[11px] shrink-0 shadow-xs">⚠</span>
                        <p class="font-semibold leading-snug break-words">{flash.error}</p>
                    </div>
                    <button
                        type="button"
                        onclick={() => { flashDismissed = true; flashHovered = false; }}
                        class="text-slate-400 hover:text-slate-700 dark:text-slate-400 dark:hover:text-white font-bold text-sm leading-none px-1 py-0.5 rounded-md transition-colors shrink-0 cursor-pointer"
                        aria-label="Cerrar notificación"
                    >
                        ×
                    </button>
                </div>
            {/if}
        </div>
    {/if}
</div>
