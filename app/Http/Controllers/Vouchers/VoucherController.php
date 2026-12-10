<?php

namespace App\Http\Controllers\Vouchers;

use App\Enums\PrintTemplateType;
use App\Enums\TeamPermission;
use App\Enums\VoucherStatus;
use App\Http\Controllers\Controller;
use App\Jobs\GeneratePrintPdfJob;
use App\Models\Plan;
use App\Models\PrintJob;
use App\Models\PrintPdfJob;
use App\Models\PrintTemplate;
use App\Models\Router;
use App\Models\Team;
use App\Models\Voucher;
use App\Services\RouterProvisioner;
use App\Services\ThermalPrinterService;
use App\Services\VoucherService;
use App\Support\ActivityLogger;
use App\Support\QrCodeService;
use App\Support\QrPayloadBuilder;
use App\Support\VoucherPrintCards;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

class VoucherController extends Controller
{
    public function index(Request $request, VoucherService $service): Response
    {
        $team = $this->routeTeam($request);

        $search = $request->query('q');

        $vouchers = Voucher::query()
            ->where('team_id', $team->id)
            ->with('plan')
            ->when(is_string($search) && $search !== '', function ($query) use ($search) {
                $query->where(function ($sub) use ($search) {
                    $sub->where('code', 'like', '%'.$search.'%')
                        ->orWhere('mac_address', 'like', '%'.$search.'%');
                });
            })
            ->when($request->query('status'), fn ($query, $status) => $query->where('status', $status))
            ->when($request->query('plan_id'), fn ($query, $planId) => $query->where('plan_id', $planId))
            ->latest('id')
            ->paginate(50)
            ->withQueryString();

        return Inertia::render('vouchers/index', [
            'vouchers' => $vouchers,
            'plans' => Plan::query()->where('team_id', $team->id)->orderBy('name')->get(['id', 'name']),
            'inventory' => $service->inventoryCounts(),
            'canGenerate' => $request->user()->hasTeamPermission($team, TeamPermission::VouchersGenerate),
            'canPrint' => $request->user()->hasTeamPermission($team, TeamPermission::VouchersPrint),
            'canExtend' => $request->user()->hasTeamPermission($team, TeamPermission::VouchersGenerate),
            'canDisable' => $request->user()->hasTeamPermission($team, TeamPermission::VouchersDisable),
            'escposEnabled' => app(ThermalPrinterService::class)->config($team)['enabled'],
            'printTemplates' => PrintTemplate::query()
                ->where('team_id', $team->id)
                ->orderByDesc('is_default')->orderBy('name')
                ->get(['id', 'name', 'type', 'is_default'])
                ->map(fn (PrintTemplate $t) => [
                    'id' => $t->id,
                    'name' => $t->name,
                    'type' => $t->type->value,
                    'isDefault' => $t->is_default,
                ])->values(),
            'pdfJobs' => PrintPdfJob::query()
                ->where('team_id', $team->id)
                ->latest('id')
                ->limit(5)
                ->get()
                ->map(fn (PrintPdfJob $job) => $this->pdfJobData($job, $team, $request))
                ->values(),
            'filters' => $request->only(['q', 'status', 'plan_id']),
        ]);
    }

    public function store(Request $request, VoucherService $service, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::VouchersGenerate);

        $data = $request->validate([
            'plan_id' => ['required', 'integer'],
            'quantity' => ['required', 'integer', 'min:1', 'max:500'],
            'prefix' => ['nullable', 'string', 'max:10'],
            'code_length' => ['nullable', 'integer', 'min:4', 'max:20'],
            'with_password' => ['nullable', 'boolean'],
        ]);

        $plan = Plan::query()->where('team_id', $team->id)->whereKey($data['plan_id'])->firstOrFail();

        $batch = $service->generateBatch(
            $team,
            $plan,
            $request->user(),
            $data['quantity'],
            $data['prefix'] ?? null,
            $data['code_length'] ?? 10,
            (bool) ($data['with_password'] ?? false),
        );

        $activity->log('voucher.batch.generated', $team, $request->user(), $batch, ['quantity' => $data['quantity']]);

