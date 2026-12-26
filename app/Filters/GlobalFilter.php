<?php

namespace App\Filters;

use Illuminate\Database\Eloquent\Builder;
use Spatie\QueryBuilder\Filters\Filter;

class GlobalFilter implements Filter
{
    protected array $searchableFields;

    public function __construct(array $searchableFields)
    {
        $this->searchableFields = $searchableFields;
    }

    public function __invoke(Builder $query, mixed $value, string $property): void
    {
        // A comma in the text arrives already split into parts.
        $value = is_array($value) ? implode(',', $value) : $value;

        if (! empty($value)) {
            $query->where(function (Builder $query) use ($value) {
                foreach ($this->searchableFields as $field) {
                    $query->orWhere($field, 'ilike', '%'.$value.'%');
                }
            });
        }
    }
}
