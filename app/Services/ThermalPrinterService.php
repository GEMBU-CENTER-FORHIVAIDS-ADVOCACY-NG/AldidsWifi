<?php

namespace App\Services;

use App\Enums\QrMode;
use App\Models\Sale;
use App\Models\Team;
use App\Models\Voucher;
use App\Support\QrPayloadBuilder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;
use Mike42\Escpos\EscposImage;
use Mike42\Escpos\PrintConnectors\NetworkPrintConnector;
use Mike42\Escpos\PrintConnectors\PrintConnector;
use Mike42\Escpos\Printer;
use Throwable;

/**
 * Direct ESC/POS thermal printing over the LAN (default port 9100)
 * via mike42/escpos-php. Configuration lives in the tenant settings
 * (`escpos_printer`: host, port, paper 58|80, enabled). All public
 * print methods return ['ok' => bool, 'error' => ?string] and never
 * throw, so callers can show the failure to the cashier.
 */
class ThermalPrinterService
{
    public function __construct(
        protected QrPayloadBuilder $payloads,
    ) {}

    /**
     * @return array{host: ?string, port: int, paper: int, enabled: bool}
     */
    public function config(Team $team): array
    {
        $raw = $team->setting('escpos_printer', []);
        $raw = is_array($raw) ? $raw : [];

        $host = isset($raw['host']) && is_string($raw['host']) && trim($raw['host']) !== ''
            ? trim($raw['host'])
            : null;
        $port = isset($raw['port']) && is_numeric($raw['port'])
            ? max(1, min(65535, (int) $raw['port']))
            : 9100;
        $paper = isset($raw['paper']) && (int) $raw['paper'] === 58 ? 58 : 80;

        return [
            'host' => $host,
            'port' => $port,
            'paper' => $paper,
            'enabled' => ! empty($raw['enabled']) && $host !== null,
        ];
    }

    /**
     * @param  Collection<int, Voucher>  $vouchers
     * @param  array<string, mixed>  $layout
     * @return array{ok: bool, error: ?string}
     */
    public function printVouchers(Team $team, Collection $vouchers, array $layout, string $hotspotBase, string $ssid, string $portalUrl, ?PrintConnector $connector = null): array
    {
        return $this->send($team, function (Printer $printer) use ($team, $vouchers, $layout, $hotspotBase, $ssid, $portalUrl) {
            $first = true;
            foreach ($vouchers as $voucher) {
                if (! $first) {
                    $printer->feed(2);
                }
                $first = false;
                $this->voucherCard($printer, $team, $voucher, $layout, $hotspotBase, $ssid, $portalUrl);
            }
            $printer->feed(3);
            $printer->cut();
        }, $connector);
    }

