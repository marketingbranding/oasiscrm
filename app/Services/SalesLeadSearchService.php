<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;

class SalesLeadSearchService
{
    public function __construct(private readonly PhoneNormalizationService $phones) {}

    public function apply(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);

        if ($term === '') {
            return $query;
        }

        $digits = preg_replace('/\D+/', '', $term) ?? '';
        $phone = strlen($digits) >= 4 ? $this->phones->normalize($term) : null;

        return $query->where(function (Builder $search) use ($term, $phone): void {
            $search->where('customer_name', 'like', $term.'%');

            if ($phone !== null) {
                $search->orWhere('normalized_phone', 'like', $phone.'%');
            }
        });
    }
}
