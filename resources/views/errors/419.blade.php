@extends('errors.layout')

@section('title', 'Sesi Anda habis')
@section('code', '419')
@section('heading', 'Sesi Anda habis')
@section('message', 'Sesi Anda habis. Silakan login ulang; isian yang belum tersimpan perlu diisi lagi.')

@section('actions')
    @auth
        <form method="POST" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="btn btn-secondary">Login ulang</button>
        </form>
    @endauth
@endsection
