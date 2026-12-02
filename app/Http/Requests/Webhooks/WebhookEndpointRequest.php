<?php

namespace App\Http\Requests\Webhooks;

use App\Models\WebhookEndpoint;
use App\Rules\PublicUrl;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class WebhookEndpointRequest extends FormRequest
{
    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $required = $this->isMethod('post') ? 'required' : 'sometimes';

        return [
            'url' => [$required, 'url:https,http', 'max:500', new PublicUrl],
            'events' => [$required, 'array', 'min:1'],
            'events.*' => ['string', Rule::in([...WebhookEndpoint::EVENTS, '*'])],
            'is_active' => ['sometimes', 'boolean'],
        ];
    }
}
