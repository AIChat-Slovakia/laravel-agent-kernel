<?php

declare(strict_types=1);

namespace App\Exceptions;

use Exception;

final class BillingException extends Exception
{
    public static function subscriptionNotFound(string $userId, string $employeeId): self
    {
        return new self("No subscription found for user '{$userId}' and employee '{$employeeId}'.");
    }

    public static function paymentFailed(string $reason): self
    {
        return new self("Payment processing failed: {$reason}");
    }

    public static function stripeWebhookFailed(string $eventType, string $reason): self
    {
        return new self("Stripe webhook failed for event '{$eventType}': {$reason}");
    }

    public static function subscriptionCancellationFailed(string $subscriptionId, string $reason): self
    {
        return new self("Failed to cancel subscription '{$subscriptionId}': {$reason}");
    }

    public static function checkoutCreationFailed(string $reason): self
    {
        return new self("Failed to create Stripe checkout session: {$reason}");
    }

    public static function subscriptionAlreadyActive(string $employeeId): self
    {
        return new self("Employee '{$employeeId}' already has an active subscription.");
    }

    public static function invalidPriceId(string $priceId): self
    {
        return new self("Invalid Stripe price ID: '{$priceId}'.");
    }

    public static function billingPortalFailed(string $reason): self
    {
        return new self("Failed to create billing portal session: {$reason}");
    }

    public static function from(string $message): self
    {
        return new self($message);
    }
}
