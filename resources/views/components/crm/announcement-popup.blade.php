@props(['announcements'])

@if($announcements->isNotEmpty())
    @php
        $service = app(\App\Services\AnnouncementService::class);
        $payload = $announcements->map(fn ($announcement) => [
            'id' => $announcement->id,
            'readUrl' => route('announcements.read', $announcement),
            'title' => $announcement->title,
            'meta' => 'Dari '.($announcement->sentBy?->name ?? 'Superadmin').' · '.$announcement->sent_at?->format('d/m/Y H:i'),
            'body' => $service->bodyHtml($announcement->body),
        ])->values();
    @endphp

    <div x-data="crmAnnouncements(@js(['items' => $payload, 'csrf' => csrf_token()]))"
         x-show="index < items.length" x-cloak
         :aria-labelledby="items[index] ? 'announcement-popup-title-' + items[index].id : null"
         class="fixed inset-0 z-[950] flex items-center justify-center bg-black/60 p-4"
         role="dialog" aria-modal="true">
        <div class="max-h-[90vh] w-full max-w-lg overflow-y-auto border-2 border-black bg-white shadow-2xl">
            <div class="flex items-center justify-between border-b-2 border-black bg-[var(--oasis-yellow)] px-4 py-2">
                <span class="font-[Helvetica] text-xs font-bold uppercase tracking-[0.16em]">Pengumuman</span>
                <span class="font-[Helvetica] text-[10px] font-bold uppercase" x-text="(index + 1) + ' / ' + items.length"></span>
            </div>
            <template x-for="(item, itemIndex) in items" :key="item.id">
                <div x-show="index === itemIndex" class="p-5">
                    <h2 :id="'announcement-popup-title-' + item.id" class="font-[Helvetica] text-lg font-bold" x-text="item.title"></h2>
                    <p class="mt-1 text-xs text-gray-600" x-text="item.meta"></p>
                    <div class="announcement-body mt-4" x-html="item.body"></div>
                    <div class="mt-6 flex justify-end">
                        <button type="button" data-announcement-ack :disabled="saving" @click="acknowledge(item)"
                                class="crm-button crm-button--primary crm-button--md disabled:opacity-60">
                            <span x-text="saving ? 'Menyimpan...' : 'Saya mengerti'"></span>
                        </button>
                    </div>
                </div>
            </template>
        </div>
    </div>
@endif
