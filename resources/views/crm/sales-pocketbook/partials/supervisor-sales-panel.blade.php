@php
    $query = fn (array $changes = []) => array_filter(array_merge(request()->only(['view', 'tab', 'project_id', 'period', 'date_from', 'date_to', 'branch_id', 'coordinator_id', 'sales_id', 'detail_sales_id', 'detail_tab', 'lead_stage', 'lead_q', 'monitor_date', 'monitor_status']), $changes), fn ($value) => filled($value));
    $monitorDate = $dayBoard['date'];
    $todayJakarta = \Carbon\CarbonImmutable::today(config('app.timezone'));
    $viewMode = $filters['view'] ?? 'harian';
    $fmtHours = static fn (int $minutes): string => str_replace('.', ',', rtrim(rtrim(number_format($minutes / 60, 1, '.', ''), '0'), '.'));
    $detailSalesId = $filters['detail_sales_id'] ?? $filters['sales_id'] ?? null;
    $detailCloseUrl = route('sales-pocketbook.index', $query(['detail_sales_id' => null, 'detail_tab' => null, 'lead_stage' => null, 'lead_q' => null, 'lead_page' => null]));
    $salesRowById = collect($salesRows ?? [])->keyBy('id');
    $rowsAll = collect($dayBoard['groups_all'] ?? [])->flatMap(fn (array $group) => $group['rows']->map(fn (array $row) => [$row, $group]));
    $selectedSalesPair = $detailSalesId ? $rowsAll->first(fn (array $pair): bool => (int) $pair[0]['id'] === (int) $detailSalesId) : null;
    $selectedSalesRow = $selectedSalesPair[0] ?? null;
    $selectedSalesUser = $selectedSalesRow['sales'] ?? null;
    $selectedPhone = $selectedSalesUser ? (preg_replace('/\D+/', '', (string) ($selectedSalesUser->phone ?? '')) ?: '') : '';
    $selectedWaPhone = str_starts_with($selectedPhone, '0') ? '62'.substr($selectedPhone, 1) : $selectedPhone;
    $periodRangeLabel = \Carbon\CarbonImmutable::parse($period['from'])->locale('id')->translatedFormat('l d').' – '.\Carbon\CarbonImmutable::parse($period['to'])->locale('id')->translatedFormat('l d M Y');
    $detailLeadTotal = (int) array_sum($selectedSalesStageCounts ?? []);
@endphp

