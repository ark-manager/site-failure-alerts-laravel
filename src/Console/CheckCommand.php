<?php

declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts\Console;

use AgencyResourceKeeper\SiteFailureAlerts\Watch;
use Illuminate\Console\Command;

final class CheckCommand extends Command
{
    protected $signature = 'site-failure-alerts:check';

    protected $description = 'Run the silent failure checks now and send an alert if something changed';

    public function handle(Watch $watch): int
    {
        $r = $watch->run('command');
        if (!$r['ran']) {
            $this->warn('Another check is running right now; nothing done.');
            return self::SUCCESS;
        }
        if (!$r['problems']) {
            $this->info('No silent failures found.');
        }
        foreach ($r['problems'] as $k => $text) {
            $this->line('<fg=red>• ' . (Watch::LABELS[$k] ?? $k) . '</> — ' . $text);
        }
        foreach ($r['cleared'] as $k) {
            $this->line('<fg=green>✓ ' . (Watch::LABELS[$k] ?? $k) . '</> — back to normal.');
        }
        if ($r['new'] || $r['cleared']) {
            $this->line($r['sent'] ? 'Alert sent.' : '<fg=yellow>The alert could not be sent; it will be tried again on the next run.</>');
        }
        return self::SUCCESS;
    }
}
