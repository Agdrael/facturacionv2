<?php

namespace App\Services\Contaduria;

use App\Models\User;

class WorkspaceModuleRegistry
{
    public function __construct(private CatalogRegistry $catalogs) {}

    /** @return array<string, array{label: string, component: string, permission: string}> */
    public function all(): array
    {
        $modules = [];
        foreach ($this->catalogs->all() as $slug => $catalog) {
            $modules[$slug] = ['label' => $catalog->title, 'component' => 'workspace.catalog', 'permission' => 'contaduria.'.$slug.'.ver'];
        }

        return $modules + [
            'paquetes' => ['label' => 'Paquetes', 'component' => 'workspace.packages', 'permission' => 'contaduria.paquetes.ver'],
            'contadores' => ['label' => 'Contadores DTE', 'component' => 'workspace.counters', 'permission' => 'contaduria.contadores.ver'],
        ];
    }

    /** @return array<string, array{label: string, component: string, permission: string}> */
    public function available(User $user): array
    {
        return array_filter($this->all(), fn (array $module): bool => $user->can($module['permission']));
    }

    public function allowed(User $user, string $slug): bool
    {
        $module = $this->all()[$slug] ?? null;

        return $module !== null && $user->can($module['permission']);
    }

    /** @return array{label: string, component: string, permission: string} */
    public function authorize(User $user, string $slug): array
    {
        abort_unless($this->allowed($user, $slug), 403);

        return $this->all()[$slug];
    }
}
