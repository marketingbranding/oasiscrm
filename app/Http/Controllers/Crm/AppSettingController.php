<?php

namespace App\Http\Controllers\Crm;

use App\Enums\AccountStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\UpdateAppSettingsRequest;
use App\Models\SalesLeadTarget;
use App\Models\User;
use App\Services\AppSettingService;
use App\Services\SalesLeadTargetService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class AppSettingController extends Controller
{
    public function index(AppSettingService $settings, SalesLeadTargetService $targets): View
    {
        $settings->assertCanManage(request()->user());

        $monthValue = (string) request()->query('month', now(config('app.timezone'))->format('Y-m'));
        if (! preg_match('/^\d{4}-\d{2}$/', $monthValue)) {
            $monthValue = now(config('app.timezone'))->format('Y-m');
        }
        $month = CarbonImmutable::createFromFormat('Y-m-d', $monthValue.'-01', config('app.timezone'));

        $targetOverrides = SalesLeadTarget::query()
            ->with('sales.branch:id,name')
            ->where('is_override', true)
            ->where(function (Builder $query) use ($month): void {
                $query->whereDate('target_month', $month->toDateString())
                    ->orWhere(fn (Builder $legacy): Builder => $legacy->where('period_year', $month->year)->where('period_month', $month->month));
            })->get()->sortBy(fn (SalesLeadTarget $target): string => $target->sales?->name ?? '');

        $targetSalesUsers = User::query()
            ->with('branch:id,name')
            ->where('account_status', AccountStatus::Active->value)
            ->where('is_active', true)
            ->whereHas('role', fn (Builder $role): Builder => $role->where('slug', 'sales'))
            ->orderBy('name')->get();

        return view('crm.app-settings.index', [
            'definitions' => $settings->definitions(),
            'targetMonth' => $month,
            'targetPreview' => $targets->preview($month),
            'targetOverrides' => $targetOverrides,
            'targetSalesUsers' => $targetSalesUsers,
            'targetCategoryDefault' => fn (User $sales): ?int => $targets->categoryDefault($sales),
        ]);
    }

    public function update(UpdateAppSettingsRequest $request, AppSettingService $settings): RedirectResponse
    {
        $settings->update($request->user(), $request->validated()['settings'] ?? []);

        return to_route('admin.app-settings.index')->with('success', 'Pengaturan aturan berhasil disimpan.');
    }
}
