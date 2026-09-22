@component('mail::message')
{{-- Branded ScoutEdge notification wrapper. Overrides Laravel's default
     resources/views/vendor/notifications/email.blade.php so every notification
     the framework sends (password reset, verify email, custom notifications)
     lands with the ScoutEdge logo on top instead of the generic Laravel bell. --}}

<div style="text-align: center; margin-bottom: 24px;">
    <a href="{{ config('app.url') }}" style="text-decoration: none; display: inline-block;">
        <img src="{{ asset('images/scoutedge-logo.webp') }}"
             alt="ScoutEdge"
             width="88" height="88"
             style="width: 88px; height: 88px; border-radius: 50%; display: block; margin: 0 auto 12px auto;">
        <div style="font-family: 'Space Grotesk', Helvetica, Arial, sans-serif; font-size: 18px; font-weight: 600; color: #0A0E1A; letter-spacing: -0.01em;">
            ScoutEdge
        </div>
        <div style="font-family: 'JetBrains Mono', ui-monospace, Menlo, monospace; font-size: 10px; color: #6B7A99; letter-spacing: 0.14em; text-transform: uppercase; margin-top: 2px;">
            The Scouting Log
        </div>
    </a>
</div>

{{-- Greeting --}}
@if (! empty($greeting))
# {{ $greeting }}
@else
@if ($level === 'error')
# @lang('Whoops!')
@else
# @lang('Hello!')
@endif
@endif

{{-- Intro Lines --}}
@foreach ($introLines as $line)
{{ $line }}

@endforeach

{{-- Action Button --}}
@isset($actionText)
<?php
    $color = match ($level) {
        'success', 'error' => $level,
        default => 'primary',
    };
?>
@component('mail::button', ['url' => $actionUrl, 'color' => $color])
{{ $actionText }}
@endcomponent
@endisset

{{-- Outro Lines --}}
@foreach ($outroLines as $line)
{{ $line }}

@endforeach

{{-- Salutation --}}
@if (! empty($salutation))
{{ $salutation }}
@else
@lang('Regards'),<br>
{{ config('app.name') }}
@endif

{{-- Subcopy --}}
@isset($actionText)
@slot('subcopy')
@lang(
    "If you're having trouble clicking the \":actionText\" button, copy and paste the URL below\n".
    'into your web browser:',
    [
        'actionText' => $actionText,
    ]
) <span class="break-all">[{{ $displayableActionUrl }}]({{ $actionUrl }})</span>
@endslot
@endisset
@endcomponent
