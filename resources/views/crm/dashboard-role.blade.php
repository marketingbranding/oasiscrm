@extends('layouts.crm')

@section('title', 'Beranda - Oasis CRM')

@section('content')
<div class="crm-page role-home">
    <p class="role-home-eyebrow">{{ $home['role_label'] }} &middot; {{ $home['branch_name'] ?? 'Cabang belum ditentukan' }} &middot; {{ $home['sales_count'] }} sales</p>
    <h1 class="role-home-title">{{ $home['greeting'] }}, {{ $home['first_name'] }}</h1>

    <section class="role-home-hero">
        <p class="role-home-hero-date">Hari ini, {{ $home['today_label'] }}</p>
        <p class="role-home-headline">{{ $home['headline'] }}</p>
        <a class="role-home-hero-btn" href="{{ $home['book_url'] }}">{{ $home['book_label'] }}</a>
    </section>

    <div class="role-home-layout">
        <section class="role-home-tasks" aria-label="Yang perlu dikerjakan">
            <h2>Yang perlu dikerjakan</h2>
            @forelse(array_slice($home['tasks'], 0, 5) as $task)
                <article class="role-home-task is-{{ $task['tone'] }}">
                    <span class="role-home-task-strip" aria-hidden="true"></span>
                    <span class="role-home-task-count">{{ $task['count'] }}</span>
                    <div class="role-home-task-text">
                        <h3>{{ $task['title'] }}</h3>
                        @if(filled($task['detail'] ?? null))<p>{{ $task['detail'] }}</p>@endif
                    </div>
                    <a class="role-home-task-btn" href="{{ $task['url'] }}">{{ $task['label'] }}</a>
                </article>
            @empty
                <p class="role-home-empty">Tidak ada yang mendesak. Tim berjalan baik.</p>
            @endforelse
        </section>

        <aside class="role-home-side">
            <section class="role-home-card role-home-queue" aria-label="Antrean Lead">
                <p class="role-home-card-label">Antrean Lead</p>
                <p class="role-home-queue-count">{{ $home['queue']['count'] }}</p>
                <p class="role-home-card-detail">{{ $home['queue']['detail'] }}</p>
                <a class="role-home-card-btn" href="{{ $home['queue']['url'] }}">Buka Antrean Lead</a>
            </section>

            <section class="role-home-card" aria-label="Ringkasan">
                @foreach($home['summary']['rows'] as $row)
                    <p class="role-home-summary-row"><span>{{ $row['label'] }}</span><strong>{{ $row['value'] }}</strong></p>
                @endforeach
                <a class="role-home-summary-link" href="{{ $home['summary']['detail_url'] }}">{{ $home['summary']['detail_label'] }} &rsaquo;</a>
            </section>
        </aside>
    </div>
</div>
@endsection
