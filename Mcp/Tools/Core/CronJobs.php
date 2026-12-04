<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Core;

use Magento\Cron\Model\ConfigInterface as CronConfig;
use Magento\Framework\App\Config\ScopeConfigInterface;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * Cron groups and jobs from the merged crontab.xml (+ schedules configured in
 * core_config_data via config_path), the declaring module, the group settings, and the recent
 * cron_schedule history per job, plus a "is cron actually running" check.
 */
class CronJobs extends CoreTool
{
    private const GROUP_SETTINGS = [
        'schedule_generate_every', 'schedule_ahead_for', 'schedule_lifetime', 'history_cleanup_every',
        'history_success_lifetime', 'history_failure_lifetime', 'use_separate_process',
    ];

    public function name(): string
    {
        return 'cron-jobs';
    }

    public function description(): string
    {
        return 'List Magento cron groups and jobs (from crontab.xml and config_path schedules): schedule expression, class::method, '
            . 'declaring module, and recent cron_schedule runs (status, error message, times). Also reports whether cron is running '
            . 'at all and which jobs are stuck "running" or failing. Use it to debug "my cron job never runs" or to pick a group for a new job.';
    }

    public function properties(): array
    {
        return [
            'job' => ['type' => 'string', 'description' => 'Job code substring or glob, e.g. "indexer_*" or "currency".'],
            'group' => ['type' => 'string', 'description' => 'Only this cron group, e.g. "default", "index", "consumers".'],
            'include_history' => ['type' => 'boolean', 'description' => 'Include the latest cron_schedule rows per job (default true when filtering by job, else false).'],
            'history_limit' => ['type' => 'integer', 'description' => 'History rows per job (default 5).'],
            'only_failing' => ['type' => 'boolean', 'description' => 'Only jobs whose most recent finished run errored or that are stuck (default false).'],
        ];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $om = $context->magento('global');
        $jobFilter = $this->string($arguments, 'job');
        $groupFilter = $this->string($arguments, 'group');
        $onlyFailing = $this->bool($arguments, 'only_failing');
        $withHistory = $this->bool($arguments, 'include_history', $jobFilter !== null || $onlyFailing);
        $historyLimit = $this->int($arguments, 'history_limit', 5, 1, 50);

        try {
            $jobs = (array) $om->get(CronConfig::class)->getJobs();
        } catch (\Throwable $e) {
            throw new ToolException('Could not read cron config (is Magento_Cron enabled?): ' . $e->getMessage());
        }
        $scopeConfig = $om->get(ScopeConfigInterface::class);
        $declared = $this->declaringModules($om, $context);
        $db = $context->database();

        $last = $this->latestPerJob($context);
        $result = ['cron' => $this->liveness($context)];
        $groups = [];
        foreach ($jobs as $group => $groupJobs) {
            if ($groupFilter !== null && $group !== $groupFilter) {
                continue;
            }
            $rows = [];
            foreach ((array) $groupJobs as $code => $job) {
                if (!self::matches((string) $code, $jobFilter)) {
                    continue;
                }
                $schedule = $job['schedule'] ?? null;
                if (isset($job['config_path'])) {
                    $schedule = $scopeConfig->getValue((string) $job['config_path']) ?: ($schedule ?? null);
                }
                $state = $last[$code] ?? null;
                if ($onlyFailing && !($state !== null && ($state['last_status'] === 'error' || $state['stuck']))) {
                    continue;
                }
                $row = array_filter([
                    'job' => (string) $code,
                    'schedule' => $schedule ?: 'NOT SCHEDULED (no schedule and empty config_path value - never runs)',
                    'config_path' => $job['config_path'] ?? null,
                    'run' => ($job['instance'] ?? '?') . '::' . ($job['method'] ?? 'execute'),
                    'module' => $declared[$code] ?? null,
                    'last' => $state !== null ? array_filter($state, static fn ($v) => $v !== null && $v !== false) : null,
                ], static fn ($v) => $v !== null && $v !== []);
                if ($withHistory) {
                    $row['history'] = $db->select(
                        'SELECT status, scheduled_at, executed_at, finished_at, LEFT(messages, 300) AS messages FROM ' . $db->table('cron_schedule')
                        . ' WHERE job_code = ? ORDER BY scheduled_at DESC LIMIT ' . $historyLimit,
                        [(string) $code]
                    );
                }
                $rows[] = $row;
            }
            if ($rows === []) {
                continue;
            }
            $settings = [];
            foreach (self::GROUP_SETTINGS as $setting) {
                $settings[$setting] = $scopeConfig->getValue("system/cron/{$group}/{$setting}");
            }
            $groups[$group] = ['settings' => array_filter($settings, static fn ($v) => $v !== null), 'jobs' => $rows];
        }
        if ($groups === [] && $onlyFailing) {
            return $result + ['groups' => [], 'message' => 'No job has an errored last run or is stuck running.'];
        }
        if ($groups === []) {
            throw new ToolException('No cron jobs match' . ($jobFilter ? " \"{$jobFilter}\"" : '') . ($groupFilter ? " in group {$groupFilter}" : '') . '.');
        }
        $result['groups'] = $groups;
        $result['note'] = 'Run a group by hand: ' . $context->project->environment()->magentoCommand('cron:run --group=<group>') . '. Jobs run in the crontab area; use_separate_process=1 groups run in their own process.';
        return $result;
    }

