@extends('emails.layout')

{{-- P4-b (D-P4-3) — end of contract : before the end, at the end (final extraction offered), before the window closes --}}
@section('content')
    <h2>{{ __('email.billing.'.$kind.'.greeting', ['name' => $user->first_name]) }}</h2>

    <p>{{ __('email.billing.'.$kind.'.line1', $vars) }}</p>

    <div class="highlight">
        <p style="margin:0">{{ __('email.billing.'.$kind.'.line2', $vars) }}</p>
    </div>

    <a href="{{ url($link) }}" class="btn">
        {{ __('email.billing.'.$kind.'.action') }}
    </a>
@endsection
