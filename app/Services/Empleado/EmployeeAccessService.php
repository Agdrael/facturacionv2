<?php

namespace App\Services\Empleado;

use App\Models\Dte\Empleado;
use App\Models\User;

class EmployeeAccessService
{
    /**
     * Create a new class instance.
     */
    public function __construct()
    {
        //
    }

    public function employeeFor(?User $user): ?Empleado
    {
        if ($user === null) {
            return null;
        }
        $email = $this->normalizeEmail($user->email);
        if ($email === null || ! $this->hasAllowedDomain($email)) {
            return null;
        }

        return Empleado::query()
            ->where('correo', $email)
            ->first();
    }

    /**
     * @param  list<string>  $emails
     * @return array<string, string|null>
     */
    public function rejectionReasonsForEmails(array $emails): array
    {
        $reasons = [];
        $originals = [];
        foreach (array_unique($emails) as $original) {
            $email = $this->normalizeEmail($original);
            if ($email === null) {
                $reasons[$original] = 'Correo no válido';
            } elseif (! $this->hasAllowedDomain($email)) {
                $reasons[$original] = 'Dominio no permitido';
            } else {
                $reasons[$original] = 'Empleado no encontrado en DTE';
                $originals[$email][] = $original;
            }
        }
        foreach (array_chunk(array_keys($originals), 500) as $batch) {
            foreach (Empleado::query()->whereIn('correo', $batch)->distinct()->pluck('correo') as $email) {
                foreach ($originals[$this->normalizeEmail((string) $email) ?? ''] ?? [] as $original) {
                    $reasons[$original] = null;
                }
            }
        }

        return $reasons;
    }

    private function normalizeEmail(string $email): ?string
    {
        $email = trim($email);
        $email = strtolower($email);

        return filter_var($email, FILTER_VALIDATE_EMAIL) ? $email : null;
    }

    private function hasAllowedDomain(string $email): bool
    {
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $domain = strrchr($email, '@');

        return $domain !== false && strtolower(substr($domain, 1)) === config('employee-access.allowed_domain');
    }
}
