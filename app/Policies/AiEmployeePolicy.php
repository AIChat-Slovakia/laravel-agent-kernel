<?php

declare(strict_types=1);

namespace App\Policies;

use App\Models\AiEmployee;
use App\Models\User;

final class AiEmployeePolicy
{
    /**
     * Determine whether the user can view any models.
     */
    public function viewAny(User $user): bool
    {
        return true; // Users can see their own employees
    }

    /**
     * Determine whether the user can view the model.
     */
    public function view(User $user, AiEmployee $aiEmployee): bool
    {
        return $user->id === $aiEmployee->user_id;
    }

    /**
     * Determine whether the user can create models.
     */
    public function create(User $user): bool
    {
        return true; // All authenticated users can create employees
    }

    /**
     * Determine whether the user can update the model.
     */
    public function update(User $user, AiEmployee $aiEmployee): bool
    {
        return $user->id === $aiEmployee->user_id;
    }

    /**
     * Determine whether the user can delete the model.
     */
    public function delete(User $user, AiEmployee $aiEmployee): bool
    {
        return $user->id === $aiEmployee->user_id;
    }

    /**
     * Determine whether the user can restore the model.
     */
    public function restore(User $user, AiEmployee $aiEmployee): bool
    {
        return $user->id === $aiEmployee->user_id;
    }

    /**
     * Determine whether the user can permanently delete the model.
     */
    public function forceDelete(User $user, AiEmployee $aiEmployee): bool
    {
        return $user->is_admin && $user->id === $aiEmployee->user_id;
    }

    /**
     * Determine whether the user can perform actions on the employee.
     */
    public function performAction(User $user, AiEmployee $aiEmployee): bool
    {
        return $user->id === $aiEmployee->user_id;
    }

    /**
     * Determine whether the user can view employee files.
     */
    public function viewFiles(User $user, AiEmployee $aiEmployee): bool
    {
        return $user->id === $aiEmployee->user_id;
    }

    /**
     * Determine whether the user can edit employee files.
     */
    public function updateFiles(User $user, AiEmployee $aiEmployee): bool
    {
        return $user->id === $aiEmployee->user_id;
    }

    /**
     * Determine whether the user can view employee logs.
     */
    public function viewLogs(User $user, AiEmployee $aiEmployee): bool
    {
        return $user->id === $aiEmployee->user_id;
    }

    /**
     * Determine whether the user can access the Brain (workspace file editor).
     */
    public function brain(User $user, AiEmployee $aiEmployee): bool
    {
        return $user->id === $aiEmployee->user_id;
    }

    /**
     * Determine whether the user can open the platform-side chat with this
     * employee. Self-scoped: only the owner may chat with their agent.
     */
    public function chat(User $user, AiEmployee $aiEmployee): bool
    {
        return $user->id === $aiEmployee->user_id;
    }
}
