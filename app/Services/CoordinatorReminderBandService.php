<?php

namespace App\Services;

use App\Models\ContentItem;
use App\Models\SalesAgendaDaySubmission;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Database\Eloquent\Builder;

class CoordinatorReminderBandService
{
    public const TYPE_CHANGE_REQUEST = 'coordinator_change_request';

    /**
     * Pita pengingat koordinator yang masih berlaku untuk Sales.
     *
     * @return array<string, mixed>|null
     */
    public function forSales(User $sales): ?array
    {
        $candidates = UserNotification::query()
            ->where('user_id', $sales->id)
            ->whereIn('type', [
                CoordinatorAgendaReminderService::TYPE_PLAN,
                CoordinatorAgendaReminderService::TYPE_RESULT,
                self::TYPE_CHANGE_REQUEST,
            ])
            ->where('created_at', '>=', now()->subHours(48))
            ->latest('created_at')
            ->get();

        foreach ($candidates as $notification) {
            $band = $this->bandFor($sales, $notification);
            if ($band !== null) {
                return $band;
            }
        }

        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private function bandFor(User $sales, UserNotification $notification): ?array
    {
        $data = is_array($notification->data) ? $notification->data : [];
        $actorName = (string) ($data['actor_name'] ?? $notification->actor?->name ?? 'Atasan');
        $actorPosition = (string) ($data['actor_position'] ?? 'Koordinator');
        $sender = $actorName.' ('.$actorPosition.')';
        $time = $notification->created_at?->format('H.i') ?? '';

        if ($notification->type === CoordinatorAgendaReminderService::TYPE_PLAN) {
            $date = (string) ($data['date'] ?? today()->toDateString());
            $submitted = SalesAgendaDaySubmission::query()
                ->where('owner_user_id', $sales->id)
                ->whereDate('scheduled_date', $date)
                ->exists();
            if ($submitted) {
                return null;
            }

            return [
                'type' => $notification->type,
                'title' => 'Pengingat dari '.$sender.' · '.$time,
                'message' => $notification->message,
                'action_label' => 'Susun rencana',
                'action_url' => route('sales-agendas.index', ['tab' => 'agenda', 'work_date' => $date]),
                'dismiss_key' => $notification->type.'-'.$notification->id,
            ];
        }

        if ($notification->type === CoordinatorAgendaReminderService::TYPE_RESULT) {
            $incomplete = $this->incompleteAgendaQuery($sales)->exists();
            if (! $incomplete) {
                return null;
            }

            return [
                'type' => $notification->type,
                'title' => 'Pengingat dari '.$sender.' · '.$time,
                'message' => $notification->message,
                'action_label' => 'Lengkapi hasil',
                'action_url' => route('sales-agendas.index', ['tab' => 'agenda']),
                'dismiss_key' => $notification->type.'-'.$notification->id,
            ];
        }

        $agendaId = (int) ($data['agenda_id'] ?? 0);
        $agenda = $agendaId > 0
            ? ContentItem::query()->whereKey($agendaId)->where('owner_user_id', $sales->id)->first()
            : null;
        if ($agenda === null || ($notification->created_at !== null && $agenda->updated_at?->gt($notification->created_at))) {
            return null;
        }

        $tanggal = $agenda->scheduled_date?->locale('id')->translatedFormat('D j M') ?? '';

        return [
            'type' => $notification->type,
            'title' => 'Minta ubah "'.$agenda->title.'"'.($tanggal !== '' ? ' · '.$tanggal : '').' — dari '.$sender,
            'message' => (string) ($data['catatan'] ?? 'Atasan meminta Anda mengubah kegiatan.'),
            'action_label' => 'Ubah kegiatan',
            'action_url' => route('sales-agendas.index', ['tab' => 'agenda', 'work_date' => $agenda->scheduled_date?->toDateString()]),
            'dismiss_key' => $notification->type.'-'.$notification->id,
        ];
    }

    private function incompleteAgendaQuery(User $sales): Builder
    {
        return ContentItem::query()
            ->where('item_type', 'agenda')
            ->where('agenda_type', ContentItem::SALES_AGENDA_TYPE)
            ->where('owner_user_id', $sales->id)
            ->whereDate('scheduled_date', '>=', today()->subWeek()->toDateString())
            ->whereDate('scheduled_date', '<=', today()->toDateString())
            ->whereNotIn('status', ['cancelled', 'rescheduled'])
            ->where(function (Builder $query): void {
                $query->whereNull('activity_result')
                    ->orWhere('activity_result', '')
                    ->orWhereDoesntHave('evidence', fn (Builder $evidence) => $evidence->whereNull('purged_at'));
            });
    }
}
