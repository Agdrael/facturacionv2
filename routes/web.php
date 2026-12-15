<?php

use App\Http\Controllers\Auth\EmployeeAccessRejectedController;
use App\Http\Controllers\Auth\LoginPageController;
use App\Http\Controllers\Contaduria\CatalogController;
use App\Http\Controllers\Contaduria\CatalogRecordController;
use App\Http\Controllers\Contaduria\DteCounterController;
use App\Http\Controllers\Contaduria\PackageController;
use App\Http\Controllers\Libreria\CashReconciliationController;
use App\Http\Controllers\Libreria\CashRegisterController;
use App\Http\Controllers\Libreria\CfpRequestController;
use App\Http\Controllers\Libreria\DteHistoryPrintController;
use App\Http\Controllers\Libreria\LegacyCashBridgeController;
use App\Http\Controllers\Libreria\ReceiptController;
use App\Http\Controllers\Libreria\RegistrationRequestController;
use App\Http\Controllers\Libreria\RequisitionController;
use App\Http\Controllers\Libreria\SaleClientController;
use App\Http\Controllers\Libreria\SaleController;
use App\Http\Controllers\Libreria\SaleGenerationController;
use App\Http\Controllers\Libreria\SaleInvalidationController;
use App\Http\Controllers\Libreria\SalePackageController;
use App\Http\Controllers\Libreria\SaleProductController;
use App\Http\Controllers\Libreria\SaleStockController;
use App\Http\Controllers\Libreria\SaleTicketController;
use App\Http\Controllers\Libreria\StudentController;
use App\Http\Controllers\Libreria\StudentTuitionController;
use App\Http\Controllers\Reports\ReportController;
use App\Http\Middleware\AuthorizeCatalogAction;
use App\Http\Middleware\EnsureUserHasRoles;
use App\Http\Middleware\EnsureUserIsEmpleado;
use App\Http\Middleware\LogTuitionLookup;
use App\Http\Middleware\ResolvePuntoVentaById;
use Illuminate\Support\Facades\Route;
use Laravel\WorkOS\Http\Middleware\ValidateSessionWithWorkOS;

Route::get('/', LoginPageController::class)->name('home');

Route::middleware(['auth', ValidateSessionWithWorkOS::class])
    ->get('employee-access/rejected', EmployeeAccessRejectedController::class)
    ->name('employee-access.rejected');

Route::view('access/pending', 'auth.access-pending')
    ->middleware(['auth', ValidateSessionWithWorkOS::class, EnsureUserIsEmpleado::class, ResolvePuntoVentaById::class])->name('access.pending');

