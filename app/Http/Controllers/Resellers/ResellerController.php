<?php

namespace App\Http\Controllers\Resellers;

use App\Enums\TeamPermission;
use App\Enums\TeamRole;
use App\Http\Controllers\Controller;
use App\Models\Reseller;
use App\Models\User;
use App\Services\ResellerWalletService;
use App\Support\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class ResellerController extends Controller
{
    public function index(Request $request): Response
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::ResellersManage);

        return Inertia::render('resellers/index', [
            'resellers' => Reseller::query()
                ->where('team_id', $team->id)
                ->with('user')
                ->withCount(['transactions', 'sales'])
                ->orderBy('name')
                ->get()
                ->map(fn (Reseller $r) => [
                    'id' => $r->id,
                    'name' => $r->name,
                    'phone' => $r->phone,
                    'email' => $r->user?->email,
                    'hasLogin' => $r->user_id !== null,
                    'discountPct' => $r->discount_pct,
                    'commissionPct' => $r->commission_pct,
                    'walletBalance' => $r->wallet_balance,
                    'creditLimit' => $r->credit_limit,
                    'status' => $r->status,
                    'transactionsCount' => $r->transactions_count,
                    'salesCount' => $r->sales_count,
                ]),
            'currency' => $team->currency,
        ]);
    }

    public function store(Request $request, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::ResellersManage);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:120', 'unique:users,email'],
            'password' => ['required_with:email', 'nullable', 'string', 'min:8', 'max:255'],
            'discount_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'commission_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', Rule::in(['active', 'suspended'])],
        ]);

        $reseller = DB::transaction(function () use ($team, $data) {
            $userId = null;

            if (! empty($data['email'])) {
                $user = User::create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'email_verified_at' => now(),
                    'password' => Hash::make($data['password']),
                ]);
                $userId = $user->id;
                $team->members()->attach($user, ['role' => TeamRole::Reseller->value]);
                $user->switchTeam($team);
            }

            return Reseller::create([
                'team_id' => $team->id,
                'name' => $data['name'],
                'phone' => $data['phone'] ?? null,
                'discount_pct' => $data['discount_pct'] ?? 0,
                'commission_pct' => $data['commission_pct'] ?? 0,
                'credit_limit' => $data['credit_limit'] ?? 0,
                'wallet_balance' => 0,
                'status' => $data['status'] ?? 'active',
                'user_id' => $userId,
            ]);
        });

        $activity->log('reseller.created', $team, $request->user(), $reseller);

        return $this->success('Reseller created.'.($reseller->user_id ? ' Login account linked — share the email/password you set.' : ''));
    }

    public function update(Request $request, string $current_team, Reseller $reseller): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($reseller, $team);
        $this->ensurePermission($request, $team, TeamPermission::ResellersManage);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'discount_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'commission_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'credit_limit' => ['nullable', 'numeric', 'min:0'],
            'status' => ['nullable', Rule::in(['active', 'suspended'])],
        ]);

        $reseller->update($data);

        return $this->success('Reseller updated.');
    }

    public function topup(Request $request, string $current_team, Reseller $reseller, ResellerWalletService $wallet): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($reseller, $team);
        $this->ensurePermission($request, $team, TeamPermission::ResellersManage);

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'reference' => ['nullable', 'string', 'max:120'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        $updated = $wallet->topup($reseller, (float) $data['amount'], $request->user(), $data['reference'] ?? null, $data['notes'] ?? null);

        return $this->success("Topped up {$reseller->name}: new balance {$updated->wallet_balance}.");
    }

    public function payout(Request $request, string $current_team, Reseller $reseller, ResellerWalletService $wallet): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($reseller, $team);
        $this->ensurePermission($request, $team, TeamPermission::ResellersManage);

        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0.01'],
            'notes' => ['nullable', 'string', 'max:255'],
        ]);

        try {
            $updated = $wallet->payout($reseller, (float) $data['amount'], $request->user(), $data['notes'] ?? null);
        } catch (ValidationException $e) {
            return $this->failure(implode(' ', $e->validator->errors()->all()));
        }

        return $this->success("Paid out {$data['amount']} to {$reseller->name}. New wallet balance {$updated->wallet_balance}.");
    }

    public function statement(Request $request, string $current_team, Reseller $reseller): Response
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($reseller, $team);
        $this->ensurePermission($request, $team, TeamPermission::ResellersManage);

        return Inertia::render('resellers/statement', [
            'tenantName' => $team->name,
            'currency' => $team->currency,
            'reseller' => [
                'name' => $reseller->name,
                'phone' => $reseller->phone,
                'discountPct' => $reseller->discount_pct,
                'commissionPct' => $reseller->commission_pct,
                'walletBalance' => $reseller->wallet_balance,
                'creditLimit' => $reseller->credit_limit,
                'status' => $reseller->status,
            ],
            'transactions' => $reseller->transactions()->latest('id')->limit(100)->get()
                ->map(fn ($t) => [
                    'type' => $t->type->value,
                    'amount' => $t->amount,
                    'balanceAfter' => $t->balance_after,
                    'reference' => $t->reference,
                    'notes' => $t->notes,
                    'at' => $t->created_at?->toISOString(),
                ])->values(),
            'sales' => $reseller->sales()->with('items.voucher', 'items.plan')->latest('id')->limit(50)->get()
                ->map(fn ($s) => [
                    'receiptNo' => $s->receipt_no,
                    'status' => $s->status->value,
                    'total' => $s->total,
                    'discount' => $s->discount,
                    'codes' => $s->items->map(fn ($i) => $i->voucher?->code)->filter()->values(),
                    'at' => $s->created_at?->toISOString(),
                ])->values(),
        ]);
    }

    protected function success(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return back()->with('success', $message);
    }

    protected function failure(string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

        return back()->withErrors(['reseller' => $message]);
    }
}
