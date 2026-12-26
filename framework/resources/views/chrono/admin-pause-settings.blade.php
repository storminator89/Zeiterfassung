@extends('chrono.layouts.app')

@section('content')
@php
    $managedUsersEnabled = $managedUsersEnabled ?? false;
@endphp
<main class="container mx-auto px-4 py-8 chrono-page">
    <div class="chrono-page-intro chrono-page-banner"><h1 class="text-2xl font-bold"><x-chrono-icon name="settings" size="24" /> Verwaltung</h1><x-chrono-page-art name="settings" /></div>
    @if ($adminPauseSettings->error)
    <div class="alert alert-error shadow-lg mb-4" role="alert"><div><i class="fas fa-exclamation-circle" aria-hidden="true"></i><span>{{ $adminPauseSettings->error }}</span></div></div>
    @endif
    @if ($adminPauseSettings->success)
    <div class="alert alert-success shadow-lg mb-4" role="status"><div><i class="fas fa-check-circle" aria-hidden="true"></i><span>{{ $adminPauseSettings->success }}</span></div></div>
    @endif
    @php
        $adminSections = $adminPauseSettings->sections();
        $adminSection = $adminPauseSettings->section(request()->query('section'));
    @endphp
    <nav class="chrono-admin-tabs" aria-label="Verwaltungsbereiche">
        @foreach($adminSections as $key => $label)
            <a href="admin.php?section={{ $key }}" @if($key === $adminSection) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>
    @if ($adminPauseSettings->localSecurityControls)
        @include('chrono.admin.users')
    @endif
    @include('chrono.admin.departments')
    @include('chrono.admin.rules')
    @if ($adminPauseSettings->localSecurityControls)
        @include('chrono.admin.access')
    @endif
    @include('chrono.admin.system')
</main>
@include('chrono.admin.dialogs')
<script src="assets/js/chrono-admin.js?v={{ substr(hash_file('sha256', public_path('assets/js/chrono-admin.js')), 0, 12) }}"
    @if ($page->cspNonce !== null) nonce="{{ $page->cspNonce }}" @endif
    data-delete-department="{{ $page->copy->text('CONFIRM_DELETE_DEPARTMENT') }}" defer></script>
@if ($adminPauseSettings->localSecurityControls)
    <script src="assets/js/chrono-admin-users.js?v={{ substr(hash_file('sha256', public_path('assets/js/chrono-admin-users.js')), 0, 12) }}"
        @if ($page->cspNonce !== null) nonce="{{ $page->cspNonce }}" @endif
        data-managed-users="{{ $managedUsersEnabled ? '1' : '0' }}"
        data-delete-user="{{ $page->copy->text('CONFIRM_DELETE_USER') }}"
        data-no-supervisor="{{ $page->copy->text('FORM_NO_SUPERVISOR') }}" defer></script>
@endif
@endsection
