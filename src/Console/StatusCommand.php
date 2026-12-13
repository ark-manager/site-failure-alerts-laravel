<?php

declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts\Console;

use AgencyResourceKeeper\SiteFailureAlerts\Readings;
use AgencyResourceKeeper\SiteFailureAlerts\Rules;
use AgencyResourceKeeper\SiteFailureAlerts\Store;
use AgencyResourceKeeper\SiteFailureAlerts\Watch;
use Illuminate\Console\Command;

final class StatusCommand extends Command
{
    protected $signature = 'site-failure-alerts:status';

    protected $description = 'Show what the silent failure checks read, without sending anything';

    public function handle(Watch $watch, Readings $readings, Store $store): int
    {
        $now      = time();
        $state    = $store->state();
        $settings = $watch->settings();
        $r        = $readings->collect($settings, $state + ['watching_since' => $now], $now);
        $problems = Rules::evaluate($r, $settings);

        $rows = [];
        foreach (Rules::CHECKS as $k) {
            $rows[] = [
                Watch::LABELS[$k],
                $settings['enabled'][$k] ? ($r[$k] === null ? 'not measured here' : (isset($problems[$k]) ? 'PROBLEM' : 'ok')) : 'off',
                $r[$k] === null ? '' : json_encode($r[$k]),
            ];
        }
        $this->table(['Check', 'Status', 'Reading'], $rows);
        foreach ($problems as $k => $text) {
            $this->line('<fg=red>• ' . Watch::LABELS[$k] . '</> — ' . $text);
        }
        $to = $watch->recipients();
        $this->line('Alerts go to: ' . ($to ? implode(', ', $to) : 'the log only (set SITE_FAILURE_ALERTS_TO)'));
        $this->line('Last run: ' . (isset($state['last_run']) ? date('Y-m-d H:i:s', (int) $state['last_run']) . ' (' . ($state['last_from'] ?? '?') . ')' : 'never'));
        return self::SUCCESS;
    }
}
