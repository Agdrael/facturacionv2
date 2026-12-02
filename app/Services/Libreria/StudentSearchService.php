<?php

namespace App\Services\Libreria;

use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;

class StudentSearchService
{
    private const DIACRITICS = [
        'á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n',
        'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U', 'Ü' => 'U', 'Ñ' => 'N',
        "\u{0301}" => '', "\u{0308}" => '', "\u{0303}" => '',
    ];

    /** @param literal-string $alias */
    public function apply(Builder $query, string $search, string $alias = 'students'): void
    {
        $search = trim($search);
        if ($search === '') {
            return;
        }
        if (ctype_digit($search)) {
            $query->where($alias.'.student_id', $search);

            return;
        }
        $query->where(function (Builder $names) use ($search, $alias): void {
            foreach (preg_split('/\s+/u', $search) ?: [] as $word) {
                $names->where(function (Builder $part) use ($word, $alias): void {
                    foreach (['first_name', 'middle_name', 'last_name'] as $column) {
                        $part->orWhere(function (Builder $field) use ($alias, $column, $word): void {
                            $this->whereTextContains($field, $alias.'.'.$column, $word);
                        });
                    }
                });
            }
        });
    }

    /** @param literal-string $column */
    public function whereTextContains(Builder $query, string $column, string $search): void
    {
        $expression = $column;
        $bindings = [];
        foreach (self::DIACRITICS as $accent => $letter) {
            $expression = 'REPLACE('.$expression.', ?, ?)';
            $bindings[] = $accent;
            $bindings[] = $letter;
        }
        $query->whereRaw('LOWER('.$expression.') LIKE ?', [...$bindings, '%'.Str::lower(strtr(trim($search), self::DIACRITICS)).'%']);
    }
}
