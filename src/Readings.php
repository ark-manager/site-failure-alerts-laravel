<?php

declare(strict_types=1);

namespace AgencyResourceKeeper\SiteFailureAlerts;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * What the checks read. Counts and dates only — never the payload of a job, the body of an
 * e-mail or any customer data. A reading this application cannot give is null ("not
 * measured here"), never zero.
 */
final class Readings
{
    public function __construct(private Application $app, private Store $store)
    {
    }

    /**
     * @param array<string,mixed> $settings Normalised.
     * @param array<string,mixed> $state
     * @return array<string,mixed>
     */
    public function collect(array $settings, array $state, int $now): array
    {
        $on = $settings['enabled'];
        return [
            'scheduler' => !empty($on['scheduler']) ? $this->scheduler($state, $now) : null,
            'queue'     => !empty($on['queue']) ? $this->queue($now) : null,
            'failed'    => !empty($on['failed']) ? $this->failed($now) : null,
            'mail'      => !empty($on['mail']) ? ['failed_24h' => $this->store->mailFailures24h($now)] : null,
            'home'      => !empty($on['home']) ? $this->home() : null,
        ];
    }

    /**
     * @param array<string,mixed> $state
     * @return array{last_age_min: ?int, watching_for_min: int}
     */
    public function scheduler(array $state, int $now): array
    {
        $beat  = $this->store->lastBeat();
        $since = isset($state['watching_since']) ? (int) $state['watching_since'] : $now;
        return [
            'last_age_min'     => $beat === null ? null : intdiv(max(0, $now - $beat), 60),
            'watching_for_min' => intdiv(max(0, $now - $since), 60),
        ];
    }

    /** @return array{name: string, size: ?int, oldest_age_min: ?int}|null */
    public function queue(int $now): ?array
    {
        // The package config holds null when the env variables are not set: fall back explicitly.
        $conn   = (string) (config('site-failure-alerts.queue.connection') ?: config('queue.default'));
        $driver = (string) config("queue.connections.$conn.driver", '');
        if ($driver === '' || $driver === 'sync' || $driver === 'null') {
            return null; // jobs run inline or are dropped: there is no queue to fall behind
        }
        $name = (string) (config('site-failure-alerts.queue.name') ?: config("queue.connections.$conn.queue") ?: 'default');

        $size = null;
        try {
            $size = (int) Queue::connection($conn)->size($name);
        } catch (Throwable) {
            $size = null;
        }

        $oldest = null;
        if ($driver === 'database') {
            try {
                $table = (string) config("queue.connections.$conn.table", 'jobs');
                $min = DB::connection(config("queue.connections.$conn.connection"))
                    ->table($table)
                    ->where('queue', $name)
                    ->whereNull('reserved_at')
                    ->where('available_at', '<=', $now)
                    ->min('available_at');
                $oldest = $min === null ? null : intdiv(max(0, $now - (int) $min), 60);
            } catch (Throwable) {
                $oldest = null;
            }
        }

        if ($size === null && $oldest === null) {
            return null;
        }
        return ['name' => $name, 'size' => $size, 'oldest_age_min' => $oldest];
    }

    /** @return array{n_24h: int}|null */
    public function failed(int $now): ?array
    {
        $driver = (string) config('queue.failed.driver', '');
        if (!in_array($driver, ['database', 'database-uuids'], true)) {
            return null;
        }
        try {
            $db    = DB::connection(config('queue.failed.database'));
            $table = (string) config('queue.failed.table', 'failed_jobs');
            if (!$db->getSchemaBuilder()->hasTable($table)) {
                return null;
            }
            $n = $db->table($table)->where('failed_at', '>=', date('Y-m-d H:i:s', $now - 86400))->count();
            return ['n_24h' => (int) $n];
        } catch (Throwable) {
            return null;
        }
    }

    /** @return array{code: int, text_n: int, html: bool, error: string}|null */
    public function home(): ?array
    {
        $url = (string) (config('site-failure-alerts.home_url') ?: config('app.url'));
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return null;
        }
        try {
            $res = Http::timeout(20)
                ->withHeaders(['User-Agent' => 'Site Failure Alerts (self-check)'])
                ->withOptions(['verify' => (bool) config('site-failure-alerts.verify_tls', true)])
                ->get($url);
            $type = (string) $res->header('Content-Type');
            $html = $type === '' || stripos($type, 'html') !== false;
            return [
                'code'   => $res->status(),
                'text_n' => $html ? Rules::visibleTextLength($res->body()) : 0,
                'html'   => $html,
                'error'  => '',
            ];
        } catch (Throwable $e) {
            $msg = preg_replace('/\s+/', ' ', $e->getMessage()) ?? '';
            $msg = preg_replace('/\s*\(see https?:[^)]*\).*$/', '', $msg) ?? $msg; // cURL's help link adds nothing
            return ['code' => 0, 'text_n' => 0, 'html' => true, 'error' => mb_substr($msg, 0, 160)];
        }
    }
}
