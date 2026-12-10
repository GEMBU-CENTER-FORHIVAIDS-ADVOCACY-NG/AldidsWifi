<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>Vouchers — {{ $tenant['name'] }}</title>
<style>
  body { font-family: {{ $fontFamily ?? 'DejaVu Sans' }}, sans-serif; color: #111; }
  table.cards { width: 100%; border-collapse: separate; border-spacing: 8px; }
  td.card { border: 1px {{ ($layout['cut_lines'] ?? true) ? 'dashed' : 'solid' }} #888; padding: 12px; text-align: center; vertical-align: top; width: {{ 100 / max($columns, 1) }}%; }
  .tenant { font-weight: bold; font-size: 14px; @if(!empty($layout['accent_color'])) color: {{ $layout['accent_color'] }}; @endif }
  .plan { font-size: 12px; color: #444; }
  .qr img { width: {{ $qrSizePx ?? 120 }}px; height: {{ $qrSizePx ?? 120 }}px; }
  .code { font-family: DejaVu Sans Mono, monospace; font-size: 18px; font-weight: bold; letter-spacing: 2px; margin: 6px 0 2px; @if(!empty($layout['accent_color'])) color: {{ $layout['accent_color'] }}; @endif }
  .pin { font-family: DejaVu Sans Mono, monospace; font-size: 12px; }
  .dup { color: #c00; font-size: 11px; font-weight: bold; }
  .foot { font-size: 10px; color: #666; margin-top: 6px; }
  .logo img { max-height: 40px; max-width: 140px; }
</style>
</head>
<body>
  @foreach (array_chunk($vouchers, $columns) as $row)
    <table class="cards"><tr>
      @foreach ($row as $voucher)
        <td class="card">
          @if(($layout['show_logo'] ?? true) && !empty($tenant['logoDataUri']))<div class="logo"><img src="{{ $tenant['logoDataUri'] }}" alt=""></div>@endif
          @if ($layout['show_tenant_name'] ?? true)<div class="tenant">{{ $tenant['name'] }}</div>@endif
          @if (($layout['show_plan_name'] ?? true) && $voucher['planName'])
            <div class="plan">{{ $voucher['planName'] }}@if(($layout['show_price'] ?? true) && $voucher['price']) · {{ $tenant['currency'] }} {{ $voucher['price'] }}@endif</div>
          @elseif(($layout['show_price'] ?? true) && $voucher['price'])
            <div class="plan">{{ $tenant['currency'] }} {{ $voucher['price'] }}</div>
          @endif
          @if(($layout['show_ssid'] ?? false) && !empty($tenant['ssid']))<div class="plan">Wi-Fi: {{ $tenant['ssid'] }}</div>@endif
          <div class="plan">
            @if(($layout['show_duration'] ?? true) && $voucher['durationMinutes']) {{ $voucher['durationMinutes'] }} min @endif
            @if(($layout['show_data_limit'] ?? true) && $voucher['dataLimitBytes']) · {{ round($voucher['dataLimitBytes'] / 1048576) }} MB @endif
            @if(($layout['show_validity'] ?? true) && $voucher['validityDays']) · valid {{ $voucher['validityDays'] }}d @endif
            @if(($layout['show_rate_limit'] ?? false) && $voucher['rateLimit']) · {{ $voucher['rateLimit'] }} @endif
            @if(($layout['show_expiry'] ?? false) && $voucher['expiresAt']) · expires {{ $voucher['expiresAt'] }} @endif
            @if(($layout['show_serial'] ?? false)) · Batch #{{ $voucher['batchId'] ?? '—' }} · Serial #{{ $voucher['id'] }} @endif
          </div>
          @if(($layout['show_qr'] ?? true) && ($layout['qr_placement'] ?? 'top') !== 'bottom')<div class="qr"><img src="{{ $voucher['qrDataUri'] }}" alt="QR"></div>@endif
          @if($layout['show_code'] ?? true)<div class="code">{{ $voucher['code'] }}</div>@endif
          @if(($layout['show_password'] ?? true) && $voucher['password'])<div class="pin">PIN: {{ $voucher['password'] }}</div>@endif
          @if(($layout['show_qr'] ?? true) && ($layout['qr_placement'] ?? 'top') === 'bottom')<div class="qr"><img src="{{ $voucher['qrDataUri'] }}" alt="QR"></div>@endif
          @if ($voucher['isReprint'])<div class="dup">DUPLICATE REPRINT</div>@endif
          <div class="foot">Scan QR or enter code on the Wi-Fi login page.@if(($layout['show_support_phone'] ?? true) && $tenant['supportPhone']) Support: {{ $tenant['supportPhone'] }}@endif</div>
          @if(!empty($footerText))<div class="foot">{{ $footerText }}</div>@endif
        </td>
      @endforeach
      @for ($i = count($row); $i < $columns; $i++)
        <td></td>
      @endfor
    </tr></table>
  @endforeach
</body>
</html>
