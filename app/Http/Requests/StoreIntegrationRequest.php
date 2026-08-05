<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\IntegrationProvider;
use Illuminate\Foundation\Http\FormRequest;

final class StoreIntegrationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        $apiKeyProviders = implode(',', array_map(
            fn (IntegrationProvider $p) => $p->value,
            IntegrationProvider::apiKeyProviders(),
        ));

        return [
            'provider' => ['required', 'string', "in:{$apiKeyProviders}"],
            'api_key' => ['required', 'string', 'min:10'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'provider.required' => 'The integration provider is required.',
            'provider.in' => 'Only API key integrations can be connected this way.',
            'api_key.required' => 'The API key is required.',
            'api_key.min' => 'The API key must be at least 10 characters long.',
        ];
    }
}
