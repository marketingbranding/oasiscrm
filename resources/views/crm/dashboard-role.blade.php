@extends('layouts.crm')

@section('title', 'Beranda - Oasis CRM')

@section('content')
<div class="crm-page">
    <h1>{{ $home['greeting'] ?? 'Beranda' }}, {{ $home['first_name'] ?? '' }}</h1>
</div>
@endsection
