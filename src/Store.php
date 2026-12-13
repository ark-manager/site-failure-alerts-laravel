<?php

declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts;

/**
 * Small files under storage/app/site-failure-alerts: no migration, no cache dependency
 * (a cache:clear must not make the watch forget what it already told you).
 * Nothing personal is ever written: timestamps and the problem keys only.
 */
final class Store
{
    private string $dir;

    public function __construct(string $dir)
    {
        $this->dir = rtrim($dir, '/\\');
    }

    public function dir(): string
    {
        if (!is_dir($this->dir)) {
            @mkdir($this->dir, 0775, true);
        }
        return $this->dir;
    }

    public function path(string $name): string
    {
        return $this->dir() . DIRECTORY_SEPARATOR . $name;
    }

    /** @return array<string,mixed> */
    public function state(): array
    {
        $f = $this->path('state.json');
        $raw = is_file($f) ? @file_get_contents($f) : false;
        $s = is_string($raw) ? json_decode($raw, true) : null;
        return is_array($s) ? $s : [];
    }

    /** @param array<string,mixed> $s */
    public function saveState(array $s): void
    {
        $f = $this->path('state.json');
        $tmp = $f . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, json_encode($s, JSON_PRETTY_PRINT)) !== false) {
            @rename($tmp, $f);
        }
    }

    /** The scheduler's heartbeat: touched every minute by the scheduler itself. */
    public function beat(int $now): void
    {
        @file_put_contents($this->path('heartbeat'), (string) $now);
    }

    public function lastBeat(): ?int
    {
        $f = $this->path('heartbeat');
        $raw = is_file($f) ? @file_get_contents($f) : false;
        return is_string($raw) && ctype_digit(trim($raw)) ? (int) trim($raw) : null;
    }

    /** One line per failed e-mail: the time only. */
    public function recordMailFailure(int $now): void
    {
        @file_put_contents($this->path('mail_failures'), $now . "\n", FILE_APPEND | LOCK_EX);
    }

    /** Failed e-mails in the last 24 hours; older lines are dropped. */
    public function mailFailures24h(int $now): int
    {
        $f = $this->path('mail_failures');
        if (!is_file($f)) {
            return 0;
        }
        $keep = [];
        foreach (@file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            $t = (int) $line;
            if ($t >= $now - 86400) {
                $keep[] = $t;
            }
        }
        @file_put_contents($f, $keep ? implode("\n", $keep) . "\n" : '', LOCK_EX);
        return count($keep);
    }

    /**
     * Run $fn only if no other run holds the lock (the scheduler and a web request
     * may both decide to check at the same moment: only one may send).
     *
     * @template T
     * @param callable():T $fn
     * @return T|null
     */
    public function exclusively(callable $fn)
    {
        $h = @fopen($this->path('lock'), 'c');
        if ($h === false) {
            return null;
        }
        try {
            if (!flock($h, LOCK_EX | LOCK_NB)) {
                return null;
            }
            try {
                return $fn();
            } finally {
                flock($h, LOCK_UN);
            }
        } finally {
            fclose($h);
        }
    }
}
