<?php

namespace App\Services\Access;

use App\Models\User;
use App\Services\Empleado\EmployeeAccessService;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;

/** @phpstan-type AccessState array{key: string, label: string, reason: string} */
class UserAccessDirectory
{
    public const FILTERS = ['pending' => 'Pendientes', 'active' => 'Con acceso', 'rejected' => 'Sin vínculo válido', 'all' => 'Todos'];

    public function __construct(private EmployeeAccessService $employees) {}

    /**
     * @return array{users: LengthAwarePaginator<int, User>, counts: array<string, int>, states: array<int, AccessState>}
     */
    public function listing(string $status, string $search, string $role, int $page): array
    {
        abort_unless(array_key_exists($status, self::FILTERS) && mb_strlen($role) <= 80, 422);
        $accounts = User::query()->select(['id', 'name', 'email'])->withExists('roles')->get();
        $reasons = $this->employees->rejectionReasonsForEmails(array_values($accounts->map(fn (User $user): string => $user->email)->all()));
        $counts = ['pending' => 0, 'active' => 0, 'rejected' => 0, 'all' => $accounts->count()];
        $states = [];
        $ids = [];
        $words = preg_split('/\s+/u', $this->normalize(mb_substr(trim($search), 0, 100)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        foreach ($accounts as $user) {
            $reason = $reasons[$user->email];
            $key = $reason !== null ? 'rejected' : ($user->getAttribute('roles_exists') ? 'active' : 'pending');
            $counts[$key]++;
            $states[$user->id] = ['key' => $key, 'label' => $key === 'pending' ? 'Pendiente' : self::FILTERS[$key],
                'reason' => $reason ?? ($key === 'pending' ? 'Empleado válido · Sin roles asignados' : 'Empleado válido · Roles asignados')];
            if ($status !== 'all' && $status !== $key) {
                continue;
            }
            $text = $this->normalize($user->name.' '.$user->email);
            foreach ($words as $word) {
                if (! str_contains($text, $word)) {
                    continue 2;
                }
            }
            $ids[] = $user->id;
        }
        $query = User::query()->with('roles')->whereIntegerInRaw('id', $ids)
            ->when($role !== '', fn ($query) => $query->whereHas('roles', fn ($roles) => $roles->where('code', $role)));
        if ($status === 'pending') {
            $query->orderByDesc('created_at')->orderByDesc('id');
        } else {
            $query->orderBy('name')->orderBy('id');
        }

        return ['users' => $query->paginate(20, ['*'], 'page', $page), 'counts' => $counts, 'states' => $states];
    }

    private function normalize(string $value): string
    {
        return Str::lower(Str::ascii($value));
    }
}
