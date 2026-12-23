<?php

namespace App\Services;

use App\Models\LeadMaster;
use App\Models\ProjectPromo;
use App\Models\ProjectSpreadsheet;
use App\Models\Promo;
use App\Models\SalesLead;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use InvalidArgumentException;

class PromoOptionService
{
    public const NO_PROMO = 'No Promo';

    /**
     * Pilihan promo untuk sebuah proyek pada satu tanggal.
     *
     * Proyek yang spreadsheet promonya sudah pernah berhasil dibaca memakai
     * promo proyek; proyek lain tetap memakai promo cabang. Promo yang sudah
     * tersimpan pada lead tetap ditawarkan selama proyek lead tidak berubah.
     *
     * @return Collection<int, array{name: string, description: ?string, end_date: ?string}>
     */
    public function optionsForProject(LeadMaster $project, CarbonInterface|string $date, ?SalesLead $lead = null): Collection
    {
        $date = $this->dateString($date);

        $options = $this->projectUsesProjectPromos($project)
            ? $this->projectPromoOptions($project, $date)
            : $this->branchPromoOptions((int) $project->branch_id, $date);

        $current = $lead?->id_promo;
        $sameProject = $lead !== null && (int) $lead->project_id === (int) $project->id;
        if ($sameProject && filled($current) && $current !== self::NO_PROMO) {
            $exists = $options->contains(fn (array $option): bool => $option['name'] === $current);
            if (! $exists) {
                $options->push($this->currentOption($project, (string) $current));
            }
        }

        return collect([$this->noPromoOption()])
            ->merge($options)
            ->unique(fn (array $option): string => $option['name'])
            ->values();
    }

    /**
     * @return Collection<int, string>
     */
    public function namesForProject(LeadMaster $project, CarbonInterface|string $date, ?SalesLead $lead = null): Collection
    {
        return $this->optionsForProject($project, $date, $lead)->pluck('name')->values();
    }

    /**
     * @return array<string, array{description: ?string, end_date: ?string}>
     */
    public function detailsForProject(LeadMaster $project, CarbonInterface|string $date, ?SalesLead $lead = null): array
    {
        return $this->optionsForProject($project, $date, $lead)
            ->mapWithKeys(fn (array $option): array => [
                $option['name'] => [
                    'description' => $option['description'],
                    'end_date' => $option['end_date'],
                ],
            ])
            ->all();
    }

    public function acceptsProject(LeadMaster $project, CarbonInterface|string $date, ?string $value, ?SalesLead $lead = null): bool
    {
        if (blank($value)) {
            return true;
        }

        if ($lead !== null
            && (int) $lead->project_id === (int) $project->id
            && $this->normalizePromoName($lead->id_promo) === $this->normalizePromoName($value)) {
            return true;
        }

        return $this->optionsForProject($project, $date, $lead)
            ->contains(fn (array $option): bool => $option['name'] === $value);
    }

    public function availableForBranchAndDate(int $branchId, CarbonInterface|string $date, ?string $current = null): Collection
    {
        $date = $this->dateString($date);

        $names = $this->branchPromoOptions($branchId, $date)->pluck('name');

        if (filled($current) && ! $names->contains($current)) {
            $names->push($current);
        }

        return collect([self::NO_PROMO])->merge($names)->unique()->values();
    }

    public function accepts(int $branchId, CarbonInterface|string $date, ?string $value, ?string $current = null): bool
    {
        return blank($value) || $this->availableForBranchAndDate($branchId, $date, $current)->containsStrict($value);
    }

    private function projectUsesProjectPromos(LeadMaster $project): bool
    {
        return ProjectSpreadsheet::query()
            ->where('lead_master_id', $project->id)
            ->where('is_active', true)
            ->whereNotNull('promo_synced_at')
            ->exists();
    }

    /**
     * @return Collection<int, array{name: string, description: ?string, end_date: ?string}>
     */
    private function projectPromoOptions(LeadMaster $project, string $date): Collection
    {
        return ProjectPromo::query()
            ->where('lead_master_id', $project->id)
            ->whereNull('removed_at')
            ->where(fn ($query) => $query->whereNull('start_date')->orWhereDate('start_date', '<=', $date))
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', $date))
            ->orderBy('row_number')
            ->orderBy('id')
            ->get()
            ->map(fn (ProjectPromo $promo): array => [
                'name' => (string) $promo->name,
                'description' => $promo->description,
                'end_date' => $promo->end_date?->toDateString(),
            ])
            ->unique(fn (array $option): string => $option['name'])
            ->values();
    }

    /**
     * @return Collection<int, array{name: string, description: ?string, end_date: ?string}>
     */
    private function branchPromoOptions(int $branchId, string $date): Collection
    {
        return Promo::query()
            ->where('branch_id', $branchId)
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('start_date')->orWhereDate('start_date', '<=', $date))
            ->where(fn ($query) => $query->whereNull('end_date')->orWhereDate('end_date', '>=', $date))
            ->where('name', '!=', self::NO_PROMO)
            ->orderBy('name')
            ->get()
            ->map(fn (Promo $promo): array => [
                'name' => (string) $promo->name,
                'description' => $promo->description,
                'end_date' => $promo->end_date?->toDateString(),
            ])
            ->unique(fn (array $option): string => $option['name'])
            ->values();
    }

    private function normalizePromoName(?string $name): string
    {
        return (string) Str::of($name ?? '')->lower()->squish();
    }

    /**
     * @return array{name: string, description: ?string, end_date: ?string}
     */
    private function currentOption(LeadMaster $project, string $name): array
    {
        $normalized = $this->normalizePromoName($name);

        $projectPromo = ProjectPromo::query()
            ->where('lead_master_id', $project->id)
            ->where(fn ($query) => $query->where('name', $name)->orWhere('name_normalized', $normalized))
            ->orderByDesc('row_number')
            ->first();
        if ($projectPromo !== null) {
            return [
                'name' => $name,
                'description' => $projectPromo->description,
                'end_date' => $projectPromo->end_date?->toDateString(),
            ];
        }

        $branchPromo = Promo::query()
            ->where('branch_id', $project->branch_id)
            ->where('name', $name)
            ->orderByDesc('id')
            ->first();
        if ($branchPromo !== null) {
            return [
                'name' => (string) $branchPromo->name,
                'description' => $branchPromo->description,
                'end_date' => $branchPromo->end_date?->toDateString(),
            ];
        }

        return ['name' => $name, 'description' => null, 'end_date' => null];
    }

    /**
     * @return array{name: string, description: ?string, end_date: ?string}
     */
    private function noPromoOption(): array
    {
        return ['name' => self::NO_PROMO, 'description' => null, 'end_date' => null];
    }

    private function dateString(CarbonInterface|string $date): string
    {
        if ($date instanceof CarbonInterface) {
            return $date->toDateString();
        }

        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $errors = \DateTimeImmutable::getLastErrors();
        if (! $parsed || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $parsed->format('Y-m-d') !== $date) {
            throw new InvalidArgumentException('Tanggal promo harus berformat Y-m-d.');
        }

        return $date;
    }
}
