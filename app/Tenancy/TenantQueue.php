<?php

namespace App\Tenancy;

use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Queue;

/**
 * Queued work (jobs, queued mail and notifications, queued listeners) runs as the tenant
 * it was dispatched under.
 *
 * The tenant id is written into every queue payload. When a worker starts a job it switches
 * to that tenant, and switches back to the previous one when the job ends. Switching back
 * (rather than clearing) matters for the sync driver, which runs jobs inside the request.
 */
final class TenantQueue
{
    /** @var array<int, int|null> tenants to restore, one per running job */
    private static array $stack = [];

    public static function register(): void
    {
        Queue::createPayloadUsing(function () {
            return TenantContext::active() ? ['tenant_id' => TenantContext::id()] : [];
        });

        Event::listen(JobProcessing::class, function (JobProcessing $event) {
            self::$stack[] = TenantContext::id();
            $tenantId = $event->job->payload()['tenant_id'] ?? null;
            TenantContext::set($tenantId === null ? null : (int) $tenantId);
        });

        $restore = function () {
            if (self::$stack) {
                TenantContext::set(array_pop(self::$stack));
            }
        };
        Event::listen(JobProcessed::class, $restore);
        Event::listen(JobFailed::class, $restore);
        Event::listen(JobExceptionOccurred::class, $restore);
    }
}
