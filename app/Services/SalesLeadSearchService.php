<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;

class SalesLeadSearchService
{
    public function __construct(private readonly PhoneNormalizationService $phones) {}

    private function escapeLike(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }

    public function apply(Builder $query, ?string $term): Builder
    {
        $term = trim((string) $term);

        if ($term === '') {
            return $query;
        }

        $digits = preg_replace('/\D+/', '', $term) ?? '';
        $escapedTerm = $this->escapeLike($term);
        $namePrefix = $escapedTerm.'%';
        $nameWord = '% '.$escapedTerm.'%';
        $nameHyphenWord = '%-'.$escapedTerm.'%';
        $phone = null;
        $phoneSuffix = null;

        if (strlen($digits) >= 4) {
            $isPhonePrefix = str_starts_with($term, '08')
                || str_starts_with($term, '628')
                || str_starts_with($term, '+62');

            if ($isPhonePrefix) {
                $phone = $this->escapeLike((string) $this->phones->normalize($term)).'%';
            } else {
                $phoneSuffix = '%'.$this->escapeLike($digits).'%';
            }
        }

        return $query->where(function (Builder $search) use ($namePrefix, $nameWord, $nameHyphenWord, $phone, $phoneSuffix): void {
            $search->whereRaw("customer_name LIKE ? ESCAPE '!'", [$namePrefix])
                ->orWhereRaw("customer_name LIKE ? ESCAPE '!'", [$nameWord])
                ->orWhereRaw("customer_name LIKE ? ESCAPE '!'", [$nameHyphenWord]);

            if ($phone !== null) {
                $search->orWhereRaw("normalized_phone LIKE ? ESCAPE '!'", [$phone]);
            }

            if ($phoneSuffix !== null) {
                $search->orWhereRaw("normalized_phone LIKE ? ESCAPE '!'", [$phoneSuffix]);
            }
        });
    }
}
