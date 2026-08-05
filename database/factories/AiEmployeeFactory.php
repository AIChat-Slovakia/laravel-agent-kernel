<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\AiEmployee;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<AiEmployee> */
class AiEmployeeFactory extends Factory
{
    protected $model = AiEmployee::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'name' => fake()->name().' AI',
            'status' => 'draft',
            'model' => fake()->randomElement(['gpt-4.1', 'gpt-4o', 'claude-sonnet-4', 'claude-opus-4']),
            // The in-process laravel runtime is the only cohort (ENG-714);
            // runtime=laravel implies kb_store=central (ADR-0024 §33).
            'runtime' => AiEmployee::RUNTIME_LARAVEL,
            'kb_store' => 'central',
        ];
    }

    /**
     * ENG-628: the in-process cohort (the default CI job). runtime=laravel
     * implies kb_store=central (ADR-0024 §33); a minted key + a runtime model so
     * a turn can actually run.
     */
    public function laravelRuntime(): static
    {
        return $this->state(fn (): array => [
            'status' => 'online',
            'runtime' => AiEmployee::RUNTIME_LARAVEL,
            'kb_store' => 'central',
            'litellm_key' => 'sk-virtual-test',
            'model' => 'litellm/qwen3.6-plus',
        ]);
    }

    /**
     * ENG-628: the gateway/VM cohort (the legacy-vm CI job). A reachable gateway
     * base url + tokens so the gateway producer path is exercisable.
     */
    public function vmRuntime(): static
    {
        return $this->state(fn (): array => [
            'status' => 'online',
            'runtime' => AiEmployee::RUNTIME_VM,
            'kb_store' => 'central',
            'ip_address' => '10.0.0.5',
            'gateway_url' => 'http://10.0.0.5:18789',
            'gateway_auth_token' => 'hooks-token',
            'config' => ['observability' => ['clawmetry_auth_token' => 'gw-token']],
        ]);
    }
}
