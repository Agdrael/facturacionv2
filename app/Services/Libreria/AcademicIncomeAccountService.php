<?php

namespace App\Services\Libreria;

use Carbon\CarbonInterface;

class AcademicIncomeAccountService
{
    /** @var array<string, string> */
    private const DEFERRED = [
        'PARV5' => '210601020101', 'PARV6' => '210601020102', 'PARV4' => '210601020103',
        'G1' => '210601020201', 'G2' => '210601020202', 'G3' => '210601020203',
        'G4' => '210601020301', 'G5' => '210601020302', 'G6' => '210601020303',
        'G7' => '210601020401', 'G8' => '210601020402', 'G9' => '210601020403',
        'AG1' => '210601020501', 'AG2' => '210601020502',
        'AT1' => '210601020601', 'AT2' => '210601020602', 'AT3' => '210601020603',
    ];

    public function isDeferred(int $balanceYear, int $month, CarbonInterface $issuedAt): bool
    {
        return $month >= 2 && $month <= 11
            && (SchoolYear::display($balanceYear) * 100 + $month) > ($issuedAt->year * 100 + $issuedAt->month);
    }

    public function deferredAccount(string $gradeCode, string $specialty): ?string
    {
        if (preg_match('/^B([123])$/', $gradeCode, $matches)) {
            $track = match (TuitionProductService::normalize($specialty)) {
                'comunicaciones', 'salud', 'bachillerato general' => 'AG',
                'electronica', 'electromecanica', 'diseno grafico', 'informatica', 'sistemas informaticos', 'desarrollo de software' => 'AT',
                default => null,
            };
            $gradeCode = $track === null ? '' : $track.$matches[1];
        }

        return self::DEFERRED[$gradeCode] ?? null;
    }
}