    /**
     * Sale receipt text followed (optionally) by the sale's ticket
     * cards, as one continuous thermal roll.
     *
     * @param  array<string, mixed>  $layout
     * @return array{ok: bool, error: ?string}
     */
    public function printSaleReceipt(Team $team, Sale $sale, array $layout, string $hotspotBase, string $ssid, string $portalUrl, bool $includeVouchers = true, ?string $changeDue = null, ?PrintConnector $connector = null): array
    {
        return $this->send($team, function (Printer $printer) use ($team, $sale, $layout, $hotspotBase, $ssid, $portalUrl, $includeVouchers, $changeDue) {
            $config = $this->config($team);
            $width = $config['paper'] === 58 ? 32 : 42;

            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $this->printLogo($printer, $team, $layout);
            $printer->setEmphasis(true);
            $printer->text($this->ascii($team->name)."\n");
            $printer->setEmphasis(false);
            if ($phone = $team->setting('support_phone')) {
                $printer->text('Support: '.$this->ascii((string) $phone)."\n");
            }
            $printer->text(($sale->receipt_no ?? 'Sale #'.$sale->id).' - '.$this->statusLabel($sale->status->value)."\n");
            $printer->setJustification(Printer::JUSTIFY_LEFT);
            $printer->text($this->ascii($sale->created_at?->format('Y-m-d H:i') ?? '')."\n");
            $printer->text(str_repeat('-', $width)."\n");

            $grouped = $sale->items->groupBy(fn ($item) => ($item->plan_id ?? 0).'|'.$item->unit_price);
            foreach ($grouped as $group) {
                $label = ($group->first()->plan_id ? $group->first()->plan->name : 'Item')
                    .' x'.$group->sum('qty');
                $printer->text($this->line($label, number_format((float) $group->sum('line_total'), 2), $width)."\n");
            }

            $printer->text(str_repeat('-', $width)."\n");
            $printer->text($this->line('Subtotal', number_format((float) $sale->subtotal, 2), $width)."\n");
            if ((float) $sale->discount > 0) {
                $printer->text($this->line('Discount', '-'.number_format((float) $sale->discount, 2), $width)."\n");
            }
            if ((float) $sale->tax > 0) {
                $printer->text($this->line('Tax/VAT', number_format((float) $sale->tax, 2), $width)."\n");
            }
            $printer->setEmphasis(true);
            $printer->text($this->line('TOTAL', $team->currency.' '.number_format((float) $sale->total, 2), $width)."\n");
            $printer->setEmphasis(false);

            foreach ($sale->payments as $payment) {
                $label = self::paymentLabel($payment->method->value)
                    .($payment->status->value !== 'confirmed' ? ' ('.$this->ascii(str_replace('_', ' ', $payment->status->value)).')' : '');
                $printer->text($this->line($label, number_format((float) $payment->amount, 2), $width)."\n");
            }
            if ($changeDue !== null && (float) $changeDue > 0) {
                $printer->setEmphasis(true);
                $printer->text($this->line('Change due', $team->currency.' '.number_format((float) $changeDue, 2), $width)."\n");
                $printer->setEmphasis(false);
            }

            $footer = $layout['footer_text'] !== '' ? (string) $layout['footer_text'] : $team->setting('receipt_footer');
            if (is_string($footer) && trim($footer) !== '') {
                $printer->feed(1);
                $printer->setJustification(Printer::JUSTIFY_CENTER);
                $printer->text($this->ascii($footer)."\n");
                $printer->setJustification(Printer::JUSTIFY_LEFT);
            }

            if ($includeVouchers) {
                $vouchers = $sale->items->pluck('voucher')->filter()->unique('id')->values();

                if ($vouchers->isNotEmpty()) {
                    $printer->feed(1);
                    $printer->text(str_repeat('=', $width)."\n");
                    $printer->setJustification(Printer::JUSTIFY_CENTER);
                    $printer->setEmphasis(true);
                    $printer->text("Your ticket(s)\n");
                    $printer->setEmphasis(false);
                    $printer->setJustification(Printer::JUSTIFY_LEFT);

                    foreach ($vouchers as $voucher) {
                        $printer->feed(2);
                        $this->voucherCard($printer, $team, $voucher, $layout, $hotspotBase, $ssid, $portalUrl);
                    }
                }
            }

            $printer->feed(3);
            $printer->cut();
        }, $connector);
    }

    /**
     * @return array{ok: bool, error: ?string}
     */
    public function printTest(Team $team, ?PrintConnector $connector = null): array
    {
        return $this->send($team, function (Printer $printer) use ($team) {
            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->setEmphasis(true);
            $printer->text($this->ascii($team->name)."\n");
            $printer->setEmphasis(false);
            $printer->text("ESC/POS test print\n");
            $printer->text(now()->format('Y-m-d H:i')."\n");
            $printer->text("If you can read this, direct thermal printing works.\n");
            $printer->feed(2);
            $printer->qrCode('AldidsWifi ESC/POS test', Printer::QR_ECLEVEL_M, 4);
            $printer->feed(3);
            $printer->cut();
        }, $connector);
    }

