<?php

namespace App\Http\Requests\Teams;

use App\Rules\TeamName;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class SaveTeamRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255', new TeamName],
            // Per-tenant (business) settings — optional on create.
            'currency' => ['nullable', 'string', 'size:3'],
            'timezone' => ['nullable', 'string', 'max:64', Rule::in(timezone_identifiers_list())],
            'locale' => ['nullable', 'string', 'max:16'],
            'tax_pct' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'support_phone' => ['nullable', 'string', 'max:40'],
            'receipt_footer' => ['nullable', 'string', 'max:500'],
            'portal_welcome' => ['nullable', 'string', 'max:500'],
            'bank_details' => ['nullable', 'string', 'max:1000'],
            'ssid' => ['nullable', 'string', 'max:120'],
            'transfer_requires_confirmation' => ['nullable', 'boolean'],
            'require_open_shift' => ['nullable', 'boolean'],
            'portal_offline_payment' => ['nullable', 'boolean'],
            'pos_auto_print' => ['nullable', Rule::in(['none', 'combo', 'receipt', 'tickets'])],
            'mac_binding_enabled' => ['nullable', 'boolean'],
            'max_staff' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'max_vouchers' => ['nullable', 'integer', 'min:0', 'max:10000000'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function tenantAttributes(): array
    {
        $data = $this->validated();

        return [
            'columns' => array_filter([
                'currency' => isset($data['currency']) ? strtoupper($data['currency']) : null,
                'timezone' => $data['timezone'] ?? null,
                'locale' => $data['locale'] ?? null,
            ], fn ($value) => $value !== null),
            'settings' => array_filter([
                'tax_pct' => isset($data['tax_pct']) ? (float) $data['tax_pct'] : null,
                'support_phone' => $data['support_phone'] ?? null,
                'receipt_footer' => $data['receipt_footer'] ?? null,
                'portal_welcome' => $data['portal_welcome'] ?? null,
                'bank_details' => $data['bank_details'] ?? null,
                'ssid' => $data['ssid'] ?? null,
                'transfer_requires_confirmation' => array_key_exists('transfer_requires_confirmation', $data) ? (bool) $data['transfer_requires_confirmation'] : null,
                'require_open_shift' => array_key_exists('require_open_shift', $data) ? (bool) $data['require_open_shift'] : null,
                'portal_offline_payment' => array_key_exists('portal_offline_payment', $data) ? (bool) $data['portal_offline_payment'] : null,
                'pos_auto_print' => $data['pos_auto_print'] ?? null,
                'mac_binding_enabled' => array_key_exists('mac_binding_enabled', $data) ? (bool) $data['mac_binding_enabled'] : null,
            ], fn ($value) => $value !== null),
            'limits' => array_filter([
                'max_staff' => isset($data['max_staff']) ? (int) $data['max_staff'] : null,
                'max_vouchers' => isset($data['max_vouchers']) ? (int) $data['max_vouchers'] : null,
            ], fn ($value) => $value !== null),
        ];
    }
}
