@extends('signing.layout')

@php
    use App\Services\ContractDocument;
    use Carbon\CarbonImmutable;

    $vat = (float) $doc['vat_percentage'];
    $price = (float) $doc['price'];
    $total = ContractDocument::totalWithVat($doc);
    $money = fn (float $amount) => ContractDocument::formatAmount($amount).' '.$doc['currency'];
    $code = fn (array $airport) => $airport['iata'] ?: $airport['icao'];
    $expiresUtc = $expiresAt->copy()->utc();
@endphp

@section('title', __('signing.page_title', ['reference' => $doc['reference_number']]))

@section('content')
    <section class="sg-intro">
        <p class="sg-eyebrow">{{ __('signing.agreement') }}</p>
        <h1 class="sg-title">{{ __('signing.reference') }} {{ $doc['reference_number'] }}</h1>
        <p class="sg-muted">{{ __('signing.intro') }}</p>
        <p class="sg-muted sg-small">
            {!! __('signing.link_expires', ['date' => '<time class="sg-local-time" datetime="'.e($expiresUtc->toIso8601String()).'">'.e($expiresUtc->format('d M Y, H:i').' UTC').'</time>']) !!}
        </p>
    </section>

    <section class="sg-card">
        <h2 class="sg-section-title">{{ __('signing.charterer') }}</h2>
        <p class="sg-strong">{{ $doc['client']['name'] }}</p>
    </section>

    <section class="sg-card">
        <h2 class="sg-section-title">{{ __('signing.itinerary') }}</h2>
        <ol class="sg-legs">
            @foreach ($doc['legs'] as $leg)
                @php
                    $date = CarbonImmutable::parse($leg['flight_date']);
                    $arrivalDate = CarbonImmutable::parse($leg['arrival_date']);
                    $dayOffset = $date->diffInDays($arrivalDate, false);
                @endphp
                <li class="sg-leg">
                    {{-- LEG 1 · THU, 10 DEC 2026 · 5 PASSENGERS --}}
                    <p class="sg-leg-head">
                        <span class="sg-leg-number">{{ __('signing.leg', ['number' => $leg['leg_number']]) }}</span>
                        <span aria-hidden="true">·</span>
                        <span>{{ $date->format('D, d M Y') }}</span>
                        <span aria-hidden="true">·</span>
                        <span>{{ trans_choice('signing.pax_count', $leg['pax']) }}</span>
                    </p>
                    {{--
                        One 3-column grid per leg, same widths for every leg:
                          LCG  ——✈——  AAL
                          name         name
                          TAKE-OFF  FLIGHT TIME  ARRIVAL
                          12:00     2h 18m       14:18
                        The groups use display: contents, so the reading
                        order stays departure, flight, arrival.
                    --}}
                    <div class="sg-leg-route">
                        <div class="sg-leg-group">
                            <span class="sg-leg-code sg-leg-dep-code">{{ $code($leg['departure']) }}<span class="sg-leg-rule" aria-hidden="true"></span></span>
                            <span class="sg-leg-airport sg-leg-dep-name">{{ $leg['departure']['name'] }}</span>
                            <span class="sg-leg-stat sg-leg-dep-time">
                                <span class="sg-leg-label">{{ __('signing.take_off') }}</span>
                                <span class="sg-leg-value">{{ $leg['departure_time'] }}</span>
                            </span>
                        </div>
                        <div class="sg-leg-group">
                            <span class="sg-leg-plane" aria-hidden="true">
                                <span class="sg-leg-rule"></span>
                                <svg viewBox="0 0 24 24" width="14" height="14" focusable="false"><path transform="rotate(90 12 12)" fill="currentColor" d="M21 16v-2l-8-5V3.5c0-.83-.67-1.5-1.5-1.5S10 2.67 10 3.5V9l-8 5v2l8-2.5V19l-2 1.5V22l3.5-1 3.5 1v-1.5L13 19v-5.5l8 2.5z"/></svg>
                                <span class="sg-leg-rule"></span>
                            </span>
                            <span class="sg-leg-stat sg-leg-duration">
                                <span class="sg-leg-label">{{ __('signing.flight_time') }}</span>
                                <span class="sg-leg-value">{{ ContractDocument::formatDuration($leg['flight_duration_minutes']) }}</span>
                            </span>
                        </div>
                        <div class="sg-leg-group">
                            <span class="sg-leg-code sg-leg-arr-code"><span class="sg-leg-rule" aria-hidden="true"></span>{{ $code($leg['arrival']) }}</span>
                            <span class="sg-leg-airport sg-leg-arr-name">{{ $leg['arrival']['name'] }}</span>
                            <span class="sg-leg-stat sg-leg-arr-time">
                                <span class="sg-leg-label">{{ __('signing.arrival') }}</span>
                                <span class="sg-leg-value">{{ $leg['arrival_time'] }}@if ($dayOffset > 0)<sup class="sg-day-offset">+{{ $dayOffset }}</sup>@endif</span>
                            </span>
                        </div>
                    </div>
                </li>
            @endforeach
        </ol>
        <p class="sg-muted sg-small">{{ __('signing.local_time_note') }}</p>
    </section>

    <section class="sg-card">
        <h2 class="sg-section-title">{{ __('signing.aircraft') }}</h2>
        <dl class="sg-details">
            <div><dt>{{ __('signing.aircraft_type') }}</dt><dd>{{ $doc['aircraft_type'] ?? '—' }}</dd></div>
            @if (! empty($doc['aircraft_category']))
                <div><dt>{{ __('signing.aircraft_category') }}</dt><dd>{{ $doc['aircraft_category'] }}</dd></div>
            @endif
            @if (! empty($doc['aircraft_seats']))
                <div><dt>{{ __('signing.aircraft_seats') }}</dt><dd>{{ $doc['aircraft_seats'] }}</dd></div>
            @endif
        </dl>
    </section>

    <section class="sg-card">
        <h2 class="sg-section-title">{{ __('signing.price') }}</h2>
        <dl class="sg-price">
            @if ($vat > 0)
                <div><dt>{{ __('signing.price_excl_vat') }}</dt><dd>{{ $money($price) }}</dd></div>
                <div><dt>{{ __('signing.vat_amount', ['percentage' => ContractDocument::formatPercentage($vat)]) }}</dt><dd>{{ $money($total - $price) }}</dd></div>
            @else
                <div><dt>{{ __('signing.vat') }}</dt><dd>{{ __('signing.vat_not_applicable') }}</dd></div>
            @endif
            <div><dt>{{ __('signing.currency') }}</dt><dd>{{ $doc['currency'] }}</dd></div>
            <div class="sg-price-total"><dt>{{ __('signing.total') }}</dt><dd>{{ $money($total) }}</dd></div>
        </dl>
    </section>

    @if ($doc['special_information'])
        <section class="sg-card">
            <h2 class="sg-section-title">{{ __('signing.special_information') }}</h2>
            <p class="sg-prewrap">{{ $doc['special_information'] }}</p>
        </section>
    @endif

    @if ($doc['cancellation_policy'])
        <section class="sg-card">
            <h2 class="sg-section-title">{{ __('signing.cancellation_policy') }}</h2>
            <p class="sg-prewrap">{{ $doc['cancellation_policy'] }}</p>
        </section>
    @endif

    <section class="sg-card">
        <h2 class="sg-section-title">{{ __('signing.terms') }}</h2>
        <div class="sg-terms" tabindex="0" role="region" aria-label="{{ __('signing.terms') }}">
            @forelse ($termsParagraphs as $paragraph)
                <div class="sg-terms-block">
                    @if ($paragraph['heading'])
                        <h3 class="{{ $paragraph['isTitle'] ? 'sg-terms-title' : 'sg-terms-heading' }}">{{ $paragraph['heading'] }}</h3>
                    @endif
                    @foreach ($paragraph['lines'] as $line)
                        <p>{{ $line }}</p>
                    @endforeach
                </div>
            @empty
                <p>{{ __('signing.terms_missing') }}</p>
            @endforelse
        </div>
    </section>

    <section class="sg-card sg-sign" id="sign">
        <h2 class="sg-section-title">{{ __('signing.sign_heading') }}</h2>

        @if ($errors->any())
            <div class="sg-errors" role="alert">
                <p>{{ __('signing.errors.heading') }}</p>
                <ul>
                    @foreach ($errors->all() as $error)
                        <li>{{ $error }}</li>
                    @endforeach
                </ul>
            </div>
        @endif

        <form method="POST" action="{{ route('signing.sign', $token) }}" id="sign-form" novalidate
              data-signing-label="{{ __('signing.signing') }}">
            @csrf
            <input type="hidden" name="signature" id="signature-input">

            <label class="sg-check">
                <input type="checkbox" name="agree" value="1" id="agree" @checked(old('agree')) required>
                <span>{{ __('signing.agree') }}</span>
            </label>

            <label class="sg-label" for="signer_name">{{ __('signing.signer_name') }}</label>
            <input class="sg-input" type="text" name="signer_name" id="signer_name" value="{{ old('signer_name') }}"
                   autocomplete="name" autocapitalize="words" maxlength="120" required
                   placeholder="{{ __('signing.signer_name_placeholder') }}">

            <div class="sg-signature-head">
                <span class="sg-label" id="signature-label">{{ __('signing.signature') }}</span>
                <button type="button" class="sg-link-button" id="signature-clear">{{ __('signing.clear') }}</button>
            </div>
            <div class="sg-signature-wrap">
                <canvas id="signature-pad" class="sg-signature-canvas" aria-labelledby="signature-label" role="img"></canvas>
                <span class="sg-signature-baseline" aria-hidden="true"></span>
            </div>
            <p class="sg-muted sg-small">{{ __('signing.signature_hint') }}</p>

            <button type="submit" class="sg-button sg-button-primary sg-button-block" id="sign-submit" disabled>
                {{ __('signing.sign_button') }}
            </button>

            {{-- The unsigned contract, to read or keep before signing: secondary to Sign. --}}
            <div class="sg-pdf-actions sg-pdf-actions-under-sign">
                <button type="button" class="sg-button sg-button-secondary" data-pdf-share="{{ route('signing.pdf', $token) }}"
                        data-label="{{ __('signing.download_unsigned') }}" data-label-loading="{{ __('signing.share_preparing') }}"
                        data-label-tap-again="{{ __('signing.share_tap_again') }}" data-label-failed="{{ __('signing.share_failed') }}">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/></svg>
                    <span data-share-text>{{ __('signing.download_unsigned') }}</span>
                </button>
                <p class="sg-pdf-error" role="alert" hidden></p>
            </div>

            <p class="sg-muted sg-small sg-legal">{{ __('signing.legal_note') }}</p>
            <p class="sg-muted sg-small">{{ __('signing.document_id') }}: {{ $documentId }}</p>
        </form>
    </section>
@endsection
