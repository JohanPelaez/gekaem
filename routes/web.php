<?php

declare(strict_types=1);

use App\Http\Controllers\Admin\AdminManagementController;
use App\Http\Controllers\Admin\SuperAdminWompiTestController;
use App\Http\Controllers\SuperAdminAuditController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Auth\RegisteredUserController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\BillingController;
use App\Http\Controllers\CustomerController;
use App\Http\Controllers\KanbanController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\OrderPaymentController;
use App\Http\Controllers\OrderPaymentScheduleController;
use App\Http\Controllers\OrderStatusController;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\QuickCreateController;
use App\Http\Controllers\RawMaterialController;
use App\Http\Controllers\SupplierController;
use App\Http\Controllers\TenantSettingsController;
use App\Http\Controllers\TrashController;
use App\Http\Controllers\UnitOfMeasureController;
use App\Http\Controllers\WorkflowController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\MaterialRequestController;
use App\Http\Controllers\PaymentController;
use App\Http\Middleware\EnsureNotWorker;
use App\Http\Middleware\EnsureSingleActiveSession;
use App\Http\Middleware\EnsureSubscriptionActive;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

// Rutas de Autenticación
Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
Route::post('/login', [AuthController::class, 'login']);
Route::post('/demo-login', [AuthController::class, 'demoLogin'])->name('demo-login');
Route::post('/logout', [AuthController::class, 'logout'])->name('logout');
Route::get('/register', [RegisteredUserController::class, 'create'])->name('register');
Route::post('/register', [RegisteredUserController::class, 'store']);

// Recuperación de Contraseña (Solo invitados)
Route::middleware('guest')->group(function (): void {
    Route::get('/forgot-password', [PasswordResetController::class, 'showLinkRequestForm'])->name('password.request');
    Route::post('/forgot-password', [PasswordResetController::class, 'sendResetLinkEmail'])
        ->middleware('throttle:5,1')
        ->name('password.email');
    Route::get('/reset-password/{token}', [PasswordResetController::class, 'showResetForm'])->name('password.reset');
    Route::post('/reset-password', [PasswordResetController::class, 'reset'])
        ->middleware('throttle:5,1')
        ->name('password.store');
});

// Ruta Principal Pública (Landing Comercial gipPyme)
Route::get('/', fn () => Inertia::render('Welcome', [
    'canLogin' => Route::has('login'),
    'canRegister' => Route::has('register'),
    'plansCatalog' => config('plans'),
]))->name('home');

// Logo público de talleres (servido por Laravel para evitar 403 en /storage en Hostinger)
Route::get('/media/tenants/{tenant}/logo', [TenantSettingsController::class, 'showLogo'])
    ->name('tenants.logo.show');

// Términos de aceptación legales de Wompi (público para /register)
Route::get('/wompi/acceptance', [BillingController::class, 'publicWompiAcceptance'])
    ->middleware('throttle:30,1')
    ->name('wompi.acceptance.public');

// Webhook Público de Wompi (sin auth y sin CSRF)
Route::post('/webhooks/wompi', [BillingController::class, 'webhook'])
    ->name('webhooks.wompi')
    ->withoutMiddleware([
        \Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class,
        \Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class,
    ]);

// Verificación ligera de sesión única activa
Route::middleware(['auth', EnsureSingleActiveSession::class])->group(function (): void {
    Route::get('/session/verify', fn () => response()->json(['valid' => true]))->name('session.verify');
});

