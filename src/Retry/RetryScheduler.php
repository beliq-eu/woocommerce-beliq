<?php declare(strict_types=1);

namespace Beliq\WooCommerce\Retry;

/** The one pending action per order that runs its next attempt, and the one that runs a first attempt put off. */
interface RetryScheduler
{
    /** Replaces any pending action of the order with one due at $at. */
    public function scheduleAt(int $orderId, int $at): void;

    public function unschedule(int $orderId): void;

    /** Replaces any put-off first attempt of the order with one due at $at. */
    public function scheduleFirstAt(int $orderId, int $at): void;
}
