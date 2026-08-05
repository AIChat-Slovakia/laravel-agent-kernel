<?php

declare(strict_types=1);

namespace App\Enums;

enum EmployeeStatus: string
{
    case DRAFT = 'draft';
    case PENDING_PAYMENT = 'pending_payment';
    case PROVISIONING = 'provisioning';
    case BOOTSTRAPPING = 'bootstrapping';
    case ONLINE = 'online';
    case OFFLINE = 'offline';
    case ERROR = 'error';
    case TERMINATING = 'terminating';

    /**
     * Get a human-readable label for the status.
     */
    public function label(): string
    {
        return match ($this) {
            self::DRAFT => 'Draft',
            self::PENDING_PAYMENT => 'Pending Payment',
            self::PROVISIONING => 'Provisioning',
            self::BOOTSTRAPPING => 'Bootstrapping',
            self::ONLINE => 'Online',
            self::OFFLINE => 'Offline',
            self::ERROR => 'Error',
            self::TERMINATING => 'Terminating',
        };
    }

    /**
     * Get CSS class for status display.
     */
    public function cssClass(): string
    {
        return match ($this) {
            self::DRAFT => 'text-gray-500',
            self::PENDING_PAYMENT => 'text-yellow-500',
            self::PROVISIONING => 'text-blue-500',
            self::BOOTSTRAPPING => 'text-indigo-500',
            self::ONLINE => 'text-green-500',
            self::OFFLINE => 'text-red-500',
            self::ERROR => 'text-red-600',
            self::TERMINATING => 'text-orange-500',
        };
    }

    /**
     * Check if the status indicates the employee is actively running.
     */
    public function isRunning(): bool
    {
        return $this === self::ONLINE;
    }

    /**
     * Get all statuses as an array of values.
     *
     * @return array<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