@if($detailSalesId && $selectedSalesRow)
    @php($selectedCoordinatorNames = implode('; ', $salesRowById->get((int) $detailSalesId)?->coordinator_names ?? []))
    @php($selectedDays = collect($selectedSalesWeek ?? [])->values())
    @php($workWeekDays = $selectedDays->filter(fn ($day) => $day['requires_target'])->values())
    @php($lastFiveWorkDays = $workWeekDays->take(-5)->values())
    @php($submittedLastFive = $lastFiveWorkDays->where('submitted', true)->count())
    @php($todayWeekMinutes = (int) ($selectedDays->last()['minutes'] ?? 0))
    @php($movementWeek = $selectedSalesWeekMovement ?? [])
    @php($detailPeriodLabel = $viewMode === 'kinerja' ? (['week' => 'Minggu ini', 'last_week' => 'Minggu lalu', 'month' => 'Bulan ini', 'custom' => 'Rentang'][$filters['period'] ?? 'week'] ?? 'Rentang').' ('.$periodRangeLabel.')' : 'Minggu ini')
    @php($weekTargetMinutes = (int) ($workWeekDays->last()['target_minutes'] ?? 480))
    @php($stageMax = max(1, ...array_values($selectedSalesStageCounts ?? ['lead_baru' => 0])))
    <div class="spv-detail-backdrop" data-spv-detail-close aria-hidden="true"></div>
    <aside id="sales-detail" class="spv-sales-detail" role="dialog" aria-modal="true" aria-labelledby="spv-detail-name" tabindex="-1">
        <div class="spv-detail-head">
            <div class="spv-detail-head-main">
                <p class="spv-detail-coordinator">{{ $selectedCoordinatorNames ?: '-' }} · {{ $selectedSalesUser->branch?->name ?? $salesRowById->get((int) $detailSalesId)?->branch_name ?? '-' }}</p>
                <h2 id="spv-detail-name">{{ $selectedSalesRow['name'] }}</h2>
            </div>
            <button type="button" class="spv-detail-close" data-spv-detail-close aria-label="Tutup detail sales">✕</button>
        </div>

        @if($selectedPhone)
            <a class="spv-detail-wa" href="https://wa.me/{{ $selectedWaPhone }}?text={{ rawurlencode('Saya '.auth()->user()->name.' ('.app(\App\Services\FallbackCoordinatorService::class)->positionLabel(auth()->user()).').') }}">Chat lewat WhatsApp</a>
        @endif

        <div class="spv-detail-summary-box">
            Kirim rencana {{ $submittedLastFive }} dari {{ $lastFiveWorkDays->count() }} hari kerja terakhir. Hari ini {{ $fmtHours($todayWeekMinutes) }} jam. {{ $detailPeriodLabel }} {{ $movementWeek['tatap_muka'] ?? 0 }} lead naik ke Tatap muka, {{ $movementWeek['utj'] ?? 0 }} UTJ.
        </div>

        <nav class="spv-detail-tabs" aria-label="Tab detail sales">
            <a href="{{ route('sales-pocketbook.index', $query(['detail_tab' => 'ringkasan'])) }}" class="{{ ($detailTab ?? 'ringkasan') === 'ringkasan' ? 'is-active' : '' }}">Ringkasan</a>
            <a href="{{ route('sales-pocketbook.index', $query(['detail_tab' => 'lead'])) }}" class="{{ ($detailTab ?? 'ringkasan') === 'lead' ? 'is-active' : '' }}">Lead ({{ $detailLeadTotal }})</a>
        </nav>

        @if(($detailTab ?? 'ringkasan') === 'lead')
            <form method="GET" class="spv-detail-lead-search" action="{{ route('sales-pocketbook.index') }}">
                @foreach(['view' => $viewMode, 'tab' => request('tab'), 'project_id' => request('project_id'), 'period' => $filters['period'] ?? null, 'date_from' => $filters['date_from'] ?? null, 'date_to' => $filters['date_to'] ?? null, 'coordinator_id' => $filters['coordinator_id'] ?? null, 'sales_id' => $filters['sales_id'] ?? null, 'detail_sales_id' => $detailSalesId, 'detail_tab' => 'lead', 'lead_stage' => $leadStageFilter ?? 'semua', 'monitor_date' => $monitorDate->toDateString()] as $hiddenName => $hiddenValue)
                    @if(filled($hiddenValue))<input type="hidden" name="{{ $hiddenName }}" value="{{ $hiddenValue }}">@endif
                @endforeach
                <label><span class="sr-only">Cari nama atau nomor HP lead</span><input type="search" name="lead_q" value="{{ $leadQ ?? '' }}" placeholder="Cari nama / HP" maxlength="100"></label>
                <button type="submit">Cari</button>
            </form>
            <div class="spv-detail-lead-chips">
                @foreach(['semua' => 'Semua '.$detailLeadTotal, 'tanpa_kabar' => 'Tanpa kabar '.($selectedSalesStaleCount ?? 0), 'lead_baru' => 'Baru '.($selectedSalesStageCounts['lead_baru'] ?? 0), 'dihubungi' => 'Dihubungi '.($selectedSalesStageCounts['dihubungi'] ?? 0), 'tatap_muka' => 'Tatap muka '.($selectedSalesStageCounts['tatap_muka'] ?? 0), 'survey' => 'Survey '.($selectedSalesStageCounts['survey'] ?? 0), 'utj' => 'UTJ '.($selectedSalesStageCounts['utj'] ?? 0)] as $chipKey => $chipLabel)
                    <a href="{{ route('sales-pocketbook.index', $query(['lead_stage' => $chipKey === 'semua' ? null : $chipKey, 'lead_page' => null])) }}" class="{{ ($leadStageFilter ?? 'semua') === $chipKey ? 'is-active' : '' }}">{{ $chipLabel }}</a>
                @endforeach
            </div>
            <ol class="spv-detail-leads">
                @forelse($detailLeads ?? [] as $detailLead)
                    @php($detailLeadStage = $detailLead->resolveStageV3())
                    @php($detailLeadIsStale = $detailLead->needs_attention && in_array($detailLeadStage, ['tatap_muka', 'survey'], true))
                    @php($detailLeadLast = $detailLead->lastActivityAt())
                    @php($detailLeadToday = $detailLeadLast !== null && $detailLeadLast->toDateString() === $todayJakarta->toDateString())
                    @php($detailLeadDays = $detailLeadLast !== null ? (int) \Carbon\CarbonImmutable::parse($detailLeadLast->toDateString(), config('app.timezone'))->diffInDays($todayJakarta, false) : null)
                    <li>
                        <a href="{{ route('sales-leads.show', $detailLead) }}"><strong>{{ $detailLead->customer_name }} ›</strong></a>
                        <small>{{ $detailLead->project?->project_name ?: '-' }} · masuk {{ $detailLead->lead_date->format('d/m/Y') }}</small>
                        @if($detailLeadIsStale)
                            <span class="is-stale">Terakhir ada kabar {{ $detailLeadDays ?? 0 }} hari lalu</span>
                        @elseif($detailLeadToday)
                            <span class="is-contacted">Dihubungi hari ini</span>
                        @elseif($detailLeadStage === 'lead_baru' && blank($detailLead->contacted_at))
                            <span>Belum dihubungi</span>
                        @elseif($detailLeadDays !== null)
                            <span>Terakhir ada kabar {{ $detailLeadDays }} hari lalu</span>
                        @else
                            <span>Belum dihubungi</span>
                        @endif
                        <em class="spv-lead-stage-badge is-{{ $detailLeadStage }}">{{ \App\Models\SalesLead::STAGE_V3_LABELS[$detailLeadStage] ?? $detailLeadStage }}</em>
                    </li>
                @empty
                    <li>Tidak ada lead pada filter ini.</li>
                @endforelse
            </ol>
            @if($detailLeads && $detailLeads->hasMorePages())
                <a class="spv-detail-leads-more" data-spv-load-more href="{{ route('sales-pocketbook.index', $query(['lead_page' => $detailLeads->currentPage() + 1])) }}">Muat 20 lead berikutnya</a>
            @endif
            <p class="spv-detail-lead-note">Hanya lihat. Perubahan lead tetap dilakukan sales.</p>
        @else
            <section class="spv-detail-box">
                <h3>Jam kegiatan 7 hari terakhir</h3>
                <p class="spv-detail-box-desc">Batang = jam yang dikirim ke koordinator. Garis putus = target {{ $fmtHours($weekTargetMinutes) }} jam.</p>
                <div class="spv-detail-week-bars">
                    @foreach($selectedDays as $weekDay)
                        @php($weekBarPercent = min(100, max(0, ((int) $weekDay['minutes'] / 600) * 100)))
                        @php($weekTargetPercent = min(100, max(0, ((int) $weekDay['target_minutes'] / 600) * 100)))
                        @php($weekDayDate = \Carbon\CarbonImmutable::parse($weekDay['date'])->format('j'))
                        <div class="spv-detail-week-bar-row">
                            <small>{{ $weekDay['label'] }} {{ $weekDayDate }}</small>
                            <span class="spv-detail-week-bar-track">
                                @if($weekDay['requires_target'] && $weekDay['submitted'] && (int) $weekDay['minutes'] > 0)
                                    <span class="spv-detail-week-bar {{ (int) $weekDay['minutes'] >= (int) $weekDay['target_minutes'] ? 'is-done' : 'is-less' }}" style="width:{{ $weekBarPercent }}%"></span>
                                @endif
                                @if($weekDay['requires_target'] && $weekDay['target_minutes'] > 0)
                                    <i class="spv-detail-week-target" style="left:{{ $weekTargetPercent }}%"></i>
                                @endif
                            </span>
                            @if(! $weekDay['requires_target'])
                                <em class="is-free">libur</em>
                            @elseif(! $weekDay['submitted'])
                                <em class="is-none">tidak kirim</em>
                            @else
                                <em>{{ $fmtHours((int) $weekDay['minutes']) }} jam</em>
                            @endif
                        </div>
                    @endforeach
                </div>
            </section>

            <section class="spv-detail-box">
                <h3>Posisi lead saat ini</h3>
                <p class="spv-detail-box-desc">Semua lead aktif milik sales ini, menurut tahap sekarang.</p>
                <div class="spv-detail-stage-bars">
                    @foreach(['lead_baru' => 'Baru', 'dihubungi' => 'Dihubungi', 'tatap_muka' => 'Tatap muka', 'survey' => 'Survey', 'utj' => 'UTJ'] as $stageKey => $stageCaption)
                        @php($stageCount = (int) ($selectedSalesStageCounts[$stageKey] ?? 0))
                        @php($stagePercent = $stageCount > 0 ? max(2, ($stageCount / $stageMax) * 100) : 0)
                        <div class="spv-detail-stage-bar-row"><small>{{ $stageCaption }}</small><span class="spv-detail-stage-bar-track"><span class="spv-detail-stage-bar is-{{ in_array($stageKey, ['lead_baru', 'dihubungi'], true) ? 'done' : 'less' }}" style="width:{{ $stagePercent }}%"></span></span><strong>{{ $stageCount }}</strong></div>
                    @endforeach
                </div>
                @if(($selectedSalesStaleCount ?? 0) > 0)<p class="spv-detail-stale">{{ $selectedSalesStaleCount }} lead Tatap muka/Survey tertunda.</p>@endif
                <div class="spv-detail-links">
                    <a href="{{ route('sales-pocketbook.index', $query(['detail_tab' => 'lead'])) }}">Lihat semua lead sales ini</a>
                </div>
            </section>

            @php($detailAgendas = collect($agendas instanceof \Illuminate\Pagination\LengthAwarePaginator ? $agendas->getCollection() : ($agendas ?? []))->filter(function ($item) use ($monitorDate) { $itemDate = data_get($item, 'scheduled_date'); return ! is_array($item) && $itemDate !== null && \Illuminate\Support\Carbon::parse($itemDate)->toDateString() === $monitorDate->toDateString(); })->values())
            <section class="spv-detail-box">
                <h3>Kegiatan hari ini</h3>
                @if($detailAgendas->isEmpty())
                    <p class="spv-detail-box-empty">Belum ada rencana hari ini.</p>
                @else
                    <ol class="spv-detail-agendas">
                        @foreach($detailAgendas as $detailAgenda)
                            @php($detailRunning = $detailAgenda->status !== 'done' && $detailAgenda->start_time && $detailAgenda->end_time && now(config('app.timezone'))->betweenIncluded(\Carbon\CarbonImmutable::parse($monitorDate->toDateString().' '.substr((string) $detailAgenda->start_time, 0, 5), config('app.timezone')), \Carbon\CarbonImmutable::parse($monitorDate->toDateString().' '.substr((string) $detailAgenda->end_time, 0, 5), config('app.timezone'))))
                            @php($detailStatus = $detailAgenda->status === 'done' ? 'Selesai' : ($detailRunning ? 'Berjalan' : 'Menunggu'))
                            <li>
                                <small class="spv-detail-agenda-time">{{ $detailAgenda->start_time && $detailAgenda->end_time ? str_replace(':', '.', substr((string) $detailAgenda->start_time, 0, 5)).'–'.str_replace(':', '.', substr((string) $detailAgenda->end_time, 0, 5)) : 'Fleksibel' }}</small>
                                <span class="spv-detail-agenda-body">
                                    <strong>{{ $detailAgenda->title }}</strong>
                                    <span class="spv-detail-agenda-result">{{ filled($detailAgenda->activity_result) ? $detailAgenda->activity_result : 'Belum ada hasil' }}</span>
                                    @foreach($detailAgenda->evidence ?? [] as $evidence)
                                        @if($evidence->purged_at)<span>Bukti foto telah dipindahkan ke arsip.</span>@else<a href="{{ route('sales-agendas.evidence.show', [$detailAgenda, $evidence]) }}">{{ $evidence->original_name }}</a>@endif
                                    @endforeach
                                </span>
                                <em class="spv-detail-agenda-status is-{{ $detailAgenda->status === 'done' ? 'done' : ($detailRunning ? 'running' : 'waiting') }}">{{ $detailStatus }}</em>
                            </li>
                        @endforeach
                    </ol>
                @endif
            </section>

            @if(in_array((int) $detailSalesId, $fallbackSalesIds ?? [], true))
                <section class="spv-detail-box">
                    <h3>Aksi untuk sales</h3>
                    <p class="spv-detail-box-desc">{{ auth()->user()->hasPrimaryRole('branch_manager') ? 'Hanya untuk sales langsung ke BM: tanpa koordinator aktif dan tanpa SPV aktif.' : 'Hanya untuk sales yang tidak punya koordinator aktif.' }}</p>
                    <div class="team-day-row-actions">
                        <button type="button" @click="$dispatch('team-remind', { ids: [{{ (int) $detailSalesId }}], reason: '{{ ($selectedSalesRow['status'] ?? '') === 'Belum kirim' ? 'plan' : 'result' }}' })">Ingatkan</button>
                        <button type="button" @click="$dispatch('team-activity', { salesId: {{ (int) $detailSalesId }} })">+ Kegiatan</button>
                    </div>
                    @php($changeableAgendas = $detailAgendas->filter(fn ($agenda) => (int) $agenda->created_by !== (int) auth()->id()))
                    @if($changeableAgendas->isNotEmpty())
                        <h3>Minta ubah kegiatan</h3>
                        <p class="spv-detail-box-desc">Atasan tidak mengubah kegiatan buatan Sales. Kirim catatan agar Sales memperbaikinya.</p>
                        @foreach($changeableAgendas as $agenda)
                            <details class="team-change-request">
                                <summary>Minta ubah "{{ $agenda->title }}"</summary>
                                <form method="POST" action="{{ route('coordinator-agendas.change-request', $agenda) }}" class="team-change-request-form">
                                    @csrf
                                    <label for="spv-change-note-{{ $agenda->id }}">Catatan untuk Sales (10–200 karakter)</label>
                                    <textarea id="spv-change-note-{{ $agenda->id }}" name="catatan" minlength="10" maxlength="200" rows="2" required placeholder="Contoh: Jam selesai keliru, mohon sesuaikan."></textarea>
                                    <button type="submit">Kirim permintaan</button>
                                </form>
                            </details>
                        @endforeach
                    @endif
                </section>
            @endif
        @endif
    </aside>
@endif
