@extends('emails.layout')

@section('content')
    <h2>{{ __("email.billing.{$key}.greeting", ['name' => $user->first_name]) }}</h2>

    <p>{{ __("email.billing.{$key}.line1", ['plan' => $planName, 'amount' => $amount, 'date' => $until]) }}</p>

    @if ($amount)
        <div class="highlight">
            <strong>{{ $amount }}</strong>
            @if ($until)
                <br><small>{{ __("email.billing.{$key}.until", ['date' => $until]) }}</small>
            @endif
        </div>
    @endif

    <a href="{{ url('/company/billing/plan') }}" class="btn">
        {{ __("email.billing.{$key}.action") }}
    </a>

    <p>{{ __("email.billing.{$key}.line2") }}</p>
@endsection
