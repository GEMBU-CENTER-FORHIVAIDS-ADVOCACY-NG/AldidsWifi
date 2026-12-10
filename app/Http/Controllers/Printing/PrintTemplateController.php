<?php

namespace App\Http\Controllers\Printing;

use App\Enums\PrintTemplateType;
use App\Enums\QrMode;
use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Models\PrintTemplate;
use App\Services\ThermalPrinterService;
use App\Support\ActivityLogger;
use App\Support\PrintTemplateLayout;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Print template management (editor + per-tenant default).
 * Managed by settings managers; cashiers only print with them.
 */
class PrintTemplateController extends Controller
{
    public function index(Request $request): Response
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::SettingsManage);

        $templates = PrintTemplate::query()
            ->where('team_id', $team->id)
            ->orderByDesc('is_default')
            ->orderBy('name')
            ->get()
            ->map(fn (PrintTemplate $t) => [
                'id' => $t->id,
                'name' => $t->name,
                'type' => $t->type->value,
                'isDefault' => $t->is_default,
                'layout' => PrintTemplateLayout::normalize($t->layout),
                'updatedAt' => $t->updated_at?->toISOString(),
            ])->values();

        return Inertia::render('print-templates/index', [
            'templates' => $templates,
            'tenant' => [
                'name' => $team->name,
                'currency' => $team->currency,
                'ssid' => $team->setting('ssid', $team->name),
                'supportPhone' => $team->setting('support_phone'),
                'footer' => $team->setting('receipt_footer'),
                'logoUrl' => $team->logo_path ? route('teams.logo.show', ['tenant' => $team->slug]) : null,
            ],
            'types' => collect(PrintTemplateType::cases())
                ->map(fn (PrintTemplateType $t) => ['value' => $t->value, 'label' => self::typeLabel($t)])
                ->values(),
            'qrModes' => collect(QrMode::cases())
                ->map(fn (QrMode $m) => ['value' => $m->value, 'label' => self::qrModeLabel($m)])
                ->values(),
            'printer' => app(ThermalPrinterService::class)->config($team),
        ]);
    }

    public function store(Request $request, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::SettingsManage);
        $data = $this->validated($request);

        $template = DB::transaction(function () use ($team, $data) {
            $isDefault = (bool) ($data['is_default'] ?? false)
                || ! PrintTemplate::query()->where('team_id', $team->id)->where('is_default', true)->exists();

            if ($isDefault) {
                $this->clearDefaults($team->id);
            }

            return PrintTemplate::create([
                'team_id' => $team->id,
                'name' => $data['name'],
                'type' => PrintTemplateType::from($data['type']),
                'layout' => PrintTemplateLayout::normalize($data['layout']),
                'branding' => $data['branding'] ?? null,
                'is_default' => $isDefault,
            ]);
        });

        $activity->log('print_template.created', $team, $request->user(), $template, [
            'type' => $template->type->value, 'is_default' => $template->is_default,
        ]);

        return $this->success('Template “'.$template->name.'” created'.($template->is_default ? ' and set as the default print template.' : '.'));
    }

    public function update(Request $request, string $current_team, PrintTemplate $template, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($template, $team);
        $this->ensurePermission($request, $team, TeamPermission::SettingsManage);
        $data = $this->validated($request);

        $wantsDefault = (bool) ($data['is_default'] ?? false);
        $note = '';

        DB::transaction(function () use ($team, $template, $data, $wantsDefault, &$note) {
            $isDefault = $template->is_default;

            if ($wantsDefault && ! $template->is_default) {
                $this->clearDefaults($team->id);
                $isDefault = true;
            } elseif (! $wantsDefault && $template->is_default) {
                // Never leave the tenant without a default via edit:
                // set another template as default first.
                $isDefault = true;
                $note = ' Kept as the default — set another template as default to move it.';
            }

            $template->update([
                'name' => $data['name'],
                'type' => PrintTemplateType::from($data['type']),
                'layout' => PrintTemplateLayout::normalize($data['layout']),
                'branding' => $data['branding'] ?? $template->branding,
                'is_default' => $isDefault,
            ]);
        });

        $activity->log('print_template.updated', $team, $request->user(), $template, [
            'type' => $template->type->value, 'is_default' => $template->is_default,
        ]);

        return $this->success('Template “'.$template->name.'” saved.'.$note);
    }

    public function setDefault(Request $request, string $current_team, PrintTemplate $template, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($template, $team);
        $this->ensurePermission($request, $team, TeamPermission::SettingsManage);

        DB::transaction(function () use ($team, $template) {
            $this->clearDefaults($team->id);
            $template->update(['is_default' => true]);
        });

        $activity->log('print_template.default_set', $team, $request->user(), $template);

        return $this->success('“'.$template->name.'” is now the default print template.');
    }

    public function destroy(Request $request, string $current_team, PrintTemplate $template, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($template, $team);
        $this->ensurePermission($request, $team, TeamPermission::SettingsManage);

        $wasDefault = $template->is_default;
        $name = $template->name;
        $promoted = null;

        DB::transaction(function () use ($team, $template, $wasDefault, &$promoted) {
            $template->delete();

            if ($wasDefault) {
                $promoted = PrintTemplate::query()
                    ->where('team_id', $team->id)
                    ->orderBy('id')
                    ->first();

                $promoted?->update(['is_default' => true]);
            }
        });

        $activity->log('print_template.deleted', $team, $request->user(), null, [
            'name' => $name, 'was_default' => $wasDefault,
            'promoted_default_id' => $promoted?->id,
        ]);

        return $this->success('Template “'.$name.'” deleted.'
            .($promoted ? ' “'.$promoted->name.'” is now the default.' : ''));
    }

    /**
     * Save the tenant's ESC/POS thermal printer settings (LAN host,
     * port, paper width). Stored in team settings.
     */
    public function updatePrinter(Request $request, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::SettingsManage);

        $data = $request->validate([
            'enabled' => ['nullable', 'boolean'],
            'host' => ['nullable', 'string', 'max:255', 'required_if:enabled,true'],
            'port' => ['nullable', 'integer', 'min:1', 'max:65535'],
            'paper' => ['nullable', Rule::in([58, 80])],
        ]);

        $config = [
            'enabled' => (bool) ($data['enabled'] ?? false),
            'host' => isset($data['host']) ? trim($data['host']) : null,
            'port' => (int) ($data['port'] ?? 9100),
            'paper' => (int) ($data['paper'] ?? 80),
        ];

        $team->update(['settings' => array_merge($team->settings ?? [], ['escpos_printer' => $config])]);

        $activity->log('printer.updated', $team, $request->user(), null, [
            'host' => $config['host'], 'port' => $config['port'], 'paper' => $config['paper'], 'enabled' => $config['enabled'],
        ]);

        return $this->success('Thermal printer settings saved.');
    }

    public function testPrinter(Request $request, ThermalPrinterService $thermal): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::SettingsManage);

        $result = $thermal->printTest($team);

        if (! $result['ok']) {
            return back()->withErrors(['printer' => $result['error'] ?? 'Test print failed.']);
        }

        return $this->success('Test print sent to the thermal printer.');
    }

    /**
     * @return array<string, mixed>
     */
    protected function validated(Request $request): array
    {
        $toggleRules = collect(PrintTemplateLayout::TOGGLES)
            ->mapWithKeys(fn (string $t) => ['layout.'.$t => ['nullable', 'boolean']])
            ->all();

        return $request->validate(array_merge([
            'name' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::enum(PrintTemplateType::class)],
            'is_default' => ['nullable', 'boolean'],
            'branding' => ['nullable', 'array'],
            'layout' => ['required', 'array'],
            'layout.qr_mode' => ['required', Rule::in(array_column(QrMode::cases(), 'value'))],
            'layout.per_page' => ['required', 'integer', Rule::in(PrintTemplateLayout::PER_PAGE_OPTIONS)],
            'layout.qr_size' => ['nullable', Rule::in(array_keys(PrintTemplateLayout::QR_SIZES))],
            'layout.qr_error_correction' => ['nullable', Rule::in(PrintTemplateLayout::ERROR_CORRECTIONS)],
            'layout.qr_placement' => ['nullable', Rule::in(PrintTemplateLayout::QR_PLACEMENTS)],
            'layout.font_family' => ['nullable', Rule::in(PrintTemplateLayout::FONT_FAMILIES)],
            'layout.footer_text' => ['nullable', 'string', 'max:200'],
            'layout.accent_color' => ['nullable', 'string', 'regex:/^#[0-9a-fA-F]{6}$/'],
        ], $toggleRules));
    }

    protected function clearDefaults(int $teamId): void
    {
        PrintTemplate::query()
            ->where('team_id', $teamId)
            ->where('is_default', true)
            ->update(['is_default' => false]);
    }

    protected function success(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back()->with('success', $message);
    }

    public static function typeLabel(PrintTemplateType $type): string
    {
        return match ($type) {
            PrintTemplateType::A4Grid => 'A4 card grid',
            PrintTemplateType::ThermalReceipt => 'Thermal receipt (58 mm)',
            PrintTemplateType::ThermalVoucher => 'Thermal voucher (80 mm)',
        };
    }

    public static function qrModeLabel(QrMode $mode): string
    {
        return match ($mode) {
            QrMode::AutoLogin => 'Auto-login link',
            QrMode::PlainCode => 'Plain code',
            QrMode::WifiJoin => 'Wi-Fi join',
            QrMode::PortalLink => 'Portal link',
        };
    }
}
