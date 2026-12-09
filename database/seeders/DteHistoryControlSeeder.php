<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Services\Access\AccessControlService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class DteHistoryControlSeeder extends Seeder
{
    public function run(AccessControlService $access): void
    {
        DB::transaction(function () use ($access): void {
            $access->synchronize();
            if (! DB::table('libreria.report_settings')->insertOrIgnore(['key' => 'dte-history-access-v1', 'value' => 'true'])) {
                return;
            }
            foreach (['libreria' => ['ver', 'imprimir'], 'contador' => ['ver', 'ver_todos', 'imprimir']] as $role => $actions) {
                Role::query()->where('code', $role)->sole()->permissions()->syncWithoutDetaching(
                    Permission::query()->whereIn('code', array_map(fn ($action) => 'libreria.dtes.'.$action, $actions))->pluck('id')->all(),
                );
            }
        });
    }
}
