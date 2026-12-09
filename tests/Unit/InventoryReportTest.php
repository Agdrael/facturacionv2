<?php

use App\Http\Middleware\EnsureUserIsEmpleado;
use App\Models\Permission;
use App\Models\Role;
use App\Models\User;
use App\Services\Reports\InventoryReportService;
use App\Services\Reports\ReportExportService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Laravel\WorkOS\Http\Middleware\ValidateSessionWithWorkOS;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\IOFactory;
use Tests\TestCase;

require_once __DIR__.'/../Fixtures/AccessDatabase.php';

uses(TestCase::class);

beforeEach(function () {
    config(['database.default' => 'sqlite', 'database.connections.sqlite' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
    DB::purge('sqlite');
    DB::statement("ATTACH DATABASE ':memory:' AS public");
    DB::statement("ATTACH DATABASE ':memory:' AS inv");
    DB::statement('CREATE TABLE public.productos (id_producto INTEGER PRIMARY KEY, codigo TEXT, descrip TEXT, c_inv TEXT, c_ing TEXT, c_gas TEXT, p_costo TEXT, p_venta TEXT)');
    DB::statement('CREATE TABLE inv.inv_existencias (producto_id INTEGER, bodega_id INTEGER, propiedad TEXT, stock_actual NUMERIC)');
    DB::table('public.productos')->insert([
        ['id_producto' => 1, 'codigo' => '001', 'descrip' => 'Cuaderno, "edición especial"', 'c_inv' => '01105', 'c_ing' => '05101', 'c_gas' => '04110', 'p_costo' => '12.345678', 'p_venta' => '15.500001'],
        ['id_producto' => 2, 'codigo' => '002', 'descrip' => 'Solo consignado', 'c_inv' => null, 'c_ing' => null, 'c_gas' => null, 'p_costo' => null, 'p_venta' => '2.000000'],
        ['id_producto' => 3, 'codigo' => '003', 'descrip' => 'Otra bodega', 'c_inv' => 'I3', 'c_ing' => 'V3', 'c_gas' => 'G3', 'p_costo' => '2', 'p_venta' => '3'],
        ['id_producto' => 4, 'codigo' => '004', 'descrip' => 'Sin existencia', 'c_inv' => 'I4', 'c_ing' => 'V4', 'c_gas' => 'G4', 'p_costo' => '2', 'p_venta' => '3'],
        ['id_producto' => 5, 'codigo' => '005', 'descrip' => '=SUM(1,2)', 'c_inv' => null, 'c_ing' => null, 'c_gas' => null, 'p_costo' => '0.000001', 'p_venta' => null],
    ]);
    foreach ([[1, 1, 'PROPIO', '2.1256'], [1, 1, 'CONSIGNADO', '3.5'], [1, 2, 'PROPIO', '100'], [2, 1, 'CONSIGNADO', '7.1251'],
        [3, 2, 'PROPIO', '999'], [4, 1, 'PROPIO', '0'], [4, 1, 'CONSIGNADO', '-1'], [5, 1, 'PROPIO', '4']] as [$product, $warehouse, $property, $quantity]) {
        DB::table('inv.inv_existencias')->insert(['producto_id' => $product, 'bodega_id' => $warehouse, 'propiedad' => $property, 'stock_actual' => $quantity]);
    }
    $this->withoutVite();
    $this->withoutMiddleware([ValidateSessionWithWorkOS::class, EnsureUserIsEmpleado::class]);
});

function inventoryReportUser(TestCase $test): User
{
    (require database_path('migrations/0001_01_01_000000_create_users_table.php'))->up();
    $user = User::factory()->create();
    grantTestRoles($user);
    $test->actingAs($user);

    return $user;
}

test('inventory reports separate ownership in warehouse one and preserve catalog accounts and precision', function () {
    $user = inventoryReportUser($this);
    $before = DB::table('inv.inv_existencias')->get()->all();

    $own = app(InventoryReportService::class)->build($user, 'propio');
    $consigned = app(InventoryReportService::class)->build($user, 'consignado');

    expect($own['inventory']['table']['headers'])->toBe(['codigo', 'nombre', 'existencia', 'c_inv', 'c_ing', 'c_cos', 'precio_costo', 'precio_venta']);
    expect($own['inventory']['table']['rows'])->toBe([
        ['005', '=SUM(1,2)', '4.0000', null, null, null, '0.000001', null],
        ['001', 'Cuaderno, "edición especial"', '2.1256', '01105', '05101', '04110', '12.345678', '15.500001'],
    ]);
    expect($own['inventory']['quantity'])->toBe('6.1256');
    expect($consigned['inventory']['table']['rows'])->toBe([
        ['001', 'Cuaderno, "edición especial"', '3.5000', '01105', '05101', '04110', '12.345678', '15.500001'],
        ['002', 'Solo consignado', '7.1251', null, null, null, null, '2.000000'],
    ]);
    expect($consigned['inventory']['quantity'])->toBe('10.6251');
    expect(DB::table('inv.inv_existencias')->get()->all())->toEqual($before);
});

test('inventory downloads support CSV PDF and Excel with the same eight columns and safe identifiers', function (string $format) {
    inventoryReportUser($this);

    $response = $this->get(route('contaduria.reportes.inventario', ['property' => 'propio', 'format' => $format]));

    $response->assertOk();
    $bytes = $format === 'pdf' ? $response->getContent() : $response->streamedContent();
    if ($format === 'csv') {
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        expect($bytes)->toStartWith("\xEF\xBB\xBFcodigo,nombre,existencia,c_inv,c_ing,c_cos,precio_costo,precio_venta\r\n");
        expect($bytes)->toContain('001,"Cuaderno, ""edición especial""",2.1256,01105,05101,04110,12.345678,15.500001');
        expect($bytes)->toContain("\"'=SUM(1,2)\"");
    } elseif ($format === 'pdf') {
        $response->assertHeader('Content-Type', 'application/pdf');
        expect($bytes)->toStartWith('%PDF-');
    } else {
        $path = tempnam(sys_get_temp_dir(), 'inventory-report-');
        try {
            File::put($path, $bytes);
            $book = IOFactory::load($path);
            $sheet = $book->getActiveSheet();
            expect($sheet->rangeToArray('A5:H5')[0])->toBe(['codigo', 'nombre', 'existencia', 'c_inv', 'c_ing', 'c_cos', 'precio_costo', 'precio_venta']);
            expect($sheet->getCell('A7')->getValue())->toBe('001');
            expect($sheet->getCell('D7')->getValue())->toBe('01105');
            expect($sheet->getCell('B6')->getValue())->toBe('=SUM(1,2)');
            expect($sheet->getCell('B6')->getDataType())->toBe(DataType::TYPE_STRING);
            expect($sheet->getCell('G7')->getValue())->toBe(12.345678);
            expect($sheet->getCell('C7')->getValue())->toBe(2.1256);
            expect($book->getSheetCount())->toBe(1);
            $book->disconnectWorksheets();
        } finally {
            File::delete($path);
        }
    }
    if (getenv('INVENTORY_REPORT_PREVIEW') === '1') {
        File::ensureDirectoryExists(storage_path('framework/testing'));
        File::put(storage_path('framework/testing/inventory-report.'.$format), $bytes);
    }
})->with(['csv', 'pdf', 'xlsx']);

test('inventory reports use the product consultation permission independently of sales and receipt reports', function () {
    $this->get(route('contaduria.reportes.inventario'))->assertRedirect(route('login'));
    $user = inventoryReportUser($this);
    $role = Role::query()->create(['code' => 'inventory-reader', 'name' => 'Consulta de inventario']);
    $role->permissions()->attach(Permission::query()->where('code', 'contaduria.productos.ver')->sole());
    $user->roles()->sync([$role->id]);
    $user->unsetRelation('roles');

    $this->get(route('contaduria.reportes.index'))->assertOk()->assertSee('Existencias y cuentas contables')->assertDontSee('Período y filtros');
    $this->get(route('contaduria.reportes.inventario', ['property' => 'propio', 'format' => 'csv']))->assertOk();
    $this->getJson(route('contaduria.reportes.inventario', ['property' => 'otro', 'format' => 'exe']))->assertUnprocessable()->assertJsonValidationErrors(['property', 'format']);
    $role->permissions()->detach();
    $this->get(route('contaduria.reportes.inventario', ['property' => 'propio', 'format' => 'csv']))->assertForbidden();
    $this->get(route('contaduria.reportes.index'))->assertForbidden();
    $this->get(route('libreria.reportes.download', 'inventario'))->assertNotFound();
});

test('empty inventory keeps its headers and exports an explicit empty PDF and workbook', function () {
    $user = inventoryReportUser($this);
    DB::table('inv.inv_existencias')->delete();

    $report = app(InventoryReportService::class)->build($user, 'propio');

    expect($report['inventory']['table']['rows'])->toBe([]);
    expect($report['inventory']['quantity'])->toBe('0.0000');
    expect(view('reportes.inventario-pdf', ['report' => $report, 'export' => app(ReportExportService::class)])->render())->toContain('No hay productos con existencia positiva');
    $this->get(route('contaduria.reportes.inventario', ['property' => 'propio', 'format' => 'xlsx']))->assertOk()->assertStreamed();
});
