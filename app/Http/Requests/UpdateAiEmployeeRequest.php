<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\AiEmployee;
use App\Support\SelectableModels;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

final class UpdateAiEmployeeRequest extends FormRequest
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
        // ENG-890: the same list the page offered — one entry for a customer, the
        // full set for an admin. SelectableModels is the only reader of the
        // pinned model, so the picker and this rule narrow together.
        $allowed = SelectableModels::idsForUser($this->user());

        // Legacy employees keep working with their existing model id even if it's
        // no longer offered (Edit.vue shows it as "(current)"). This is also what
        // stops an admin-flipped agent from being wedged: its owner can still
        // rename it without being forced back onto the pinned model.
        $employee = $this->route('employee');
        if ($employee instanceof AiEmployee && $employee->model && ! in_array($employee->model, $allowed, true)) {
            $allowed[] = $employee->model;
        }

        return [
            'name' => ['required', 'string', 'max:255'],
            'model' => ['required', 'string', Rule::in($allowed)],
            'config' => ['nullable', 'array'],
        ];
    }

    /**
     * Pre-flight: bail with a 422 if the platform isn't wired up to mint the
     * per-agent LiteLLM virtual key the new model would need. All three
     * supported models live behind one proxy + one master key; if it's set,
     * the model is reachable.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            $newModel = $this->input('model');
            $employee = $this->route('employee');

            if (! is_string($newModel) || $newModel === '') {
                return;
            }
            if (! $employee instanceof AiEmployee) {
                return;
            }
            if ($newModel === $employee->model) {
                return;
            }

            if ((string) config('services.litellm.master_key') === '') {
                $v->errors()->add('model', 'LiteLLM proxy is not configured on the platform.');
            }
        });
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
            'model.required' => 'Please select an AI model.',
            'model.in' => 'The selected AI model is not supported.',
        ];
    }
}
