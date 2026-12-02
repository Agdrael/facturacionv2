<?php

namespace App\Services\Libreria;

class SchoolYear
{
    public static function display(int|string|null $internalYear): ?int
    {
        $year = filter_var($internalYear, FILTER_VALIDATE_INT);

        return $year === false || $year < 1 ? null : $year + 1;
    }

    public static function description(string $description, int|string|null $internalYear): string
    {
        $displayYear = self::display($internalYear);
        $suffix = ' · '.$internalYear;

        return $displayYear !== null && str_ends_with($description, $suffix)
            ? substr($description, 0, -strlen($suffix)).' · '.$displayYear
            : $description;
    }
}
