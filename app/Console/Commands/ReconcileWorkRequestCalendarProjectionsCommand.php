<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\WorkRequestCalendarProjectionReconciler;
use Illuminate\Console\Command;

final class ReconcileWorkRequestCalendarProjectionsCommand extends Command
{
    protected $signature = 'work-requests:reconcile-calendar-projections {--limit=200 : Maximum drifted terminal work requests to inspect per run}';

    protected $description = 'Idempotently reconcile missing or drifted Calendar deadline projections for terminal work requests';

    public function handle(WorkRequestCalendarProjectionReconciler $reconciler): int
    {
        $limit = max(1, (int) $this->option('limit'));
        $result = $reconciler->reconcilePending($limit);

        $this->info(sprintf(
            'Work request Calendar projection reconciliation complete: checked=%d reconciled=%d failed=%d.',
            $result['checked'],
            $result['reconciled'],
            $result['failed'],
        ));

        return $result['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
