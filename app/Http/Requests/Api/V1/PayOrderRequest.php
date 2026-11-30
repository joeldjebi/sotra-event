<?php

namespace App\Http\Requests\Api\V1;

use App\Contracts\PaymentGateway;
use App\Enums\PaymentMethod;
use App\Rules\ValidPhoneNumber;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class PayOrderRequest extends FormRequest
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
        $isMobileMoney = PaymentMethod::tryFrom((string) $this->input('method'))?->isMobileMoney() ?? false;

        $available = array_map(fn (PaymentMethod $method): string => $method->value, app(PaymentGateway::class)->methods());

        return [
            // Facultatif quand le paiement se fait sur une page hébergée (un seul moyen : FineoPay).
            'method' => [count($available) > 1 ? 'required' : 'nullable', Rule::in($available)],
            'msisdn' => [Rule::requiredIf($isMobileMoney), 'nullable', 'string', new ValidPhoneNumber],
        ];
    }
}
