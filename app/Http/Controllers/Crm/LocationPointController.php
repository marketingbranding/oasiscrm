<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\LocationPointPreviewRequest;
use App\Http\Requests\Crm\LocationPointRequest;
use App\Models\Branch;
use App\Models\LeadMaster;
use App\Models\LocationPoint;
use App\Services\LocationPointAdministrationService;
use App\Services\LocationPointCoordinateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use InvalidArgumentException;

class LocationPointController extends Controller
{
    public function index(Request $request): View
    {
        abort_unless($this->canManage($request), 403);

        $editing = $request->integer('edit') > 0
            ? LocationPoint::query()->with(['branches:id,name', 'projects:id,project_name'])->findOrFail($request->integer('edit'))
            : null;

        return $this->page($editing);
    }

    public function preview(LocationPointPreviewRequest $request, LocationPointCoordinateService $coordinates): View
    {
        $editing = $request->integer('location_point_id') > 0
            ? LocationPoint::query()->with(['branches:id,name', 'projects:id,project_name'])->findOrFail($request->integer('location_point_id'))
            : null;

        try {
            $preview = $coordinates->resolve($request->validated('location_input'));
        } catch (InvalidArgumentException $exception) {
            return $this->page($editing, $request->all(), null, $exception->getMessage());
        }

        $preview['location_preview_signature'] = $this->locationPreviewSignature($request->validated('location_input'), $preview);

        return $this->page($editing, $request->all(), $preview);
    }

    public function store(LocationPointRequest $request, LocationPointCoordinateService $coordinates, LocationPointAdministrationService $administration): RedirectResponse
    {
        try {
            $parsed = $coordinates->resolve($request->validated('location_input'));
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['location_input' => $exception->getMessage()])->withInput();
        }

        if ($this->mapCenterNeedsConfirmation($request, $parsed)) {
            return back()->withErrors(['confirm_map_center' => 'Baca lokasi ulang, periksa titik pin, lalu konfirmasi koordinat pusat layar sebelum menyimpan.'])->withInput();
        }

        $administration->create($request->user(), $request->validated(), $parsed);

        return to_route('admin.location-points.index')->with('success', 'Titik lokasi absen berhasil ditambahkan.');
    }

    public function update(LocationPointRequest $request, LocationPoint $locationPoint, LocationPointCoordinateService $coordinates, LocationPointAdministrationService $administration): RedirectResponse
    {
        try {
            $parsed = $coordinates->resolve($request->validated('location_input'));
        } catch (InvalidArgumentException $exception) {
            return back()->withErrors(['location_input' => $exception->getMessage()])->withInput();
        }

        if ($this->mapCenterNeedsConfirmation($request, $parsed)) {
            return back()->withErrors(['confirm_map_center' => 'Baca lokasi ulang, periksa titik pin, lalu konfirmasi koordinat pusat layar sebelum menyimpan.'])->withInput();
        }

        $administration->update($request->user(), $locationPoint, $request->validated(), $parsed);

        return to_route('admin.location-points.index')->with('success', 'Titik lokasi absen berhasil diperbarui.');
    }

    public function toggle(Request $request, LocationPoint $locationPoint, LocationPointAdministrationService $administration): RedirectResponse
    {
        abort_unless($this->canManage($request), 403);
        $administration->setActive($request->user(), $locationPoint, ! $locationPoint->is_active);

        return to_route('admin.location-points.index')->with('success', $locationPoint->is_active ? 'Titik lokasi absen diaktifkan.' : 'Titik lokasi absen dinonaktifkan.');
    }

    private function page(?LocationPoint $editing = null, array $formData = [], ?array $preview = null, ?string $previewError = null): View
    {
        $branches = Branch::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']);
        $projects = LeadMaster::query()->where('is_active', true)->orderBy('project_name')->get(['id', 'project_name', 'branch_id']);
        $points = LocationPoint::query()
            ->with(['branches:id,name', 'projects:id,project_name'])
            ->orderBy('name')
            ->get();
        $activePoints = $points->where('is_active', true);

        $selectedBranchIds = array_map('intval', $formData['branch_ids'] ?? $editing?->branches->pluck('id')->all() ?? []);
        $selectedProjectIds = array_map('intval', $formData['project_ids'] ?? $editing?->projects->pluck('id')->all() ?? []);

        return view('crm.location-points.index', [
            'points' => $points,
            'branches' => $branches,
            'projects' => $projects,
            'branchesWithoutPoint' => $branches->filter(fn (Branch $branch): bool => ! $activePoints->flatMap(fn (LocationPoint $point) => $point->branches)->contains('id', $branch->id)),
            'projectsWithoutPoint' => $projects->filter(fn (LeadMaster $project): bool => ! $activePoints->flatMap(fn (LocationPoint $point) => $point->projects)->contains('id', $project->id)),
            'editing' => $editing,
            'formData' => $formData,
            'selectedBranchIds' => $selectedBranchIds,
            'selectedProjectIds' => $selectedProjectIds,
            'preview' => $preview,
            'previewError' => $previewError,
        ]);
    }

    /**
     * @param  array{warning:bool}  $parsed
     */
    private function mapCenterNeedsConfirmation(Request $request, array $parsed): bool
    {
        if ($parsed['warning'] !== true) {
            return false;
        }

        $locationInput = trim((string) $request->validated('location_input'));
        $previewSignature = (string) $request->input('location_preview_signature');
        $expectedSignature = $this->locationPreviewSignature($locationInput, $parsed);

        return ! $request->boolean('confirm_map_center')
            || $previewSignature === ''
            || ! hash_equals($expectedSignature, $previewSignature);
    }

    /**
     * @param  array{latitude:float,longitude:float,source:string,warning:bool,final_url:?string}  $parsed
     */
    private function locationPreviewSignature(string $locationInput, array $parsed): string
    {
        $payload = json_encode([
            'input' => trim($locationInput),
            'latitude' => number_format($parsed['latitude'], 7, '.', ''),
            'longitude' => number_format($parsed['longitude'], 7, '.', ''),
            'source' => $parsed['source'],
            'warning' => $parsed['warning'],
            'final_url' => $parsed['final_url'],
        ], JSON_THROW_ON_ERROR);

        return hash_hmac('sha256', $payload, (string) config('app.key'));
    }

    private function canManage(Request $request): bool
    {
        return $request->user()?->isSuperadmin() === true
            && $request->user()?->hasPermission('system.settings_manage') === true;
    }
}
