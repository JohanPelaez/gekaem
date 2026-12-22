<script>
    import { untrack } from 'svelte';
    import { router, Link, page } from '@inertiajs/svelte';
    import AppLayout from '../../Layouts/AppLayout.svelte';
    import AddonPurchaseModal from '../../Components/AddonPurchaseModal.svelte';
    import { csrfFetch } from '../../Utils/csrfFetch.js';

    let {
        profileUser = null,
        tenant = null,
        teamMembers = [],
        seatsInfo = null,
        canManageTenant = false,
        initialTab = 'profile',
        errors = {},
    } = $props();

    // Pestaña activa ('profile' | 'tenant' | 'team')
    let activeTab = $state('profile');

    $effect(() => {
        const tab = initialTab;
        untrack(() => {
            if (tab && (tab === 'profile' || (canManageTenant && ['tenant', 'team'].includes(tab)))) {
                activeTab = tab;
            }
        });
    });

    // Estados de procesamiento
    let profileProcessing = $state(false);
    let passwordProcessing = $state(false);
    let settingsProcessing = $state(false);
    let memberProcessing = $state(false);
    let showAddMemberModal = $state(false);
    let memberErrorMessage = $state('');
    let editMemberErrorMessage = $state('');

    // Control de cupos oficiales (Plan Básico / Pro + Adicionales)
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
    let ceoQuota = $derived(activePlanQuotas?.quotas?.ceo ?? { used: 0, base: 1, extra: 0, max: 1, can_add: false });
    let workerQuota = $derived(activePlanQuotas?.quotas?.worker ?? { used: 0, base: 0, extra: 0, max: 0, can_add: false });

    // Modal de Compra de Adicionales
    let addonModalOpen = $state(false);
    let addonModalType = $state('worker');
    let quotaSuccessToast = $state('');

    function openAddonModal(type) {
        addonModalType = type === 'ceo' ? 'ceo' : 'worker';
        addonModalOpen = true;
    }

    function handleAddonPurchased(data) {
        if (data?.planQuotas) {
            localPlanQuotas = data.planQuotas;
        }
        quotaSuccessToast = data?.message || '¡Adicional habilitado correctamente! Ya puedes continuar.';
        setTimeout(() => {
            quotaSuccessToast = '';
        }, 6000);
    }

    function roleHasQuota(role) {
        const isCeo = role === 'owner' || role === 'admin';
        return isCeo ? Boolean(ceoQuota.can_add) : Boolean(workerQuota.can_add);
    }

    function openAddMemberModal() {
        memberErrorMessage = '';
        // Preseleccionar un rol que tenga cupo si existe
        if (workerQuota.can_add) {
            memberForm.role = 'worker';
        } else if (ceoQuota.can_add) {
            memberForm.role = 'owner';
        } else {
            memberForm.role = 'worker';
        }
        showAddMemberModal = true;
    }

    function handleNewMemberRoleChange(e) {
        const selectedRole = e.target.value;
        memberForm.role = selectedRole;
        if (!roleHasQuota(selectedRole)) {
            openAddonModal(selectedRole === 'owner' ? 'ceo' : 'worker');
        }
    }

    // Estado y modal para editar miembro del equipo
    let showEditMemberModal = $state(false);
    let editingMember = $state(null);
    let editMemberProcessing = $state(false);
    let editMemberForm = $state({
        name: '',
        email: '',
        role: 'worker',
        password: '',
    });

    // Formulario de Perfil de Usuario
    let profileForm = $state({
        name: '',
        email: '',
    });

    let prevProfileUserId = null;
    $effect(() => {
        const curId = profileUser?.id ?? null;
        if (curId && curId !== prevProfileUserId) {
            prevProfileUserId = curId;
            untrack(() => {
                profileForm.name = profileUser.name ?? '';
                profileForm.email = profileUser.email ?? '';
            });
        }
    });

    // Formulario de Cambio de Contraseña
    let passwordForm = $state({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    // Formulario de Parámetros del Taller
    let settingsForm = $state({
        name: '',
        daily_hours: 8,
        default_buffer_percent: 20,
        parallel_workers: 1,
        workdays: [1, 2, 3, 4, 5, 6],
        currency: 'COP',
    });

    // Formulario de Datos de Remitente para Guías de Envío
    let senderForm = $state({
        shipping_header: '',
        name: '',
        tax_id: '',
        phone: '',
        email: '',
        address: '',
        city: '',
        department: '',
    });
    let senderProcessing = $state(false);
    let senderFeedback = $state({ type: '', message: '' });

    // Estado de Identidad Visual y Logo de la Empresa
    let selectedLogoFile = $state(null);
    let logoPreviewUrl = $state(null);
    let logoUploading = $state(false);
    let logoDeleting = $state(false);
    let logoDragActive = $state(false);
    let showDeleteLogoModal = $state(false);
    let logoFeedback = $state({ type: '', message: '' });
    let logoInputEl = $state(null);
    let localLogoUrl = $state(undefined);

    let savedLogoUrl = $derived(
        localLogoUrl !== undefined
            ? localLogoUrl
            : (tenant?.logo_url ?? page.props.auth?.tenant?.logo_url ?? null)
    );
    let displayLogoUrl = $derived(logoPreviewUrl || savedLogoUrl);
    let tenantInitials = $derived.by(() => {
        const raw = String(settingsForm.name || tenant?.name || page.props.auth?.tenant?.name || 'GP').trim();
        const parts = raw.split(/\s+/).filter(Boolean);
        if (parts.length >= 2) {
            return (parts[0][0] + parts[1][0]).toUpperCase();
        }
        return raw.slice(0, 2).toUpperCase() || 'GP';
    });

    $effect(() => {
        return () => {
            if (logoPreviewUrl && typeof URL !== 'undefined') {
                URL.revokeObjectURL(logoPreviewUrl);
            }
        };
    });

    function clearSelectedLogo() {
        if (logoPreviewUrl && typeof URL !== 'undefined') {
            URL.revokeObjectURL(logoPreviewUrl);
        }
        logoPreviewUrl = null;
        selectedLogoFile = null;
        if (logoInputEl) {
            logoInputEl.value = '';
        }
    }

    function validateAndSelectLogo(file) {
        logoFeedback = { type: '', message: '' };
        if (!file) return;

        const allowedTypes = ['image/png', 'image/jpeg', 'image/webp'];
        const allowedExt = /\.(png|jpe?g|webp)$/i;
        if (!allowedTypes.includes(file.type) && !allowedExt.test(file.name)) {
            logoFeedback = {
                type: 'error',
                message: 'Formato no válido. Selecciona una imagen PNG, JPG, JPEG o WebP.',
            };
            return;
        }

        const maxBytes = 2 * 1024 * 1024;
        if (file.size > maxBytes) {
            logoFeedback = {
                type: 'error',
                message: 'El archivo supera el tamaño máximo permitido de 2 MB.',
            };
            return;
        }

        if (logoPreviewUrl && typeof URL !== 'undefined') {
            URL.revokeObjectURL(logoPreviewUrl);
        }
        selectedLogoFile = file;
        logoPreviewUrl = URL.createObjectURL(file);
    }

    function handleLogoInputChange(e) {
        const file = e.target?.files?.[0] ?? null;
        validateAndSelectLogo(file);
    }

    function handleLogoDragOver(e) {
        e.preventDefault();
        logoDragActive = true;
    }

    function handleLogoDragLeave(e) {
        e.preventDefault();
        logoDragActive = false;
    }

    function handleLogoDrop(e) {
        e.preventDefault();
        logoDragActive = false;
        const file = e.dataTransfer?.files?.[0] ?? null;
        validateAndSelectLogo(file);
    }

    async function submitCompanyLogo() {
        if (!selectedLogoFile || logoUploading) return;
        logoFeedback = { type: '', message: '' };
        logoUploading = true;

        try {
            const formData = new FormData();
            formData.append('logo', selectedLogoFile);

            const res = await csrfFetch('/settings/company/logo', {
                method: 'POST',
                body: formData,
            });
            const data = await res.json().catch(() => ({}));

            if (!res.ok) {
                if (data.errors && typeof data.errors === 'object') {
                    const firstErr = Object.values(data.errors)[0];
                    logoFeedback = {
                        type: 'error',
                        message: Array.isArray(firstErr) ? firstErr[0] : String(firstErr),
                    };
                } else {
                    logoFeedback = {
                        type: 'error',
                        message: data.message || 'No se pudo subir el logo de la empresa.',
                    };
                }
                return;
            }

            localLogoUrl = data.logo_url ?? null;
            clearSelectedLogo();
            logoFeedback = {
                type: 'success',
                message: data.message || 'Logo de la empresa actualizado correctamente.',
            };

            router.reload({
                only: ['auth', 'tenant', 'senderProfile'],
                preserveScroll: true,
                onSuccess: () => {
                    localLogoUrl = undefined;
                },
            });
        } catch (err) {
            logoFeedback = {
                type: 'error',
                message: err?.message || 'Error de conexión al subir el logo.',
            };
        } finally {
            logoUploading = false;
        }
    }

    async function confirmDeleteCompanyLogo() {
        if (logoDeleting) return;
        logoFeedback = { type: '', message: '' };
        logoDeleting = true;

        try {
            const res = await csrfFetch('/settings/company/logo', {
                method: 'DELETE',
            });
            const data = await res.json().catch(() => ({}));

            if (!res.ok) {
                logoFeedback = {
                    type: 'error',
                    message: data.message || 'No se pudo eliminar el logo.',
                };
                showDeleteLogoModal = false;
                return;
            }

            localLogoUrl = null;
            clearSelectedLogo();
            showDeleteLogoModal = false;
            logoFeedback = {
                type: 'success',
                message: data.message || 'Logo eliminado correctamente.',
            };

            router.reload({
                only: ['auth', 'tenant', 'senderProfile'],
                preserveScroll: true,
                onSuccess: () => {
                    localLogoUrl = undefined;
                },
            });
        } catch (err) {
            logoFeedback = {
                type: 'error',
                message: err?.message || 'Error de conexión al eliminar el logo.',
            };
            showDeleteLogoModal = false;
        } finally {
            logoDeleting = false;
        }
    }

    let prevTenantId = null;
    $effect(() => {
        const curTId = tenant?.id ?? null;
        if (curTId && curTId !== prevTenantId) {
            prevTenantId = curTId;
            untrack(() => {
                settingsForm.name = tenant.name ?? '';
                settingsForm.daily_hours = tenant.daily_hours ?? 8;
                settingsForm.default_buffer_percent = tenant.default_buffer_percent ?? 20;
                settingsForm.parallel_workers = tenant.settings?.parallel_workers ?? 1;
                settingsForm.workdays = tenant.settings?.workdays ?? [1, 2, 3, 4, 5, 6];
                settingsForm.currency = tenant.settings?.currency ?? 'COP';

                senderForm.shipping_header = tenant.shipping_header ?? '';
                senderForm.name = tenant.name ?? '';
                senderForm.tax_id = tenant.tax_id ?? '';
                senderForm.phone = tenant.phone ?? '';
                senderForm.email = tenant.email ?? '';
                senderForm.address = tenant.address ?? '';
                senderForm.city = tenant.city ?? '';
                senderForm.department = tenant.department ?? '';
            });
        }
    });

    // Formulario de Nuevo Miembro del Equipo
    let memberForm = $state({
        name: '',
        email: '',
        password: '',
        role: 'worker',
    });

    // Cálculo reactivo de minutos productivos mediante Rune $derived
    let productiveMinutesDerived = $derived(
        Math.round(Number(settingsForm.daily_hours || 0) * 60),
    );

    const weekDays = [
        { id: 1, label: 'Lun', name: 'Lunes' },
        { id: 2, label: 'Mar', name: 'Martes' },
        { id: 3, label: 'Mié', name: 'Miércoles' },
        { id: 4, label: 'Jue', name: 'Jueves' },
        { id: 5, label: 'Vie', name: 'Viernes' },
        { id: 6, label: 'Sáb', name: 'Sábado' },
        { id: 7, label: 'Dom', name: 'Domingo' },
    ];

    function toggleWorkday(dayId) {
        if (settingsForm.workdays.includes(dayId)) {
            settingsForm.workdays = settingsForm.workdays.filter((d) => d !== dayId);
        } else {
            settingsForm.workdays = [...settingsForm.workdays, dayId].sort();
        }
    }

    function submitProfile(e) {
        e.preventDefault();
        profileProcessing = true;
        router.patch('/profile', profileForm, {
            preserveScroll: true,
            onStart: () => { profileProcessing = true; },
            onFinish: () => { profileProcessing = false; },
        });
    }

    function submitPassword(e) {
        e.preventDefault();
        passwordProcessing = true;
        router.put('/profile/password', passwordForm, {
            preserveScroll: true,
            onStart: () => { passwordProcessing = true; },
            onFinish: () => { passwordProcessing = false; },
            onSuccess: () => {
                passwordForm.current_password = '';
                passwordForm.password = '';
                passwordForm.password_confirmation = '';
            },
        });
    }

    function submitSettings(e) {
        e.preventDefault();
        settingsProcessing = true;
        router.patch('/settings/tenant', settingsForm, {
            preserveScroll: true,
            onStart: () => { settingsProcessing = true; },
            onFinish: () => { settingsProcessing = false; },
        });
    }

    async function submitSenderProfile(e) {
        e.preventDefault();
        senderFeedback = { type: '', message: '' };
        senderProcessing = true;
        try {
            const res = await csrfFetch('/settings/sender-profile', {
                method: 'PUT',
                body: JSON.stringify(senderForm),
            });
            const data = await res.json().catch(() => ({}));
            if (!res.ok) {
                if (data.errors && typeof data.errors === 'object') {
                    const firstErr = Object.values(data.errors)[0];
                    senderFeedback = {
                        type: 'error',
                        message: Array.isArray(firstErr) ? firstErr[0] : String(firstErr),
                    };
                } else {
                    senderFeedback = {
                        type: 'error',
                        message: data.message || 'No se pudieron guardar los datos del remitente.',
                    };
                }
                return;
            }
            if (data.senderProfile?.name) {
                settingsForm.name = data.senderProfile.name;
            }
            senderFeedback = {
                type: 'success',
                message: data.message || 'Datos de remitente actualizados correctamente.',
            };
            setTimeout(() => {
                if (senderFeedback.type === 'success') {
                    senderFeedback = { type: '', message: '' };
                }
            }, 5000);
        } catch (err) {
            senderFeedback = {
                type: 'error',
                message: err?.message || 'Error de conexión al guardar datos del remitente.',
            };
        } finally {
            senderProcessing = false;
        }
    }

    async function submitMember(e) {
        e.preventDefault();
        memberErrorMessage = '';

        if (!roleHasQuota(memberForm.role)) {
            openAddonModal(memberForm.role === 'owner' ? 'ceo' : 'worker');
            return;
        }

        memberProcessing = true;
        try {
            const res = await csrfFetch('/settings/members', {
                method: 'POST',
                body: JSON.stringify(memberForm),
            });
            const data = await res.json().catch(() => ({}));

            if (!res.ok) {
                if (data.limit_reached) {
                    openAddonModal(data.addon_type || (memberForm.role === 'owner' ? 'ceo' : 'worker'));
                    return;
                }
                if (data.errors && typeof data.errors === 'object') {
                    const firstErr = Object.values(data.errors)[0];
                    memberErrorMessage = Array.isArray(firstErr) ? firstErr[0] : String(firstErr);
                } else {
                    memberErrorMessage = data.message || 'No se pudo registrar el miembro.';
                }
                return;
            }

            if (data.planQuotas) {
                localPlanQuotas = data.planQuotas;
            }
            showAddMemberModal = false;
            memberForm.name = '';
            memberForm.email = '';
            memberForm.password = '';
            memberForm.role = 'worker';
            router.reload({ preserveScroll: true });
        } catch (err) {
            memberErrorMessage = err?.message || 'Error de conexión al registrar el miembro.';
        } finally {
            memberProcessing = false;
        }
    }

    function upgradeAndAddMember() {
        memberProcessing = true;
        router.post('/settings/billing/upgrade', memberForm, {
            preserveScroll: true,
            onStart: () => { memberProcessing = true; },
            onFinish: () => { memberProcessing = false; },
            onSuccess: () => {
                showAddMemberModal = false;
                memberForm.name = '';
                memberForm.email = '';
                memberForm.password = '';
                memberForm.role = 'worker';
            },
        });
    }

    function formatCurrency(amount) {
        return new Intl.NumberFormat('es-CO', {
            style: 'currency',
            currency: 'COP',
            maximumFractionDigits: 0,
        }).format(amount ?? 0);
    }

    function openEditMember(member) {
        editingMember = member;
        editMemberForm.name = member.name ?? '';
        editMemberForm.email = member.email ?? '';
        editMemberForm.role = member.pivot?.role ?? 'worker';
        editMemberForm.password = '';
        editMemberErrorMessage = '';
        showEditMemberModal = true;
    }

    async function submitEditMember(e) {
        e.preventDefault();
        if (!editingMember) return;
        editMemberErrorMessage = '';

        const prevRole = editingMember.pivot?.role ?? 'worker';
        const prevIsCeo = prevRole === 'owner' || prevRole === 'admin';
        const nextIsCeo = editMemberForm.role === 'owner' || editMemberForm.role === 'admin';

        if (prevIsCeo !== nextIsCeo && !roleHasQuota(editMemberForm.role)) {
            openAddonModal(nextIsCeo ? 'ceo' : 'worker');
            return;
        }

        editMemberProcessing = true;
        try {
            const res = await csrfFetch(`/settings/members/${editingMember.id}`, {
                method: 'PUT',
                body: JSON.stringify(editMemberForm),
            });
            const data = await res.json().catch(() => ({}));

            if (!res.ok) {
                if (data.limit_reached) {
                    openAddonModal(data.addon_type || (nextIsCeo ? 'ceo' : 'worker'));
                    return;
                }
                if (data.errors && typeof data.errors === 'object') {
                    const firstErr = Object.values(data.errors)[0];
                    editMemberErrorMessage = Array.isArray(firstErr) ? firstErr[0] : String(firstErr);
                } else {
                    editMemberErrorMessage = data.message || 'No se pudo actualizar el miembro.';
                }
                return;
            }

            if (data.planQuotas) {
                localPlanQuotas = data.planQuotas;
            }
            showEditMemberModal = false;
            editingMember = null;
            router.reload({ preserveScroll: true });
        } catch (err) {
            editMemberErrorMessage = err?.message || 'Error de conexión al actualizar el miembro.';
        } finally {
            editMemberProcessing = false;
        }
    }

    function removeMember(member) {
        if (confirm(`¿Remover a "${member.name}" de este taller?`)) {
            router.delete(`/settings/members/${member.id}`, {
                preserveScroll: true,
            });
        }
    }
</script>

<AppLayout title="Ajustes y Perfil">
    <div class="space-y-4 w-full max-w-none">
        <!-- ENCABEZADO -->
        <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3">
            <div>
                <h1 class="text-xl sm:text-2xl font-bold tracking-tight text-slate-900 dark:text-white">Ajustes y Configuración</h1>
                <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                    Administra tu perfil personal, la capacidad operativa del taller y los colaboradores del equipo.
                </p>
            </div>

            <!-- SELECTOR DE PESTAÑAS -->
            <div class="flex items-center gap-1 p-1 bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-xl self-start sm:self-auto overflow-x-auto shadow-sm">
                <button
                    type="button"
                    onclick={() => activeTab = 'profile'}
                    class="px-3 py-1.5 rounded-lg text-xs font-semibold transition-all flex items-center gap-1.5 {activeTab === 'profile' ? 'bg-[#4F46E5] text-white shadow-sm' : 'text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800'}"
                >
                    <span>👤</span>
                    <span>Mi Perfil</span>
                </button>

                {#if canManageTenant}
                    <button
                        type="button"
                        onclick={() => activeTab = 'tenant'}
                        class="px-3 py-1.5 rounded-lg text-xs font-semibold transition-all flex items-center gap-1.5 {activeTab === 'tenant' ? 'bg-[#4F46E5] text-white shadow-sm' : 'text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800'}"
                    >
                        <span>⚙️</span>
                        <span>Configuración del Taller</span>
                    </button>

                    <button
                        type="button"
                        onclick={() => activeTab = 'team'}
                        class="px-3 py-1.5 rounded-lg text-xs font-semibold transition-all flex items-center gap-1.5 {activeTab === 'team' ? 'bg-[#4F46E5] text-white shadow-sm' : 'text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800'}"
                    >
                        <span>👥</span>
                        <span>Equipo de Trabajo</span>
                        {#if teamMembers.length > 0}
                            <span class="px-1.5 py-0.2 rounded-full text-[10px] font-bold {activeTab === 'team' ? 'bg-indigo-900 text-indigo-100' : 'bg-slate-200 dark:bg-slate-800 text-slate-700 dark:text-slate-300'}">
                                {teamMembers.length}
                            </span>
                        {/if}
                    </button>

                    <Link
                        href="/settings/billing"
                        class="px-3 py-1.5 rounded-lg text-xs font-semibold text-slate-600 dark:text-slate-400 hover:text-slate-900 dark:hover:text-slate-200 hover:bg-slate-100 dark:hover:bg-slate-800 transition-all flex items-center gap-1.5"
                    >
                        <span>💳</span>
                        <span>Suscripción</span>
                    </Link>
                {/if}
            </div>
        </div>


        <!-- CONTENIDO DE LAS PESTAÑAS -->
        {#if activeTab === 'profile'}
            <!-- PESTAÑA 1: MI PERFIL (VISIBLE PARA TODOS) -->
            <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
                <!-- FORMULARIO 1: DATOS PERSONALES -->
                <div class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-3xl p-6 shadow-sm space-y-5 text-slate-900 dark:text-slate-100">
                    <div class="border-b border-slate-100 dark:border-[#26334D] pb-3 flex items-center justify-between">
                        <div>
                            <h2 class="text-base font-bold text-slate-900 dark:text-white flex items-center gap-2">
                                <span>👤</span> Información Personal
                            </h2>
                            <p class="text-xs text-slate-500 dark:text-slate-400">Actualiza tu nombre y correo electrónico de acceso.</p>
                        </div>
                        <span class="px-2.5 py-0.5 rounded-full text-[10px] font-bold uppercase tracking-wider border {profileUser?.role === 'owner' ? 'bg-emerald-50 dark:bg-emerald-500/20 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-500/30' : profileUser?.is_super_admin ? 'bg-purple-50 dark:bg-purple-500/20 text-purple-700 dark:text-purple-300 border-purple-200 dark:border-purple-500/30' : 'bg-sky-50 dark:bg-sky-500/20 text-sky-700 dark:text-sky-300 border-sky-200 dark:border-sky-500/30'}">
                            Rol: {profileUser?.role === 'owner' ? 'Dueño' : profileUser?.is_super_admin ? 'SuperAdmin' : 'Trabajador'}
                        </span>
                    </div>

                    <form onsubmit={submitProfile} class="space-y-4 text-xs">
                        <div>
                            <label for="prof-name" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Nombre Completo *</label>
                            <input
                                id="prof-name"
                                type="text"
                                bind:value={profileForm.name}
                                required
                                class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-slate-900 dark:text-white text-xs focus:outline-none focus:border-[#4F46E5]"
                            />
                            {#if errors.name}
                                <p class="text-[11px] text-rose-500 mt-1">{errors.name}</p>
                            {/if}
                        </div>

                        <div>
                            <label for="prof-email" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Correo Electrónico *</label>
                            <input
                                id="prof-email"
                                type="email"
                                bind:value={profileForm.email}
                                required
                                class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-slate-900 dark:text-white text-xs focus:outline-none focus:border-[#4F46E5]"
                            />
                            {#if errors.email}
                                <p class="text-[11px] text-rose-500 mt-1">{errors.email}</p>
                            {/if}
                        </div>

                        <div class="pt-2 flex justify-end">
                            <button
                                type="submit"
                                disabled={profileProcessing}
                                class="px-5 py-2.5 rounded-xl bg-[#4F46E5] hover:bg-[#4338CA] text-white font-semibold text-xs shadow-sm transition-all disabled:opacity-50"
                            >
                                {profileProcessing ? 'Guardando...' : 'Actualizar Información'}
                            </button>
                        </div>
                    </form>
                </div>

                <!-- FORMULARIO 2: CAMBIO DE CONTRASEÑA -->
                <div class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-3xl p-6 shadow-sm space-y-5 text-slate-900 dark:text-slate-100">
                    <div class="border-b border-slate-100 dark:border-[#26334D] pb-3">
                        <h2 class="text-base font-bold text-slate-900 dark:text-white flex items-center gap-2">
                            <span>🔒</span> Seguridad y Contraseña
                        </h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400">Garantiza la seguridad de tu cuenta actualizando tu contraseña periódicamente.</p>
                    </div>

                    <form onsubmit={submitPassword} class="space-y-4 text-xs">
                        <div>
                            <label for="pwd-curr" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Contraseña Actual *</label>
                            <input
                                id="pwd-curr"
                                type="password"
                                bind:value={passwordForm.current_password}
                                required
                                placeholder="••••••••"
                                class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-slate-900 dark:text-white text-xs focus:outline-none focus:border-[#4F46E5]"
                            />
                            {#if errors.current_password}
                                <p class="text-[11px] text-rose-500 mt-1">{errors.current_password}</p>
                            {/if}
                        </div>

                        <div>
                            <label for="pwd-new" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Nueva Contraseña (mínimo 8 caracteres) *</label>
                            <input
                                id="pwd-new"
                                type="password"
                                bind:value={passwordForm.password}
                                required
                                minlength="8"
                                placeholder="••••••••"
                                class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-slate-900 dark:text-white text-xs focus:outline-none focus:border-[#4F46E5]"
                            />
                            {#if errors.password}
                                <p class="text-[11px] text-rose-500 mt-1">{errors.password}</p>
                            {/if}
                        </div>

                        <div>
                            <label for="pwd-conf" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Confirmar Nueva Contraseña *</label>
                            <input
                                id="pwd-conf"
                                type="password"
                                bind:value={passwordForm.password_confirmation}
                                required
                                minlength="8"
                                placeholder="••••••••"
                                class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-slate-900 dark:text-white text-xs focus:outline-none focus:border-[#4F46E5]"
                            />
                        </div>

                        <div class="pt-2 flex justify-end">
                            <button
                                type="submit"
                                disabled={passwordProcessing}
                                class="px-5 py-2.5 rounded-xl bg-slate-100 hover:bg-slate-200 text-[#4F46E5] dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-indigo-300 border border-slate-200 dark:border-[#26334D] font-semibold text-xs transition-all disabled:opacity-50"
                            >
                                {passwordProcessing ? 'Cambiando...' : 'Cambiar Contraseña'}
                            </button>
                        </div>
                    </form>
                </div>
            </div>

        {:else if activeTab === 'tenant' && canManageTenant}
            <!-- PESTAÑA 2: CONFIGURACIÓN DEL TALLER (SOLO DUEÑO Y ADMIN) -->
            <!-- BLOQUE: IDENTIDAD VISUAL Y LOGO DE LA EMPRESA -->
            <div class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-3xl p-6 shadow-sm space-y-5 text-slate-900 dark:text-slate-100">
                <div class="border-b border-slate-100 dark:border-[#26334D] pb-3 flex flex-col sm:flex-row sm:items-center justify-between gap-2">
                    <div>
                        <h2 class="text-base font-bold text-slate-900 dark:text-white flex items-center gap-2">
                            <span>🎨</span> Identidad Visual y Logo de la Empresa
                        </h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            Tu logo se reutilizará en guías de envío, documentos, comprobantes y reportes generados por gipPyme.
                        </p>
                    </div>
                    {#if savedLogoUrl}
                        <span class="inline-flex items-center gap-1.5 px-2.5 py-1 rounded-full text-[10px] font-bold uppercase tracking-wider bg-emerald-50 dark:bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 border border-emerald-200 dark:border-emerald-500/30 self-start sm:self-auto">
                            <span class="w-1.5 h-1.5 rounded-full bg-emerald-500"></span>
                            Logo Activo
                        </span>
                    {/if}
                </div>

                {#if logoFeedback.message}
                    <div
                        class="p-3 rounded-xl text-xs font-semibold border {logoFeedback.type === 'success'
                            ? 'bg-emerald-500/10 border-emerald-500/30 text-emerald-700 dark:text-emerald-300'
                            : 'bg-rose-500/10 border-rose-500/30 text-rose-700 dark:text-rose-300'}"
                    >
                        {logoFeedback.type === 'success' ? '✓ ' : '⚠ '}{logoFeedback.message}
                    </div>
                {/if}

                <!-- Vista Previa Dual (Fondo Claro vs Fondo Oscuro) -->
                {#if displayLogoUrl}
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div class="rounded-2xl bg-white border border-slate-200 p-4 flex flex-col items-center justify-center gap-2.5 min-h-[132px]">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-500">
                                Vista en Documentos / PDF (Fondo Blanco)
                            </span>
                            <div class="h-20 w-full flex items-center justify-center">
                                <img
                                    src={displayLogoUrl}
                                    alt="Vista previa de logo en fondo blanco"
                                    class="max-h-20 max-w-full object-contain"
                                />
                            </div>
                        </div>

                        <div class="rounded-2xl bg-slate-900 border border-slate-700 p-4 flex flex-col items-center justify-center gap-2.5 min-h-[132px]">
                            <span class="text-[10px] font-bold uppercase tracking-wider text-slate-400">
                                Vista en Fondo Oscuro
                            </span>
                            <div class="h-20 w-full flex items-center justify-center">
                                <img
                                    src={displayLogoUrl}
                                    alt="Vista previa de logo en fondo oscuro"
                                    class="max-h-20 max-w-full object-contain"
                                />
                            </div>
                        </div>
                    </div>
                {:else}
                    <div class="rounded-2xl bg-slate-50 dark:bg-[#0B0F17] border border-dashed border-slate-300 dark:border-[#26334D] p-5 flex flex-col sm:flex-row items-center gap-4">
                        <div class="w-14 h-14 rounded-2xl bg-gradient-to-tr from-[#4F46E5] to-[#06B6D4] flex items-center justify-center font-extrabold text-lg text-white shadow-sm shrink-0">
                            {tenantInitials}
                        </div>
                        <div class="text-center sm:text-left">
                            <p class="text-xs font-bold text-slate-800 dark:text-slate-100">
                                {settingsForm.name || tenant?.name || 'Tu Taller'}
                            </p>
                            <p class="text-xs text-slate-500 dark:text-slate-400 mt-0.5">
                                Sin logo configurado — se usará el nombre del taller en tus documentos
                            </p>
                        </div>
                    </div>
                {/if}

                <!-- Selector / Zona Drag & Drop -->
                <div class="space-y-2 text-xs">
                    <label for="company-logo-input" class="block font-semibold text-slate-700 dark:text-slate-300">
                        Archivo de Logo (PNG transparente recomendado, JPG o WebP · Máx. 2 MB)
                    </label>

                    <div
                        role="region"
                        aria-label="Zona para arrastrar y soltar el logo"
                        ondragover={handleLogoDragOver}
                        ondragleave={handleLogoDragLeave}
                        ondrop={handleLogoDrop}
                        class="relative rounded-2xl border-2 border-dashed p-5 transition-all text-center {logoDragActive
                            ? 'border-[#4F46E5] bg-indigo-50/70 dark:bg-[#4F46E5]/10'
                            : 'border-slate-300 dark:border-[#26334D] bg-slate-50/70 dark:bg-[#0B0F17] hover:border-[#4F46E5]/60'}"
                    >
                        <input
                            id="company-logo-input"
                            bind:this={logoInputEl}
                            type="file"
                            accept="image/png,image/jpeg,image/webp,.png,.jpg,.jpeg,.webp"
                            onchange={handleLogoInputChange}
                            class="block w-full text-xs text-slate-600 dark:text-slate-300 file:mr-3 file:py-2 file:px-4 file:rounded-xl file:border-0 file:text-xs file:font-semibold file:bg-[#4F46E5]/10 file:text-[#4F46E5] dark:file:bg-[#4F46E5]/20 dark:file:text-indigo-300 hover:file:bg-[#4F46E5]/20 cursor-pointer"
                        />
                        <p class="text-[11px] text-slate-500 dark:text-slate-400 mt-2">
                            Haz clic para elegir una imagen o arrastra y suelta el archivo aquí. Se optimizará automáticamente hasta 600 px conservando transparencia.
                        </p>

                        {#if selectedLogoFile}
                            <div class="mt-3 inline-flex items-center gap-2 px-3 py-1.5 rounded-xl bg-indigo-50 dark:bg-[#4F46E5]/15 border border-indigo-200 dark:border-[#4F46E5]/30 text-indigo-800 dark:text-indigo-200 text-[11px] font-semibold">
                                <span>📎 {selectedLogoFile.name}</span>
                                <span class="text-slate-500 dark:text-slate-400">({Math.max(1, Math.round(selectedLogoFile.size / 1024))} KB)</span>
                                <button
                                    type="button"
                                    onclick={clearSelectedLogo}
                                    class="ml-1 text-slate-500 hover:text-rose-600 dark:hover:text-rose-400 font-bold cursor-pointer"
                                    aria-label="Quitar archivo seleccionado"
                                >
                                    ×
                                </button>
                            </div>
                        {/if}
                    </div>
                </div>

                <!-- Botones de Acción -->
                <div class="pt-3 border-t border-slate-100 dark:border-[#26334D] flex flex-wrap items-center justify-between gap-3">
                    <div>
                        {#if savedLogoUrl}
                            <button
                                type="button"
                                onclick={() => { logoFeedback = { type: '', message: '' }; showDeleteLogoModal = true; }}
                                disabled={logoUploading || logoDeleting}
                                class="px-4 py-2 rounded-xl bg-rose-50 hover:bg-rose-100 text-rose-700 dark:bg-rose-950/30 dark:hover:bg-rose-950/50 dark:text-rose-300 border border-rose-200 dark:border-rose-500/30 font-semibold text-xs transition-all disabled:opacity-50 cursor-pointer"
                            >
                                Eliminar Logo
                            </button>
                        {/if}
                    </div>

                    <button
                        type="button"
                        onclick={submitCompanyLogo}
                        disabled={!selectedLogoFile || logoUploading || logoDeleting}
                        class="px-6 py-2.5 rounded-xl bg-[#4F46E5] hover:bg-[#4338CA] text-white font-semibold text-xs shadow-sm transition-all disabled:opacity-50 cursor-pointer"
                    >
                        {logoUploading ? 'Subiendo y optimizando...' : 'Guardar Logo'}
                    </button>
                </div>
            </div>

            <div class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-3xl p-6 shadow-sm space-y-6 text-slate-900 dark:text-slate-100">
                <div class="border-b border-slate-100 dark:border-[#26334D] pb-3">
                    <h2 class="text-base font-bold text-slate-900 dark:text-white flex items-center gap-2">
                        <span>⚙️</span> Parámetros Productivos del Taller
                    </h2>
                    <p class="text-xs text-slate-500 dark:text-slate-400">
                        Estos valores alimentan el motor MRP ligero, el cálculo de fechas de entrega y el control de holgura.
                    </p>
                </div>

                <form onsubmit={submitSettings} class="space-y-5 text-xs">
                    <div>
                        <label for="t-name" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Nombre Comercial del Taller *</label>
                        <input
                            id="t-name"
                            type="text"
                            bind:value={settingsForm.name}
                            required
                            class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-slate-900 dark:text-white text-xs focus:outline-none focus:border-[#4F46E5] font-medium"
                        />
                        {#if errors.name}
                            <p class="text-[11px] text-rose-500 mt-1">{errors.name}</p>
                        {/if}
                    </div>

                    <!-- Jornada Productiva en Horas y Minutos calculados dinámicamente -->
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 p-5 bg-slate-50 dark:bg-[#0B0F17] rounded-2xl border border-slate-200 dark:border-[#26334D]">
                        <div>
                            <label for="t-hours" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Jornada Laboral Diaria (en Horas) *
                            </label>
                            <div class="flex items-center gap-2.5">
                                <input
                                    id="t-hours"
                                    type="number"
                                    step="0.5"
                                    min="1"
                                    max="24"
                                    bind:value={settingsForm.daily_hours}
                                    required
                                    class="w-32 bg-white dark:bg-[#151D2C] border border-slate-300 dark:border-slate-700 rounded-xl px-3.5 py-2 text-slate-900 dark:text-white font-mono font-bold text-sm focus:outline-none focus:border-[#4F46E5]"
                                />
                                <span class="text-slate-500 dark:text-slate-400 font-medium">horas / día</span>
                            </div>
                            <span class="text-[10px] text-slate-400 dark:text-slate-500 mt-1.5 block">
                                Tiempo efectivo de trabajo productivo diario por turno.
                            </span>
                        </div>

                        <div class="flex flex-col justify-center">
                            <span class="block font-semibold text-slate-500 dark:text-slate-400 mb-1 text-[11px]">Equivalente en Minutos Productivos:</span>
                            <div class="text-2xl font-mono font-black text-amber-500 dark:text-amber-300 flex items-center gap-2">
                                <span>⏱</span>
                                <span>{productiveMinutesDerived} min</span>
                            </div>
                            <span class="text-[10px] text-slate-400 dark:text-slate-500 mt-1 block">
                                Se almacena como <code class="text-slate-600 dark:text-slate-400">daily_productive_minutes</code> para la predicción de pedidos.
                            </span>
                        </div>
                    </div>

                    <!-- Holgura, Trabajadores Paralelos y Moneda -->
                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <label for="t-buffer" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Holgura por Defecto (%) *</label>
                            <input
                                id="t-buffer"
                                type="number"
                                min="0"
                                max="100"
                                bind:value={settingsForm.default_buffer_percent}
                                required
                                class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-emerald-600 dark:text-emerald-400 font-mono font-bold text-xs focus:outline-none focus:border-[#4F46E5]"
                            />
                            <span class="text-[10px] text-slate-400 dark:text-slate-500 mt-1 block">Margen de holgura para imprevistos (0 a 100%)</span>
                            {#if errors.default_buffer_percent}
                                <p class="text-[11px] text-rose-500 mt-1">{errors.default_buffer_percent}</p>
                            {/if}
                        </div>

                        <div>
                            <label for="t-workers" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Operarios Simultáneos (Capacidad)</label>
                            <input
                                id="t-workers"
                                type="number"
                                min="1"
                                max="50"
                                bind:value={settingsForm.parallel_workers}
                                class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-slate-900 dark:text-white font-mono font-bold text-xs focus:outline-none focus:border-[#4F46E5]"
                            />
                            <span class="text-[10px] text-slate-400 dark:text-slate-500 mt-1 block">Estaciones o personas trabajando a la vez</span>
                            {#if errors.parallel_workers}
                                <p class="text-[11px] text-rose-500 mt-1">{errors.parallel_workers}</p>
                            {/if}
                        </div>

                        <div>
                            <label for="t-curr" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Moneda del Taller</label>
                            <select
                                id="t-curr"
                                bind:value={settingsForm.currency}
                                class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-slate-900 dark:text-white text-xs focus:outline-none focus:border-[#4F46E5]"
                            >
                                <option value="COP">COP ($ Pesos Colombianos)</option>
                                <option value="USD">USD ($ Dólares Americanos)</option>
                                <option value="MXN">MXN ($ Pesos Mexicanos)</option>
                                <option value="EUR">EUR (€ Euros)</option>
                            </select>
                        </div>
                    </div>

                    <!-- Días Laborales de la Semana -->
                    <div>
                        <span class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">Días Laborales de la Semana</span>
                        <div class="flex flex-wrap gap-2">
                            {#each weekDays as day}
                                {@const isChecked = settingsForm.workdays.includes(day.id)}
                                <button
                                    type="button"
                                    onclick={() => toggleWorkday(day.id)}
                                    class="px-3.5 py-2 rounded-xl text-xs font-semibold border transition-all flex items-center gap-1.5 {isChecked ? 'bg-[#4F46E5] text-white border-[#4F46E5] shadow-sm' : 'bg-white dark:bg-[#0B0F17] text-slate-500 dark:text-slate-400 border-slate-200 dark:border-[#26334D] hover:text-slate-900 dark:hover:text-slate-200'}"
                                >
                                    <span>{isChecked ? '✓' : '○'}</span>
                                    <span>{day.name}</span>
                                </button>
                            {/each}
                        </div>
                        <span class="text-[10px] text-slate-400 dark:text-slate-500 mt-1.5 block">
                            Los días no seleccionados se consideran días no laborables al predecir la fecha de entrega de los pedidos.
                        </span>
                    </div>

                    <div class="pt-4 border-t border-slate-100 dark:border-[#26334D] flex justify-end">
                        <button
                            type="submit"
                            disabled={settingsProcessing}
                            class="px-6 py-2.5 rounded-xl bg-[#4F46E5] hover:bg-[#4338CA] text-white font-semibold text-xs shadow-sm transition-all disabled:opacity-50"
                        >
                            {settingsProcessing ? 'Guardando...' : 'Guardar Ajustes del Taller'}
                        </button>
                    </div>
                </form>
            </div>

            <!-- BLOQUE: DATOS DE REMITENTE PARA GUÍAS DE ENVÍO -->
            <div class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-3xl p-6 shadow-sm space-y-5 text-slate-900 dark:text-slate-100">
                <div class="border-b border-slate-100 dark:border-[#26334D] pb-3">
                    <h2 class="text-base font-bold text-slate-900 dark:text-white flex items-center gap-2">
                        <span>📦</span> Datos de Remitente para Guías de Envío
                    </h2>
                    <p class="text-xs text-slate-500 dark:text-slate-400">
                        Información de origen que se precargará automáticamente en las guías de envío generadas para tus clientes.
                    </p>
                </div>

                {#if senderFeedback.message}
                    <div
                        class="p-3 rounded-xl text-xs font-semibold border {senderFeedback.type === 'success'
                            ? 'bg-emerald-500/10 border-emerald-500/30 text-emerald-700 dark:text-emerald-300'
                            : 'bg-rose-500/10 border-rose-500/30 text-rose-700 dark:text-rose-300'}"
                    >
                        {senderFeedback.type === 'success' ? '✓ ' : '⚠ '}{senderFeedback.message}
                    </div>
                {/if}

                <form onsubmit={submitSenderProfile} class="space-y-4 text-xs">
                    <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                        <div>
                            <label for="s-header" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Encabezado de Guía
                            </label>
                            <input
                                id="s-header"
                                type="text"
                                bind:value={senderForm.shipping_header}
                                placeholder="Ej. LOGÍSTICA & ENVÍOS EXPRESS o Nombre del Taller"
                                class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-slate-900 dark:text-white placeholder-slate-400 text-xs focus:outline-none focus:border-[#4F46E5]"
                            />
                        </div>

                        <div>
                            <label for="s-name" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Nombre / Razón Social
                            </label>
                            <input
                                id="s-name"
                                type="text"
                                bind:value={senderForm.name}
                                placeholder="Ej. Taller Creativo S.A.S."
                                class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-slate-900 dark:text-white placeholder-slate-400 text-xs focus:outline-none focus:border-[#4F46E5]"
                            />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div>
                            <label for="s-tax-id" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                NIT / Cédula
                            </label>
                            <input
                                id="s-tax-id"
                                type="text"
                                bind:value={senderForm.tax_id}
                                placeholder="Ej. 900.123.456-7"
                                class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-slate-900 dark:text-white placeholder-slate-400 text-xs font-mono focus:outline-none focus:border-[#4F46E5]"
                            />
                        </div>

                        <div>
                            <label for="s-phone" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Celular
                            </label>
                            <input
                                id="s-phone"
                                type="text"
                                bind:value={senderForm.phone}
                                placeholder="Ej. +57 300 123 4567"
                                class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-slate-900 dark:text-white placeholder-slate-400 text-xs focus:outline-none focus:border-[#4F46E5]"
                            />
                        </div>

                        <div>
                            <label for="s-email" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Email de Despachos
                            </label>
                            <input
                                id="s-email"
                                type="email"
                                bind:value={senderForm.email}
                                placeholder="Ej. despachos@mitaller.com"
                                class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-slate-900 dark:text-white placeholder-slate-400 text-xs focus:outline-none focus:border-[#4F46E5]"
                            />
                        </div>
                    </div>

                    <div class="grid grid-cols-1 sm:grid-cols-3 gap-4">
                        <div class="sm:col-span-1">
                            <label for="s-address" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Dirección de Origen
                            </label>
                            <input
                                id="s-address"
                                type="text"
                                bind:value={senderForm.address}
                                placeholder="Ej. Calle 10 # 40-50, Bodega 2"
                                class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-slate-900 dark:text-white placeholder-slate-400 text-xs focus:outline-none focus:border-[#4F46E5]"
                            />
                        </div>

                        <div>
                            <label for="s-city" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Ciudad
                            </label>
                            <input
                                id="s-city"
                                type="text"
                                bind:value={senderForm.city}
                                placeholder="Ej. Medellín"
                                class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-slate-900 dark:text-white placeholder-slate-400 text-xs focus:outline-none focus:border-[#4F46E5]"
                            />
                        </div>

                        <div>
                            <label for="s-dept" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1.5">
                                Departamento
                            </label>
                            <input
                                id="s-dept"
                                type="text"
                                bind:value={senderForm.department}
                                placeholder="Ej. Antioquia"
                                class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3.5 py-2.5 text-slate-900 dark:text-white placeholder-slate-400 text-xs focus:outline-none focus:border-[#4F46E5]"
                            />
                        </div>
                    </div>

                    <div class="pt-4 border-t border-slate-100 dark:border-[#26334D] flex justify-end">
                        <button
                            type="submit"
                            disabled={senderProcessing}
                            class="px-6 py-2.5 rounded-xl bg-[#4F46E5] hover:bg-[#4338CA] text-white font-semibold text-xs shadow-sm transition-all disabled:opacity-50"
                        >
                            {senderProcessing ? 'Guardando...' : '💾 Guardar Datos de Remitente'}
                        </button>
                    </div>
                </form>
            </div>

        {:else if activeTab === 'team' && canManageTenant}
            <!-- PESTAÑA 3: EQUIPO DE TRABAJO (SOLO DUEÑO Y ADMIN) -->
            <div class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-3xl p-6 shadow-sm space-y-6 text-slate-900 dark:text-slate-100">
                <div class="flex flex-col sm:flex-row sm:items-center justify-between gap-3 border-b border-slate-100 dark:border-[#26334D] pb-3">
                    <div>
                        <h2 class="text-base font-bold text-slate-900 dark:text-white flex items-center gap-2">
                            <span>👥</span> Equipo del Taller
                        </h2>
                        <p class="text-xs text-slate-500 dark:text-slate-400">
                            Administra los trabajadores operativos y colaboradores asignados a tu taller.
                        </p>
                    </div>
                    <button
                        type="button"
                        onclick={openAddMemberModal}
                        class="px-4 py-2 rounded-xl bg-[#4F46E5] hover:bg-[#4338CA] text-white font-semibold text-xs shadow-sm transition-colors flex items-center gap-1.5 self-start sm:self-auto cursor-pointer"
                    >
                        <span>+</span>
                        <span>Agregar Miembro</span>
                    </button>
                </div>

                {#if quotaSuccessToast}
                    <div class="p-3 rounded-xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-700 dark:text-emerald-300 text-xs font-semibold">
                        ✓ {quotaSuccessToast}
                    </div>
                {/if}

                <!-- RESUMEN DE CUPOS SEPARADO: USUARIOS CEO Y USUARIOS OPERARIO -->
                {#if activePlanQuotas}
                    <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
                        <!-- Cupo Usuarios CEO -->
                        <div class="p-4 rounded-2xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] space-y-2.5">
                            <div class="flex items-center justify-between gap-2">
                                <div>
                                    <span class="text-[10px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400 block">
                                        Usuarios CEO - Administrador
                                    </span>
                                    <div class="text-sm font-extrabold text-slate-900 dark:text-white mt-0.5">
                                        <span class="text-[#4F46E5] dark:text-indigo-400 font-mono">{ceoQuota.used}</span>
                                        <span class="text-slate-400 mx-0.5">/</span>
                                        <span class="font-mono">{ceoQuota.max}</span>
                                        <span class="text-xs font-medium text-slate-500 dark:text-slate-400 ml-1">permitidos</span>
                                    </div>
                                </div>
                                {#if !ceoQuota.can_add}
                                    <button
                                        type="button"
                                        onclick={() => openAddonModal('ceo')}
                                        class="px-2.5 py-1 rounded-xl text-[11px] font-bold bg-[#4F46E5]/10 hover:bg-[#4F46E5] text-[#4F46E5] hover:text-white border border-[#4F46E5]/30 transition-colors cursor-pointer"
                                    >
                                        + Comprar CEO
                                    </button>
                                {:else}
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 border border-emerald-500/30">
                                        Disponible
                                    </span>
                                {/if}
                            </div>
                            <div class="w-full bg-slate-200 dark:bg-slate-800 h-2 rounded-full overflow-hidden">
                                <div
                                    class="h-full rounded-full transition-all duration-300 {ceoQuota.can_add ? 'bg-[#4F46E5]' : 'bg-amber-500'}"
                                    style="width: {Math.min(100, Math.round((ceoQuota.used / Math.max(1, ceoQuota.max)) * 100))}%"
                                ></div>
                            </div>
                            <p class="text-[11px] text-slate-500 dark:text-slate-400">
                                Plan base: {ceoQuota.base} · Adicionales: {ceoQuota.extra} · {activePlanQuotas.plan_name}
                            </p>
                        </div>

                        <!-- Cupo Usuarios Operario -->
                        <div class="p-4 rounded-2xl bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] space-y-2.5">
                            <div class="flex items-center justify-between gap-2">
                                <div>
                                    <span class="text-[10px] font-bold uppercase tracking-wider text-slate-500 dark:text-slate-400 block">
                                        Usuarios Operario
                                    </span>
                                    <div class="text-sm font-extrabold text-slate-900 dark:text-white mt-0.5">
                                        <span class="text-[#4F46E5] dark:text-indigo-400 font-mono">{workerQuota.used}</span>
                                        <span class="text-slate-400 mx-0.5">/</span>
                                        <span class="font-mono">{workerQuota.max}</span>
                                        <span class="text-xs font-medium text-slate-500 dark:text-slate-400 ml-1">permitidos</span>
                                    </div>
                                </div>
                                {#if !workerQuota.can_add}
                                    <button
                                        type="button"
                                        onclick={() => openAddonModal('worker')}
                                        class="px-2.5 py-1 rounded-xl text-[11px] font-bold bg-[#4F46E5]/10 hover:bg-[#4F46E5] text-[#4F46E5] hover:text-white border border-[#4F46E5]/30 transition-colors cursor-pointer"
                                    >
                                        + Comprar Operario
                                    </button>
                                {:else}
                                    <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-500/15 text-emerald-700 dark:text-emerald-300 border border-emerald-500/30">
                                        Disponible
                                    </span>
                                {/if}
                            </div>
                            <div class="w-full bg-slate-200 dark:bg-slate-800 h-2 rounded-full overflow-hidden">
                                <div
                                    class="h-full rounded-full transition-all duration-300 {workerQuota.can_add ? 'bg-emerald-500' : 'bg-amber-500'}"
                                    style="width: {workerQuota.max === 0 ? 100 : Math.min(100, Math.round((workerQuota.used / Math.max(1, workerQuota.max)) * 100))}%"
                                ></div>
                            </div>
                            <p class="text-[11px] text-slate-500 dark:text-slate-400">
                                Plan base: {workerQuota.base} · Adicionales: {workerQuota.extra} · {activePlanQuotas.plan_name}
                            </p>
                        </div>
                    </div>
                {/if}

                <div class="grid grid-cols-1 md:grid-cols-2 lg:grid-cols-3 gap-4">
                    {#each teamMembers as member (member.id)}
                        {@const isOwner = member.pivot?.role === 'owner'}
                        <div class="p-4 bg-slate-50 dark:bg-[#0B0F17] rounded-2xl border border-slate-200 dark:border-[#26334D] flex items-start justify-between text-xs space-y-1">
                            <div class="space-y-1 min-w-0 pr-2">
                                <div class="font-bold text-slate-900 dark:text-white truncate text-sm">{member.name}</div>
                                <div class="text-slate-400 dark:text-slate-500 text-[11px] font-mono truncate">{member.email}</div>
                                <div class="pt-1">
                                    <span class="inline-block text-[9px] px-2 py-0.5 rounded-full font-bold uppercase tracking-wider border {isOwner ? 'bg-emerald-50 dark:bg-emerald-500/20 text-emerald-700 dark:text-emerald-300 border-emerald-200 dark:border-emerald-500/30' : 'bg-sky-50 dark:bg-sky-500/20 text-sky-700 dark:text-sky-300 border-sky-200 dark:border-sky-500/30'}">
                                        {isOwner ? 'Dueño / Administrador' : 'Trabajador Operativo'}
                                    </span>
                                </div>
                            </div>

                            <div class="flex items-center gap-1.5 shrink-0 self-center">
                                <button
                                    type="button"
                                    onclick={() => openEditMember(member)}
                                    class="px-2.5 py-1 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-slate-200 border border-slate-200 dark:border-[#26334D] text-xs font-semibold transition-colors"
                                    title="Editar datos del miembro"
                                >
                                    Editar
                                </button>
                                {#if member.id !== profileUser?.id}
                                    <button
                                        type="button"
                                        onclick={() => removeMember(member)}
                                        class="text-slate-400 hover:text-rose-600 dark:hover:text-rose-400 text-xs p-1 rounded-lg hover:bg-rose-50 dark:hover:bg-rose-950/20 transition-colors"
                                        title="Remover colaborador del taller"
                                    >
                                        ✕
                                    </button>
                                {/if}
                            </div>
                        </div>
                    {/each}

                    {#if teamMembers.length === 0}
                        <div class="col-span-full p-8 text-center bg-slate-50 dark:bg-[#0B0F17] rounded-2xl border border-dashed border-slate-200 dark:border-[#26334D] text-slate-400 dark:text-slate-500 text-xs">
                            No hay miembros registrados en este taller.
                        </div>
                    {/if}
                </div>
            </div>
        {/if}
    </div>
</AppLayout>

<!-- MODAL AGREGAR MIEMBRO AL EQUIPO -->
{#if showAddMemberModal}
    <div class="fixed inset-0 z-50 bg-slate-950/70 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] text-slate-900 dark:text-slate-100 rounded-3xl max-w-md w-full p-6 shadow-2xl space-y-4">
            <div class="flex items-center justify-between border-b border-slate-100 dark:border-[#26334D] pb-3">
                <h3 class="text-base font-bold text-slate-900 dark:text-white">Agregar Miembro al Equipo</h3>
                <button type="button" onclick={() => showAddMemberModal = false} class="text-slate-400 hover:text-slate-700 dark:hover:text-white">✕</button>
            </div>

            <!-- AVISO DE CUPO SEGÚN ROL SELECCIONADO -->
            {#if memberErrorMessage}
                <div class="p-3 rounded-xl bg-rose-500/10 border border-rose-500/30 text-rose-700 dark:text-rose-300 text-xs font-medium">
                    {memberErrorMessage}
                </div>
            {/if}

            {#if activePlanQuotas}
                {@const selectedRoleAvailable = roleHasQuota(memberForm.role)}
                {#if selectedRoleAvailable}
                    <div class="p-3 rounded-xl bg-emerald-500/10 border border-emerald-500/30 text-emerald-700 dark:text-emerald-300 font-bold text-xs flex items-center gap-2">
                        <span class="text-emerald-500">✓</span>
                        <span>
                            Cupo disponible para {memberForm.role === 'owner' ? `CEO (${ceoQuota.used}/${ceoQuota.max})` : `Operario (${workerQuota.used}/${workerQuota.max})`}.
                        </span>
                    </div>
                {:else}
                    <div class="p-3 rounded-xl bg-amber-500/10 border border-amber-500/30 text-amber-800 dark:text-amber-200 text-xs flex items-center justify-between gap-2">
                        <span class="font-semibold">
                            🔒 Límite alcanzado para {memberForm.role === 'owner' ? 'Usuarios CEO' : 'Usuarios Operario'}.
                        </span>
                        <button
                            type="button"
                            onclick={() => openAddonModal(memberForm.role === 'owner' ? 'ceo' : 'worker')}
                            class="px-2.5 py-1 rounded-lg bg-[#4F46E5] text-white font-bold text-[11px] shrink-0 cursor-pointer"
                        >
                            Comprar Adicional
                        </button>
                    </div>
                {/if}
            {/if}

            <form onsubmit={submitMember} class="space-y-4 text-xs">
                <div>
                    <label for="m-name" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Nombre Completo *</label>
                    <input
                        id="m-name"
                        type="text"
                        bind:value={memberForm.name}
                        placeholder="Ej. Andrés Ramírez"
                        required
                        class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5] text-xs"
                    />
                </div>

                <div>
                    <label for="m-email" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Correo Electrónico *</label>
                    <input
                        id="m-email"
                        type="email"
                        bind:value={memberForm.email}
                        placeholder="andres@taller.com"
                        required
                        class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5] text-xs"
                    />
                </div>

                <div>
                    <label for="m-pass" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Contraseña Temporal *</label>
                    <input
                        id="m-pass"
                        type="password"
                        bind:value={memberForm.password}
                        placeholder="••••••••"
                        required
                        minlength="6"
                        class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5] text-xs"
                    />
                </div>

                <div>
                    <label for="m-role" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Rol en este Taller *</label>
                    <select
                        id="m-role"
                        value={memberForm.role}
                        onchange={handleNewMemberRoleChange}
                        class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white focus:outline-none focus:border-[#4F46E5] text-xs"
                    >
                        <option value="worker">Operario ({workerQuota.used}/{workerQuota.max}) — Tableros Kanban y Solicitud de Materiales</option>
                        <option value="owner">CEO - Administrador ({ceoQuota.used}/{ceoQuota.max}) — Acceso total a gestión y valores</option>
                    </select>
                </div>

                <div class="flex items-center justify-end gap-2 pt-3 border-t border-slate-100 dark:border-[#26334D]">
                    <button
                        type="button"
                        onclick={() => showAddMemberModal = false}
                        class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-slate-200 border border-slate-200 dark:border-[#26334D] font-semibold"
                    >
                        Cancelar
                    </button>
                    <button
                        type="submit"
                        disabled={memberProcessing}
                        class="px-5 py-2 rounded-xl bg-[#4F46E5] hover:bg-[#4338CA] text-white font-semibold shadow-sm disabled:opacity-50 cursor-pointer"
                    >
                        {memberProcessing ? 'Guardando...' : 'Guardar Miembro'}
                    </button>
                </div>
            </form>
        </div>
    </div>
{/if}

<!-- MODAL EDITAR MIEMBRO DEL EQUIPO -->
{#if showEditMemberModal}
    <div class="fixed inset-0 z-50 bg-slate-950/70 backdrop-blur-sm flex items-center justify-center p-4">
        <div class="bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] text-slate-900 dark:text-slate-100 rounded-3xl max-w-sm w-full p-6 shadow-2xl space-y-4">
            <div class="flex items-center justify-between border-b border-slate-100 dark:border-[#26334D] pb-3">
                <h3 class="text-base font-bold text-slate-900 dark:text-white">Editar Miembro del Equipo</h3>
                <button type="button" onclick={() => showEditMemberModal = false} class="text-slate-400 hover:text-slate-700 dark:hover:text-white">✕</button>
            </div>

            {#if editMemberErrorMessage}
                <div class="p-3 rounded-xl bg-rose-500/10 border border-rose-500/30 text-rose-700 dark:text-rose-300 text-xs font-medium">
                    {editMemberErrorMessage}
                </div>
            {/if}

            <form onsubmit={submitEditMember} class="space-y-4 text-xs">
                <div>
                    <label for="em-name" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Nombre Completo *</label>
                    <input
                        id="em-name"
                        type="text"
                        bind:value={editMemberForm.name}
                        placeholder="Ej. Andrés Ramírez"
                        required
                        class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5] text-xs"
                    />
                    {#if errors.name}
                        <p class="text-[10px] text-rose-500 mt-1">{errors.name}</p>
                    {/if}
                </div>

                <div>
                    <label for="em-email" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Correo Electrónico *</label>
                    <input
                        id="em-email"
                        type="email"
                        bind:value={editMemberForm.email}
                        placeholder="andres@taller.com"
                        required
                        class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5] text-xs"
                    />
                    {#if errors.email}
                        <p class="text-[10px] text-rose-500 mt-1">{errors.email}</p>
                    {/if}
                </div>

                <div>
                    <label for="em-role" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Rol en este Taller *</label>
                    <select
                        id="em-role"
                        bind:value={editMemberForm.role}
                        class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white focus:outline-none focus:border-[#4F46E5] text-xs"
                    >
                        <option value="worker">Trabajador (Módulos Kanban, Pedidos, Productos, Inventario)</option>
                        <option value="owner">Dueño Co-Administrador (Acceso a configuración)</option>
                    </select>
                    {#if errors.role}
                        <p class="text-[10px] text-rose-500 mt-1">{errors.role}</p>
                    {/if}
                </div>

                <div>
                    <label for="em-pass" class="block font-semibold text-slate-700 dark:text-slate-300 mb-1">Nueva Contraseña (dejar en blanco para mantener la actual)</label>
                    <input
                        id="em-pass"
                        type="password"
                        bind:value={editMemberForm.password}
                        placeholder="•••••••• (opcional)"
                        minlength="6"
                        class="w-full bg-slate-50 dark:bg-[#0B0F17] border border-slate-200 dark:border-[#26334D] rounded-xl px-3 py-2 text-slate-900 dark:text-white placeholder-slate-400 focus:outline-none focus:border-[#4F46E5] text-xs"
                    />
                    {#if errors.password}
                        <p class="text-[10px] text-rose-500 mt-1">{errors.password}</p>
                    {/if}
                </div>

                <div class="flex items-center justify-end gap-2 pt-3 border-t border-slate-100 dark:border-[#26334D]">
                    <button
                        type="button"
                        onclick={() => showEditMemberModal = false}
                        class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-slate-200 border border-slate-200 dark:border-[#26334D] font-semibold"
                    >
                        Cancelar
                    </button>
                    <button
                        type="submit"
                        disabled={editMemberProcessing}
                        class="px-5 py-2 rounded-xl bg-[#4F46E5] hover:bg-[#4338CA] text-white font-semibold shadow-sm disabled:opacity-50"
                    >
                        {editMemberProcessing ? 'Actualizando...' : 'Actualizar Miembro'}
                    </button>
                </div>
            </form>
        </div>
    </div>
{/if}

<!-- MODAL DE CONFIRMACIÓN PARA ELIMINAR LOGO -->
{#if showDeleteLogoModal}
    <div class="fixed inset-0 z-50 flex items-center justify-center p-4 bg-slate-950/80 backdrop-blur-sm">
        <div class="w-full max-w-md bg-white dark:bg-[#151D2C] border border-slate-200 dark:border-[#26334D] rounded-3xl shadow-2xl overflow-hidden text-slate-900 dark:text-slate-100">
            <div class="p-5 border-b border-slate-100 dark:border-[#26334D] flex items-center justify-between">
                <h3 class="text-sm font-bold text-slate-900 dark:text-white flex items-center gap-2">
                    <span>🗑️</span> Eliminar Logo de la Empresa
                </h3>
                <button
                    type="button"
                    onclick={() => showDeleteLogoModal = false}
                    class="text-slate-400 hover:text-slate-600 dark:hover:text-white text-lg leading-none cursor-pointer"
                    aria-label="Cerrar modal"
                >
                    ×
                </button>
            </div>
            <div class="p-5 space-y-4 text-xs">
                <p class="text-slate-600 dark:text-slate-300 leading-relaxed">
                    ¿Estás seguro de que deseas eliminar el logo actual de tu taller? A partir de ese momento tus documentos y reportes mostrarán únicamente el nombre comercial del taller hasta que cargues un nuevo logo.
                </p>
                <div class="flex items-center justify-end gap-2 pt-3 border-t border-slate-100 dark:border-[#26334D]">
                    <button
                        type="button"
                        onclick={() => showDeleteLogoModal = false}
                        disabled={logoDeleting}
                        class="px-4 py-2 rounded-xl bg-slate-100 hover:bg-slate-200 text-slate-700 dark:bg-slate-800 dark:hover:bg-slate-700 dark:text-slate-200 border border-slate-200 dark:border-[#26334D] font-semibold cursor-pointer"
                    >
                        Cancelar
                    </button>
                    <button
                        type="button"
                        onclick={confirmDeleteCompanyLogo}
                        disabled={logoDeleting}
                        class="px-5 py-2 rounded-xl bg-rose-600 hover:bg-rose-700 text-white font-semibold shadow-sm disabled:opacity-50 cursor-pointer"
                    >
                        {logoDeleting ? 'Eliminando...' : 'Sí, Eliminar Logo'}
                    </button>
                </div>
            </div>
        </div>
    </div>
{/if}

<!-- MODAL DE COMPRA DE ADICIONALES (CEO / OPERARIO) -->
<AddonPurchaseModal
    open={addonModalOpen}
    addonType={addonModalType}
    planQuotas={activePlanQuotas}
    onClose={() => addonModalOpen = false}
    onPurchased={handleAddonPurchased}
/>
