<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Services\Access\AccessControlService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RegistrationControlSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(AccessControlService $access): void
    {
        DB::transaction(function () use ($access): void {
            $access->synchronize();
            if (! DB::table('libreria.registro_settings')->insertOrIgnore(['key' => 'initialized-v1', 'value' => json_encode(true)])) {
                return;
            }
            Role::query()->where('code', 'libreria')->sole()->permissions()->syncWithoutDetaching(
                Permission::query()->whereIn('code', ['libreria.solicitudes_registro.ver', 'libreria.solicitudes_registro.facturar'])->pluck('id')->all(),
            );
        });
    }
}