        return back()->with('success', "{$data['quantity']} vouchers generated.");
    }

    public function disable(Request $request, Team $current_team, Voucher $voucher, RouterProvisioner $provisioner, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($voucher, $team);
        $this->ensurePermission($request, $team, TeamPermission::VouchersDisable);

        $voucher->update(['status' => VoucherStatus::Disabled]);
        $provisioner->disable($voucher);
        $activity->log('voucher.disabled', $team, $request->user(), $voucher);

        return back()->with('success', 'Voucher disabled.');
    }

    /**
     * Print view (A4 grid / thermal) with server-generated QR SVGs.
     * Selection: ?ids=1,2,3 | ?from&to | ?batch_id= | ?unprinted=1&plan_id=
     * Template: ?template=<id> (defaults to the tenant default template).
     */
    public function print(Request $request, QrCodeService $qrCodes, QrPayloadBuilder $payloads, ActivityLogger $activity): Response
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::VouchersPrint);

        $vouchers = $this->selectVouchers($request, $team);

        [$template, $templateType, $layout, $hotspotBase, $portalUrl, $ssid] = $this->printContext($team, $request);
        $templateId = $template instanceof PrintTemplate ? $template->id : null;

        $this->markPrinted($vouchers, $request, $team, $templateId, $activity);

        return Inertia::render('vouchers/print', [
            'tenant' => [
                'name' => $team->name,
                'currency' => $team->currency,
                'supportPhone' => $team->setting('support_phone'),
                'footer' => $team->setting('receipt_footer'),
                'ssid' => $ssid,
                'logoUrl' => $team->logo_path ? route('teams.logo.show', ['tenant' => $team->slug]) : null,
            ],
            'template' => $template ? [
                'id' => $template->id,
                'name' => $template->name,
                'type' => $template->type->value,
                'isDefault' => $template->is_default,
            ] : null,
            'templateType' => $templateType->value,
            'layout' => $layout,
            'vouchers' => $vouchers->map(fn (Voucher $voucher) => $this->cardData($voucher, $layout, $qrCodes, $payloads, $hotspotBase, (string) $ssid, $portalUrl))->values(),
        ]);
    }

    /**
     * PDF export of the same selection as the print view (A4 sheets
     * for external print shops). Counts as a print (audit + counters).
     */
    public function pdf(Request $request, QrCodeService $qrCodes, QrPayloadBuilder $payloads, ActivityLogger $activity): \Symfony\Component\HttpFoundation\Response
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::VouchersPrint);

        $vouchers = $this->selectVouchers($request, $team);
        [$template, $templateType, $layout, $hotspotBase, $portalUrl, $ssid] = $this->printContext($team, $request);
        $templateId = $template instanceof PrintTemplate ? $template->id : null;

        $this->markPrinted($vouchers, $request, $team, $templateId, $activity, ['format' => 'pdf']);

        return Pdf::loadView('vouchers.pdf', app(VoucherPrintCards::class)->pdfViewData(
            $team,
            $layout,
            $vouchers,
            $hotspotBase,
            (string) $ssid,
            $portalUrl,
        ))->setPaper('a4', 'portrait')
            ->download('vouchers-'.now()->format('Ymd-His').'.pdf');
    }

    /**
     * Queue a large-batch PDF export (chunked part-PDFs zipped with a
     * code manifest). Selection params mirror print/PDF; up to 10,000
     * vouchers. Progress is polled via the status endpoint.
     */
    public function storePdfJob(Request $request, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::VouchersPrint);

        $vouchers = $this->selectVouchers($request, $team, limit: 10001);
        abort_if($vouchers->count() > 10000, 422, 'Large PDF exports support at most 10,000 vouchers per job.');

        [$template] = $this->printContext($team, $request);

        $label = match (true) {
            $request->filled('ids') => 'Selected vouchers',
            $request->filled('from') || $request->filled('to') => 'Range '.$request->integer('from').'–'.$request->integer('to'),
            $request->filled('batch_id') => 'Batch #'.$request->integer('batch_id'),
            default => 'Unprinted vouchers',
        };

        $job = PrintPdfJob::create([
            'team_id' => $team->id,
            'user_id' => $request->user()->id,
            'template_id' => $template?->id,
            'selection_label' => $label,
            'voucher_ids' => $vouchers->pluck('id')->values()->all(),
            'total' => $vouchers->count(),
            'processed' => 0,
            'status' => PrintPdfJob::STATUS_PENDING,
        ]);

        GeneratePrintPdfJob::dispatch($job->id);

        $activity->log('voucher.pdf_job.queued', $team, $request->user(), $job, [
            'count' => $job->total,
            'template_id' => $job->template_id,
            'selection' => $label,
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Large PDF queued for '.$job->total.' voucher(s) — watch progress below.']);

        return back()->with('success', 'Large PDF queued for '.$job->total.' voucher(s).');
    }

    public function pdfJobStatus(Request $request, string $current_team, PrintPdfJob $job): JsonResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($job, $team);
        $this->ensurePermission($request, $team, TeamPermission::VouchersPrint);
        $this->ensureCanDownloadPdfJob($request, $team, $job);

        return response()->json($this->pdfJobData($job, $team, $request));
    }

    public function downloadPdfJob(Request $request, string $current_team, PrintPdfJob $job): \Symfony\Component\HttpFoundation\Response
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($job, $team);
        $this->ensurePermission($request, $team, TeamPermission::VouchersPrint);
        $this->ensureCanDownloadPdfJob($request, $team, $job);

        abort_unless(
            $job->status === PrintPdfJob::STATUS_READY && $job->file_path && Storage::disk('local')->exists($job->file_path),
            404,
            'This PDF export is not ready yet.'
        );

        return Storage::disk('local')->download($job->file_path, 'vouchers-export-'.$job->id.'.zip');
    }

    protected function ensureCanDownloadPdfJob(Request $request, Team $team, PrintPdfJob $job): void
    {
        $user = $request->user();
        abort_unless(
            $job->user_id === $user->id || $user->hasTeamPermission($team, TeamPermission::SettingsManage),
            403
        );
    }

    /**
     * @return array<string, mixed>
     */
    protected function pdfJobData(PrintPdfJob $job, Team $team, Request $request): array
    {
        $user = $request->user();

        return [
            'id' => $job->id,
            'label' => $job->selection_label,
            'status' => $job->status,
            'processed' => $job->processed,
            'total' => $job->total,
            'error' => $job->error,
            'createdAt' => $job->created_at?->toISOString(),
            'canDownload' => $job->status === PrintPdfJob::STATUS_READY
                && ($job->user_id === $user->id || $user->hasTeamPermission($team, TeamPermission::SettingsManage)),
            'downloadUrl' => $job->status === PrintPdfJob::STATUS_READY
                ? '/'.$team->slug.'/vouchers/pdf-jobs/'.$job->id.'/download'
                : null,
        ];
    }

    /**
     * Send the selected voucher cards straight to the tenant's
     * ESC/POS thermal printer. Vouchers are marked printed only
     * after the printer accepted the job.
     */
    public function escPosPrint(Request $request, ThermalPrinterService $thermal, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::VouchersPrint);

        $vouchers = $this->selectVouchers($request, $team);
        [$template, $templateType, $layout, $hotspotBase, $portalUrl, $ssid] = $this->printContext($team, $request);

        $result = $thermal->printVouchers($team, $vouchers, $layout, $hotspotBase, (string) $ssid, $portalUrl);

        if (! $result['ok']) {
            return back()->withErrors(['escpos' => $result['error'] ?? 'Thermal printing failed.']);
        }

        $this->markPrinted($vouchers, $request, $team, $template?->id, $activity, ['format' => 'escpos']);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Sent '.$vouchers->count().' voucher(s) to the thermal printer.']);

        return back()->with('success', 'Sent '.$vouchers->count().' voucher(s) to the thermal printer.');
    }

    /**
     * Extend a voucher by N days (or to an explicit expiry date) and
     * push the extra time onto the router user's limit-uptime.
     */
    public function extend(Request $request, string $current_team, Voucher $voucher, RouterProvisioner $provisioner, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($voucher, $team);
        $this->ensurePermission($request, $team, TeamPermission::VouchersGenerate);

        $data = $request->validate([
            'days' => ['nullable', 'integer', 'min:1', 'max:365', 'required_without:expires_at'],
            'expires_at' => ['nullable', 'date'],
        ]);

        $base = $voucher->expires_at !== null && $voucher->expires_at->isFuture()
            ? $voucher->expires_at
            : now();

        $newExpiry = ! empty($data['expires_at'])
            ? Carbon::parse($data['expires_at'])
            : $base->copy()->addDays((int) $data['days']);

        $addedMinutes = max(0, (int) $base->diffInMinutes($newExpiry));

        $status = $voucher->status === VoucherStatus::Expired
            ? ($voucher->activated_at ? VoucherStatus::Sold : VoucherStatus::Unused)
            : $voucher->status;

        $voucher->update([
            'expires_at' => $newExpiry,
            'status' => $status,
        ]);

        $synced = $addedMinutes > 0 && $provisioner->extendOnRouter($voucher->fresh(), $addedMinutes);

        $activity->log('voucher.extended', $team, $request->user(), $voucher, [
            'days' => $data['days'] ?? null,
            'expires_at' => $newExpiry->toDateTimeString(),
            'router_synced' => $synced,
        ]);

        return back()->with('success', 'Voucher '.$voucher->code.' extended to '.$newExpiry->format('Y-m-d').($synced ? '.' : ' (router sync pending — will apply on next provisioning).'));
    }

    /**
     * Delete an unused/expired/disabled voucher (never a sold/active
     * one referenced by a sale). Router users are removed first.
     */
    public function destroy(Request $request, string $current_team, Voucher $voucher, RouterProvisioner $provisioner, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($voucher, $team);
        $this->ensurePermission($request, $team, TeamPermission::VouchersDisable);

        // Any voucher may be deleted, used or not: router accounts
        // are removed first (best-effort, queued retry if the router
        // is unreachable), and sale_items.voucher_id nulls on delete
        // (FK nullOnDelete) so the sale ledger row stays intact.
        $hadSale = $voucher->saleItems()->exists();
        $meta = [
            'code' => $voucher->code,
            'status' => $voucher->status->value,
            'had_sale' => $hadSale,
        ];

        $provisioner->disable($voucher);
        $voucher->delete();

        $activity->log('voucher.deleted', $team, $request->user(), null, $meta);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Voucher deleted.']);

        return back()->with('success', 'Voucher deleted.');
    }

    /**
     * Voucher selection for print/PDF: ids | range (from&to) | batch | unprinted.
     *
     * @return Collection<int, Voucher>
     */
    protected function selectVouchers(Request $request, Team $team, int $limit = 500): Collection
    {
        $query = Voucher::query()->where('team_id', $team->id)->with('plan');

        if ($request->filled('ids')) {
            $query->whereIn('id', array_map('intval', explode(',', (string) $request->input('ids'))));
        } elseif ($request->filled('from') || $request->filled('to')) {
            $from = $request->integer('from');
            $to = $request->integer('to');
            abort_if($from <= 0 || $to < $from, 422, 'Print range requires a valid From <= To voucher ID range.');
            $query->whereBetween('id', [$from, $to]);
        } elseif ($request->filled('batch_id')) {
            $query->where('batch_id', $request->integer('batch_id'));
        } elseif ($request->boolean('unprinted')) {
            $query->whereNull('printed_at')
                ->when($request->filled('plan_id'), fn ($q) => $q->where('plan_id', $request->integer('plan_id')));
        }

        $vouchers = $query->orderBy('id')->limit($limit)->get();
        abort_if($vouchers->isEmpty(), 404, 'No vouchers selected for printing.');

        return $vouchers;
    }

    /**
     * @return array{0: ?PrintTemplate, 1: PrintTemplateType, 2: array<string, mixed>, 3: string, 4: string, 5: mixed}
     */
    protected function printContext(Team $team, ?Request $request = null): array
    {
        $templateId = $request?->integer('template') ?? 0;
        $context = app(VoucherPrintCards::class)->context($team, $templateId > 0 ? $templateId : null);

        return [$context['template'], $context['templateType'], $context['layout'], $context['hotspotBase'], $context['portalUrl'], $context['ssid']];
    }

    /**
     * One voucher card's data for print/PDF rendering.
     *
     * @param  array<string, mixed>  $layout
     * @return array<string, mixed>
     */
    protected function cardData(Voucher $voucher, array $layout, QrCodeService $qrCodes, QrPayloadBuilder $payloads, string $hotspotBase, string $ssid, string $portalUrl, bool $forPdf = false): array
    {
        return app(VoucherPrintCards::class)->card($voucher, $layout, $hotspotBase, $ssid, $portalUrl, $forPdf);
    }

    /**
     * @param  array<string, mixed>  $layout
     */
    protected function qrSvg(Voucher $voucher, array $layout, QrCodeService $qrCodes, QrPayloadBuilder $payloads, string $hotspotBase, string $ssid, string $portalUrl): string
    {
        return app(VoucherPrintCards::class)->qrSvg($voucher, $layout, $hotspotBase, $ssid, $portalUrl);
    }

    /**
     * @param  Collection<int, Voucher>  $vouchers
     * @param  array<string, mixed>  $meta
     */
    protected function markPrinted($vouchers, Request $request, Team $team, ?int $templateId, ActivityLogger $activity, array $meta = []): void
    {
        DB::transaction(function () use ($vouchers, $request, $team, $templateId) {
            foreach ($vouchers as $voucher) {
                $voucher->printed_at = now();
                $voucher->print_count = $voucher->print_count + 1;
                $voucher->save();
            }

            PrintJob::create([
                'team_id' => $team->id,
                'batch_id' => $vouchers->first()->batch_id,
                'template_id' => $templateId,
                'user_id' => $request->user()->id,
                'voucher_count' => $vouchers->count(),
                'printed_at' => now(),
            ]);
        });

        $activity->log('voucher.printed', $team, $request->user(), null, array_merge(['count' => $vouchers->count()], $meta));
    }
}
