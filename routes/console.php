<?php

use App\Jobs\DeliverNotificationEmail;
use App\Services\Attendance\WorkModeService;
use App\Services\Biometrics\BiometricAdmsGatewayForwarder;
use App\Services\Biometrics\BiometricAdmsGatewayQueue;
use App\Services\Employees\ApprovalReminderService;
use App\Services\Employees\AutomationControlService;
use App\Services\Employees\LeaveBalanceService;
use App\Services\Employees\NoticeManagementService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('attendance:reconcile-expired-work-modes')->everyMinute()->withoutOverlapping();
Schedule::command('attendance:close-stale-system-work')->everyMinute()->withoutOverlapping();
Schedule::command('task-time:reconcile-expired')->everyMinute()->withoutOverlapping();
Schedule::command('biometric:gateway:forward')->everyMinute()->withoutOverlapping()
    ->when(fn (): bool => (bool) config('biometric-adms-gateway.enabled'));

Artisan::command('biometric:gateway:forward', function (BiometricAdmsGatewayForwarder $forwarder): void {
    $result = $forwarder->forwardPending();
    $this->info("Forwarded {$result['forwarded_batches']} batch(es); {$result['pending_batches']} remain queued.");
    if ($result['blocked']) {
        $this->warn('A batch was retained for retry or configuration review.');
    }
})->purpose('Forward durable encrypted office ADMS batches to the authenticated HRMS ingestion API');

Artisan::command('biometric:gateway:status', function (BiometricAdmsGatewayQueue $queue): void {
    $status = $queue->status();
    $this->line('Gateway: '.(config('biometric-adms-gateway.enabled') ? 'enabled by configuration' : 'disabled'));
    $this->line('Encrypted batches pending: '.$status['pending_batches']);
    $this->line('Encrypted queue size (bytes): '.$status['queued_bytes']);
    $this->line('Oldest queued at (UTC): '.($status['oldest_queued_at'] ?? 'none'));
})->purpose('Show privacy-safe local ADMS gateway queue health');

Artisan::command('attendance:close-stale-system-work', function (WorkModeService $workModes): void {
    $closed = $workModes->closeAllStaleSystemWorkOnHeartbeatLoss();
    $this->info("Closed {$closed} stale attendance session(s) on heartbeat loss.");
})->purpose('Close open attendance sessions whose desktop heartbeat exceeded the grace window');

Artisan::command('notifications:dispatch', function (): void {
    if (config('queue.default') !== 'database') {
        $this->warn('Database queue is required for notification delivery.');

        return;
    }
    DB::table('notifications')->where('channel', 'email')->whereIn('delivery_status', ['pending', 'failed'])
        ->where('attempt_count', '<', 3)->where('next_attempt_at_utc', '<=', now('UTC'))
        ->orderBy('next_attempt_at_utc')->limit(100)->pluck('id')
        ->each(fn (string $id) => DeliverNotificationEmail::dispatch($id));
})->purpose('Queue eligible notification emails from durable database records');

Schedule::command('notifications:dispatch')->everyMinute()->withoutOverlapping();

Artisan::command('notifications:remind', function (ApprovalReminderService $reminders): void {
    $this->info($reminders->run().' eligible reminders processed.');
})->purpose('Publish configured pending approval reminders');

Artisan::command('automation:run', function (AutomationControlService $automations): void {
    $this->info($automations->runDue().' automation execution(s) completed.');
})->purpose('Run configured, allowlisted reminder automations and record execution history');

Schedule::command('automation:run')->everyMinute()->withoutOverlapping();

Artisan::command('notices:dispatch', function (NoticeManagementService $notices): void {
    $this->info($notices->dispatchDueNotices().' scheduled notice(s) published.');
})->purpose('Publish scheduled company notices and notify eligible employees');

Schedule::command('notices:dispatch')->everyMinute()->withoutOverlapping();

Artisan::command('leave:accrue {month?}', function (LeaveBalanceService $balances): void {
    $month = $this->argument('month')
        ?? CarbonImmutable::now('UTC')->startOfMonth()->subMonth()->format('Y-m');
    $this->info($balances->accrueMonth((string) $month).' leave balances accrued for '.$month.'.');
})->purpose('Accrue monthly leave using active, approved, effective-dated leave policies');

Schedule::command('leave:accrue')->monthlyOn(1, '02:00')->timezone('UTC')->withoutOverlapping();

Artisan::command('biometric:purge-expired-historical-import-sources', function (): void {
    $cutoff = CarbonImmutable::now('UTC');
    $deletedChunks = 0;

    do {
        $importIds = DB::table('biometric_historical_imports')
            ->whereIn('status', ['completed', 'completed_with_errors'])
            ->whereNotNull('source_retention_until')
            ->where('source_retention_until', '<=', $cutoff->format('Y-m-d H:i:s.u'))
            ->whereExists(function ($query): void {
                $query->selectRaw('1')
                    ->from('biometric_historical_import_chunks')
                    ->whereColumn('biometric_historical_import_chunks.historical_import_id', 'biometric_historical_imports.id');
            })
            ->orderBy('id')->limit(100)->pluck('id')->all();

        if ($importIds === []) {
            break;
        }

        $deletedChunks += DB::transaction(function () use ($importIds, $cutoff): int {
            $eligibleIds = DB::table('biometric_historical_imports')
                ->whereIn('id', $importIds)
                ->whereIn('status', ['completed', 'completed_with_errors'])
                ->whereNotNull('source_retention_until')
                ->where('source_retention_until', '<=', $cutoff->format('Y-m-d H:i:s.u'))
                ->lockForUpdate()->pluck('id')->all();

            return $eligibleIds === [] ? 0 : DB::table('biometric_historical_import_chunks')
                ->whereIn('historical_import_id', $eligibleIds)->delete();
        }, 3);
    } while ($importIds !== []);

    $this->info("Purged {$deletedChunks} expired encrypted attendance source chunk(s).");
})->purpose('Remove only expired source-file chunks for completed historical attendance imports');

Schedule::command('biometric:purge-expired-historical-import-sources')->dailyAt('02:30')->timezone('UTC')->withoutOverlapping();
