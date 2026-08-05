<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Support\SelectableModels;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class StoreAiEmployeeRequest extends FormRequest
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
        // ENG-890: the same list the page offered, so a narrowed picker and the
        // validator cannot disagree. SelectableModels is the only reader of the
        // pinned model.
        $allowedModels = SelectableModels::idsForUser($this->user());

        return [
            'name' => ['required', 'string', 'max:255'],
            'blueprint_id' => ['nullable', 'exists:blueprints,id'],
            'model' => ['nullable', 'string', Rule::in($allowedModels)],
            'config' => ['nullable', 'array'],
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
            'name.required' => 'The employee name is required.',
            'name.max' => 'The employee name must not be longer than 255 characters.',
            'model.max' => 'The selected AI model identifier is too long.',
            'blueprint_id.exists' => 'The selected blueprint does not exist.',
        ];
    }
}
