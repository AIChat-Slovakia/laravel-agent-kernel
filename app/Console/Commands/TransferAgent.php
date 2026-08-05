<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Exceptions\AgentTransferException;
use App\Models\AiEmployee;
use App\Models\User;
use App\Services\Agent\AgentTransferService;
use Illuminate\Console\Command;

/**
 * CLI face of {@see AgentTransferService}. The admin dashboard drives the same
 * service, so the two surfaces cannot drift; everything interesting (what moves,
 * what is deliberately left behind, why) is documented there.
 *
 * `from_email` is a safety assertion, not a lookup — the command refuses unless
 * the agent currently belongs to that account, the same guard `user:reset` uses.
 */
final class TransferAgent extends Command
{
    protected $signature = 'agent:transfer
                            {agent_id : The agent (AiEmployee) UUID to transfer}
                            {from_email : Current owner email (must match for safety)}
                            {to_email : Email of the account to transfer the agent to}
                            {--drop-integrations : Drop the agent connected integrations instead of handing the previous owner OAuth tokens to the new owner (does not revoke them upstream)}
                            {--dry-run : Show exactly what would change, write nothing}
                            {--force : Skip the confirmation prompt}';

    protected $description = 'Transfer an agent (and its brand + onboarding context) from one user account to another';

    public function handle(AgentTransferService $transfers): int
    {
        $agent = AiEmployee::with('user')->find($this->argument('agent_id'));
        if (! $agent) {
            $this->error("Agent {$this->argument('agent_id')} not found.");

            return self::FAILURE;
        }

        $from = $agent->user;
        if (! $from || $from->email !== $this->argument('from_email')) {
            $this->error(sprintf(
                'Owner mismatch: agent %s belongs to %s, not %s.',
                $agent->id,
                $from->email ?? '(no owner)',
                $this->argument('from_email'),
            ));

            return self::FAILURE;
        }

        $to = User::where('email', $this->argument('to_email'))->first();
        if (! $to) {
            $this->error("No user found with email: {$this->argument('to_email')}");

            return self::FAILURE;
        }

        $preview = $transfers->preview($agent, $to);
        $this->printPlan($preview);

        if ($this->option('dry-run')) {
            $this->newLine();
            $this->info('--dry-run: nothing was written.');

            return self::SUCCESS;
        }

        if (! $this->option('force')
            && ! $this->confirm("Transfer {$agent->name} from {$from->email} to {$to->email}?", false)) {
            $this->line('Aborted.');

            return self::FAILURE;
        }

        try {
            $steps = $transfers->transfer($agent, $to, (bool) $this->option('drop-integrations'));
        } catch (AgentTransferException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($steps as $step) {
            $this->line('  '.$step);
        }

        $this->newLine();
        $this->info("Done. {$agent->name} ({$agent->id}) now belongs to {$to->email}.");

        if (! $this->option('drop-integrations') && $agent->integrations()->connected()->exists()) {
            $this->newLine();
            $this->warn("This agent carries OAuth tokens issued to {$from->email}.");
            $this->warn('If that is a different person, re-run with --drop-integrations or revoke them in the UI.');
        }

        return self::SUCCESS;
    }

    /**
     * @param  array<string, mixed>  $preview
     */
    private function printPlan(array $preview): void
    {
        $this->info("Agent:  {$preview['agent_name']} ({$preview['agent_id']})");
        $this->line("  from: {$preview['from_email']}");
        $this->line("  to:   {$preview['to_email']}");
        $this->newLine();

        $this->line('Follows the agent automatically (FK):');
        foreach ((array) $preview['counts'] as $label => $count) {
            $this->line(sprintf('  %-22s %d', $label, $count));
        }

        $this->newLine();
        $verb = $preview['context_mode'] === 'copy' ? 'copied to' : 'moved to';
        $this->line("Brand + onboarding context will be {$verb} the new owner:");
        $this->line(sprintf('  %-22s %s', 'brand_name', $preview['brand_name'] ?: '(none)'));
        $this->line(sprintf('  %-22s %s', 'brand_url', $preview['brand_url'] ?: '(none)'));
        foreach ((array) $preview['context_counts'] as $table => $count) {
            $this->line(sprintf('  %-22s %d row(s)', $table, $count));
        }

        if ($preview['context_mode'] === 'copy') {
            $this->newLine();
            $this->warn('The source account keeps other agents, so brand/onboarding rows are COPIED, not moved.');
        }

        $this->newLine();
        $this->line(sprintf(
            'New owner spendable balance: %d  → agent will be %s after transfer.',
            $preview['target_balance'],
            $preview['will_suspend'] ? 'SUSPENDED' : 'ACTIVE',
        ));
    }
}
