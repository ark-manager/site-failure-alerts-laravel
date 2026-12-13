<?php

declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts;

/**
 * The rules: plain thresholds the owner sets. No learning, no scoring — a reading either
 * crosses the line the owner chose or it does not. Pure PHP (no framework, no database,
 * no HTTP), so it can be proven without Laravel: see tests/rules_test.php.
 */
final class Rules
{
    /** Every check this package knows, in the order the e-mail and the status command show them. */
    public const CHECKS = ['scheduler', 'queue', 'failed', 'mail', 'home'];

    /** A home page with fewer visible characters than this, while answering 200, is treated as blank. */
    public const BLANK_TEXT_CHARS = 50;

    /** @return array<string,mixed> */
    public static function defaults(): array
    {
        return [
            'enabled'           => array_fill_keys(self::CHECKS, true),
            'scheduler_minutes' => 15,
            'queue_minutes'     => 30,
            'queue_size'        => 1000,
            'failed_24h'        => 1,
            'mail_failed_min'   => 1,
        ];
    }

    /**
     * Clamp whatever the config holds into sane numbers.
     *
     * @param mixed $in
     * @return array<string,mixed>
     */
    public static function normalise($in): array
    {
        $d   = self::defaults();
        $in  = is_array($in) ? $in : [];
        $out = $d;
        $en  = isset($in['enabled']) && is_array($in['enabled']) ? $in['enabled'] : $d['enabled'];
        foreach (self::CHECKS as $c) {
            $out['enabled'][$c] = array_key_exists($c, $en) ? (bool) $en[$c] : true;
        }
        $out['scheduler_minutes'] = self::clamp($in['scheduler_minutes'] ?? $d['scheduler_minutes'], 3, 1440);
        $out['queue_minutes']     = self::clamp($in['queue_minutes'] ?? $d['queue_minutes'], 1, 10080);
        $out['queue_size']        = self::clamp($in['queue_size'] ?? $d['queue_size'], 1, 10000000);
        $out['failed_24h']        = self::clamp($in['failed_24h'] ?? $d['failed_24h'], 1, 100000);
        $out['mail_failed_min']   = self::clamp($in['mail_failed_min'] ?? $d['mail_failed_min'], 1, 100000);
        return $out;
    }

    /**
     * Turn readings into problems. A null reading = not measured here, never a problem.
     *
     * @param array<string,mixed> $r
     * @param array<string,mixed> $s Normalised settings.
     * @return array<string,string> check => what the owner reads
     */
    public static function evaluate(array $r, array $s): array
    {
        $on = $s['enabled'];
        $p  = [];

        // 1. The scheduler stopped (or never started). Nothing scheduled runs: reports,
        //    clean-ups, renewals, and the queue jobs the scheduler dispatches.
        $sc = $r['scheduler'] ?? null;
        if (!empty($on['scheduler']) && is_array($sc)) {
            if ($sc['last_age_min'] === null) {
                if ($sc['watching_for_min'] >= $s['scheduler_minutes']) {
                    $p['scheduler'] = sprintf(
                        'The scheduler has not run once in the %d minutes since this check was installed. Make sure the server runs "php artisan schedule:run" every minute (or "schedule:work").',
                        $sc['watching_for_min']
                    );
                }
            } elseif ($sc['last_age_min'] >= $s['scheduler_minutes']) {
                $p['scheduler'] = sprintf(
                    'The scheduler last ran %d minutes ago. Scheduled tasks are not running: check the cron entry for "php artisan schedule:run".',
                    $sc['last_age_min']
                );
            }
        }

        // 2. The queue is not being worked.
        $q = $r['queue'] ?? null;
        if (!empty($on['queue']) && is_array($q)) {
            $why = [];
            if ($q['oldest_age_min'] !== null && $q['oldest_age_min'] >= $s['queue_minutes']) {
                $why[] = sprintf('the oldest waiting job has been there for %d minutes', $q['oldest_age_min']);
            }
            if ($q['size'] !== null && $q['size'] >= $s['queue_size']) {
                $why[] = sprintf('%d jobs are waiting', $q['size']);
            }
            if ($why) {
                $p['queue'] = sprintf(
                    'The "%s" queue is not keeping up: %s. Check that a queue worker is running.',
                    $q['name'],
                    implode(' and ', $why)
                );
            }
        }

        // 3. Jobs are failing.
        $f = $r['failed'] ?? null;
        if (!empty($on['failed']) && is_array($f) && $f['n_24h'] >= $s['failed_24h']) {
            $p['failed'] = sprintf(
                '%d queued %s failed in the last 24 hours. See "php artisan queue:failed".',
                $f['n_24h'],
                $f['n_24h'] === 1 ? 'job' : 'jobs'
            );
        }

        // 4. E-mails are failing.
        $m = $r['mail'] ?? null;
        if (!empty($on['mail']) && is_array($m) && $m['failed_24h'] >= $s['mail_failed_min']) {
            $p['mail'] = sprintf(
                '%d %s from this application failed to send in the last 24 hours. Notifications to customers may not be arriving.',
                $m['failed_24h'],
                $m['failed_24h'] === 1 ? 'e-mail' : 'e-mails'
            );
        }

        // 5. The home page does not answer properly.
        $h = $r['home'] ?? null;
        if (!empty($on['home']) && is_array($h)) {
            if ($h['error'] !== '') {
                $p['home'] = sprintf('The home page did not answer (%s).', $h['error']);
            } elseif ($h['code'] !== 200) {
                $p['home'] = sprintf('The home page answered with error %d.', $h['code']);
            } elseif ($h['html'] && $h['text_n'] < self::BLANK_TEXT_CHARS) {
                $p['home'] = 'The home page opens but shows almost nothing (a blank page).';
            }
        }

        return $p;
    }

    /**
     * What to send: problems new since the last run, and the ones that cleared.
     *
     * @param array<string,string> $problems Now.
     * @param array<string,int>    $open     Open since (timestamp), from the last run.
     * @return array{new: array<string,string>, cleared: list<string>, open: array<string,int>}
     */
    public static function diff(array $problems, array $open, int $now): array
    {
        $new = [];
        $cleared = [];
        $next = [];
        foreach ($problems as $k => $text) {
            if (!isset($open[$k])) {
                $new[$k] = $text;
            }
            $next[$k] = isset($open[$k]) ? (int) $open[$k] : $now;
        }
        foreach ($open as $k => $since) {
            if (!isset($problems[$k])) {
                $cleared[] = (string) $k;
            }
        }
        return ['new' => $new, 'cleared' => $cleared, 'open' => $next];
    }

    /** Visible text length of an HTML page: tags, scripts and styles removed. */
    public static function visibleTextLength(string $html): int
    {
        $t = preg_replace('#<(script|style|noscript|template)\b[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $t = strip_tags($t);
        $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $t = preg_replace('/\s+/u', ' ', $t) ?? $t;
        return mb_strlen(trim($t));
    }

    /** @param mixed $v */
    private static function clamp($v, int $lo, int $hi): int
    {
        $n = is_numeric($v) ? (int) $v : $lo;
        return max($lo, min($hi, $n));
    }
}
