<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\BulkStoreSalesLeadTargetRequest;
use App\Http\Requests\Crm\StoreSalesLeadTargetRequest;
use App\Models\User;
use App\Services\AppSettingService;
use App\Services\SalesLeadTargetService;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class SalesLeadTargetController extends Controller
{
    public function __construct(private readonly SalesLeadTargetService $targets) {}

    public function index(Request $request): RedirectResponse
    {
        $monthValue = (string) $request->query('month', now(config('app.timezone'))->format('Y-m'));
        if (! preg_match('/^\d{4}-\d{2}$/', $monthValue)) {
            $monthValue = now(config('app.timezone'))->format('Y-m');
        }

        return redirect()->to(route('admin.app-settings.index', ['month' => $monthValue]).'#target-lead');
    }

    public function updateDefaults(Request $request, AppSettingService $settings): RedirectResponse
    {
        $data = $request->validate([
            'default_inhouse' => ['nullable', 'integer', 'min:1', 'max:100000'],
            'default_ojt' => ['nullable', 'integer', 'min:1', 'max:100000'],
        ], [
            'default_inhouse.min' => 'Target bawaan Inhouse minimal 1.',
            'default_ojt.min' => 'Target bawaan OJT minimal 1.',
        ]);

        $settings->update($request->user(), [
            'sales_target.default_inhouse' => $data['default_inhouse'] ?? null,
            'sales_target.default_ojt' => $data['default_ojt'] ?? null,
        ]);

        return $this->redirectToTargetBoard(now(config('app.timezone'))->format('Y-m'), 'Target bawaan disimpan.');
    }

    public function applyCategory(Request $request): RedirectResponse
    {
        $data = $request->validate(['month' => ['required', 'date_format:Y-m']]);
        $month = CarbonImmutable::createFromFormat('Y-m-d', $data['month'].'-01', config('app.timezone'));
        $counts = $this->targets->applyCategoryDefaults($request->user(), $month);

        return $this->redirectToTargetBoard($data['month'], 'Target '.$month->locale('id')->translatedFormat('F Y').' diterapkan ke '.$counts['written'].' sales.');
    }

    public function storeOverride(StoreSalesLeadTargetRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $sales = User::query()->findOrFail($data['sales_user_id']);
        $month = CarbonImmutable::createFromFormat('Y-m-d', $data['month'].'-01', config('app.timezone'));
        $this->targets->setOverride($request->user(), $sales, $month, (int) $data['target_leads']);

        return $this->redirectToTargetBoard($data['month'], 'Pengecualian target disimpan.');
    }

    public function clearOverride(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'sales_user_id' => ['required', 'integer', 'exists:users,id'],
            'month' => ['required', 'date_format:Y-m'],
        ]);
        $sales = User::query()->findOrFail($data['sales_user_id']);
        $month = CarbonImmutable::createFromFormat('Y-m-d', $data['month'].'-01', config('app.timezone'));
        $this->targets->clearOverride($request->user(), $sales, $month);

        return $this->redirectToTargetBoard($data['month'], 'Pengecualian dikembalikan ke bawaan.');
    }

    private function redirectToTargetBoard(string $monthValue, string $message): RedirectResponse
    {
        return redirect()->to(route('admin.app-settings.index', ['month' => $monthValue]).'#target-lead')
            ->with('success', $message);
    }

    public function store(StoreSalesLeadTargetRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $sales = User::query()->findOrFail($data['sales_user_id']);
        $month = CarbonImmutable::createFromFormat('Y-m-d', $data['month'].'-01', config('app.timezone'));
        $this->targets->upsert($sales, $month, (int) $data['target_leads'], $request->user());

        return to_route('sales-lead-targets.index', ['month' => $data['month']])->with('success', 'Target Lead berhasil disimpan.');
    }

    public function bulkStore(BulkStoreSalesLeadTargetRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $month = CarbonImmutable::createFromFormat('Y-m-d', $data['month'].'-01', config('app.timezone'));
        $count = $this->targets->applyToAllActiveSales($request->user(), $month, (int) $data['target_leads']);

        return to_route('sales-lead-targets.index', ['month' => $data['month']])
            ->with('success', "Target Lead diterapkan ke {$count} Sales aktif.");
    }
}