    /**
     * @param  \Closure(Printer): void  $build
     * @return array{ok: bool, error: ?string}
     */
    protected function send(Team $team, \Closure $build, ?PrintConnector $connector): array
    {
        $config = $this->config($team);

        if ($connector === null && (! $config['enabled'] || $config['host'] === null)) {
            return ['ok' => false, 'error' => 'No thermal printer is configured for this tenant (Print templates → printer settings).'];
        }

        $printer = null;

        try {
            $connector ??= new NetworkPrintConnector($config['host'], $config['port'], 5);
            $printer = new Printer($connector);
            $build($printer);
            $printer->close();

            return ['ok' => true, 'error' => null];
        } catch (Throwable $e) {
            try {
                $printer?->close();
            } catch (Throwable) {
                // best effort
            }

            return ['ok' => false, 'error' => 'Thermal printer unreachable at '.($config['host'] ?? 'not set').':'.$config['port'].' — '.$e->getMessage()];
        }
    }

    /**
     * Print the tenant logo as a raster image when available.
     * escpos-php raster input is PNG-only, so JPEG/WebP logos are
     * skipped here (they still appear in browser/PDF printing).
     * Failures are silent — the tenant name text always prints.
     *
     * @param  array<string, mixed>  $layout
     */
    protected function printLogo(Printer $printer, Team $team, array $layout): void
    {
        if (! ($layout['show_logo'] ?? true) || ! $team->logo_path) {
            return;
        }

        if (strtolower(pathinfo($team->logo_path, PATHINFO_EXTENSION)) !== 'png') {
            return;
        }

        $disk = Storage::disk('local');

        if (! $disk->exists($team->logo_path)) {
            return;
        }

        try {
            if (! function_exists('imagecreatefrompng')) {
                return;
            }

            $image = @imagecreatefrompng($disk->path($team->logo_path));
            if ($image === false) {
                return;
            }

            $maxWidth = $this->config($team)['paper'] === 58 ? 384 : 576;
            $width = imagesx($image);
            $height = imagesy($image);

            if ($width > $maxWidth) {
                $newHeight = max(1, (int) round($height * $maxWidth / $width));
                $resized = imagecreatetruecolor($maxWidth, $newHeight);
                imagecopyresampled($resized, $image, 0, 0, 0, 0, $maxWidth, $newHeight, $width, $height);
                imagedestroy($image);
                $image = $resized;
            }

            $tmp = tempnam(sys_get_temp_dir(), 'aldidswifi-logo-');
            if ($tmp === false) {
                imagedestroy($image);

                return;
            }
            $tmp .= '.png';
            imagepng($image, $tmp);
            imagedestroy($image);

            try {
                $printer->bitImage(EscposImage::load($tmp));
                $printer->feed(1);
            } finally {
                @unlink($tmp);
            }
        } catch (Throwable) {
            // Logo is decorative; the printed name/text carries on.
        }
    }

