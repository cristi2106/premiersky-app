@extends('signing.layout')

@php
    $reference = $reference ?? null;
@endphp

@section('title', $reference ? __('signing.page_title', ['reference' => $reference]) : __('signing.agreement'))

@if ($state === 'closed')
    {{-- The page body already lists the contacts. --}}
    @section('hide_footer_contact', '1')
@endif

@section('content')
    <section class="sg-card sg-state sg-state-{{ $state }}">
        <div class="sg-state-icon" aria-hidden="true">
            @if ($state === 'signed')
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg>
            @else
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><circle cx="12" cy="12" r="9"/><path d="M12 8v5"/><path d="M12 16h.01"/></svg>
            @endif
        </div>

        <h1 class="sg-state-title">{{ __("signing.states.{$state}.title") }}</h1>

        @if ($reference)
            <p class="sg-muted">{{ __('signing.reference') }} {{ $reference }}</p>
        @endif

        @if ($state === 'signed')
            {{-- A plain download: the server sends the PDF as an attachment
                 with its file name, so iPhone Safari saves it to Downloads
                 (Files), Android Chrome and desktop browsers to Downloads.
                 No Web Share here. Share is a separate, optional button,
                 shown by signing.js only where the browser can share files. --}}
            <div class="sg-pdf-actions sg-pdf-actions-stacked">
                <a class="sg-button sg-button-primary" href="{{ route('signing.signed-pdf', $token) }}" download>
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/></svg>
                    {{ __('signing.download_signed') }}
                </a>
                <button type="button" class="sg-share-small" hidden data-share-optional
                        data-pdf-share="{{ route('signing.signed-pdf', $token) }}"
                        data-label="{{ __('signing.share_signed') }}" data-label-loading="{{ __('signing.share_preparing') }}"
                        data-label-tap-again="{{ __('signing.share_tap_again') }}" data-label-failed="{{ __('signing.share_failed') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v13"/><path d="m7 8 5-5 5 5"/><path d="M5 13v6a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2v-6"/></svg>
                    <span data-share-text>{{ __('signing.share_signed') }}</span>
                </button>
                <p class="sg-pdf-error" role="alert" hidden></p>
            </div>
        @elseif ($state === 'closed')
            <p class="sg-state-body">{{ __('signing.states.closed.body') }}</p>
            <ul class="sg-contact-list">
                <li><a href="mailto:{{ __('signing.contact_email') }}">{{ __('signing.contact_email') }}</a></li>
                @foreach (__('signing.contact_phones') as $phone)
                    <li><a href="tel:{{ preg_replace('/[^+0-9]/', '', $phone) }}">{{ $phone }}</a></li>
                @endforeach
            </ul>
        @else
            <p class="sg-state-body">{{ __("signing.states.{$state}.body") }}</p>
        @endif
    </section>
@endsection
