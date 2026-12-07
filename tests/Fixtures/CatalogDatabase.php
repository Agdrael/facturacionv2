<?php

use App\Http\Middleware\EnsureUserIsEmpleado;
use App\Http\Middleware\ResolvePuntoVentaById;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Laravel\WorkOS\Http\Middleware\ValidateSessionWithWorkOS;
use Tests\TestCase;

require_once __DIR__.'/AccessDatabase.php';

function prepareLegacyCatalogs(): Connection
{
    $db = DB::connection();
    $db->statement("ATTACH DATABASE ':memory:' AS public");
    $db->statement("ATTACH DATABASE ':memory:' AS libreria");
    (require database_path('migrations/2026_10_21_200430_create_clientes_table.php'))->up();
    $schema = $db->getSchemaBuilder();
    $schema->create('public.catalogo_contabilidad', function (Blueprint $table) {
        $table->increments('id_catalogo');
        $table->string('cuenta', 32);
        $table->integer('nivel')->nullable();
        $table->string('terminal', 1)->nullable();
        $table->string('tipo_saldo', 1)->nullable();
        $table->string('descripcion', 100)->nullable();
        $table->string('cuenta2')->nullable();
    });
    $schema->create('public.productos', function (Blueprint $table) {
        $table->increments('id_producto');
        foreach (['codigo', 'descrip', 'abreviado', 'grupo', 'ubicacion', 'ubica2', 'cod_prov', 'tipo_prod',
            'tipo_prec', 'unidad', 'iva2', 'iva', 'c_inv', 'c_gas', 'c_ing', 'libreria',
            'codigo_proveedor', 'yellow_w_descuento', 'procedencia', 'linea'] as $column) {
            $table->string($column)->nullable();
        }
        foreach (['p_costo', 'p_venta', 'cos_consig'] as $column) {
            $table->decimal($column, 26, 6)->nullable();
        }
        foreach (['ex_fisica', 'ex_actual', 'ex_virtual', 'ex_virtcon', 'fis_consig', 'ex_consig', 'ex_minima', 'ex_maxima'] as $column) {
            $table->integer($column)->nullable();
        }
        foreach (['descuento', 'yellow_w', 'servicio'] as $column) {
            $table->boolean($column)->nullable();
        }
        $table->timestamp('fecha_modificacion')->nullable();
    });
    $schema->create('public.catalogo_recibos', function (Blueprint $table) {
        $table->increments('id');
        $table->string('nombre_recibo')->nullable();
        $table->string('cuenta_abono')->nullable();
        $table->integer('precio')->nullable();
    });
    $schema->create('public.clientes', function (Blueprint $table) {
        $table->increments('id');
        foreach (['nombre', 'cliente', 'direccion', 'telefono1', 'telefono2', 'r_fiscal', 'nit', 'dui', 'otro_doc',
            'giro', 'cta_cte', 'cod_emp', 'retiene', 'actividad', 'establecim', 'email', 'depa', 'muni', 'nombre_comercial', 'tamaño'] as $column) {
            $table->string($column)->nullable();
        }
        foreach (['codigo', 'id_nacionalidad', 'id_distrito', 'id_municipio'] as $column) {
            $table->integer($column)->nullable();
        }
        $table->double('saldo')->nullable();
    });
    $schema->create('public.proveedores', function (Blueprint $table) {
        $table->increments('id_proveedor');
        $table->string('nombre_proveedor', 64);
        $table->integer('id_nacionalidad');
        foreach (['n_comercial', 'contacto', 'domiciliado', 'direccion', 'id_departamento', 'municipio',
            'telefono', 'telefono2', 'nit', 'dui', 'r_fiscal', 'giro', 'cuenta', 'tamaño'] as $column) {
            $table->string($column)->nullable();
        }
        $table->integer('codigo_act_economica')->nullable();
        $table->string('codigo_distrito')->nullable();
        $table->string('correo_electronico')->nullable()->unique();
        $table->timestamp('fecha_creacion')->useCurrent();
        $table->timestamp('fecha_actualizacion')->nullable();
    });
    $schema->create('public.recibos', function (Blueprint $table) {
        $table->increments('id');
        $table->string('cuenta_cargo')->nullable();
        $table->string('cuenta_abono')->nullable();
    });
    foreach ([['nacionalidades', 'id_nacionalidad', 'nacionalidad'], ['distritos', 'distrito_id', 'nombre'], ['municipios', 'municipio_id', 'nombre']] as [$name, $key, $label]) {
        $schema->create('public.'.$name, function (Blueprint $table) use ($key, $label) {
            $table->increments($key);
            $table->string($label);
        });
        $db->table('public.'.$name)->insert([$key => 1, $label => $name === 'nacionalidades' ? 'El Salvador' : 'Referencia de prueba']);
    }

    $dte = DB::connection('dtesantacecilia');
    $dte->statement("ATTACH DATABASE ':memory:' AS public");
    foreach (['012', '019'] as $number) {
        $dte->getSchemaBuilder()->create('public.CAT-'.$number, function (Blueprint $table) {
            $table->string('codigo');
            $table->string('valores');
        });
    }
    $dte->table('public.CAT-012')->insert([
        ['codigo' => '05', 'valores' => 'La Libertad'], ['codigo' => '01', 'valores' => 'Otro departamento'],
    ]);
    $dte->table('public.CAT-019')->insert(['codigo' => '12345', 'valores' => 'Actividad de prueba']);
    $dte->getSchemaBuilder()->create('public.municipios', function (Blueprint $table) {
        $table->increments('id_muni');
        $table->string('codigo');
        $table->string('nombre');
        $table->string('departamento_codigo');
    });
    $dte->getSchemaBuilder()->create('public.distritos', function (Blueprint $table) {
        $table->increments('id');
        $table->string('nombre');
        $table->string('departamento_codigo');
        $table->integer('municipio_codigo');
    });
    $dte->table('public.municipios')->insert([
        ['codigo' => '09', 'nombre' => 'La Libertad Sur', 'departamento_codigo' => '05'],
        ['codigo' => '01', 'nombre' => 'Otro municipio', 'departamento_codigo' => '05'],
        ['codigo' => '01', 'nombre' => 'Municipio del otro departamento', 'departamento_codigo' => '01'],
    ]);
    $dte->table('public.distritos')->insert([
        ['id' => 7, 'nombre' => 'Santa Tecla', 'departamento_codigo' => '05', 'municipio_codigo' => 9],
        ['id' => 8, 'nombre' => 'Otro distrito', 'departamento_codigo' => '01', 'municipio_codigo' => 1],
    ]);

    return $db;
}

function authenticateCatalogUser(TestCase $test): void
{
    $test->withoutMiddleware([ValidateSessionWithWorkOS::class, EnsureUserIsEmpleado::class, ResolvePuntoVentaById::class]);
    $test->actingAs(User::factory()->make(['id' => 1]));
    grantTestRoles(auth()->user());
}

/** @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function catalogSharedClient(array $overrides = []): array
{
    return array_replace([
        'nombre' => 'Cliente de prueba', 'direccion' => 'Dirección de prueba', 'telefono_1' => '2222-3333',
        'telefono_2' => null, 'email' => 'cliente@example.test', 'nacionalidad' => 'El Salvador',
        'departamento' => '05', 'distrito' => '7', 'municipio' => '09', 'domiciliado' => 1, 'credito' => 0,
        'tipo_cliente' => 'normal', 'tamano' => 'P', 'cuenta_contable' => '11010101',
    ], $overrides);
}
