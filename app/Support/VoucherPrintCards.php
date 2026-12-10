<?php

namespace App\Support;

use App\Enums\PrintTemplateType;
use App\Enums\QrMode;
use App\Models\PrintTemplate;
use App\Models\Router;
use App\Models\Team;
use App\Models\Voucher;
use BaconQrCode\Common\ErrorCorrectionLevel;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Storage;

/**
 * Shared voucher-card data for the print view, the synchronous PDF,
 * the sale receipt combo, and queued large-batch PDFs. Resolves the
 * effective template/layout and builds per-card QR data.
 */
class VoucherPrintCards
{
    public function __construct(
        protected QrCodeService $qrCodes,
        protected QrPayloadBuilder $payloads,
    ) {}

    /**
     * @return array{template: ?PrintTemplate, templateType: PrintTemplateType, layout: array<string, mixed>, hotspotBase: string, portalUrl: string, ssid: string}
     */
    public function context(Team $team, ?int $templateId = null): array
    {
        $router = Router::query()->where('team_id', $team->id)->first();
        $hotspotBase = $router?->hotspot_dns_name
            ? 'http://'.$router->hotspot_dns_name
            : rtrim(config('app.url'), '/');
        $portalUrl = rtrim(config('app.url'), '/').'/p/'.$team->slug;
        $ssid = (string) $team->setting('ssid', $team->name);

        $template = $templateId
            ? PrintTemplate::query()->where('team_id', $team->id)->whereKey($templateId)->firstOrFail()
            : PrintTemplate::query()
                ->where('team_id', $team->id)
                ->where('is_default', true)
                ->first();

        return [
            'template' => $template,
            'templateType' => $template ? $template->type : PrintTemplateType::A4Grid,
            'layout' => PrintTemplateLayout::normalize($template?->layout),
            'hotspotBase' => $hotspotBase,
            'portalUrl' => $portalUrl,
            'ssid' => $ssid,
        ];
    }

    /**
     * One voucher card's data for print/PDF rendering.
     *
     * @param  array<string, mixed>  $layout
     * @return array<string, mixed>
     */
    public function card(Voucher $voucher, array $layout, string $hotspotBase, string $ssid, string $portalUrl, bool $forPdf = false): array
    {
        $data = [
            'id' => $voucher->id,
            'batchId' => $voucher->batch_id,
            'code' => $voucher->code,
            'password' => $voucher->password,
            'isReprint' => $voucher->print_count > 1,
            'planName' => $voucher->plan->name,
            'price' => $voucher->plan->price,
            'durationMinutes' => $voucher->plan->duration_minutes,
            'dataLimitBytes' => $voucher->plan->data_limit_bytes,
            'validityDays' => $voucher->plan->validity_days,
            'rateLimit' => $voucher->plan->rate_limit,
            'expiresAt' => $voucher->expires_at?->toDateTimeString(),
        ];

        if (! $forPdf) {
            $data['qrSvg'] = $this->qrSvg($voucher, $layout, $hotspotBase, $ssid, $portalUrl);
        }

        return $data;
    }

    /**
     * @param  array<string, mixed>  $layout
     */
    public function qrSvg(Voucher $voucher, array $layout, string $hotspotBase, string $ssid, string $portalUrl): string
    {
        $mode = QrMode::tryFrom((string) ($layout['qr_mode'] ?? '')) ?? QrMode::AutoLogin;

        $level = match ((string) ($layout['qr_error_correction'] ?? 'M')) {
            'L' => ErrorCorrectionLevel::L(),
            'Q' => ErrorCorrectionLevel::Q(),
            'H' => ErrorCorrectionLevel::H(),
            default => ErrorCorrectionLevel::M(),
        };

        return $this->qrCodes->svg(
            $this->payloads->build($mode, $voucher, $hotspotBase, $ssid, $portalUrl),
            PrintTemplateLayout::qrSize((string) ($layout['qr_size'] ?? 'medium')),
            $level,
        );
    }

    /**
     * Embedded logo for DomPDF (remote images are not fetched).
     */
    public function logoDataUri(Team $team): ?string
    {
        if (! $team->logo_path || ! Storage::disk('local')->exists($team->logo_path)) {
            return null;
        }

        $contents = Storage::disk('local')->get($team->logo_path);
        if ($contents === null || $contents === '') {
            return null;
        }

        $mime = match (strtolower(pathinfo($team->logo_path, PATHINFO_EXTENSION))) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            default => 'image/jpeg',
        };

        return 'data:'.$mime.';base64,'.base64_encode($contents);
    }

    /**
     * View data for the vouchers.pdf blade for one chunk of cards.
     *
     * @param  array<string, mixed>  $layout
     * @param  Collection<int, Voucher>  $vouchers
     * @return array<string, mixed>
     */
    public function pdfViewData(Team $team, array $layout, Collection $vouchers, string $hotspotBase, string $ssid, string $portalUrl): array
    {
        $perPage = (int) $layout['per_page'];
        $columns = $perPage >= 24 ? 4 : ($perPage >= 12 ? 3 : ($perPage >= 8 ? 2 : 1));

        return [
            'tenant' => [
                'name' => $team->name,
                'currency' => $team->currency,
                'supportPhone' => $team->setting('support_phone'),
                'footer' => $team->setting('receipt_footer'),
                'ssid' => $ssid,
                'logoUrl' => $team->logo_path ? route('teams.logo.show', ['tenant' => $team->slug]) : null,
                'logoDataUri' => $this->logoDataUri($team),
            ],
            'layout' => $layout,
            'footerText' => $layout['footer_text'] !== '' ? $layout['footer_text'] : $team->setting('receipt_footer'),
            'qrSizePx' => PrintTemplateLayout::qrSize((string) $layout['qr_size']),
            'fontFamily' => match ((string) $layout['font_family']) {
                'serif' => 'DejaVu Serif',
                'mono' => 'DejaVu Sans Mono',
                default => 'DejaVu Sans',
            },
            'columns' => max(1, $columns),
            'vouchers' => $vouchers->map(fn (Voucher $voucher) => array_merge(
                $this->card($voucher, $layout, $hotspotBase, $ssid, $portalUrl, forPdf: true),
                ['qrDataUri' => 'data:image/svg+xml;base64,'.base64_encode($this->qrSvg($voucher, $layout, $hotspotBase, $ssid, $portalUrl))]
            ))->values()->all(),
        ];
    }
}
