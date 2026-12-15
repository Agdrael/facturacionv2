<?php

namespace App\Exceptions;

use Illuminate\Validation\ValidationException;

class VatBookReviewRequired extends ValidationException
{
    /** @var array<string, mixed> */
    public array $review = [];
}
