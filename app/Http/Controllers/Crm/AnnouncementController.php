<?php

namespace App\Http\Controllers\Crm;

use App\Http\Controllers\Controller;
use App\Http\Requests\Crm\SaveAnnouncementRequest;
use App\Models\ActivityLog;
use App\Models\Announcement;
use App\Services\AnnouncementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class AnnouncementController extends Controller
{
    public function __construct(private readonly AnnouncementService $announcements) {}

    public function index(Request $request): View
    {
        $this->assertCanManage($request);

        $list = $this->announcements->listForManagement();
        $selectedId = (int) $request->query('pilih');
        $selected = $selectedId > 0 ? $list->firstWhere('id', $selectedId) : null;

        return view('crm.announcements.index', [
            'announcements' => $list,
            'selected' => $selected,
            'roles' => AnnouncementService::TARGET_ROLES,
            'roleCounts' => $this->announcements->activeUserCountByRole(),
            'stats' => $selected ? $this->announcements->readStats($selected) : null,
        ]);
    }

    public function store(SaveAnnouncementRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $mode = $data['mode'] ?? 'draft';

        $announcement = Announcement::query()->create([
            'title' => $data['title'],
            'body' => $data['body'],
            'target_roles' => $data['target_roles'] ?? [],
            'status' => Announcement::STATUS_DRAFT,
            'display_version' => 1,
            'created_by' => $request->user()->id,
            'updated_by' => $request->user()->id,
        ]);

        $this->log($request, $announcement, 'announcement_created', 'Draf pengumuman dibuat.');

        if ($mode === 'send') {
            $this->announcements->send($announcement, $request->user());
            $this->log($request, $announcement, 'announcement_sent', 'Pengumuman dikirim.');
        }

        return to_route('admin.announcements.index', ['pilih' => $announcement->id])
            ->with('success', $mode === 'send' ? 'Pengumuman berhasil dikirim.' : 'Draf pengumuman disimpan.');
    }

    public function update(SaveAnnouncementRequest $request, Announcement $announcement): RedirectResponse
    {
        $this->assertCanManage($request);
        $data = $request->validated();
        $mode = $data['mode'] ?? 'save';

        $announcement->forceFill([
            'title' => $data['title'],
            'body' => $data['body'],
            'target_roles' => $data['target_roles'] ?? [],
            'updated_by' => $request->user()->id,
        ])->save();

        $this->log($request, $announcement, 'announcement_updated', 'Isi pengumuman diperbarui.');

        if ($mode === 'send') {
            $this->announcements->send($announcement, $request->user());
            $this->log($request, $announcement, 'announcement_sent', 'Pengumuman dikirim.');
        } elseif ($mode === 'reshow') {
            $this->announcements->reshow($announcement, $request->user());
            $this->log($request, $announcement, 'announcement_reshown', 'Pengumuman ditampilkan ulang ke penerima.');
        }

        return to_route('admin.announcements.index', ['pilih' => $announcement->id])
            ->with('success', match ($mode) {
                'send' => 'Pengumuman berhasil dikirim.',
                'reshow' => 'Pengumuman disimpan dan akan ditampilkan ulang.',
                default => 'Perubahan pengumuman disimpan.',
            });
    }

    public function destroy(Request $request, Announcement $announcement): RedirectResponse
    {
        $this->assertCanManage($request);

        $this->log($request, $announcement, 'announcement_deleted', 'Pengumuman dihapus.');
        $announcement->delete();

        return to_route('admin.announcements.index')->with('success', 'Pengumuman berhasil dihapus.');
    }

    public function show(Request $request, Announcement $announcement): View
    {
        abort_unless($this->announcements->canReceive($announcement, $request->user()), 403);

        $this->announcements->markRead($announcement, $request->user());

        return view('crm.announcements.show', [
            'announcement' => $announcement,
            'bodyHtml' => $this->announcements->bodyHtml($announcement->body),
        ]);
    }

    public function read(Request $request, Announcement $announcement): JsonResponse
    {
        abort_unless($this->announcements->canReceive($announcement, $request->user()), 403);

        $this->announcements->markRead($announcement, $request->user());

        return response()->json(['ok' => true]);
    }

    private function assertCanManage(Request $request): void
    {
        $user = $request->user();
        abort_unless($user?->isSuperadmin() && $user->hasPermission('announcements.manage'), 403);
    }

    private function log(Request $request, Announcement $announcement, string $event, string $description): void
    {
        ActivityLog::query()->create([
            'causer_id' => $request->user()->id,
            'subject_type' => Announcement::class,
            'subject_id' => $announcement->id,
            'event' => $event,
            'description' => $description,
            'properties' => [
                'actor_id' => $request->user()->id,
                'title' => $announcement->title,
                'target_roles' => $announcement->target_roles,
                'display_version' => $announcement->display_version,
            ],
        ]);
    }
}
