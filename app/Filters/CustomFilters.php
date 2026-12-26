<?php

namespace App\Filters;

use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\Filters\Filter;

class CustomFilters implements Filter
{
    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        if (str_starts_with($value, 'begins_with(')) {
            $value = str_replace(['begins_with(', ')'], '', $value);
            $query->where($property, 'ilike', "$value%");
        } elseif (str_starts_with($value, 'ends_with(')) {
            $value = str_replace(['ends_with(', ')'], '', $value);
            $query->where($property, 'ilike', "%$value");
        } elseif (str_starts_with($value, 'different_than(')) {
            $value = str_replace(['different_than(', ')'], '', $value);
            $query->where($property, '!=', $value);
        } else {
            $query->where($property, $value);
        }
    }
}
