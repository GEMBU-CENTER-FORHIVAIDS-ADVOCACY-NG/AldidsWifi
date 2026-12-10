<?php

namespace App\Http\Requests\Portal;

use Illuminate\Foundation\Http\FormRequest;

class StartPurchaseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'plan_id' => ['required', 'integer'],
            'qty' => ['nullable', 'integer', 'min:1', 'max:10'],
            'provider' => ['required', 'in:paystack,flutterwave'],
            'name' => ['nullable', 'string', 'max:120'],
            'phone' => ['nullable', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:120'],
            'mac' => ['nullable', 'string', 'max:32'],
            'ip' => ['nullable', 'string', 'max:45'],
            'link_login' => ['nullable', 'string', 'max:500'],
            'link_orig' => ['nullable', 'string', 'max:500'],
            'portal_token' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
