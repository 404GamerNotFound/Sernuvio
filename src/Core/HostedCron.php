<?php
declare(strict_types=1);

namespace Sernuvio\Core;

use RuntimeException;
use Sernuvio\Repositories\CronRepository;

/**
 * Geplante Aufgaben für Webseiten auf einem Hosting-Knoten.
 *
 * Der Planer des Knotens führt sie aus; das Hauptpanel legt sie nur an und
 * zeigt sie. Die Regeln sind die des Knotens (`CronManager::problem()`): auf
 * isolierten Webseiten, und das sind Webseiten auf Knoten immer, gibt es nur
 * Adressen, keine PHP-Skripte.
 *
 * Die Paketgrenze prüft der Hauptserver, bevor er `cron-store` schickt: nur er
 * kennt Besitzer und Paket. Die Grenze je Webseite aus der Konfiguration
 * (`cron.max_tasks_per_website`) prüft der Knoten selbst.
 */
final class HostedCron
{
    public const OPERATIONS = ['cron-status', 'cron-store', 'cron-update', 'cron-toggle', 'cron-run', 'cron-delete', 'cron-runs'];

    private const OUTPUT_LIMIT = 20000;

    // --- Knoten ---------------------------------------------------------

    /** @return array<string, mixed> */
    public static function perform(array $site, string $operation, array $input): array
    {
        if (!CronManager::isEnabled()) {
            throw new RuntimeException(t('flash.cron_off'));
        }
        if ($site['status'] !== 'active') {
            throw new RuntimeException(t('hosting.feature_pending'));
        }
        CronManager::applyTimezone();
        $id = (int) $site['id'];
        $tasks = new CronRepository();
        $manager = new CronManager();

        switch ($operation) {
            case 'cron-status':
                break;
            case 'cron-store':
                $limit = max(1, (int) App::config('cron.max_tasks_per_website', 50));
                if ($tasks->countForWebsite($id) >= $limit) {
                    throw new RuntimeException(t('flash.cron_limit', ['count' => $limit]));
                }
                $data = self::fields($input, $site, $manager);
                $tasks->create($id, $data['name'], $data['type'], $data['target'], $data['arguments'],
                    $data['schedule'], $data['enabled']);
                break;
            case 'cron-update':
                $task = self::task($tasks, $id, $input);
                $data = self::fields($input, $site, $manager);
                $tasks->update((int) $task['id'], $data['name'], $data['type'], $data['target'], $data['arguments'],
                    $data['schedule'], $data['enabled']);
                break;
            case 'cron-toggle':
                $task = self::task($tasks, $id, $input);
                $problem = (int) $task['enabled'] !== 1 ? $manager->problem($task, $site) : '';
                if ($problem !== '') {
                    throw new RuntimeException($problem);
                }
                $tasks->setEnabled((int) $task['id'], (int) $task['enabled'] !== 1);
                break;
            case 'cron-run':
                $task = self::task($tasks, $id, $input);
                if ((string) ($task['running_since'] ?? '') !== '') {
                    throw new RuntimeException(t('flash.cron_busy'));
                }
                $problem = $manager->problem($task, $site);
                if ($problem !== '') {
                    throw new RuntimeException($problem);
                }
                $manager->startTask((int) $task['id']);
                break;
            case 'cron-delete':
                $tasks->delete((int) self::task($tasks, $id, $input)['id']);
                break;
            case 'cron-runs':
                $task = self::task($tasks, $id, $input);
                $runs = [];
                foreach ($tasks->runs((int) $task['id'], (int) App::config('cron.keep_runs', 20)) as $run) {
                    $output = (string) $run['output'];
                    $runs[] = [
                        'status' => (string) $run['status'], 'started_at' => (string) $run['started_at'],
                        'duration_ms' => $run['duration_ms'] === null ? null : (int) $run['duration_ms'],
                        'exit_code' => $run['exit_code'] === null ? null : (int) $run['exit_code'],
                        'source' => (string) $run['source'],
                        'output' => strlen($output) > self::OUTPUT_LIMIT ? '…' . substr($output, -self::OUTPUT_LIMIT) : $output,
                    ];
                }

                return ['task' => self::row($task), 'runs' => $runs];
            default:
                throw new RuntimeException(t('hosting.invalid_request'));
        }

        return self::snapshot($site, $tasks, $manager);
    }

    /** @return array<string, mixed> */
    public static function snapshot(array $site, CronRepository $tasks, CronManager $manager): array
    {
        $list = [];
        $busy = false;
        foreach ($tasks->forWebsite((int) $site['id']) as $task) {
            $problem = $manager->problem($task, $site);
            $row = self::row($task);
            $row['problem'] = $problem;
            $row['next'] = $problem === '' && (int) $task['enabled'] === 1
                ? CronExpression::parse((string) $task['schedule'])->nextRun()?->format('d.m.Y H:i') : null;
            $row['runs'] = array_map(static fn (array $run): array => ['status' => (string) $run['status'],
                'started_at' => (string) $run['started_at']], array_reverse($tasks->runs((int) $task['id'], 8)));
            $busy = $busy || $row['running_since'] !== '';
            $list[] = $row;
        }

        return [
            'tasks' => $list,
            'busy' => $busy,
            'alive' => $manager->schedulerAlive(),
            'last_beat' => $manager->lastBeat()?->format('d.m.Y H:i'),
            'crontab_line' => CronManager::crontabLine(),
            'timezone' => CronManager::timezone(),
        ];
    }

