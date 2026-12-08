<?php

namespace App\Console\Commands;

use App\Billing\BillingLifecycle;
use App\Constants\BusinessStatus;
use App\Models\Business;
use Illuminate\Console\Command;

/** Daily: suspend businesses whose subscription lapsed past the grace period, lift our suspensions once covered. */
class EnforceBilling extends Command
{
    protected $signature = 'saas:enforce-billing';

    protected $description = 'Suspend businesses with a lapsed subscription and reactivate the ones that paid';

    public function handle(BillingLifecycle $lifecycle): int
    {
        $counts = [BillingLifecycle::SUSPENDED => 0, BillingLifecycle::REACTIVATED => 0];
        Business::query()
            ->where(fn($q) => $q->whereIn('status', BusinessStatus::OPERATING)->orWhereNull('status')
                ->orWhere(fn($q) => $q->where('status', BusinessStatus::SUSPENDED)->whereNotNull('billing_suspended_at')))
            ->chunkById(200, function ($businesses) use ($lifecycle, &$counts) {
                foreach ($businesses as $business) {
                    try {
                        $result = $lifecycle->apply($business);
                    } catch (\Throwable $e) {
                        report($e);
                        continue;
                    }
                    if ($result) {
                        $counts[$result]++;
                    }
                }
            });

        $this->info("Suspended {$counts[BillingLifecycle::SUSPENDED]}, reactivated {$counts[BillingLifecycle::REACTIVATED]}.");
        return self::SUCCESS;
    }
}
