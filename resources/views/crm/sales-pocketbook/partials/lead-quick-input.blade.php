@php
    $salesProjectChoices = auth()->user()->isSales() ? $projects->values() : collect();
    $selectedProjectId = (string) old('project_id', $defaultProjectId);
    $selectedProject = $salesProjectChoices->firstWhere('id', (int) $selectedProjectId);
    $multipleProjectChoices = $salesProjectChoices->count() > 1;
    $saveProjectName = $selectedProject?->project_name ?? '';
    $leadDateMax = today('Asia/Jakarta')->toDateString();
@endphp
@if(request('tab') === 'leads' && auth()->user()->can('create', \App\Models\SalesLead::class))
    <details class="sales-lead-entry-panel" @if($errors->any() && request('tab') === 'leads') open @endif>
        <summary><span>+ Tambah lead</span><small>Input cepat lead baru</small></summary>
        <div class="sales-lead-entry-heading">
            <div class="sales-lead-entry-heading-copy">
                <strong>Tambah lead</strong>
                <span>Wajib diisi</span>
            </div>
            <button type="button" class="sales-lead-entry-close" aria-label="Tutup form tambah lead" @click="$el.closest('details').open = false; $el.closest('details').querySelector('summary').focus()">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="m6 6 12 12M18 6 6 18" /></svg>
            </button>
        </div>
        <form method="POST" action="{{ route('sales-leads.store') }}" class="sales-pocketbook-composer sales-lead-entry-form" data-conflict-form x-data="salesLeadSubmit()" @submit="beginSubmit($event)" :aria-busy="submitting" data-project-name="{{ $multipleProjectChoices ? ($selectedProject?->project_name ?? '') : '' }}">
            @csrf
            <input type="hidden" name="operation_uuid" value="{{ old('operation_uuid', (string) \Illuminate\Support\Str::uuid()) }}">
            <input type="hidden" name="sales_user_id" value="{{ auth()->id() }}">
            <input type="hidden" name="branch_id" value="{{ auth()->user()->branch_id }}">
            <div class="sales-lead-entry-scroll">
                @if($errors->any())<x-crm.alert variant="error" title="Data belum tersimpan.">{{ $errors->first() }}</x-crm.alert>@endif
                @if(session('success'))<x-crm.alert variant="success" title="Berhasil">{{ session('success') }}</x-crm.alert>@endif
                <fieldset class="sales-lead-form-group">
                    <legend>Data lead</legend>
                    @if(auth()->user()->isSales())
                        @if($multipleProjectChoices)
                            <div class="sales-lead-project-choice" role="radiogroup" aria-labelledby="sales-lead-project-choice-label">
                                <p class="sales-lead-project-choice-label" id="sales-lead-project-choice-label">Lead ini untuk proyek mana?</p>
                                @foreach($salesProjectChoices as $item)
                                    <label class="sales-lead-project-option">
                                        <input type="radio" name="project_id" value="{{ $item->id }}" required @checked($selectedProjectId === (string) $item->id) data-project-name="{{ $item->project_name }}" @change="chooseProject($event)">
                                        <span>{{ $item->project_name }}@if(in_array((int) $item->id, $primaryProjectIds, true))<em>Proyek utama</em>@endif</span>
                                    </label>
                                @endforeach
                                @error('project_id')<p class="sales-lead-field-error">{{ $message }}</p>@enderror
                            </div>
                        @elseif($salesProjectChoices->count() === 1)
                            <input type="hidden" name="project_id" value="{{ $salesProjectChoices->first()->id }}">
                            <p class="sales-lead-project-note"><span>Proyek</span><strong>{{ $salesProjectChoices->first()->project_name }}</strong></p>
                        @else
                            <input type="hidden" name="project_id" value="">
                            <p class="sales-lead-project-note"><span>Proyek</span><strong>Belum ada proyek untuk akun ini.</strong></p>
                        @endif
                        <div class="sales-lead-form-grid">
                            <label><span class="sales-lead-label">Tanggal Lead <span class="sales-required-mark" aria-hidden="true">*</span></span><input type="date" name="lead_date" value="{{ $leadDate }}" max="{{ $leadDateMax }}" required></label>
                        </div>
                    @else
                        <div class="sales-lead-form-grid">
                            <label><span class="sales-lead-label">Tanggal Lead <span class="sales-required-mark" aria-hidden="true">*</span></span><input type="date" name="lead_date" value="{{ $leadDate }}" max="{{ $leadDateMax }}" required></label>
                            <label><span class="sales-lead-label">Proyek <span class="sales-required-mark" aria-hidden="true">*</span></span><select name="project_id" required>@foreach($projects as $item)<option value="{{ $item->id }}" @selected((string) old('project_id', $defaultProjectId) === (string) $item->id)>{{ $item->project_name }}</option>@endforeach</select></label>
                        </div>
                    @endif
                </fieldset>
                <fieldset class="sales-lead-form-group">
                    <legend>Calon konsumen</legend>
                    <div class="sales-lead-form-grid">
                        <label><span class="sales-lead-label">Nama Calon Konsumen <span class="sales-required-mark" aria-hidden="true">*</span></span><input name="customer_name" value="{{ old('customer_name') }}" autocomplete="name" required></label>
                        <label x-data="salesDuplicatePhone(@js(route('sales-leads.duplicate-phone')))" x-init="$nextTick(() => checkPhone($refs.phone.value))"><span class="sales-lead-label">No. WhatsApp / Telepon <span class="sales-required-mark" aria-hidden="true">*</span></span><input x-ref="phone" name="phone" value="{{ old('phone') }}" type="tel" autocomplete="tel" required @blur="checkPhone($event.target.value)" x-bind:aria-busy="duplicatePending"><div id="lead-saya-duplicate-status" class="sales-pocketbook-duplicate-status" aria-live="polite" aria-atomic="true"><p x-show="duplicatePending" x-cloak>Memeriksa nomor duplikat...</p><div x-show="!duplicatePending && duplicates.length" x-cloak><strong>Peringatan duplikat, lead tetap dapat disimpan.</strong><template x-for="item in duplicates" :key="item.id"><div x-text="`${item.sales} / ${item.branch} / ${item.project} / ${item.date}`"></div></template></div></div></label>
                    </div>
                    @if(\App\Support\FeatureFlag::enabledForBranch('lead_stages_v3', auth()->user()->branch_id))
                        <p class="sales-lead-stage-note">Lead baru otomatis masuk tahap Lead baru. Tahap berikutnya dicatat dari daftar Lead Saya.</p>
                    @endif
                </fieldset>
                <fieldset class="sales-lead-form-group sales-lead-source-group">
                    <legend>Asal lead</legend>
                    <div class="sales-lead-source-label">Sumber Lead <span class="sales-required-mark" aria-hidden="true">*</span></div>
                    <div class="sales-lead-source-chips" role="radiogroup" aria-label="Sumber Lead">
                        @foreach(\App\Support\SalesLeadMasterData::SOURCES as $sourceOption)
                            <label class="sales-lead-source-chip">
                                <input type="radio" name="source" value="{{ $sourceOption }}" required @checked(old('source') === $sourceOption)>
                                <span>{{ $sourceOption }}</span>
                            </label>
                        @endforeach
                    </div>
                    @error('source')<p class="sales-lead-field-error">{{ $message }}</p>@enderror
                    <div class="sales-lead-form-grid">
                        @foreach(['platform' => ['Kanal Masuk', \App\Support\SalesLeadMasterData::CHANNELS], 'campaign_name' => ['Aktivitas Lead', \App\Support\SalesLeadMasterData::ACTIVITIES]] as $name => [$label, $options])
                            <label><span class="sales-lead-label">{{ $label }} <span class="sales-required-mark" aria-hidden="true">*</span></span><select name="{{ $name }}" required><option value="">Pilih {{ strtolower($label) }}</option>@foreach($options as $option)<option value="{{ $option }}" @selected(old($name) === $option)>{{ $option }}</option>@endforeach</select></label>
                        @endforeach
                        @if($promoOptionsEndpoint ?? null)
                            <div class="sales-lead-promo-field" x-data="salesPromoPicker(@js($promoOptionsEndpoint), @js(['project' => (string) $selectedProjectId, 'promo' => old('promo_name', old('id_promo')), 'date' => $leadDate]))" x-show="promoHasChoices() || promoOptionsError" x-cloak>
                                <label><span class="sales-lead-label">Promo (opsional)</span><select name="id_promo" x-model="promo"><template x-for="option in promoOptions" :key="option"><option :value="option" :selected="option === promo" x-text="option"></option></template></select></label>
                                <span x-show="promoOptionsLoading" class="crm-field-hint" aria-live="polite">Memuat daftar promo...</span>
                                <span x-show="promoOptionsError" class="crm-field-hint text-red-700" aria-live="polite" x-text="promoOptionsError"></span>
                                <span x-show="!promoOptionsLoading && !promoOptionsError && promo && promo !== 'No Promo'" class="sales-lead-promo-hint" aria-live="polite">
                                    <strong x-text="promo"></strong>
                                    <span x-show="promoDescription(promo)" x-text="promoDescription(promo)"></span>
                                    <span x-show="promoDetails?.[promo]?.end_date" class="sales-lead-promo-end">Berakhir: <span x-text="promoDetails?.[promo]?.end_date ? promoDetails[promo].end_date.split('-').reverse().join('/') : ''"></span></span>
                                </span>
                                @error('promo_name')<p class="sales-lead-field-error">{{ $message }}</p>@enderror
                            </div>
                        @endif
                        @if(\App\Support\FeatureFlag::enabledForBranch('lead_stages_v3', auth()->user()->branch_id))
                            <input type="hidden" name="lead_stage" value="{{ old('lead_stage', 'lead_baru') }}">
                        @else
                            <label><span class="sales-lead-label">Status Lead <span class="sales-required-mark" aria-hidden="true">*</span></span><select name="current_status" required><option value="no_response">No Respon</option><option value="discussion" @selected(old('current_status') === 'discussion')>Diskusi</option><option value="face_to_face" @selected(old('current_status') === 'face_to_face')>Tatap Muka</option><option value="site_visit" @selected(old('current_status') === 'site_visit')>Cek Lokasi</option></select></label>
                        @endif
                        <label class="sales-lead-notes-field"><span class="sales-lead-label">Catatan</span><textarea name="notes">{{ old('notes') }}</textarea></label>
                    </div>
                </fieldset>
            </div>
            <div class="sales-lead-form-actions"><button name="submit_action" value="save" class="crm-button crm-button--primary crm-button--md" data-accent="sales" x-bind:disabled="submitting" x-bind:aria-label="projectName ? `Simpan ke ${projectName}` : @js($multipleProjectChoices ? 'Simpan ke '.$saveProjectName : 'Simpan')"><span x-show="!submitting" class="sales-lead-save-label" aria-hidden="true">@if($multipleProjectChoices)<span class="sales-lead-save-line" x-show="projectName || @js($saveProjectName !== '')">Simpan ke</span><span class="sales-lead-save-line sales-lead-save-project" x-show="projectName || @js($saveProjectName !== '')" x-text="projectName || @js($saveProjectName)"></span>@else<span class="sales-lead-save-line">Simpan</span>@endif</span><span x-show="submitting" x-cloak>Menyimpan...</span></button><button name="submit_action" value="add_another" class="crm-button crm-button--secondary crm-button--md" x-bind:disabled="submitting"><span x-show="!submitting">Simpan &amp; Tambah Lagi</span><span x-show="submitting" x-cloak>Menyimpan...</span></button><span class="sr-only" aria-live="polite" x-text="submitting ? 'Lead sedang disimpan.' : ''"></span></div>
        </form>
    </details>
@endif