    /**
     * @param  array<string, mixed>  $layout
     */
    protected function voucherCard(Printer $printer, Team $team, Voucher $voucher, array $layout, string $hotspotBase, string $ssid, string $portalUrl): void
    {
        $plan = $voucher->plan;
        $showQr = (bool) ($layout['show_qr'] ?? true);

        $printer->setJustification(Printer::JUSTIFY_CENTER);

        $this->printLogo($printer, $team, $layout);

        if ($layout['show_tenant_name'] ?? true) {
            $printer->setEmphasis(true);
            $printer->text($this->ascii($team->name)."\n");
            $printer->setEmphasis(false);
        }

        $planParts = [];
        if (($layout['show_plan_name'] ?? true) && $plan->name) {
            $planParts[] = $plan->name;
        }
        if (($layout['show_price'] ?? true) && $plan->price) {
            $planParts[] = $team->currency.' '.number_format((float) $plan->price, 2);
        }
        if ($planParts !== []) {
            $printer->text($this->ascii(implode(' · ', $planParts))."\n");
        }

        if (($layout['show_ssid'] ?? false) && $ssid !== '') {
            $printer->text('Wi-Fi: '.$this->ascii($ssid)."\n");
        }

        $details = [];
        if (($layout['show_duration'] ?? true) && $plan->duration_minutes) {
            $details[] = $plan->duration_minutes.' min';
        }
        if (($layout['show_data_limit'] ?? true) && $plan->data_limit_bytes) {
            $details[] = round($plan->data_limit_bytes / 1048576).' MB';
        }
        if (($layout['show_validity'] ?? true) && $plan->validity_days) {
            $details[] = 'valid '.$plan->validity_days.'d';
        }
        if (($layout['show_rate_limit'] ?? false) && $plan->rate_limit) {
            $details[] = $plan->rate_limit;
        }
        if (($layout['show_expiry'] ?? false) && $voucher->expires_at) {
            $details[] = 'expires '.$voucher->expires_at->format('Y-m-d');
        }
        if ($layout['show_serial'] ?? false) {
            $details[] = 'Batch #'.($voucher->batch_id ?? '—').' · Serial #'.$voucher->id;
        }
        if ($details !== []) {
            $printer->text($this->ascii(implode(' · ', $details))."\n");
        }

        $printQr = function () use ($printer, $voucher, $layout, $hotspotBase, $ssid, $portalUrl, $showQr) {
            if (! $showQr) {
                return;
            }
            $mode = QrMode::tryFrom((string) ($layout['qr_mode'] ?? '')) ?? QrMode::AutoLogin;
            $ec = match ((string) ($layout['qr_error_correction'] ?? 'M')) {
                'L' => Printer::QR_ECLEVEL_L,
                'Q' => Printer::QR_ECLEVEL_Q,
                'H' => Printer::QR_ECLEVEL_H,
                default => Printer::QR_ECLEVEL_M,
            };
            $size = match ((string) ($layout['qr_size'] ?? 'medium')) {
                'small' => 3,
                'large' => 6,
                default => 4,
            };
            $printer->qrCode($this->payloads->build($mode, $voucher, $hotspotBase, $ssid, $portalUrl), $ec, $size);
            $printer->feed(1);
        };

        if (($layout['qr_placement'] ?? 'top') !== 'bottom') {
            $printQr();
        }

        if ($layout['show_code'] ?? true) {
            $printer->setEmphasis(true);
            $printer->setTextSize(2, 2);
            $printer->text($voucher->code."\n");
            $printer->setTextSize(1, 1);
            $printer->setEmphasis(false);
        }

        if (($layout['show_password'] ?? true) && $voucher->password) {
            $printer->text('PIN: '.$voucher->password."\n");
        }

        if (($layout['qr_placement'] ?? 'top') === 'bottom') {
            $printQr();
        }

        $printer->setJustification(Printer::JUSTIFY_LEFT);
        if (($layout['show_support_phone'] ?? true) && $phone = $team->setting('support_phone')) {
            $printer->text($this->ascii('Support: '.$phone)."\n");
        }
        $printer->feed(1);
    }

    protected function line(string $label, string $value, int $width): string
    {
        $label = $this->ascii($label);
        $value = $this->ascii($value);
        $gap = max(1, $width - mb_strlen($label) - mb_strlen($value));

        return mb_substr($label, 0, max(0, $width - mb_strlen($value) - 1))
            .str_repeat(' ', $gap)
            .$value;
    }

    protected function ascii(string $value): string
    {
        $converted = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $value);

        return $converted === false ? preg_replace('/[^\x20-\x7E]/', '', $value) ?? '' : $converted;
    }

    protected function statusLabel(string $status): string
    {
        return match ($status) {
            'paid' => 'PAID',
            'partial' => 'AWAITING CONFIRMATION',
            default => strtoupper(str_replace('_', ' ', $status)),
        };
    }

    protected static function paymentLabel(string $method): string
    {
        return match ($method) {
            'cash' => 'Cash',
            'bank_transfer' => 'Bank transfer',
            'pos_terminal' => 'POS terminal',
            'other' => 'Other',
            'wallet' => 'Reseller wallet',
            'paystack' => 'Paystack',
            'flutterwave' => 'Flutterwave',
            default => ucwords(str_replace('_', ' ', $method)),
        };
    }
}
