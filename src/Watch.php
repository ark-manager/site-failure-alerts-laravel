<?php

declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * One run: read, compare with the owner's thresholds, tell what changed (new problems and
 * the ones that are back to normal), remember what is open. Never tells the same open
 * problem twice.
 */
final class Watch
{
    public const LABELS = [
        'scheduler' => 'Scheduler',
        'queue'     => 'Queue',
        'failed'    => 'Failed jobs',
        'mail'      => 'E-mail',
        'home'      => 'Home page',
    ];

    public function __construct(private Readings $readings, private Store $store)
    {
    }

    /** @return array<string,mixed> */
    public function settings(): array
    {
        return Rules::normalise((array) config('site-failure-alerts.checks', []));
    }

    /** @return list<string> */
    public function recipients(): array
    {
        $raw = config('site-failure-alerts.recipients');
        $list = is_array($raw) ? $raw : preg_split('/[\s,;]+/', (string) $raw);
        $out = [];
        foreach ($list ?: [] as $a) {
            $a = trim((string) $a);
            if ($a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL)) {
                $out[] = $a;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * @return array{ran: bool, problems?: array<string,string>, new?: array<string,string>, cleared?: list<string>, sent?: bool}
     */
    public function run(string $source, ?int $now = null, array $skip = []): array
    {
        $now ??= time();
        $res = $this->store->exclusively(function () use ($source, $now, $skip): array {
            $state = $this->store->state();
            $state['watching_since'] ??= $now;

            $settings = $this->settings();
            foreach ($skip as $k) {
                $settings['enabled'][$k] = false;
            }
            $readings = $this->readings->collect($settings, $state, $now);
            $problems = Rules::evaluate($readings, $settings);
            // A check skipped in this run keeps what the last run found: skipping is not "back to normal".
            $texts = (array) ($state['texts'] ?? []);
            foreach ($skip as $k) {
                if (isset($state['open'][$k], $texts[$k])) {
                    $problems[$k] = (string) $texts[$k];
                }
            }
            $state['texts'] = $problems;
            $d = Rules::diff($problems, (array) ($state['open'] ?? []), $now);

            $sent = false;
            if ($d['new'] || $d['cleared']) {
                $sent = $this->tell($d['new'], $d['cleared'], $problems);
                if (!$sent) {
                    // The alert could not leave: keep the change pending so the next run tries again.
                    $d['open'] = (array) ($state['open'] ?? []);
                }
            }

            $state['open']      = $d['open'];
            $state['last_run']  = $now;
            $state['last_from'] = $source;
            $this->store->saveState($state);

            return ['ran' => true, 'problems' => $problems, 'new' => $d['new'], 'cleared' => $d['cleared'], 'sent' => $sent];
        });
        return $res ?? ['ran' => false];
    }

    /**
     * @param array<string,string> $new
     * @param list<string>         $cleared
     * @param array<string,string> $all
     */
    private function tell(array $new, array $cleared, array $all): bool
    {
        $app  = (string) config('app.name', 'Laravel');
        $host = (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: $app);

        $lines = [];
        foreach ($new as $k => $text) {
            Log::warning('[Site Failure Alerts] ' . (self::LABELS[$k] ?? $k) . ': ' . $text);
            $lines[] = '• ' . (self::LABELS[$k] ?? $k) . ' — ' . $text;
        }
        foreach ($cleared as $k) {
            Log::info('[Site Failure Alerts] ' . (self::LABELS[$k] ?? $k) . ': back to normal.');
            $lines[] = '✓ ' . (self::LABELS[$k] ?? $k) . ' — back to normal.';
        }
        $still = array_diff_key($all, $new);
        if ($still) {
            $lines[] = '';
            $lines[] = 'Still open:';
            foreach ($still as $k => $text) {
                $lines[] = '• ' . (self::LABELS[$k] ?? $k) . ' — ' . $text;
            }
        }

        $subject = $new
            ? sprintf('[%s] %d silent %s found', $host, count($new), count($new) === 1 ? 'failure' : 'failures')
            : sprintf('[%s] back to normal', $host);

        $body = implode("\n", $lines) . "\n\n"
            . "— Site Failure Alerts on {$host}\n\n"
            . "Looking after many client applications? Agency Resource Keeper reads every site and server\n"
            . "against its own normal and gives your team one prioritised list: https://www.ark-manager.com/\n";

        return $this->send($subject, $body);
    }

    public function send(string $subject, string $body): bool
    {
        $to = $this->recipients();
        if (!$to) {
            Log::warning('[Site Failure Alerts] no recipients set (SITE_FAILURE_ALERTS_TO): alert written to the log only.');
            return true; // nothing to retry: the log line is the alert
        }
        try {
            Mail::raw($body, function ($m) use ($to, $subject): void {
                $m->to($to)->subject($subject);
            });
            return true;
        } catch (Throwable $e) {
            $this->store->recordMailFailure(time());
            Log::error('[Site Failure Alerts] could not send the alert e-mail: ' . $e->getMessage());
            return false;
        }
    }
}
