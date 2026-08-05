<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Enums\ApiKeyProvider;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreApiKeyRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'provider' => ['required', 'string', Rule::in(ApiKeyProvider::values())],
            'key' => ['required', 'string', 'min:10'],
        ];
    }

    /**
     * Get custom error messages for validation failures.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'provider.required' => 'The API provider is required.',
            'provider.in' => 'The selected provider is not supported.',
            'key.required' => 'The API key is required.',
            'key.min' => 'The API key must be at least 10 characters long.',
        ];
    }
}
