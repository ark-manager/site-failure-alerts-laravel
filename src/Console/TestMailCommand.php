<?php

declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts\Console;

use AgencyResourceKeeper\SiteFailureAlerts\Watch;
use Illuminate\Console\Command;

final class TestMailCommand extends Command
{
    protected $signature = 'site-failure-alerts:test-mail';

    protected $description = 'Send a test alert to the configured recipients';

    public function handle(Watch $watch): int
    {
        $to = $watch->recipients();
        if (!$to) {
            $this->error('No recipients: set SITE_FAILURE_ALERTS_TO in .env.');
            return self::FAILURE;
        }
        $ok = $watch->send(
            '[' . (parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.name')) . '] Site Failure Alerts test',
            "This is a test. When a silent failure is found, the alert will arrive like this one.\n"
        );
        $ok ? $this->info('Test e-mail sent to ' . implode(', ', $to) . '.') : $this->error('The test e-mail could not be sent: see the log.');
        return $ok ? self::SUCCESS : self::FAILURE;
    }
}
