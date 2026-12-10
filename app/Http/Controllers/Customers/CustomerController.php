<?php

namespace App\Http\Controllers\Customers;

use App\Enums\TeamPermission;
use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Support\ActivityLogger;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class CustomerController extends Controller
{
    public function index(Request $request): Response
    {
        $team = $this->routeTeam($request);
        $this->ensurePermission($request, $team, TeamPermission::CustomersManage);

        $search = $request->string('q')->value();

        $customers = Customer::query()
            ->where('team_id', $team->id)
            ->withCount(['sales as purchases_count' => fn ($q) => $q->where('status', 'paid')])
            ->withSum(['sales as spent' => fn ($q) => $q->where('status', 'paid')], 'total')
            ->when($search !== '', function ($q) use ($search) {
                $q->where(function ($sub) use ($search) {
                    $sub->where('name', 'like', '%'.$search.'%')
                        ->orWhere('phone', 'like', '%'.$search.'%')
                        ->orWhere('email', 'like', '%'.$search.'%');
                });
            })
            ->when($request->boolean('blacklisted'), fn ($q) => $q->where('blacklisted', true))
            ->latest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (Customer $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'email' => $c->email,
                'notes' => $c->notes,
                'blacklisted' => $c->blacklisted,
                'blacklistReason' => $c->blacklist_reason,
                'purchasesCount' => (int) $c->purchases_count,
                'spent' => number_format((float) ($c->spent ?? 0), 2, '.', ''),
            ]);

        return Inertia::render('customers/index', [
            'customers' => $customers,
            'currency' => $team->currency,
            'filters' => $request->only(['q', 'blacklisted']),
        ]);
    }

    public function show(Request $request, string $current_team, Customer $customer): Response
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($customer, $team);
        $this->ensurePermission($request, $team, TeamPermission::CustomersManage);

        $sales = $customer->sales()
            ->with(['items.plan', 'items.voucher'])
            ->latest('id')
            ->limit(50)
            ->get()
            ->map(fn ($s) => [
                'receiptNo' => $s->receipt_no,
                'channel' => $s->channel->value,
                'status' => $s->status->value,
                'total' => $s->total,
                'at' => $s->created_at?->toISOString(),
                'items' => $s->items->map(fn ($i) => [
                    'plan' => $i->plan?->name,
                    'code' => $i->voucher?->code,
                    'qty' => $i->qty,
                ])->values(),
            ]);

        return Inertia::render('customers/show', [
            'customer' => [
                'id' => $customer->id,
                'name' => $customer->name,
                'phone' => $customer->phone,
                'email' => $customer->email,
                'notes' => $customer->notes,
                'blacklisted' => $customer->blacklisted,
                'blacklistReason' => $customer->blacklist_reason,
            ],
            'sales' => $sales,
            'currency' => $team->currency,
        ]);
    }

    public function update(Request $request, string $current_team, Customer $customer, ActivityLogger $activity): RedirectResponse
    {
        $team = $this->routeTeam($request);
        $this->ensureBelongsToTenant($customer, $team);
        $this->ensurePermission($request, $team, TeamPermission::CustomersManage);

        $data = $request->validate([
            'blacklisted' => ['required', 'boolean'],
            'blacklist_reason' => ['nullable', 'string', 'max:255', 'required_if:blacklisted,true'],
            'notes' => ['nullable', 'string', 'max:1000'],
        ]);

        $customer->update([
            'blacklisted' => (bool) $data['blacklisted'],
            'blacklist_reason' => $data['blacklisted'] ? ($data['blacklist_reason'] ?? null) : null,
            'notes' => $data['notes'] ?? $customer->notes,
        ]);

        $activity->log($data['blacklisted'] ? 'customer.blacklisted' : 'customer.unblacklisted', $team, $request->user(), $customer, [
            'reason' => $data['blacklist_reason'] ?? null,
        ]);

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $data['blacklisted'] ? 'Customer blacklisted — future sales with this phone will be blocked.' : 'Customer un-blacklisted.',
        ]);

        return back()->with('success', 'Customer updated.');
    }
}
