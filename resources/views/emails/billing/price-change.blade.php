@extends('emails.layout')

@section('content')
    <h2>{{ __("email.billing.{$key}.greeting", ['name' => $user->first_name]) }}</h2>

    <p>{{ __("email.billing.{$key}.line1", ['plan' => $planName, 'current' => $currentPrice, 'new' => $newPrice, 'date' => $firstAppliedOn]) }}</p>

    <div class="highlight">
        @if ($key === 'price_change_cancelled')
            <strong>{{ $currentPrice }}</strong>
        @else
            <span style="text-decoration: line-through; color: #999;">{{ $currentPrice }}</span>
            &rarr;
            <strong>{{ $newPrice }}</strong>
            @if ($firstAppliedOn)
                <br><small>{{ __("email.billing.{$key}.from", ['date' => $firstAppliedOn]) }}</small>
            @endif
        @endif
    </div>

    <a href="{{ url('/company/billing/plan') }}" class="btn">
        {{ __("email.billing.{$key}.action") }}
    </a>

    <p>{{ __("email.billing.{$key}.line2") }}</p>
@endsection
