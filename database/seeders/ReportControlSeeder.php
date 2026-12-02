<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Services\Access\AccessControlService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class ReportControlSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(AccessControlService $access): void
    {
        DB::transaction(function () use ($access): void {
            $access->synchronize();
            if (! DB::table('libreria.report_settings')->insertOrIgnore(['key' => 'initialized-v1', 'value' => 'true'])) {
                return;
            }
            foreach (config('reports.role_permissions') as $code => $permissions) {
                Role::query()->where('code', $code)->sole()->permissions()->syncWithoutDetaching(
                    Permission::query()->whereIn('code', $permissions)->pluck('id')->all(),
                );
            }
        });
    }
}
