<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Services\Access\AccessControlService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RequisitionControlSeeder extends Seeder
{
    public function run(AccessControlService $access): void
    {
        DB::transaction(function () use ($access): void {
            $access->synchronize();
            if (! DB::table('libreria.requisition_settings')->insertOrIgnore(['key' => 'initialized-v1', 'value' => json_encode(true)])) {
                return;
            }
            foreach (['libreria' => ['ver', 'crear', 'descargar'], 'contador' => ['ver', 'ver_todas', 'descargar']] as $role => $actions) {
                Role::query()->where('code', $role)->sole()->permissions()->syncWithoutDetaching(
                    Permission::query()->whereIn('code', array_map(fn ($action) => 'libreria.requisiciones.'.$action, $actions))->pluck('id')->all(),
                );
            }
        });
    }
}