Route::middleware([
    'auth',
    ValidateSessionWithWorkOS::class,
    EnsureUserIsEmpleado::class,
    EnsureUserHasRoles::class,
    ResolvePuntoVentaById::class,
])->group(function () {
    Route::livewire('dashboard', 'pages::dashboard')->name('dashboard');
    Route::get('contaduria/reportes/inventario/descargar', [ReportController::class, 'inventory'])
        ->middleware('can:contaduria.productos.ver')->name('contaduria.reportes.inventario');
    Route::get('contaduria/reportes/libro-iva/descargar', [ReportController::class, 'vatBook'])
        ->middleware('can:contaduria.reportes.ventas')->name('contaduria.reportes.libro-iva');
    Route::post('contaduria/reportes/libro-iva/preparar', [ReportController::class, 'vatBookStart'])
        ->middleware('can:contaduria.reportes.ventas')->name('contaduria.reportes.libro-iva.preparar');
    Route::get('contaduria/reportes/libro-iva/procesos/{export}', [ReportController::class, 'vatBookStatus'])->whereUuid('export')
        ->middleware('can:contaduria.reportes.ventas')->name('contaduria.reportes.libro-iva.estado');
    Route::get('contaduria/reportes/libro-iva/procesos/{export}/archivo', [ReportController::class, 'vatBookFile'])->whereUuid('export')
        ->middleware('can:contaduria.reportes.ventas')->name('contaduria.reportes.libro-iva.archivo');
    Route::get('contaduria/reportes/libro-iva/revisar', [ReportController::class, 'vatBookReview'])
        ->middleware('can:contaduria.reportes.ventas')->name('contaduria.reportes.libro-iva.revisar');
    Route::get('contaduria/reportes/libro-iva/diagnostico', [ReportController::class, 'vatBookDiagnostic'])
        ->middleware('can:contaduria.reportes.ventas')->name('contaduria.reportes.libro-iva.diagnostico');
    Route::get('contaduria/reportes/libro-iva/documentos/{id}', [ReportController::class, 'vatBookDocument'])->whereNumber('id')
        ->middleware('can:contaduria.reportes.ventas')->name('contaduria.reportes.libro-iva.documento');
    Route::livewire('libreria/dtes', 'pages::libreria.dtes')->middleware('can:libreria.dtes.ver')->name('libreria.dtes.index');
    Route::get('libreria/dtes/{id}/pdf', DteHistoryPrintController::class)->whereNumber('id')
        ->middleware(['can:libreria.dtes.ver', 'can:libreria.dtes.imprimir'])->name('libreria.dtes.imprimir');
    foreach (['libreria', 'contaduria'] as $area) {
        Route::get($area.'/reportes', [ReportController::class, 'index'])->defaults('area', $area)
            ->name($area.'.reportes.index');
        Route::get($area.'/reportes/{kind}/descargar', [ReportController::class, 'download'])->where('kind', 'ventas|recibos')
            ->defaults('area', $area)->name($area.'.reportes.download');
    }
    Route::get('libreria/cajas/integracion-v1/{register}', [LegacyCashBridgeController::class, 'show'])
        ->where('register', 'P00[123]')->middleware('can:libreria.arqueos.revisar')->name('libreria.cajas.legacy.show');
    Route::post('libreria/cajas/integracion-v1/{register}', [LegacyCashBridgeController::class, 'confirm'])
        ->where('register', 'P00[123]')->middleware('can:libreria.arqueos.revisar')->name('libreria.cajas.legacy.confirm');
    Route::prefix('libreria/cajas')->name('libreria.cajas.')->controller(CashRegisterController::class)->group(function () {
        Route::get('/', 'index')->middleware('can:libreria.cajas.ver')->name('index');
        Route::post('abrir', 'open')->middleware('can:libreria.cajas.abrir')->name('open');
        Route::post('reabrir', 'reopen')->middleware('can:libreria.cajas.reabrir')->name('reopen');
        Route::post('sesiones/{session}/cerrar', 'close')->whereNumber('session')->middleware('can:libreria.cajas.cerrar')->name('close');
        Route::get('sesiones/{session}/codigo', 'code')->whereNumber('session')->middleware('can:libreria.cajas.ver_codigos')->name('code');
    });
    Route::prefix('libreria/arqueos/{reconciliation}')->whereNumber('reconciliation')->name('libreria.arqueos.')->controller(CashReconciliationController::class)->group(function () {
        Route::get('/', 'show')->name('show');
        Route::get('resumenes/{kind}', 'summary')->where('kind', 'ventas|recibos')->name('summary');
        Route::get('archivos/{kind}', 'download')->where('kind', 'original|entregado|firmado')->name('download');
        Route::post('archivo', 'upload')->name('upload');
        Route::post('plantilla', 'refreshTemplate')->name('template');
        Route::post('revisar', 'review')->name('review');
        Route::post('firmar', 'sign')->name('sign');
    });
    Route::livewire('contaduria/area-trabajo', 'pages::contaduria.workspace')->name('contaduria.workspace');
    Route::livewire('contaduria/kardex', 'pages::contaduria.kardex')->middleware('can:contaduria.productos.ver')->name('contaduria.kardex');
    Route::get('contaduria/catalogos', CatalogController::class)->name('contaduria.catalogos');
    Route::get('contaduria/contadores-dte', [DteCounterController::class, 'index'])->middleware('can:contaduria.contadores.ver')->name('contaduria.contadores.index');
    Route::put('contaduria/contadores-dte/{type}', [DteCounterController::class, 'update'])->middleware('can:contaduria.contadores.editar')->where('type', '01|03')->name('contaduria.contadores.update');
    Route::prefix('contaduria/paquetes')->name('contaduria.paquetes.')->controller(PackageController::class)->group(function () {
        Route::get('/', 'index')->middleware('can:contaduria.paquetes.ver')->name('index');
        Route::get('crear', 'create')->middleware('can:contaduria.paquetes.crear')->name('create');
        Route::get('productos', 'products')->middleware('can:contaduria.paquetes.crear')->name('productos');
        Route::post('/', 'store')->middleware('can:contaduria.paquetes.crear')->name('store');
    });
    Route::prefix('contaduria/catalogos/{catalog}')->name('contaduria.catalogos.registros.')
        ->where(['catalog' => 'cuentas|productos|recibos|clientes|proveedores', 'record' => '[0-9]+'])
        ->middleware(AuthorizeCatalogAction::class)->controller(CatalogRecordController::class)->group(function () {
            Route::get('/', 'index')->name('index');
            Route::get('crear', 'create')->name('create');
            Route::post('/', 'store')->name('store');
            Route::get('{record}/editar', 'edit')->name('edit');
            Route::put('{record}', 'update')->name('update');
            Route::delete('{record}', 'destroy')->name('destroy');
        });
    Route::prefix('libreria/requisiciones')->name('libreria.requisiciones.')->middleware('can:libreria.requisiciones.ver')->group(function () {
        Route::get('/', [RequisitionController::class, 'index'])->name('index');
        Route::get('historial', [RequisitionController::class, 'history'])->name('history');
        Route::middleware(['can:libreria.requisiciones.crear', 'can:libreria.ventas.crear', 'can:libreria.ventas.transmitir'])->group(function () {
            Route::get('productos', SaleProductController::class)->name('products');
            Route::get('paquetes', [SalePackageController::class, 'index'])->name('packages');
            Route::get('paquetes/{package}', [SalePackageController::class, 'show'])->whereNumber('package')->name('packages.show');
            Route::post('disponibilidad', SaleStockController::class)->name('stock');
            Route::get('departamentos', [RequisitionController::class, 'departments'])->name('departments');
            Route::get('empleados', [RequisitionController::class, 'employees'])->name('employees');
            Route::post('cotizar', [RequisitionController::class, 'quote'])->name('quote');
            Route::post('/', [RequisitionController::class, 'store'])->name('store');
        });
        Route::get('{requisition}', [RequisitionController::class, 'show'])->whereNumber('requisition')->name('show');
        Route::get('{requisition}/ticket', [RequisitionController::class, 'ticket'])->whereNumber('requisition')->middleware('can:libreria.requisiciones.descargar')->name('ticket');
    });
    Route::get('libreria/venta', SaleController::class)->middleware('can:libreria.ventas.ver')->name('libreria.venta');
    Route::get('libreria/ventas/{journal}/ticket', SaleTicketController::class)->whereNumber('journal')->middleware('can:libreria.ventas.ver')->name('libreria.ventas.ticket');
    Route::prefix('libreria/ventas/{journal}/invalidacion')->middleware('can:libreria.ventas.invalidar')->whereNumber('journal')->name('libreria.ventas.invalidacion.')->controller(SaleInvalidationController::class)->group(function () {
        Route::get('/', 'show')->name('show');
        Route::post('/', 'store')->name('store');
        Route::post('transmitir', 'transmit')->name('transmit');
        Route::get('json', 'download')->name('download');
    });
    Route::prefix('libreria/ventas')->name('libreria.ventas.')->controller(SaleGenerationController::class)->group(function () {
        Route::post('preparar', 'quote')->middleware('can:libreria.ventas.crear')->name('quote');
        Route::post('/', 'store')->middleware('can:libreria.ventas.crear')->name('store');
        Route::get('historial', 'history')->middleware('can:libreria.ventas.ver')->name('history');
        Route::post('{journal}/guardar-dte', 'retry')->middleware('can:libreria.ventas.reintentar')->whereNumber('journal')->name('retry');
        Route::post('{journal}/transmitir', 'transmit')->middleware('can:libreria.ventas.transmitir')->whereNumber('journal')->name('transmit');
        Route::get('{journal}/json', 'download')->middleware('can:libreria.ventas.descargar')->whereNumber('journal')->name('download');
    });
    Route::prefix('libreria/recibos')->name('libreria.recibos.')->controller(ReceiptController::class)->group(function () {
        Route::get('/', 'index')->middleware('can:libreria.recibos.ver')->name('index');
        Route::get('historial', 'history')->middleware('can:libreria.recibos.ver')->name('history');
        Route::get('personas', 'recipients')->name('recipients');
        Route::get('deudas', 'debts')->name('debts');
        Route::get('cxc', 'cxc')->name('cxc');
        Route::get('preparar', 'prepare')->name('prepare');
        Route::get('cuentas-clientes', 'clientCxc')->name('client_cxc');
        Route::post('/', 'store')->middleware('can:libreria.recibos.crear')->name('store');
        Route::post('conciliar', 'reconcile')->middleware('can:libreria.recibos.conciliar')->name('reconcile');
        Route::get('creditos', 'credits')->middleware('can:libreria.recibos.conciliar')->name('credits');
        Route::post('creditos/{journal}', 'registerCredit')->whereNumber('journal')->middleware('can:libreria.recibos.conciliar')->name('credits.register');
        Route::get('anteriores/{receipt}/ticket', 'legacyTicket')->whereNumber('receipt')->middleware('can:libreria.recibos.descargar')->name('legacy.ticket');
        Route::get('{receipt}/ticket', 'ticket')->whereNumber('receipt')->middleware('can:libreria.recibos.descargar')->name('ticket');
        Route::post('{receipt}/reintentar', 'retry')->whereNumber('receipt')->middleware('can:libreria.recibos.reintentar')->name('retry');
        Route::post('{receipt}/anular', 'annul')->whereNumber('receipt')->middleware('can:libreria.recibos.anular')->name('annul');
    });
    Route::middleware('can:libreria.ventas.crear')->group(function () {
        Route::get('libreria/clientes', SaleClientController::class)->name('libreria.clientes.index');
        Route::get('libreria/productos', SaleProductController::class)->name('libreria.productos.index');
        Route::get('libreria/paquetes', [SalePackageController::class, 'index'])->name('libreria.paquetes.index');
        Route::get('libreria/paquetes/{package}', [SalePackageController::class, 'show'])->whereNumber('package')->name('libreria.paquetes.show');
        Route::post('libreria/venta/disponibilidad', SaleStockController::class)->name('libreria.venta.disponibilidad');
        Route::middleware(LogTuitionLookup::class)->group(function () {
            Route::get('libreria/alumnos', [StudentController::class, 'index'])->name('libreria.alumnos.index');
            Route::get('libreria/alumnos/{student}', [StudentController::class, 'show'])->whereNumber('student')->name('libreria.alumnos.show');
            Route::get('libreria/alumnos/{student}/cuotas', StudentTuitionController::class)->whereNumber('student')->name('libreria.alumnos.cuotas');
        });
    });

    Route::livewire('administracion/roles', 'pages::administracion.roles')->middleware('can:administracion.roles.ver')->name('administracion.roles');
    Route::livewire('cfp/solicitudes', 'pages::cfp.solicitudes')->middleware('can:cfp.solicitudes.ver')->name('cfp.solicitudes');
    Route::get('cfp/solicitudes/{cfp}/vale', [CfpRequestController::class, 'voucher'])->whereNumber('cfp')->middleware('can:cfp.solicitudes.descargar')->name('cfp.solicitudes.vale');
    Route::get('libreria/solicitudes-cfp', [CfpRequestController::class, 'index'])->middleware('can:libreria.solicitudes_cfp.ver')->name('libreria.cfp.index');
    Route::get('libreria/solicitudes-cfp/{cfp}', [CfpRequestController::class, 'show'])->whereNumber('cfp')->middleware('can:libreria.solicitudes_cfp.facturar')->name('libreria.cfp.show');
    Route::livewire('registro/solicitudes', 'pages::registro.solicitudes')->middleware('can:registro.solicitudes.ver')->name('registro.solicitudes');
    Route::get('registro/solicitudes/{registration}/vale', [RegistrationRequestController::class, 'voucher'])->whereNumber('registration')->middleware('can:registro.solicitudes.descargar')->name('registro.solicitudes.vale');
    Route::get('libreria/solicitudes-registro', [RegistrationRequestController::class, 'index'])->middleware('can:libreria.solicitudes_registro.ver')->name('libreria.registro.index');
    Route::get('libreria/solicitudes-registro/{registration}', [RegistrationRequestController::class, 'show'])->whereNumber('registration')->middleware('can:libreria.solicitudes_registro.facturar')->name('libreria.registro.show');
    Route::livewire('administracion/usuarios', 'pages::administracion.usuarios')->middleware('can:administracion.usuarios.ver')->name('administracion.usuarios');
});

require __DIR__.'/settings.php';
require __DIR__.'/auth.php';
