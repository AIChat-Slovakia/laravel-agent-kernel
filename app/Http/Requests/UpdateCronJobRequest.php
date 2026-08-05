<?php

declare(strict_types=1);

namespace App\Http\Requests;

use App\Models\AiEmployee;
use App\Services\AgentTools\CronTool;
use App\Services\AgentTools\SimpleFrequencySchedule;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Validates the dashboard's friendly schedule-builder payload before it reaches
 * CronTool::edit. Shapes mirror buildScheduleArgs(): a frequency drives which of
 * time/days/interval/at are required. Authorization defers to the AiEmployee
 * `update` policy ability (owner-only), same as the rest of employee management.
 */
final class UpdateCronJobRequest extends FormRequest
{
    public function authorize(): bool
    {
        $employee = $this->route('employee');

        return $employee instanceof AiEmployee
            && $this->user()?->can('update', $employee) === true;
    }

    /**
     * The simple variant (Research/Concepts "Frequency" button): a preset name
     * is all the client sends; the server derives the concrete schedule from
     * the job ({@see \App\Services\AgentTools\SimpleFrequencySchedule}).
     */
    public function isSimple(): bool
    {
        return $this->boolean('simple');
    }

    /**
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        if ($this->isSimple()) {
            return [
                'simple' => ['boolean'],
                'frequency' => ['required', Rule::in(SimpleFrequencySchedule::PRESETS)],
            ];
        }

        return [
            'frequency' => ['required', Rule::in(['daily', 'weekly', 'hourly', 'every_minutes', 'once'])],
            'time' => ['required_if:frequency,daily,weekly', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'tz' => ['required_if:frequency,daily,weekly', 'timezone'],
            'days' => ['required_if:frequency,weekly', 'array', 'min:1'],
            'days.*' => ['integer', 'between:0,6'],
            'interval' => ['required_if:frequency,hourly,every_minutes', 'integer', 'min:1', 'max:1000'],
            'at' => ['required_if:frequency,once', 'date', 'after:now'],
        ];
    }

    /**
     * Enforce the 30-minute floor for minutes-based schedules. It's frequency-
     * dependent (hourly intervals are fine), so it lives here rather than in the
     * static `interval` rule. Mirrors CronTool::MIN_EVERY_MINUTES, the server-side
     * guard for the agent tool path.
     */
    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $v): void {
            if ($this->input('frequency') === 'every_minutes'
                && (int) $this->input('interval') < CronTool::MIN_EVERY_MINUTES) {
                $v->errors()->add('interval', 'Minutes-based jobs must run no more than every '.CronTool::MIN_EVERY_MINUTES.' minutes.');
            }
        });
    }

    /**
     * The builder payload CronTool::edit expects, with the bound job id folded in.
     *
     * @return array<string, mixed>
     */
    public function toCronParams(string $jobId): array
    {
        return array_merge(
            ['id' => $jobId],
            $this->only(['frequency', 'time', 'tz', 'days', 'interval', 'at']),
        );
    }
}
