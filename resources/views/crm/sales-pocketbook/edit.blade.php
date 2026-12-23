@extends('layouts.crm')

@section('title', 'Edit Lead - Buku Saku Sales')

@section('content')
<x-crm.page-header
    variant="canonical"
    class="sales-pocketbook-page-header"
    eyebrow="Buku Saku Sales"
    title="Edit Lead"
    description="Perbarui identitas, penugasan, dan catatan lead tanpa mengubah progres yang sudah tercatat."
>
    <x-slot:actions><x-crm.button variant="secondary" :href="route('sales-pocketbook.index')">Kembali</x-crm.button></x-slot:actions>
</x-crm.page-header>
<x-crm.page-presence page-key="sales-pocketbook" :branch-id="$lead->branch_id" record-type="sales_lead" :record-id="$lead->id" mode="editing" />

@if($errors->any())
    <x-crm.alert variant="error" title="Perubahan belum tersimpan" role="alert">Periksa kembali bidang yang ditandai. {{ $errors->first() }}</x-crm.alert>
@endif

<x-crm.section id="sales-lead-edit" title="Data Lead" description="Bidang bertanda bintang wajib diisi." class="sales-pocketbook-edit-section">
    <x-crm.card padding="none">
    <form method="POST" action="{{ route('sales-leads.update', $lead) }}" x-data="salesCascade(@js($projects->map(fn ($project) => ['id' => (string) $project->id, 'branch_id' => (string) $project->branch_id, 'sales_ids' => $project->assignedUsers->pluck('id')->map(fn ($id) => (string) $id)->all()])), @js($salesUsers->map(fn ($sales) => ['id' => (string) $sales->id, 'project_ids' => $sales->assignedProjects->pluck('id')->map(fn ($id) => (string) $id)->all()])), @js(['branch' => ($historicalOwnerEdit ?? false) ? (string) $lead->branch_id : old('branch_id', $lead->branch_id), 'project' => ($historicalOwnerEdit ?? false) ? (string) $lead->project_id : old('project_id', $lead->project_id), 'sales' => ($historicalOwnerEdit ?? false) ? (string) $lead->sales_user_id : old('sales_user_id', $lead->sales_user_id), 'promoOptionsEndpoint' => $promoOptionsEndpoint ?? null, 'promoLeadId' => $lead->id, 'promoOriginProject' => $lead->project_id, 'promoOriginValue' => old('promo_name', $lead->id_promo), 'leadDate' => old('lead_date', $lead->lead_date->toDateString()), 'promos' => $promos->values(), 'promo' => old('promo_name', $lead->id_promo)]))" @submit="setSubmitting()" class="sales-pocketbook-edit-form" data-conflict-form :aria-busy="submitting">
        @csrf
        @method('PUT')
        <input type="hidden" name="expected_updated_at" value="{{ old('expected_updated_at', $optimisticToken) }}">

        <x-crm.field label="Tanggal Lead" for="edit-lead-date" required :error="$errors->first('lead_date')"><x-crm.date-field id="edit-lead-date" name="lead_date" :value="old('lead_date', $lead->lead_date->toDateString())" :max="today('Asia/Jakarta')->toDateString()" x-model="leadDate" @change="leadDate = $event.target.value; loadPromoOptions()" required :aria-invalid="$errors->has('lead_date') ? 'true' : 'false'" :aria-describedby="$errors->has('lead_date') ? 'edit-lead-date-error' : null" /></x-crm.field>
        <x-crm.field label="Nama Calon Konsumen" for="edit-lead-customer-name" required :error="$errors->first('customer_name')"><input id="edit-lead-customer-name" class="sales-input" name="customer_name" value="{{ old('customer_name', $lead->customer_name) }}" required aria-invalid="{{ $errors->has('customer_name') ? 'true' : 'false' }}" aria-describedby="{{ $errors->has('customer_name') ? 'edit-lead-customer-name-error' : '' }}"></x-crm.field>
        <x-crm.field label="No. WhatsApp / Telepon" for="edit-lead-phone" hint="Pemeriksaan duplikat hanya berupa peringatan dan tidak mencegah penyimpanan." :error="$errors->first('phone')" data-duplicate-url="{{ route('sales-leads.duplicate-phone') }}" data-lead-id="{{ $lead->id }}" x-data="salesDuplicatePhone($el.dataset.duplicateUrl, Number($el.dataset.leadId))">
            <input id="edit-lead-phone" class="sales-input" name="phone" value="{{ old('phone', $lead->phone) }}" required @blur="checkPhone($event.target.value)" x-bind:aria-busy="duplicatePending" aria-invalid="{{ $errors->has('phone') ? 'true' : 'false' }}" aria-describedby="edit-lead-phone-hint{{ $errors->has('phone') ? ' edit-lead-phone-error' : '' }} edit-lead-duplicate-status">
            <div id="edit-lead-duplicate-status" class="sales-pocketbook-duplicate-status" aria-live="polite" aria-atomic="true"><p x-show="duplicatePending" x-cloak>Memeriksa nomor duplikat...</p><div x-show="!duplicatePending && duplicates.length" x-cloak class="sales-pocketbook-duplicate-result"><strong>Peringatan duplikat, lead tetap dapat disimpan.</strong><template x-for="item in duplicates" :key="item.id"><div x-text="`${item.sales} / ${item.branch} / ${item.project} / ${item.date}`"></div></template></div></div>
        </x-crm.field>
        @foreach([['Sumber Lead', 'source', $sources, 'Pilih sumber', $lead->source], ['Kanal Masuk', 'platform', $channels, 'Pilih kanal masuk', $lead->platform], ['Aktivitas Lead', 'campaign_name', $activities, 'Pilih aktivitas lead', $lead->campaign_name]] as [$label, $name, $options, $placeholder, $current])
            @php
                $selected = old($name, $current);
            @endphp
            <x-crm.field :label="$label" :for="'edit-lead-'.$name" required :error="$errors->first($name)">
                <select id="{{ 'edit-lead-'.$name }}" class="sales-input" name="{{ $name }}" required>
                    <option value="">{{ $placeholder }}</option>
                    @if(filled($selected) && !in_array($selected, $options, true))
                        <option value="{{ $selected }}" selected>{{ $selected }} (historis)</option>
                    @endif
                    @foreach($options as $option)
                        <option value="{{ $option }}" {{ $selected === $option ? 'selected' : '' }}>{{ $option }}</option>
                    @endforeach
                </select>
            </x-crm.field>
        @endforeach
        <x-crm.field label="Nama Promo" for="edit-lead-promo" :error="$errors->first('promo_name')">
            <select id="edit-lead-promo" class="sales-input" name="promo_name" x-model="promo" data-promo-select>
                <template x-for="option in promoOptions" :key="option"><option :value="option" :selected="option === promo" x-text="option"></option></template>
            </select>
            <p x-show="promoOptionsLoading" x-cloak class="crm-field-hint" aria-live="polite">Memuat daftar promo...</p>
            <p x-show="promoOptionsError" x-cloak class="crm-field-hint text-red-700" aria-live="polite" x-text="promoOptionsError"></p>
            <p x-show="!promoOptionsLoading && !promoOptionsError && promoSummary(promo)" x-cloak class="crm-field-hint whitespace-pre-line" x-text="promoSummary(promo)"></p>
        </x-crm.field>
        @php
            $stageV3 = \App\Support\FeatureFlag::enabledForBranch('lead_stages_v3', $lead->branch_id);
            $statusIsManual = $lead->current_status?->isManual() ?? true;
            $selectedStatus = old('current_status', $lead->current_status?->value);
        @endphp
         @if($stageV3)
             <div class="crm-field">
                 <span id="edit-lead-stage-label" class="crm-field-label">Tahap Lead</span>
                 <div class="crm-field-control"><span class="block border border-gray-400 bg-gray-100 px-3 py-2 text-sm font-bold" aria-labelledby="edit-lead-stage-label">{{ $lead->stageV3Label() }}</span></div>
             </div>
         @elseif($statusIsManual && !($historicalOwnerEdit ?? false))
            <x-crm.field label="Status Lead" for="edit-lead-status" required :error="$errors->first('current_status')">
                <select id="edit-lead-status" class="sales-input" name="current_status" required>
                    @foreach(\App\Enums\SalesLeadStatus::MANUAL as $status)
                        <option value="{{ $status->value }}" {{ $selectedStatus === $status->value ? 'selected' : '' }}>{{ $status->label() }}</option>
                    @endforeach
                </select>
            </x-crm.field>
         @else
             <div class="crm-field">
                 <span id="edit-lead-status-label" class="crm-field-label">Status Lead</span>
                 <div class="crm-field-control"><span class="block border border-gray-400 bg-gray-100 px-3 py-2 text-sm font-bold" aria-labelledby="edit-lead-status-label">{{ $stageV3 ? $lead->stageV3Label() : $lead->current_status->label() }} ({{ $historicalOwnerEdit ?? false ? 'lead historis, baca-saja' : 'status sistem, baca-saja' }})</span></div>
                 @if(($historicalOwnerEdit ?? false) && $statusIsManual)
                     <input type="hidden" name="current_status" value="{{ $lead->current_status->value }}">
                 @endif
             </div>
         @endif
         <x-crm.field label="Cabang" for="edit-lead-branch" required :error="$errors->first('branch_id')"><select id="edit-lead-branch" class="sales-input" name="branch_id" x-model="branch" @change="branchChanged()" required @disabled($historicalOwnerEdit ?? false) aria-invalid="{{ $errors->has('branch_id') ? 'true' : 'false' }}" aria-describedby="{{ $errors->has('branch_id') ? 'edit-lead-branch-error' : '' }}">@foreach($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select>@if($historicalOwnerEdit ?? false)<input type="hidden" name="branch_id" value="{{ $lead->branch_id }}">@endif</x-crm.field>
         @if($projects->count() === 1)
         <x-crm.field label="Proyek" for="edit-lead-project-text"><span id="edit-lead-project-text" class="block border border-gray-400 bg-gray-100 px-3 py-2 text-sm font-bold" aria-labelledby="edit-lead-project-text">{{ $lead->project?->project_name ?? $projects->first()?->project_name }}</span><input type="hidden" name="project_id" value="{{ $lead->project_id }}" x-model="project"></x-crm.field>
         @else
         <x-crm.field label="Proyek" for="edit-lead-project" required :error="$errors->first('project_id')"><select id="edit-lead-project" class="sales-input" name="project_id" x-model="project" @change="projectChanged()" required @disabled($historicalOwnerEdit ?? false) aria-invalid="{{ $errors->has('project_id') ? 'true' : 'false' }}" aria-describedby="{{ $errors->has('project_id') ? 'edit-lead-project-error' : '' }}">@foreach($projects as $project)<option value="{{ $project->id }}" x-show="projectVisible('{{ $project->id }}')" :disabled="!projectVisible('{{ $project->id }}')">{{ $project->project_name }}</option>@endforeach</select>@if($historicalOwnerEdit ?? false)<input type="hidden" name="project_id" value="{{ $lead->project_id }}">@endif</x-crm.field>
         @endif
        <x-crm.field label="Sales" for="edit-lead-sales" required :error="$errors->first('sales_user_id')">
             <select id="edit-lead-sales" class="sales-input" name="sales_user_id" x-model="sales" required {{ Auth::user()->isSales() || ($historicalOwnerEdit ?? false) ? 'disabled' : '' }} aria-invalid="{{ $errors->has('sales_user_id') ? 'true' : 'false' }}" aria-describedby="{{ $errors->has('sales_user_id') ? 'edit-lead-sales-error' : '' }}">@foreach($salesUsers as $sales)@php($isHistoricalOwner = ($historicalOwnerEdit ?? false) && (int) $sales->id === (int) $lead->sales_user_id)<option value="{{ $sales->id }}" x-show="salesVisible('{{ $sales->id }}')" :disabled="!salesVisible('{{ $sales->id }}')">{{ $sales->name }}@if($isHistoricalOwner) (pemilik historis{{ $sales->is_active ? '' : ', nonaktif' }})@endif</option>@endforeach</select>
            @if(Auth::user()->isSales() || ($historicalOwnerEdit ?? false))
                <input type="hidden" name="sales_user_id" value="{{ $lead->sales_user_id }}">
            @endif
        </x-crm.field>
        <x-crm.field label="Referensi Konsumen Tertaut" for="edit-lead-consumer-reference" :error="$errors->first('linked_consumer_reference')"><input id="edit-lead-consumer-reference" class="sales-input" name="linked_consumer_reference" value="{{ old('linked_consumer_reference', $lead->linked_consumer_reference) }}" aria-invalid="{{ $errors->has('linked_consumer_reference') ? 'true' : 'false' }}" aria-describedby="{{ $errors->has('linked_consumer_reference') ? 'edit-lead-consumer-reference-error' : '' }}"></x-crm.field>
        <x-crm.field label="Catatan" for="edit-lead-notes" :error="$errors->first('notes')" class="md:col-span-2"><textarea id="edit-lead-notes" class="sales-input" name="notes" rows="4" aria-invalid="{{ $errors->has('notes') ? 'true' : 'false' }}" aria-describedby="{{ $errors->has('notes') ? 'edit-lead-notes-error' : '' }}">{{ old('notes', $lead->notes) }}</textarea></x-crm.field>
        <div class="md:col-span-2 text-xs font-bold">Status sinkronisasi: {{ $lead->external_sync_id ? 'Tersinkron dengan UUID '.$lead->external_sync_id : (filled($lead->branch?->sheet_id) ? 'Catatan historis lokal, belum memiliki UUID sinkronisasi.' : 'Spreadsheet cabang belum dikonfigurasi.') }}</div>
        <div class="sales-pocketbook-form-actions md:col-span-2"><x-crm.button type="submit" variant="primary" accent="sales" x-bind:disabled="submitting" x-bind:aria-busy="submitting"><span x-show="!submitting">Simpan Perubahan</span><span x-show="submitting" x-cloak>Menyimpan...</span></x-crm.button><x-crm.button variant="secondary" :href="route('sales-pocketbook.index')">Batal</x-crm.button><span class="sr-only" aria-live="polite" x-text="submitting ? 'Perubahan lead sedang disimpan.' : ''"></span></div>
    </form>
    </x-crm.card>
</x-crm.section>

@if(auth()->user()->hasPermission('comments.view'))
<div class="sales-pocketbook-edit-comments"><x-crm.button variant="secondary" :href="route('comments.thread', ['alias' => 'sales-lead', 'id' => $lead->id])">Komentar ({{ $lead->comments_count }})</x-crm.button></div>
@endif
@endsection