    private function liveness(ToolContext $context): array
    {
        try {
            $db = $context->database();
            $row = $db->select(
                'SELECT MAX(executed_at) AS last_executed, MAX(created_at) AS last_scheduled, NOW() AS db_now,'
                . " SUM(status = 'pending') AS pending, SUM(status = 'running') AS running, SUM(status = 'error') AS errors, SUM(status = 'missed') AS missed FROM "
                . $db->table('cron_schedule')
            )[0] ?? [];
        } catch (\Throwable $e) {
            return ['error' => 'cron_schedule not readable: ' . $e->getMessage()];
        }
        $last = $row['last_executed'] ?? null;
        $ageMinutes = $last !== null ? (int) round((strtotime((string) $row['db_now']) - strtotime((string) $last)) / 60) : null;
        $row['running_ok'] = $ageMinutes !== null && $ageMinutes <= 10;
        if (!$row['running_ok']) {
            $row['warning'] = $last === null
                ? 'cron_schedule has never executed a job: cron is not installed (' . $context->project->environment()->magentoCommand('cron:install') . ') or never ran.'
                : "Last job executed {$ageMinutes} minutes ago: cron is probably not running.";
        }
        return $row;
    }

    /** @return array<string, array{last_status: ?string, last_finished: ?string, last_error: ?string, stuck: bool}> */
    private function latestPerJob(ToolContext $context): array
    {
        try {
            $db = $context->database();
            $table = $db->table('cron_schedule');
            $rows = $db->select(
                "SELECT c.job_code, c.status, c.finished_at, c.executed_at, LEFT(c.messages, 300) AS messages FROM {$table} c"
                . " JOIN (SELECT job_code, MAX(schedule_id) AS id FROM {$table} WHERE status IN ('success','error','running','missed') GROUP BY job_code) l ON l.id = c.schedule_id"
            );
            $stuck = $db->select("SELECT DISTINCT job_code FROM {$table} WHERE status = 'running' AND executed_at < NOW() - INTERVAL 1 HOUR");
        } catch (\Throwable) {
            return [];
        }
        $stuckCodes = array_flip(array_column($stuck, 'job_code'));
        $out = [];
        foreach ($rows as $r) {
            $out[$r['job_code']] = [
                'last_status' => $r['status'],
                'last_run' => $r['finished_at'] ?? $r['executed_at'],
                'last_error' => $r['status'] === 'error' ? $r['messages'] : null,
                'stuck' => isset($stuckCodes[$r['job_code']]),
            ];
        }
        return $out;
    }

    /** @return array<string, string> job code => module */
    private function declaringModules($om, ToolContext $context): array
    {
        $map = [];
        foreach ($this->configFiles($om, 'crontab.xml', 'global') as $path => $content) {
            if (preg_match_all('/<job\s[^>]*name="([^"]+)"/', $content, $m)) {
                foreach ($m[1] as $code) {
                    $map[$code] = $this->moduleForPath($path) ?? (string) $this->relative($context, $path);
                }
            }
        }
        return $map;
    }
}
