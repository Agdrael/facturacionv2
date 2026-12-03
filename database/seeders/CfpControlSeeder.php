<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Services\Access\AccessControlService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class CfpControlSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(AccessControlService $access): void
    {
        DB::transaction(function () use ($access): void {
            $access->synchronize();
            if (! DB::table('libreria.cfp_settings')->insertOrIgnore(['key' => 'initialized-v1', 'value' => json_encode(true)])) {
                return;
            }
            Role::query()->where('code', 'cfp')->sole()->permissions()->syncWithoutDetaching(
                Permission::query()->where('code', 'like', 'cfp.solicitudes.%')->where('code', '!=', 'cfp.solicitudes.ver_todas')->pluck('id')->all(),
            );
            Role::query()->where('code', 'libreria')->sole()->permissions()->syncWithoutDetaching(
                Permission::query()->whereIn('code', ['libreria.solicitudes_cfp.ver', 'libreria.solicitudes_cfp.facturar'])->pluck('id')->all(),
            );
        });
    }
}
