<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\LiteLlmKeyException;
use App\Services\LiteLlmKeyService;
use Illuminate\Console\Command;

/**
 * Provision the ONE platform-level LiteLLM virtual key (ENG-891).
 *
 * Run once per environment, then paste the printed key into LITELLM_PLATFORM_KEY.
 * The proxy discloses a virtual key exactly once, so a lost key means minting a
 * replacement and revoking the old alias — not recovering it.
 *
 * Exists as a command rather than a documented curl so the key's scope and caps
 * come from `config/services.php` and stay reviewable in the repo. The sibling
 * platform credential (`embedding_key`) was minted by hand and left no record of
 * what it was granted, which is the thing this avoids repeating.
 */
final class LiteLlmPlatformKey extends Command
{
    protected $signature = 'litellm:platform-key
                            {--show-existing : Print what would be minted and exit without calling the proxy}';

    protected $description = 'Mint the platform-level LiteLLM virtual key (LITELLM_PLATFORM_KEY)';

    public function handle(LiteLlmKeyService $keys): int
    {
        $masterKey = (string) config('services.litellm.master_key');
        if ($masterKey === '') {
            $this->error('LITELLM_MASTER_KEY is not configured — the mint call cannot authenticate.');

            return self::FAILURE;
        }

        $models = (array) config('services.litellm.platform_models');

        $this->line('Base URL : '.config('services.litellm.base_url'));
        $this->line('Models   : '.implode(', ', $models));
        $this->line('Limits   : rpm='.config('services.litellm.platform_rpm')
            .' tpm='.config('services.litellm.platform_tpm')
            .' parallel='.config('services.litellm.platform_parallel')
            .' budget=$'.config('services.litellm.platform_daily_budget').'/day');

        if ($models === []) {
            $this->error('services.litellm.platform_models is empty — an empty allowlist grants EVERY model on the proxy.');

            return self::FAILURE;
        }

        if ($this->option('show-existing')) {
            $this->newLine();
            $this->info('Dry run — nothing was minted.');

            return self::SUCCESS;
        }

        if (config('services.litellm.platform_key') !== null && (string) config('services.litellm.platform_key') !== '') {
            $this->newLine();
            $this->warn('LITELLM_PLATFORM_KEY is already set. Minting again creates a SECOND key —');
            $this->warn('the alias `platform-llm` is not unique-enforced by the proxy on re-mint.');

            if (! $this->confirm('Mint another platform key anyway?', false)) {
                return self::SUCCESS;
            }
        }

        try {
            $result = $keys->mintPlatformKey();
        } catch (LiteLlmKeyException $e) {
            $this->error('Mint failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info('Minted '.$result['key_alias'].'. Store this in .env as LITELLM_PLATFORM_KEY —');
        $this->info('the proxy will not show it again:');
        $this->newLine();
        $this->line('LITELLM_PLATFORM_KEY='.$result['key']);

        return self::SUCCESS;
    }
}
