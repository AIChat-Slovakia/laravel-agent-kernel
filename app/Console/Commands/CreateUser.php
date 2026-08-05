<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

final class CreateUser extends Command
{
    protected $signature = 'user:create
                            {email : The user email}
                            {--password= : Password (prompted if omitted; generated if --generate is set)}
                            {--name= : Display name (defaults to the local-part of the email)}
                            {--generate : Generate a random 24-char password and print it}
                            {--admin : Mark the user as admin}
                            {--onboarded : Mark the user as fully onboarded and auto-provisioned so they land on /dashboard without triggering employee auto-provision}
                            {--update : Update the password if the user already exists (default: abort)}';

    protected $description = 'Create a user with an email and password (or update an existing user\'s password)';

    public function handle(): int
    {
        $email = (string) $this->argument('email');

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error("Invalid email: {$email}");

            return self::FAILURE;
        }

        $password = $this->resolvePassword();
        if ($password === null) {
            return self::FAILURE;
        }

        $name = (string) ($this->option('name') ?? Str::before($email, '@'));

        $existing = User::where('email', $email)->first();

        if ($existing && ! $this->option('update')) {
            $this->error("User {$email} already exists. Pass --update to change the password.");

            return self::FAILURE;
        }

        $attributes = [
            'name' => $name,
            'password' => $password,
            'auth_provider' => 'password',
        ];

        if ($this->option('admin')) {
            $attributes['is_admin'] = true;
        }

        if ($this->option('onboarded')) {
            $attributes['onboarded_at'] = now();
            $attributes['auto_provisioned'] = true;
        }

        $user = User::updateOrCreate(['email' => $email], $attributes);
        // email_verified_at is guarded; set it directly so unverified-email middleware doesn't block the account.
        $user->forceFill(['email_verified_at' => now()])->save();

        $this->info(($existing ? 'Updated' : 'Created').' user:');
        $this->line("  id:    {$user->id}");
        $this->line("  email: {$user->email}");
        $this->line("  name:  {$user->name}");

        if ($this->option('generate')) {
            $this->newLine();
            $this->line('Generated password (copy now — not logged):');
            $this->line("  {$password}");
        }

        return self::SUCCESS;
    }

    private function resolvePassword(): ?string
    {
        if ($this->option('generate')) {
            if ($this->option('password')) {
                $this->error('Pass either --password or --generate, not both.');

                return null;
            }

            return Str::password(24);
        }

        $password = $this->option('password');
        if ($password !== null && $password !== '') {
            return (string) $password;
        }

        $password = (string) $this->secret('Password');
        if ($password === '') {
            $this->error('Password cannot be empty.');

            return null;
        }

        $confirm = (string) $this->secret('Confirm password');
        if ($password !== $confirm) {
            $this->error('Passwords do not match.');

            return null;
        }

        return $password;
    }
}