    /** @return array<string, mixed> */
    private static function row(array $task): array
    {
        return [
            'id' => (int) $task['id'], 'name' => (string) $task['name'], 'type' => (string) $task['type'],
            'target' => (string) $task['target'], 'arguments' => (string) ($task['arguments'] ?? ''),
            'schedule' => (string) $task['schedule'], 'enabled' => (int) $task['enabled'],
            'running_since' => (string) ($task['running_since'] ?? ''),
            'last_status' => (string) ($task['last_status'] ?? ''),
            'last_run_at' => (string) ($task['last_run_at'] ?? ''),
            'last_duration_ms' => (int) ($task['last_duration_ms'] ?? 0),
        ];
    }

    /** @return array<string, mixed> */
    private static function task(CronRepository $tasks, int $websiteId, array $input): array
    {
        $task = is_int($input['task'] ?? null) ? $tasks->find($input['task']) : null;
        if ($task === null || (int) $task['website_id'] !== $websiteId) {
            throw new RuntimeException(t('flash.cron_not_found'));
        }

        return $task;
    }

    /** Dieselben Prüfungen wie im CronController. @return array{name: string, type: string, target: string, arguments: string, schedule: string, enabled: bool} */
    private static function fields(array $input, array $site, CronManager $manager): array
    {
        $text = static fn (string $key, int $limit): string => is_string($input[$key] ?? null)
            ? trim(mb_substr($input[$key], 0, $limit)) : '';
        $data = [
            'name' => $text('name', 200),
            'type' => $text('type', 10),
            'target' => $text('target', 2000),
            'arguments' => $text('arguments', 1000),
            'schedule' => trim((string) preg_replace('/\s+/', ' ', $text('schedule', 200))),
            'enabled' => ($input['enabled'] ?? false) === true,
        ];
        if (!CronManager::isValidName($data['name'])) {
            throw new RuntimeException(t('flash.cron_name_invalid'));
        }
        if (!CronManager::isValidType($data['type'])) {
            throw new RuntimeException(t('flash.cron_type_invalid'));
        }
        if (!CronExpression::isValid($data['schedule'])) {
            $problem = CronExpression::problem($data['schedule']);
            throw new RuntimeException(t('flash.cron_schedule_invalid') . ($problem === '' ? '' : ' ' . $problem));
        }
        $problem = $manager->problem($data, $site);
        if ($problem !== '') {
            throw new RuntimeException($problem);
        }

        return $data;
    }

    // --- Hauptserver ----------------------------------------------------

    /** @return array<string, mixed> */
    public static function normalizeTask(mixed $task): ?array
    {
        if (!is_array($task) || !is_int($task['id'] ?? null)) {
            return null;
        }
        $text = static fn (string $key): string => is_string($task[$key] ?? null) ? $task[$key] : '';
        $statuses = [CronManager::STATUS_OK, CronManager::STATUS_FAILED, CronManager::STATUS_TIMEOUT, CronManager::STATUS_RUNNING];

        return [
            'id' => $task['id'], 'name' => $text('name'),
            'type' => CronManager::isValidType($text('type')) ? $text('type') : 'url',
            'target' => $text('target'), 'arguments' => $text('arguments'), 'schedule' => $text('schedule'),
            'enabled' => ($task['enabled'] ?? 0) === 1 ? 1 : 0,
            'running_since' => $text('running_since'),
            'last_status' => in_array($text('last_status'), $statuses, true) ? $text('last_status') : '',
            'last_run_at' => $text('last_run_at'),
            'last_duration_ms' => is_int($task['last_duration_ms'] ?? null) ? max(0, $task['last_duration_ms']) : 0,
            'problem' => $text('problem'),
            'next' => $text('next') === '' ? null : $text('next'),
            'runs' => array_values(array_map(static fn (array $run): array => [
                'status' => in_array($run['status'] ?? null, $statuses, true) ? $run['status'] : '',
                'started_at' => is_string($run['started_at'] ?? null) ? $run['started_at'] : '',
            ], array_filter(is_array($task['runs'] ?? null) ? $task['runs'] : [], 'is_array'))),
        ];
    }

    /** @return array<string, mixed> */
    public static function normalize(array $data): array
    {
        $tasks = array_values(array_filter(array_map([self::class, 'normalizeTask'],
            is_array($data['tasks'] ?? null) ? $data['tasks'] : [])));

        return [
            'tasks' => $tasks,
            'busy' => ($data['busy'] ?? false) === true,
            'alive' => ($data['alive'] ?? false) === true,
            'last_beat' => is_string($data['last_beat'] ?? null) ? $data['last_beat'] : null,
            'crontab_line' => is_string($data['crontab_line'] ?? null) ? $data['crontab_line'] : '',
            'timezone' => is_string($data['timezone'] ?? null) ? $data['timezone'] : '',
            'count' => count($tasks),
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function normalizeRuns(mixed $runs): array
    {
        $list = [];
        foreach (is_array($runs) ? $runs : [] as $run) {
            if (!is_array($run)) {
                continue;
            }
            $list[] = [
                'status' => is_string($run['status'] ?? null) ? $run['status'] : '',
                'started_at' => is_string($run['started_at'] ?? null) ? $run['started_at'] : '',
                'duration_ms' => is_int($run['duration_ms'] ?? null) ? $run['duration_ms'] : null,
                'exit_code' => is_int($run['exit_code'] ?? null) ? $run['exit_code'] : null,
                'source' => in_array($run['source'] ?? null, ['schedule', 'manual'], true) ? $run['source'] : 'schedule',
                'output' => is_string($run['output'] ?? null) ? $run['output'] : '',
            ];
        }

        return $list;
    }
}
