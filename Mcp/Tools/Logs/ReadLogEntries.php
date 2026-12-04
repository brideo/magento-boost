<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Logs;

use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\LogReader;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 */
class ReadLogEntries extends Tool
{
    public function name(): string
    {
        return 'read-log-entries';
    }

    public function description(): string
    {
        return 'Read the last N entries of a Magento log in var/log (system, exception, debug, cron, support_report, payment, or any module log), correctly grouping multi-line entries such as stack traces. '
            . 'Call with "list": true to see which log files exist with their size and last modification time. Filter by "level" (e.g. ERROR) or a "contains" substring.';
    }

    public function properties(): array
    {
        return [
            'entries' => ['type' => 'integer', 'description' => 'Number of entries to return (default 10, max 200).'],
            'file' => ['type' => 'string', 'description' => 'Log file name in var/log, with or without ".log" (default "system"). Examples: exception, debug, cron, my_module.'],
            'level' => ['type' => 'string', 'description' => 'Only entries at this level or above: DEBUG, INFO, NOTICE, WARNING, ERROR, CRITICAL.'],
            'contains' => ['type' => 'string', 'description' => 'Only entries containing this text (case-insensitive).'],
            'list' => ['type' => 'boolean', 'description' => 'List the available log files instead of reading one.'],
        ];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $dir = $context->project->path('var/log');
        if ($this->bool($arguments, 'list')) {
            $files = [];
            foreach (glob($dir . '/*.log') ?: [] as $file) {
                $files[basename($file)] = ['size_kb' => (int) round((filesize($file) ?: 0) / 1024), 'modified' => date('c', (int) filemtime($file))];
            }
            uasort($files, static fn ($a, $b) => strcmp($b['modified'], $a['modified']));
            return $files === [] ? 'No log files in var/log yet.' : $files;
        }

        $name = $this->string($arguments, 'file', 'system');
        $name = basename((string) $name);
        if (!str_ends_with($name, '.log')) {
            $name .= '.log';
        }
        $file = $dir . '/' . $name;
        if (!is_file($file)) {
            throw new ToolException("var/log/{$name} does not exist. Call with list=true to see the available logs.");
        }
        $count = $this->int($arguments, 'entries', 10, 1, 200);
        $levels = null;
        $level = $this->string($arguments, 'level');
        if ($level !== null) {
            $all = ['DEBUG', 'INFO', 'NOTICE', 'WARNING', 'ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'];
            $position = array_search(strtoupper($level), $all, true);
            if ($position === false) {
                throw new ToolException('Unknown level. Use one of: ' . implode(', ', $all));
            }
            $levels = array_slice($all, (int) $position);
        }
        $entries = (new LogReader())->lastEntries($file, $count, $levels, $this->string($arguments, 'contains'));
        if ($entries === []) {
            return "No matching entries in var/log/{$name}.";
        }
        return implode("\n\n", array_map(static fn ($e) => LogReader::truncate($e, 4000), $entries));
    }
}
