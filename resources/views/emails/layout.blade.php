<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="color-scheme" content="light">
<meta name="supported-color-schemes" content="light">
<title>@yield('title', 'AldidsWifi')</title>
<style>
  body { margin: 0; padding: 0; background-color: #edeae4; }
  table { border-collapse: collapse; }
  img { border: 0; line-height: 100%; }
  .brand { font-family: Arial, Helvetica, sans-serif; font-size: 20px; font-weight: bold; color: #f5f1e8; letter-spacing: 0.2px; }
  .brand-accent { color: #c9a43a; }
  .tagline { font-family: Arial, Helvetica, sans-serif; font-size: 11px; color: #b8b1a4; }
  h1 { font-family: Arial, Helvetica, sans-serif; font-size: 22px; line-height: 28px; color: #211d18; margin: 0 0 6px 0; }
  h2 { font-family: Arial, Helvetica, sans-serif; font-size: 13px; letter-spacing: 1.2px; text-transform: uppercase; color: #635d52; margin: 26px 0 10px 0; }
  p { font-family: Arial, Helvetica, sans-serif; font-size: 14px; line-height: 21px; color: #3a362e; margin: 0 0 14px 0; }
  .muted { color: #635d52; }
  .row-label { font-family: Arial, Helvetica, sans-serif; font-size: 14px; color: #635d52; padding: 9px 0; border-bottom: 1px solid #e4dfd4; }
  .row-value { font-family: Arial, Helvetica, sans-serif; font-size: 14px; font-weight: bold; color: #211d18; text-align: right; padding: 9px 0; border-bottom: 1px solid #e4dfd4; }
  .total-label { font-family: Arial, Helvetica, sans-serif; font-size: 15px; font-weight: bold; color: #8e7222; padding: 13px 12px; background-color: #f5efdd; }
  .total-value { font-family: Arial, Helvetica, sans-serif; font-size: 17px; font-weight: bold; color: #8e7222; text-align: right; padding: 13px 12px; background-color: #f5efdd; }
  .th { font-family: Arial, Helvetica, sans-serif; font-size: 11px; letter-spacing: 1px; text-transform: uppercase; color: #ffffff; background-color: #3a362e; padding: 9px 12px; text-align: left; }
  .th-r { text-align: right; }
  .td { font-family: Arial, Helvetica, sans-serif; font-size: 14px; color: #3a362e; padding: 9px 12px; border-bottom: 1px solid #e4dfd4; }
  .td-r { text-align: right; font-weight: bold; color: #211d18; }
  .panel-warn { background-color: #fdf6e0; border-left: 4px solid #a8872a; padding: 16px 18px; }
  .mono { font-family: 'Courier New', Courier, monospace; font-size: 13px; }
  .button { display: inline-block; font-family: Arial, Helvetica, sans-serif; font-size: 14px; font-weight: bold; color: #ffffff; background-color: #a8872a; text-decoration: none; padding: 11px 22px; border-radius: 4px; }
  .footer { font-family: Arial, Helvetica, sans-serif; font-size: 11px; line-height: 16px; color: #8a8478; text-align: center; padding: 18px 24px 4px 24px; }
</style>
</head>
<body style="margin: 0; padding: 0; background-color: #edeae4;">
  <table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color: #edeae4;">
    <tr>
      <td align="center" style="padding: 28px 12px;">
        <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width: 100%; max-width: 600px;">
          {{-- Masthead --}}
          <tr>
            <td style="background-color: #211d18; border-radius: 6px 6px 0 0; padding: 18px 24px;">
              <table role="presentation" cellpadding="0" cellspacing="0">
                <tr>
                  <td style="vertical-align: middle; padding-right: 12px;">
                    <span style="display: inline-block; width: 34px; height: 34px; line-height: 34px; text-align: center; background-color: #a8872a; border-radius: 4px; color: #ffffff; font-family: Arial, Helvetica, sans-serif; font-size: 17px; font-weight: bold;">A</span>
                  </td>
                  <td style="vertical-align: middle;">
                    <span class="brand">Aldids<span class="brand-accent">Wifi</span></span><br>
                    <span class="tagline">MikroTik hotspot management</span>
                  </td>
                </tr>
              </table>
            </td>
          </tr>
          {{-- Brass accent rule --}}
          <tr><td style="height: 3px; background-color: #a8872a; font-size: 0; line-height: 0;">&nbsp;</td></tr>
          {{-- Card --}}
          <tr>
            <td style="background-color: #ffffff; border: 1px solid #ddd8ce; border-top: 0; border-radius: 0 0 6px 6px; padding: 30px 28px 26px 28px;">
              @yield('content')
            </td>
          </tr>
        </table>
        <table role="presentation" width="600" cellpadding="0" cellspacing="0" style="width: 100%; max-width: 600px;">
          <tr>
            <td class="footer">
              AldidsWifi · Self-hosted MikroTik hotspot management<br>
              You are receiving this because email reports/alerts are enabled for your tenant.
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