// Rutas protegidas de la aplicación
Route::middleware(['auth', EnsureSingleActiveSession::class, EnsureSubscriptionActive::class])->group(function (): void {
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // Módulo 5: Tablero Kanban (US = Pedidos, Tareas = Productos)
    Route::prefix('kanban')->name('kanban.')->group(function (): void {
        Route::get('/', [KanbanController::class, 'index'])->name('index');
        Route::patch('/tasks/{productionTask}/move', [KanbanController::class, 'moveTask'])->name('tasks.move');
        Route::patch('/tasks/{productionTask}/stage', [KanbanController::class, 'moveTask'])->name('tasks.stage');
        Route::patch('/orders/{order}/macro-status', [KanbanController::class, 'macroStatus'])->name('orders.macro-status');
        Route::patch('/orders/{order}/status', [KanbanController::class, 'updateOrderStatus'])->name('orders.status');
    });

    // Módulo 6: Materia Prima e Inventario (Consulta disponible para todos los roles)
    Route::prefix('raw-materials')->name('raw-materials.')->group(function (): void {
        Route::get('/', [RawMaterialController::class, 'index'])->name('index');
        Route::post('/', [RawMaterialController::class, 'store'])->name('store');
        Route::patch('/{rawMaterial}', [RawMaterialController::class, 'update'])->name('update');
        Route::delete('/{rawMaterial}', [RawMaterialController::class, 'destroy'])->name('destroy');
        Route::post('/{rawMaterial}/movements', [RawMaterialController::class, 'adjustStock'])->name('movements.store');
    });

    // Solicitudes de Materia Prima al CEO
    Route::prefix('material-requests')->name('material-requests.')->group(function (): void {
        Route::post('/', [MaterialRequestController::class, 'store'])->name('store');
        Route::patch('/{materialRequest}', [MaterialRequestController::class, 'update'])->name('update');
    });

    // Perfil de Usuario (Accesible por cualquier usuario autenticado para credenciales personales)
    Route::get('/settings', [ProfileController::class, 'edit'])->name('settings.index');
    Route::get('/profile', fn () => redirect()->route('settings.index', ['tab' => 'profile']))->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'updateProfile'])->name('profile.update');
    Route::put('/profile/password', [ProfileController::class, 'updatePassword'])->name('profile.password.update');

    // Rutas restringidas para el Rol Trabajador (Solo Dueño o Admin)
    Route::middleware([EnsureNotWorker::class])->group(function (): void {
        // Estados Personalizables de Pedidos
        Route::prefix('order-statuses')->name('order-statuses.')->group(function (): void {
            Route::post('/', [OrderStatusController::class, 'store'])->name('store');
            Route::put('/{orderStatus}', [OrderStatusController::class, 'update'])->name('update');
            Route::post('/reorder', [OrderStatusController::class, 'reorder'])->name('reorder');
            Route::delete('/{orderStatus}', [OrderStatusController::class, 'destroy'])->name('destroy');
        });

        // Módulo 1: Pedidos, Calculadora Predictiva de Entrega y Cierre Kanban
        Route::prefix('orders')->name('orders.')->group(function (): void {
            Route::get('/', [OrderController::class, 'index'])->name('index');
            Route::get('/history', [OrderController::class, 'history'])->name('history');
            Route::post('/', [OrderController::class, 'store'])->name('store');
            Route::put('/{order}', [OrderController::class, 'update'])->name('update');
            Route::post('/{order}/restore', [OrderController::class, 'restoreFromHistory'])->name('restore');
            Route::post('/predict', [OrderController::class, 'predict'])->name('predict');
            Route::get('/{order}/purchase-order', [OrderController::class, 'purchaseOrder'])->name('purchase-order.pdf');
            Route::patch('/{order}/deliver', [OrderController::class, 'markDelivered'])->name('deliver');
            Route::post('/{order}/payments', [OrderPaymentController::class, 'store'])->name('payments.store');
            Route::delete('/{order}/payments/{payment}', [OrderPaymentController::class, 'destroyForOrder'])->name('payments.destroy');
            Route::post('/{order}/payment-schedules', [OrderPaymentScheduleController::class, 'store'])->name('payment-schedules.store');
            Route::put('/{order}/payment-schedules/{schedule}', [OrderPaymentScheduleController::class, 'update'])->name('payment-schedules.update');
            Route::post('/{order}/payment-schedules/{schedule}/mark-paid', [OrderPaymentScheduleController::class, 'markPaid'])->name('payment-schedules.mark-paid');
            Route::post('/{order}/payment-schedules/{schedule}/unmark-paid', [OrderPaymentScheduleController::class, 'unmarkPaid'])->name('payment-schedules.unmark-paid');
            Route::delete('/{order}/payment-schedules/{schedule}', [OrderPaymentScheduleController::class, 'destroy'])->name('payment-schedules.destroy');
            Route::delete('/{order}', [OrderController::class, 'destroy'])->name('destroy');
        });

        Route::delete('/payments/{payment}', [OrderPaymentController::class, 'destroy'])->name('payments.destroy');

        // Módulo 2: Productos, Recetas BOM y Variantes Ortogonales (Notas 7, 8, 9)
        Route::prefix('products')->name('products.')->group(function (): void {
            Route::get('/', [ProductController::class, 'index'])->name('index');
            Route::post('/', [ProductController::class, 'store'])->name('store');
            Route::patch('/{product}', [ProductController::class, 'update'])->name('update');
            Route::delete('/{product}', [ProductController::class, 'destroy'])->name('destroy');
        });

        // Rutas auxiliares para Tipos de Producto y Ejes Ortogonales
        Route::post('/product-types', [ProductController::class, 'storeType'])->name('product-types.store');
        Route::match(['put', 'patch'], '/product-types/{productType}', [ProductController::class, 'updateType'])->name('product-types.update');
        Route::delete('/product-types/{productType}', [ProductController::class, 'destroyType'])->name('product-types.destroy');

        Route::post('/orthogonal-attributes', [ProductController::class, 'storeAttribute'])->name('orthogonal-attributes.store');
        Route::match(['put', 'patch'], '/orthogonal-attributes/{orthogonalAttribute}', [ProductController::class, 'updateAttribute'])->name('orthogonal-attributes.update');
        Route::delete('/orthogonal-attributes/{orthogonalAttribute}', [ProductController::class, 'destroyAttribute'])->name('orthogonal-attributes.destroy');
        Route::post('/orthogonal-attributes/{orthogonalAttribute}/options', [ProductController::class, 'storeOption'])->name('orthogonal-attributes.options.store');

        // Alias REST para Atributos de Producto
        Route::match(['put', 'patch'], '/product-attributes/{orthogonalAttribute}', [ProductController::class, 'updateAttribute'])->name('product-attributes.update');
        Route::delete('/product-attributes/{orthogonalAttribute}', [ProductController::class, 'destroyAttribute'])->name('product-attributes.destroy');

        // Módulo 3: Clientes (Nota 5: Todo pedido requiere cliente)
        Route::prefix('customers')->name('customers.')->group(function (): void {
            Route::get('/', [CustomerController::class, 'index'])->name('index');
            Route::post('/', [CustomerController::class, 'store'])->name('store');
            Route::patch('/{customer}', [CustomerController::class, 'update'])->name('update');
            Route::delete('/{customer}', [CustomerController::class, 'destroy'])->name('destroy');
            Route::post('/{customer}/shipping-guide/next-number', [CustomerController::class, 'nextShippingGuideNumber'])->name('shipping-guide.next-number');
        });

        // Módulo 4: Proveedores y Lead Time
        Route::prefix('suppliers')->name('suppliers.')->group(function (): void {
            Route::get('/', [SupplierController::class, 'index'])->name('index');
            Route::post('/', [SupplierController::class, 'store'])->name('store');
            Route::patch('/{supplier}', [SupplierController::class, 'update'])->name('update');
            Route::delete('/{supplier}', [SupplierController::class, 'destroy'])->name('destroy');
        });

        // Módulo 7: Tipos de Flujos y Estados Dinámicos
        Route::prefix('workflows')->name('workflows.')->group(function (): void {
            Route::get('/', [WorkflowController::class, 'index'])->name('index');
            Route::post('/', [WorkflowController::class, 'store'])->name('store');
            Route::patch('/{workflow}', [WorkflowController::class, 'update'])->name('update');
            Route::delete('/{workflow}', [WorkflowController::class, 'destroy'])->name('destroy');
            Route::post('/{workflow}/stages', [WorkflowController::class, 'storeStage'])->name('stages.store');
            Route::post('/{workflow}/stages/reorder', [WorkflowController::class, 'reorderStages'])->name('stages.reorder');
            Route::patch('/stages/{stage}', [WorkflowController::class, 'updateStage'])->name('stages.update');
            Route::delete('/stages/{stage}', [WorkflowController::class, 'destroyStage'])->name('stages.destroy');
        });

        // Unidades de Medida
        Route::prefix('units-of-measure')->name('units-of-measure.')->group(function (): void {
            Route::get('/', [UnitOfMeasureController::class, 'index'])->name('index');
            Route::post('/', [UnitOfMeasureController::class, 'store'])->name('store');
            Route::patch('/{unitOfMeasure}', [UnitOfMeasureController::class, 'update'])->name('update');
            Route::delete('/{unitOfMeasure}', [UnitOfMeasureController::class, 'destroy'])->name('destroy');
        });

        // Rutas de Creación Rápida en Contexto (Quick Create)
        Route::prefix('quick')->name('quick.')->group(function (): void {
            Route::post('/products', [ProductController::class, 'quickStore'])->name('products');
            Route::post('/product-types', [QuickCreateController::class, 'productType'])->name('product-types');
            Route::put('/product-types/{productType}', [QuickCreateController::class, 'updateProductType'])->name('product-types.update');
            Route::post('/workflows', [QuickCreateController::class, 'workflow'])->name('workflows');
            Route::post('/suppliers', [QuickCreateController::class, 'supplier'])->name('suppliers');
            Route::post('/customers', [QuickCreateController::class, 'customer'])->name('customers');
            Route::post('/raw-materials', [QuickCreateController::class, 'rawMaterial'])->name('raw-materials');
            Route::post('/units-of-measure', [QuickCreateController::class, 'unitOfMeasure'])->name('units-of-measure');
            Route::post('/attributes', [QuickCreateController::class, 'attribute'])->name('attributes');
            Route::post('/attributes/{orthogonalAttribute}/options', [QuickCreateController::class, 'attributeOption'])->name('attributes.options');
        });


        // Módulo de Suscripción y Configuración de Pagos (Wompi)
        Route::prefix('settings/billing')->name('settings.billing.')->group(function (): void {
            Route::get('/', [PaymentController::class, 'billing'])->name('index');
            Route::post('/upgrade', [PaymentController::class, 'upgradePlan'])->name('upgrade');
            Route::post('/change-plan', [PaymentController::class, 'changePlan'])->name('change-plan');
        });
        Route::get('/settings/billing', [PaymentController::class, 'billing'])->name('settings.billing');
        Route::get('/settings/billing/wompi/callback', [BillingController::class, 'wompiCallback'])->name('billing.wompi.callback');

        // Endpoints API de Facturación Wompi (CEO / Super Admin)
        Route::prefix('billing')->name('billing.')->group(function (): void {
            Route::get('/wompi/acceptance', [BillingController::class, 'wompiAcceptance'])->name('wompi.acceptance');
            Route::get('/wompi/pse-banks', [BillingController::class, 'pseBanks'])->name('wompi.pse-banks');
            Route::post('/pse/init', [BillingController::class, 'initPse'])->name('pse.init');
            Route::post('/payment-method', [BillingController::class, 'storePaymentMethod'])->name('payment-method.store');
            Route::post('/addons/purchase', [BillingController::class, 'purchaseAddon'])->name('addons.purchase');
            Route::post('/charge-now', [BillingController::class, 'chargeNow'])->name('charge-now');
            Route::get('/transactions/{billingTransaction}/status', [BillingController::class, 'transactionStatus'])->name('transactions.status');
        });

        // Papelera de Reciclaje (Exclusivo CEO / Super Admin)
        Route::prefix('trash')->name('trash.')->group(function (): void {
            Route::get('/', [TrashController::class, 'index'])->name('index');
            Route::post('/{type}/{id}/restore', [TrashController::class, 'restore'])->name('restore');
            Route::delete('/empty', [TrashController::class, 'emptyTrash'])->name('empty');
            Route::delete('/{type}/{id}/force', [TrashController::class, 'forceDelete'])->name('force-delete');
        });

        // Configuración del Taller y Equipo (Solo Dueño o Admin)
        Route::prefix('settings')->name('settings.')->group(function (): void {
            Route::patch('/tenant', [TenantSettingsController::class, 'update'])->name('tenant.update');
            Route::put('/sender-profile', [TenantSettingsController::class, 'updateSenderProfile'])->name('sender-profile.update');
            Route::post('/company/logo', [TenantSettingsController::class, 'uploadLogo'])->name('company.logo.upload');
            Route::delete('/company/logo', [TenantSettingsController::class, 'deleteLogo'])->name('company.logo.delete');
            Route::patch('/', [TenantSettingsController::class, 'update'])->name('update');
            Route::post('/members', [TenantSettingsController::class, 'addMember'])->name('members.store');
            Route::put('/members/{user}', [TenantSettingsController::class, 'updateMember'])->name('members.update');
            Route::put('/team/{user}', [TenantSettingsController::class, 'updateMember'])->name('team.update');
            Route::delete('/members/{user}', [TenantSettingsController::class, 'removeMember'])->name('members.destroy');
        });
    });

    // Panel SuperAdmin SaaS (Solo SuperAdmin)
    Route::prefix('admin')->name('admin.')->group(function (): void {
        Route::get('/', [AdminManagementController::class, 'index'])->name('index');
        Route::post('/users', [AdminManagementController::class, 'storeUser'])->name('users.store');
        Route::post('/switch-tenant/{tenant}', [AdminManagementController::class, 'switchTenant'])->name('switch-tenant');
        Route::post('/tenants/{tenant}/extend-trial', [AdminManagementController::class, 'extendTrial'])->name('tenants.extend-trial');
        Route::post('/impersonate/{user}', [AdminManagementController::class, 'impersonate'])->name('impersonate');
        Route::post('/stop-impersonating', [AdminManagementController::class, 'stopImpersonating'])->name('stop-impersonating');
    });

    // Alias para rutas de super admin
    Route::post('/super-admin/tenants/{tenant}/extend-trial', [AdminManagementController::class, 'extendTrial']);
    Route::post('/super-admin/impersonate/{user}', [AdminManagementController::class, 'impersonate'])->name('super-admin.impersonate');
    Route::post('/super-admin/stop-impersonating', [AdminManagementController::class, 'stopImpersonating'])->name('super-admin.stop-impersonating');

    // Panel de Movimientos y Auditoría SuperAdmin
    Route::prefix('super-admin/audit')->name('super-admin.audit.')->group(function (): void {
        Route::get('/', [SuperAdminAuditController::class, 'index'])->name('index');
        Route::post('/transactions/{billingTransaction}/sync', [SuperAdminAuditController::class, 'syncTransaction'])->name('sync');
    });

    // Diagnóstico de Pasarela Wompi ($1.000 COP) — Exclusivo SuperAdmin
    Route::prefix('super-admin/wompi-test')->name('super-admin.wompi-test.')->group(function (): void {
        Route::get('/config', [SuperAdminWompiTestController::class, 'config'])->name('config');
        Route::post('/card', [SuperAdminWompiTestController::class, 'testCard'])->name('card');
        Route::post('/pse', [SuperAdminWompiTestController::class, 'testPse'])->name('pse');
        Route::get('/callback', [SuperAdminWompiTestController::class, 'callback'])->name('callback');
        Route::get('/transactions/{billingTransaction}/status', [SuperAdminWompiTestController::class, 'transactionStatus'])->name('transactions.status');
    });
});