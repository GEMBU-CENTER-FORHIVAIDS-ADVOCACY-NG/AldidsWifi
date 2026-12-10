<?php

namespace App\Http\Controllers\Reports;

use App\Enums\TeamPermission;
use App\Enums\VoucherStatus;
use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Models\Reseller;
use App\Models\Sale;
use App\Models\Team;
use App\Models\User;
use App\Models\Voucher;
use App\Services\SalesReportService;
use App\Support\ActivityLogger;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\CarbonInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as HttpResponse;
use Illuminate\Support\Carbon;
use Inertia\Inertia;
use Inertia\Response;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
    public function index(Request $request, SalesReportService $reports): Response
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::ReportsView);

        [$from, $to] = $this->range($request);
        $filters = $this->filters($request);

        return Inertia::render('reports/index', [
            'summary' => $reports->summary($team, $from, $to, $filters),
            'byMethod' => $reports->byMethod($team, $from, $to, $filters),
            'byPlan' => $reports->byPlan($team, $from, $to, $filters),
            'byCashier' => $reports->byCashier($team, $from, $to, $filters),
            'voided' => $reports->voidedSales($team, $from, $to, $filters),
            'shifts' => $reports->shiftReconciliation($team, $from, $to),
            'customers' => $reports->topCustomers($team, $from, $to),
            'usage' => $reports->usageTop($team),
            'tax' => $reports->taxByMonth($team, $from, $to),
            'profit' => $reports->profit($team, $from, $to, $filters)['rows'],
            'voucherInventory' => Voucher::query()->where('team_id', $team->id)
                ->selectRaw('status, COUNT(*) as cnt')->groupBy('status')
                ->pluck('cnt', 'status'),
            'plans' => Plan::query()->where('team_id', $team->id)->orderBy('name')->get(['id', 'name']),
            'cashiers' => User::query()
                ->whereIn('id', Sale::query()->where('team_id', $team->id)->whereNotNull('cashier_id')->distinct()->pluck('cashier_id'))
                ->orderBy('name')->get(['id', 'name']),
            'resellers' => Reseller::query()->where('team_id', $team->id)->orderBy('name')->get(['id', 'name']),
            'presets' => array_values(array_filter((array) $team->setting('report_presets', []), 'is_array')),
            'currency' => $team->currency,
            'filters' => $request->only(['range', 'from', 'to', 'channel', 'method', 'plan_id', 'cashier_id', 'reseller_id', 'status']),
            'canExport' => $request->user()->hasTeamPermission($team, TeamPermission::ReportsExport),
            'reportEmail' => [
                'enabled' => (bool) $team->setting('report_email_enabled', false),
                'recipients' => (string) $team->setting('report_email_recipients', ''),
            ],
            'canManageEmailReports' => $request->user()->hasTeamPermission($team, TeamPermission::SettingsManage),
        ]);
    }

    /**
     * Save the current report filters as a named preset on the tenant
     * (team settings.report_presets, max 20; same name replaces).
     */
    public function storePreset(Request $request): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::ReportsView);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'filters' => ['required', 'array'],
        ]);

        $allowed = ['range', 'from', 'to', 'channel', 'method', 'plan_id', 'cashier_id', 'reseller_id', 'status'];
        $filters = array_filter(
            array_intersect_key($data['filters'], array_flip($allowed)),
            fn ($v) => $v !== '' && $v !== null,
        );

        $presets = array_values(array_filter(
            (array) $team->setting('report_presets', []),
            fn ($p) => is_array($p) && ($p['name'] ?? null) !== $data['name'],
        ));
        $presets[] = ['name' => $data['name'], 'filters' => $filters];
        $presets = array_slice($presets, -20);

        $team->update(['settings' => array_merge($team->settings ?? [], ['report_presets' => $presets])]);

        app(ActivityLogger::class)->log('report.preset_saved', $team, $request->user(), null, ['name' => $data['name']]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Report preset “'.$data['name'].'” saved.']);

        return back()->with('success', 'Report preset saved.');
    }

    public function destroyPreset(Request $request, string $current_team, string $name): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::ReportsView);

        $presets = array_values(array_filter(
            (array) $team->setting('report_presets', []),
            fn ($p) => is_array($p) && ($p['name'] ?? null) !== urldecode($name),
        ));

        $team->update(['settings' => array_merge($team->settings ?? [], ['report_presets' => $presets])]);

        return back()->with('success', 'Report preset deleted.');
    }

    /**
     * Scheduled daily summary email settings (team settings).
     */
    public function emailSettings(Request $request): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::SettingsManage);

        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'recipients' => ['nullable', 'string', 'max:1000'],
        ]);

        $recipients = collect(explode(',', (string) ($data['recipients'] ?? '')))
            ->map(fn ($email) => trim($email))
            ->filter(fn ($email) => $email !== '')
            ->values();

        foreach ($recipients as $email) {
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
                return back()->withErrors(['recipients' => "“{$email}” is not a valid email address."]);
            }
        }

        $team->update(['settings' => array_merge($team->settings ?? [], [
            'report_email_enabled' => (bool) ($data['enabled'] ?? false),
            'report_email_recipients' => $recipients->implode(', '),
        ])]);

        app(ActivityLogger::class)->log('report.email_settings_updated', $team, $request->user(), null, [
            'enabled' => (bool) ($data['enabled'] ?? false),
            'recipient_count' => $recipients->count(),
        ]);

        Inertia::flash('toast', ['type' => 'success', 'message' => 'Scheduled email report settings saved.']);

        return back()->with('success', 'Scheduled email report settings saved.');
    }

    public function export(Request $request): StreamedResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::ReportsExport);

        [$from, $to] = $this->range($request);
        $filters = $this->filters($request);

        $query = Sale::query()->where('team_id', $team->id)->with(['items.plan', 'payments'])
            ->when($from, fn ($q) => $q->where('created_at', '>=', $from->startOfDay()))
            ->when($to, fn ($q) => $q->where('created_at', '<=', $to->endOfDay()))
            ->when($filters['channel'] ?? null, fn ($q, $v) => $q->where('channel', $v))
            ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
            ->when($filters['cashier_id'] ?? null, fn ($q, $v) => $q->where('cashier_id', $v))
            ->when($filters['reseller_id'] ?? null, fn ($q, $v) => $q->where('reseller_id', $v))
            ->when($filters['plan_id'] ?? null, fn ($q, $v) => $q->whereHas('items', fn ($i) => $i->where('plan_id', $v)))
            ->when($filters['method'] ?? null, fn ($q, $v) => $q->whereHas('payments', fn ($p) => $p->where('method', $v)))
            ->latest('id');

        return response()->streamDownload(function () use ($query) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, ['receipt_no', 'date', 'channel', 'status', 'plan', 'qty', 'total', 'discount', 'tax', 'methods', 'fees', 'cashier_id']);
            $query->chunk(500, function ($sales) use ($out) {
                foreach ($sales as $sale) {
                    fputcsv($out, [
                        $sale->receipt_no,
                        $sale->created_at?->toDateTimeString(),
                        $sale->channel->value,
                        $sale->status->value,
                        $sale->items->map(fn ($item) => $item->plan?->name)->filter()->implode('; '),
                        $sale->items->sum('qty'),
                        $sale->total,
                        $sale->discount,
                        $sale->tax,
                        $sale->payments->pluck('method')->map(fn ($m) => $m->value)->implode(';'),
                        $sale->payments->sum('fee'),
                        $sale->cashier_id,
                    ]);
                }
            });
            fclose($out);
        }, 'sales-report-'.now()->format('Ymd-His').'.csv', [
            'Content-Type' => 'text/csv',
        ]);
    }

    /**
     * Per-report export: GET reports/{report}/export?format=csv|pdf
     * Reports: summary, by-method, by-plan, by-cashier, voucher-inventory, sales.
     */
    public function exportReport(Request $request, string $current_team, string $report, SalesReportService $reports): StreamedResponse|HttpResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::ReportsExport);

        abort_unless(in_array($report, ['summary', 'by-method', 'by-plan', 'by-cashier', 'voucher-inventory', 'voided', 'shifts', 'customers', 'usage', 'tax', 'profit', 'audit', 'sales'], true), 404);

        $format = $request->query('format', 'csv');
        abort_unless(in_array($format, ['csv', 'pdf', 'xlsx'], true), 422, 'Format must be csv, pdf or xlsx.');

        [$from, $to] = $this->range($request);
        $data = $this->buildReport($report, $team, $from, $to, $this->filters($request), $reports);
        $filename = $report.'-'.now()->format('Ymd-His');

        if ($format === 'xlsx') {
            return $this->xlsxDownload($data['title'], $data['headers'], $data['rows'], $filename.'.xlsx');
        }

        if ($format === 'pdf') {
            return Pdf::loadView('reports.pdf', [
                'title' => $data['title'],
                'subtitle' => $this->subtitle($team, $from, $to),
                'headers' => $data['headers'],
                'rows' => $data['rows'],
                'generatedAt' => now()->toDateTimeString(),
            ])->setPaper('a4', $report === 'sales' ? 'landscape' : 'portrait')
                ->download($filename.'.pdf');
        }

        return response()->streamDownload(function () use ($data) {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }
            fputcsv($out, $data['headers']);
            foreach ($data['rows'] as $row) {
                fputcsv($out, $row);
            }
            fclose($out);
        }, $filename.'.csv', ['Content-Type' => 'text/csv']);
    }

    /**
     * Direct-print view for one report (browser print / thermal-safe A4).
     */
    public function printReport(Request $request, string $current_team, string $report, SalesReportService $reports): Response
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::ReportsView);

        abort_unless(in_array($report, ['summary', 'by-method', 'by-plan', 'by-cashier', 'voucher-inventory', 'voided', 'shifts', 'customers', 'usage', 'tax', 'profit', 'audit', 'sales'], true), 404);

        [$from, $to] = $this->range($request);
        $data = $this->buildReport($report, $team, $from, $to, $this->filters($request), $reports);

        return Inertia::render('reports/print', [
            'title' => $data['title'],
            'subtitle' => $this->subtitle($team, $from, $to),
            'headers' => $data['headers'],
            'rows' => $data['rows'],
            'currency' => $team->currency,
            'generatedAt' => now()->toDateTimeString(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array{title: string, headers: array<int, string>, rows: array<int, array<int, string>>}
     */
    protected function buildReport(string $report, Team $team, ?CarbonInterface $from, ?CarbonInterface $to, array $filters, SalesReportService $reports): array
    {
        $currency = $team->currency;

        return match ($report) {
            'summary' => [
                'title' => 'Sales summary',
                'headers' => ['Metric', 'Value'],
                'rows' => collect($reports->summary($team, $from, $to, $filters))
                    ->map(fn ($value, $key) => [
                        ucfirst(str_replace('_', ' ', $key)),
                        is_numeric($value) ? $currency.' '.number_format((float) $value, 2) : (string) $value,
                    ])
                    ->values()
                    ->all(),
            ],
            'by-method' => [
                'title' => 'Sales by payment method',
                'headers' => ['Method', "Amount ({$currency})", "Fees ({$currency})", "Net ({$currency})", 'Count'],
                'rows' => collect($reports->byMethod($team, $from, $to, $filters))
                    ->map(fn ($r) => [$r['method'], $r['amount'], $r['fee'], $r['net'], (string) $r['count']])
                    ->all(),
            ],
            'by-plan' => [
                'title' => 'Sales by plan',
                'headers' => ['Plan', 'Qty sold', "Revenue ({$currency})"],
                'rows' => collect($reports->byPlan($team, $from, $to, $filters))
                    ->map(fn ($r) => [$r['plan_name'] ?? '—', (string) $r['qty'], $r['revenue']])
                    ->all(),
            ],
            'by-cashier' => [
                'title' => 'Sales by cashier',
                'headers' => ['Cashier', 'Sales count', "Total ({$currency})"],
                'rows' => collect($reports->byCashier($team, $from, $to, $filters))
                    ->map(fn ($r) => [$r['cashier_name'] ?? 'Online / system', (string) $r['count'], $r['total']])
                    ->all(),
            ],
            'voucher-inventory' => [
                'title' => 'Voucher inventory',
                'headers' => ['Status', 'Count'],
                'rows' => collect(VoucherStatus::cases())
                    ->map(fn ($s) => [
                        $s->value,
                        (string) Voucher::query()->where('team_id', $team->id)->where('status', $s->value)->count(),
                    ])
                    ->all(),
            ],
            'voided' => [
                'title' => 'Voided / refunded sales',
                'headers' => ['Receipt', 'Date', 'Status', "Total ({$currency})", "Discount ({$currency})", 'Voided by', 'Voided at', 'Reason'],
                'rows' => collect($reports->voidedSales($team, $from, $to, $filters))
                    ->map(fn ($r) => [(string) ($r['receipt_no'] ?? ''), (string) ($r['created_at'] ?? ''), (string) $r['status'], (string) $r['total'], (string) $r['discount'], (string) ($r['voided_by'] ?? ''), (string) ($r['voided_at'] ?? ''), (string) ($r['reason'] ?? '')])
                    ->all(),
            ],
            'shifts' => [
                'title' => 'Shift reconciliation',
                'headers' => ['Shift', 'Cashier', 'Opened', 'Closed', "Float ({$currency})", "Expected ({$currency})", "Counted ({$currency})", "Variance ({$currency})", 'Paid sales'],
                'rows' => collect($reports->shiftReconciliation($team, $from, $to))
                    ->map(fn ($r) => [(string) $r['shift'], (string) $r['cashier'], (string) ($r['opened_at'] ?? ''), (string) ($r['closed_at'] ?? ''), (string) $r['opening_float'], (string) $r['expected'], (string) $r['counted'], (string) $r['variance'], (string) $r['sales_count']])
                    ->all(),
            ],
            'customers' => [
                'title' => 'Top customers',
                'headers' => ['Name', 'Phone', 'Purchases', "Spent ({$currency})"],
                'rows' => collect($reports->topCustomers($team, $from, $to))
                    ->map(fn ($r) => [(string) $r['name'], (string) $r['phone'], (string) $r['purchases'], (string) $r['spent']])
                    ->all(),
            ],
            'usage' => [
                'title' => 'Usage analytics (top vouchers by data used)',
                'headers' => ['Code', 'Plan', 'Status', 'Data used', 'Time used', 'MAC'],
                'rows' => collect($reports->usageTop($team))
                    ->map(fn ($r) => [(string) $r['code'], (string) $r['plan'], (string) $r['status'], (string) $r['data_used'], (string) $r['time_used'], (string) $r['mac']])
                    ->all(),
            ],
            'tax' => [
                'title' => 'Tax / VAT by month',
                'headers' => ['Period', 'Sales', "Gross ({$currency})", "Tax ({$currency})", "Net excl. tax ({$currency})"],
                'rows' => collect($reports->taxByMonth($team, $from, $to))
                    ->map(fn ($r) => [(string) $r['period'], (string) $r['count'], (string) $r['gross'], (string) $r['tax'], (string) $r['net_excl_tax']])
                    ->all(),
            ],
            'profit' => [
                'title' => 'Profit (revenue − fees − expenses)',
                'headers' => ['Item', "Amount ({$currency})"],
                'rows' => collect($reports->profit($team, $from, $to, $filters)['rows'])
                    ->map(fn ($r) => [(string) $r['item'], (string) $r['amount']])
                    ->all(),
            ],
            'audit' => [
                'title' => 'Audit / exception log',
                'headers' => ['When', 'Action', 'User', 'Subject', 'Meta'],
                'rows' => collect($reports->auditRecent($team, $from, $to, 500))
                    ->map(fn ($r) => [(string) ($r['at'] ?? ''), (string) $r['action'], (string) $r['user'], (string) $r['subject'], (string) $r['meta']])
                    ->all(),
            ],
            default => [ // sales ledger
                'title' => 'Sales ledger',
                'headers' => ['receipt_no', 'date', 'channel', 'status', 'plan', 'qty', 'total', 'discount', 'tax', 'methods', 'fees', 'cashier_id'],
                'rows' => Sale::query()->where('team_id', $team->id)->with(['items.plan', 'payments'])
                    ->when($from, fn ($q) => $q->where('created_at', '>=', $from->startOfDay()))
                    ->when($to, fn ($q) => $q->where('created_at', '<=', $to->endOfDay()))
                    ->when($filters['channel'] ?? null, fn ($q, $v) => $q->where('channel', $v))
                    ->when($filters['status'] ?? null, fn ($q, $v) => $q->where('status', $v))
                    ->when($filters['cashier_id'] ?? null, fn ($q, $v) => $q->where('cashier_id', $v))
                    ->when($filters['reseller_id'] ?? null, fn ($q, $v) => $q->where('reseller_id', $v))
                    ->when($filters['plan_id'] ?? null, fn ($q, $v) => $q->whereHas('items', fn ($i) => $i->where('plan_id', $v)))
                    ->when($filters['method'] ?? null, fn ($q, $v) => $q->whereHas('payments', fn ($p) => $p->where('method', $v)))
                    ->latest('id')->limit(5000)->get()
                    ->map(fn (Sale $sale) => [
                        (string) ($sale->receipt_no ?? ''),
                        (string) ($sale->created_at?->toDateTimeString() ?? ''),
                        $sale->channel->value,
                        $sale->status->value,
                        $sale->items->map(fn ($item) => $item->plan->name ?? '')->filter()->implode('; '),
                        (string) $sale->items->sum('qty'),
                        (string) $sale->total,
                        (string) $sale->discount,
                        (string) $sale->tax,
                        $sale->payments->pluck('method')->map(fn ($m) => $m->value)->implode(';'),
                        (string) $sale->payments->sum('fee'),
                        (string) ($sale->cashier_id ?? ''),
                    ])
                    ->all(),
            ],
        };
    }

    /**
     * Spreadsheet download for a report's title/headers/rows.
     *
     * @param  array<int, string>  $headers
     * @param  array<int, array<int, string>>  $rows
     */
    protected function xlsxDownload(string $title, array $headers, array $rows, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($title, $headers, $rows) {
            $spreadsheet = new Spreadsheet;
            $sheet = $spreadsheet->getActiveSheet();
            $sheet->setTitle(mb_substr($title, 0, 31) ?: 'Report');
            $sheet->fromArray([$title], null, 'A1');
            $sheet->fromArray($headers, null, 'A2');
            $sheet->fromArray($rows, null, 'A3');
            $sheet->freezePane('A3');

            foreach (range(1, count($headers)) as $column) {
                $sheet->getColumnDimension(Coordinate::stringFromColumnIndex($column))->setAutoSize(true);
            }

            (new Xlsx($spreadsheet))->save('php://output');
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ]);
    }

    protected function subtitle(Team $team, ?CarbonInterface $from, ?CarbonInterface $to): string
    {
        $range = ($from && $to)
            ? $from->format('Y-m-d').' to '.$to->format('Y-m-d')
            : 'All dates';

        return $team->name.' · '.$range;
    }

    /**
     * @return array{0: ?CarbonInterface, 1: ?CarbonInterface}
     */
    protected function range(Request $request): array
    {
        $preset = $request->query('range', '7d');

        return match ($preset) {
            'today' => [now(), now()],
            'yesterday' => [now()->subDay(), now()->subDay()],
            '30d' => [now()->subDays(29), now()],
            'month' => [now()->startOfMonth(), now()],
            'custom' => [
                $request->filled('from') ? Carbon::parse($request->query('from')) : null,
                $request->filled('to') ? Carbon::parse($request->query('to')) : null,
            ],
            default => [now()->subDays(6), now()],
        };
    }

    /**
     * @return array<string, mixed>
     */
    protected function filters(Request $request): array
    {
        return [
            'channel' => $request->query('channel') ?: null,
            'method' => $request->query('method') ?: null,
            'plan_id' => $request->integer('plan_id') ?: null,
            'cashier_id' => $request->integer('cashier_id') ?: null,
            'reseller_id' => $request->integer('reseller_id') ?: null,
            'status' => $request->query('status') ?: null,
        ];
    }
}
