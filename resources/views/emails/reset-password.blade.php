@extends('emails.layout')

@section('title', 'Reset your password')

@section('content')
  <h1>Reset your password</h1>
  <p>Someone requested a password reset for your AldidsWifi account. Use the button below to choose a new password — the link expires in 60 minutes.</p>

  <div style="text-align: center; margin: 26px 0;">
    <a href="{{ $url }}" class="button">Reset password</a>
  </div>

  <p class="muted">If the button doesn’t work, copy and paste this URL into your browser:</p>
  <p class="mono" style="word-break: break-all; color: #8e7222;">{{ $url }}</p>

  <p class="muted">If you didn’t request a password reset, you can ignore this email — your password won’t change.</p>
@endsection
