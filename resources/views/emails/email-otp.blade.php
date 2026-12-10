@extends('emails.layout')

@section('title', 'Your verification code')

@section('content')
  <h1>Verify your email</h1>
  <p>Hi {{ $userName }}, use the code below to verify your AldidsWifi email address. It expires in 10 minutes.</p>

  <div class="panel-warn" style="margin: 20px 0; text-align: center;">
    <span style="font-family: 'Courier New', Courier, monospace; font-size: 34px; font-weight: bold; letter-spacing: 8px; color: #8e7222;">{{ $code }}</span>
  </div>

  <p class="muted">Enter this code on the verification page. If you didn’t create an AldidsWifi account, you can ignore this email — nobody can verify your address without the code.</p>
@endsection
