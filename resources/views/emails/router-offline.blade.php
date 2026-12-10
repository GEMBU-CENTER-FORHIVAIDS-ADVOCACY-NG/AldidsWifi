@extends('emails.layout')

@section('title', 'Router offline — '.$teamName)

@section('content')
  <h1>Router offline</h1>
  <p class="muted">AldidsWifi could not reach a monitored MikroTik router.</p>

  <div class="panel-warn" style="margin: 18px 0;">
    <table role="presentation" width="100%" cellpadding="0" cellspacing="0">
      <tr><td class="row-label" style="border-bottom: 0;">Tenant</td><td class="row-value" style="border-bottom: 0;">{{ $teamName }}</td></tr>
      <tr><td class="row-label" style="border-bottom: 0;">Router</td><td class="row-value" style="border-bottom: 0;">{{ $routerIdentity ?? $routerHost }} ({{ $routerHost }})</td></tr>
      <tr><td class="row-label" style="border-bottom: 0;">Detected</td><td class="row-value" style="border-bottom: 0;">{{ $at }}</td></tr>
      <tr><td class="row-label" style="border-bottom: 0;">Last error</td><td class="row-value mono" style="border-bottom: 0; font-weight: normal;">{{ $error }}</td></tr>
    </table>
  </div>

  <p>Hotspot sales still work offline from the app, but voucher provisioning and session sync are paused until the router is reachable again. Check power and network at the site, then open the Router page to reconnect.</p>
@endsection
