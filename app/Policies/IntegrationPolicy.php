<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AiEmployee;
use App\Models\Integration;
use App\Models\User;

final class IntegrationPolicy
{
    public function viewAny(User $user, AiEmployee $aiEmployee): bool
    {
        return $user->id === $aiEmployee->user_id || $user->is_admin;
    }

    public function view(User $user, Integration $integration): bool
    {
        return $user->id === $integration->aiEmployee->user_id || $user->is_admin;
    }

    public function create(User $user, AiEmployee $aiEmployee): bool
    {
        return $user->id === $aiEmployee->user_id || $user->is_admin;
    }

    public function delete(User $user, Integration $integration): bool
    {
        return $user->id === $integration->aiEmployee->user_id || $user->is_admin;
    }

    public function update(User $user, Integration $integration): bool
    {
        return $user->id === $integration->aiEmployee->user_id || $user->is_admin;
    }
}
