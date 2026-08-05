<?php

declare(strict_types=1);

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin \App\Models\User
 */
final class UserResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->when(
                $this->canViewEmail($request),
                $this->email
            ),
            'is_admin' => $this->when(
                $this->canViewAdminStatus($request),
                $this->is_admin
            ),
            'created_at' => $this->created_at?->toISOString(),
            'updated_at' => $this->updated_at?->toISOString(),
        ];
    }

    /**
     * Check if the current user can view email.
     */
    private function canViewEmail(Request $request): bool
    {
        $user = $request->user();

        return $user && (
            $user->is_admin ||
            $this->id === $user->id
        );
    }

    /**
     * Check if the current user can view admin status.
     */
    private function canViewAdminStatus(Request $request): bool
    {
        $user = $request->user();

        return $user && $user->is_admin;
    }
}
