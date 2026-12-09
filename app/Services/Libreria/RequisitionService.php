<?php

namespace App\Services\Libreria;

use App\Http\Resources\Libreria\SaleClientResource;
use App\Models\Libreria\Cliente;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use stdClass;

class RequisitionService
{
    public const RECEIVER = 'Asociacion Institucion Salesiana';

    public const CREDIT_ACCOUNT = '110204010122';

    public function authorizeCreation(User $user): void
    {
        abort_unless($user->can('libreria.requisiciones.crear') && $user->can('libreria.ventas.crear') && $user->can('libreria.ventas.transmitir'), 403);
    }

    /** @return array<string, mixed> */
    public function receiver(): array
    {
        $client = Cliente::query()->whereRaw('UPPER(TRIM(nombre)) = ?', ['CLIENTES VARIOS'])->sole();
        $data = SaleClientResource::make($client)->resolve();
        $documents = (array) $data['documents'];
        $type = filled($documents['13'] ?? null) ? '13' : (filled($documents['36'] ?? null) ? '36' : null);

        return [...$data, 'name' => self::RECEIVER, 'documentType' => $type, 'document' => $type === null ? null : $documents[$type]];
    }

    /** Internal fields are excluded before building the fiscal document.
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function fiscalData(array $data): array
    {
        foreach ($data['items'] as $index => $item) {
            if (! empty($item['tuition']) || ! empty($item['registrationRequestLineId']) || ! empty($item['cfpRequestLineId']) || (float) ($item['discount'] ?? 0) !== 0.0) {
                throw ValidationException::withMessages(['items.'.$index => 'Requisiciones no admite cuotas, solicitudes ni descuentos adicionales por línea.']);
            }
        }
        if (! empty($data['registrationRequestId']) || ! empty($data['cfpRequestId'])) {
            throw ValidationException::withMessages(['items' => 'No se pueden importar solicitudes en una requisición.']);
        }

        $operation = $data['operation'] ?? '1';
        if (! in_array($operation, ['1', '2'], true)) {
            throw ValidationException::withMessages(['operation' => 'Selecciona contado o crédito para la requisición.']);
        }
        unset($data['internalObservation']);

        return [...$data, 'client' => $this->receiver(), 'observation' => null, 'operation' => $operation, 'installments' => $operation === '2' ? $data['installments'] : 1, 'term' => $operation === '2' ? $data['term'] : null,
            'document' => ['type' => '01', 'date' => now('America/El_Salvador')->toDateString(), 'discount' => '20', 'account' => '11010101', 'thirdPartyType' => null, 'thirdPartyDocument' => null],
            'items' => array_map(fn (array $item): array => array_intersect_key($item, array_flip(['productId', 'quantity', 'netPrice', 'lineKey'])) + ['discount' => 0], $data['items'])];
    }

    /** @param array<string, mixed> $data
     * @return array<string, array<string, mixed>>
     */
    public function snapshots(array $data): array
    {
        $connection = DB::connection('dtesantacecilia');
        $departments = $connection->table('public.departamentos')->whereIn('id', array_column($data['items'], 'departmentId'))->get(['id', 'nombre'])->keyBy('id');
        $employees = $connection->table('public.empleados')->whereIn('empleado_id', array_merge(array_column($data['items'], 'requesterId'), array_column($data['items'], 'authorizerId')))->get(['empleado_id', 'nombre_completo', 'codigo'])->keyBy('empleado_id');
        $result = [];
        foreach ($data['items'] as $index => $item) {
            $department = $departments->get($item['departmentId'] ?? null);
            $requester = $employees->get($item['requesterId'] ?? null);
            $authorizer = $employees->get($item['authorizerId'] ?? null);
            if ($department === null || $requester === null || $authorizer === null || ! Str::isUuid($item['lineKey'] ?? '') || isset($result[$item['lineKey']])) {
                throw ValidationException::withMessages(['items.'.$index => 'Completa departamento, solicitante y autorizador válidos para cada línea.']);
            }
            $result[$item['lineKey']] = [
                'department_id' => $department->id, 'department_name' => $department->nombre,
                'requester_id' => $requester->empleado_id, 'requester_name' => $requester->nombre_completo, 'requester_code' => $requester->codigo,
                'authorizer_id' => $authorizer->empleado_id, 'authorizer_name' => $authorizer->nombre_completo, 'authorizer_code' => $authorizer->codigo,
                'observation' => $item['internalObservation'] ?? null,
            ];
        }

        return $result;
    }

    /** @param array<string, mixed> $data
     * @param  array<string, array<string, mixed>>  $snapshots
     * @param  array<string, int>  $lineIds
     */
    public function record(array $data, array $snapshots, array $lineIds, int $saleId, int $journalId, User $user): void
    {
        $id = DB::table('libreria.requisiciones')->insertGetId([
            'venta_id' => $saleId, 'venta_dte_id' => $journalId, 'user_id' => $user->id,
            'actor_name' => $user->name, 'observation' => $data['internalObservation'] ?? null,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        foreach ($snapshots as $key => $snapshot) {
            DB::table('libreria.requisicion_detalles')->insert([...$snapshot, 'requisicion_id' => $id, 'line_key' => $key, 'venta_detalle_id' => $lineIds[$key]]);
        }
    }

    public function globalAccess(User $user): bool
    {
        return $user->hasRole(['admin', 'contador']) && $user->can('libreria.requisiciones.ver_todas');
    }

    public function authorized(User $user, int $id): stdClass
    {
        abort_unless($user->can('libreria.requisiciones.ver'), 403);
        $row = DB::table('libreria.requisiciones as r')->join('libreria.ventas as v', 'v.id', '=', 'r.venta_id')->where('r.id', $id)
            ->when(! $this->globalAccess($user), fn ($query) => $query->where('v.caja', (string) $user->getAttribute('puntoventa')))
            ->first(['r.*', 'v.caja']);
        abort_if($row === null, 404);

        return $row;
    }

    /** @return array<string, mixed> */
    public function detail(stdClass $row): array
    {
        return ['folio' => 'REQ-'.str_pad((string) $row->id, 6, '0', STR_PAD_LEFT), 'observation' => $row->observation,
            'lines' => DB::table('libreria.requisicion_detalles as r')->join('libreria.venta_detalles as d', 'd.id', '=', 'r.venta_detalle_id')->where('r.requisicion_id', $row->id)->orderBy('d.id')
                ->get(['r.*', 'd.nombre as product_name', 'd.cantidad as quantity', 'd.valor_final as amount'])->map(fn ($line) => (array) $line)->all()];
    }

    /** @return list<array{id: int|string, name: string, code: string}> */
    public function search(string $kind, string $search): array
    {
        $departments = $kind === 'departments';
        $rows = DB::connection('dtesantacecilia')->table($departments ? 'public.departamentos' : 'public.empleados')
            ->get($departments ? ['id', 'nombre as name'] : ['empleado_id as id', 'nombre_completo as name', 'codigo as code']);
        $words = preg_split('/\\s+/u', Str::lower(Str::ascii(trim($search))), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values($rows->filter(function ($row) use ($words): bool {
            $text = Str::lower(Str::ascii($row->name.' '.($row->code ?? $row->id)));

            return collect($words)->every(fn ($word) => str_contains($text, $word));
        })->sortBy('name')->take(30)->map(fn ($row): array => ['id' => $departments ? (int) $row->id : (string) $row->id, 'name' => (string) $row->name, 'code' => (string) ($row->code ?? $row->id)])->values()->all());
    }
}
