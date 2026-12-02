<?php

namespace Database\Seeders;

use App\Models\Contaduria\Producto;
use App\Services\Libreria\TuitionProductService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class ServiciosAcademicosSeeder extends Seeder
{
    protected const string CONCEPT = 'colegiatura';

    protected const string PREFIX = 'COL';

    /** @var array<string, array{string, string}> */
    private const ASSIGNMENTS = [
        'COL-001' => ['Parvularia 4', ''],
        'COL-002' => ['Parvularia 5', ''],
        'COL-003' => ['Parvularia 6', ''],
        'COL-004' => ['1°', ''],
        'COL-005' => ['2°', ''],
        'COL-006' => ['3°', ''],
        'COL-007' => ['4°', ''],
        'COL-008' => ['5°', ''],
        'COL-009' => ['6°', ''],
        'COL-010' => ['7°', ''],
        'COL-011' => ['8°', ''],
        'COL-012' => ['9°', ''],
        'COL-013' => ['1er. Año', 'Bachillerato General'],
        'COL-014' => ['2° Año', 'Bachillerato General'],
        'COL-015' => ['1er. Año', 'Electrónica'],
        'COL-016' => ['2° Año', 'Electrónica'],
        'COL-017' => ['3er. Año', 'Electrónica'],
        'COL-018' => ['1er. Año', 'Informática'],
        'COL-019' => ['2° Año', 'Informática'],
        'COL-020' => ['3er. Año', 'Informática'],
        'COL-021' => ['1er. Año', 'Electromecánica'],
        'COL-022' => ['2° Año', 'Electromecánica'],
        'COL-023' => ['3er. Año', 'Electromecánica'],
        'COL-024' => ['1er. Año', 'Diseño Gráfico'],
        'COL-025' => ['2° Año', 'Diseño Gráfico'],
        'COL-026' => ['3er. Año', 'Diseño Gráfico'],
        'COL-027' => ['1er. Año', 'Salud'],
        'COL-028' => ['2° Año', 'Salud'],
    ];

    public function run(): void
    {
        $grades = DB::connection('plataforma')->table('academico.grados')->pluck('codigo')->all();
        DB::transaction(function () use ($grades): void {
            $codes = array_map(fn (string $code): string => str_replace('COL-', static::PREFIX.'-', $code), array_keys(self::ASSIGNMENTS));
            $products = Producto::query()->whereIn('codigo', $codes)->lockForUpdate()->get()->groupBy('codigo');
            $rows = [];
            $now = now();
            foreach (self::ASSIGNMENTS as $code => [$title, $specialty]) {
                $code = str_replace('COL-', static::PREFIX.'-', $code);
                $matches = $products->get($code);
                if ($matches === null || $matches->count() !== 1) {
                    $seeder = static::CONCEPT === 'matricula' ? 'MatriculasAcademicasSeeder' : 'ProductosColegiaturaSeeder';
                    throw new RuntimeException('Debe existir un único producto '.$code.'. Ejecuta primero '.$seeder.' o corrige el catálogo.');
                }
                $product = $matches->sole();
                if ($product->getAttribute('grupo') !== 'COLEGIATURA' || $product->getAttribute('tipo_prod') !== 'S'
                    || $product->getAttribute('tipo_prec') !== 'F' || $product->getAttribute('iva2') !== 'E') {
                    throw new RuntimeException('El producto '.$code.' debe ser un servicio de colegiatura exento y de precio fijo.');
                }
                $gradeCode = match ($title) {
                    'Parvularia 4' => 'PARV4', 'Parvularia 5' => 'PARV5', 'Parvularia 6' => 'PARV6',
                    '1°' => 'G1', '2°' => 'G2', '3°' => 'G3', '4°' => 'G4', '5°' => 'G5',
                    '6°' => 'G6', '7°' => 'G7', '8°' => 'G8', '9°' => 'G9',
                    '1er. Año' => 'B1', '2° Año' => 'B2', '3er. Año' => 'B3',
                };
                if (! in_array($gradeCode, $grades, true)) {
                    throw new RuntimeException('No se encontró el grado '.$title.' en la plataforma.');
                }
                foreach (TuitionProductService::configuredGradeIds($gradeCode) as $gradeId) {
                    $specialties = $specialty === 'Informática' ? ['Informática', 'Desarrollo de Software'] : [$specialty];
                    foreach ($specialties as $name) {
                        $rows[] = [
                            'producto_id' => $product->getKey(), 'grado_id' => $gradeId,
                            'especialidad' => TuitionProductService::normalize($name), 'financiamiento' => 'normal',
                            'concepto' => static::CONCEPT, 'created_at' => $now, 'updated_at' => $now,
                        ];
                    }
                }
            }
            if (static::CONCEPT === 'matricula') {
                DB::table('libreria.servicios_academicos')->insertOrIgnore($rows);
            } else {
                DB::table('libreria.servicios_academicos')->upsert($rows,
                    ['grado_id', 'especialidad', 'financiamiento', 'concepto'], ['producto_id', 'updated_at']);
            }
            // V1 shares tuition income accounts; each funding source keeps its own academic balances.
            foreach (['beca', 'bienhechor'] as $funding) {
                DB::table('libreria.servicios_academicos')->insertOrIgnore(array_map(
                    fn (array $row): array => array_replace($row, ['financiamiento' => $funding]), $rows,
                ));
            }
        });
    }
}
