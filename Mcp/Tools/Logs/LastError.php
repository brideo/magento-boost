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
 *
 * The newest backend error: the last ERROR/CRITICAL/ALERT/EMERGENCY entry across
 * var/log/exception.log, system.log and debug.log, or the newest var/report/* error report
 * (the "There has been an error processing your request. Error log record number: ..." page),
 * whichever is most recent. Works without bootstrapping Magento.
 */
class LastError extends Tool
{
    private const LOGS = ['exception.log', 'system.log', 'debug.log'];

    public function name(): string
    {
        return 'last-error';
    }

    public function description(): string
    {
        return 'Get the most recent backend error/exception in this Magento application: the newest ERROR/CRITICAL entry from var/log/exception.log, system.log or debug.log, or the newest var/report error report (the "Error log record number" page), with its stack trace. Works even when Magento cannot bootstrap. Pass "report_id" to read a specific var/report file. Use browser-logs for JavaScript errors.';
    }

    public function properties(): array
    {
        return [
            'report_id' => ['type' => 'string', 'description' => 'A specific error report id from var/report (the "Error log record number" shown on the error page).'],
            'max_length' => ['type' => 'integer', 'description' => 'Truncate the entry to this many characters (default 6000).'],
        ];
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $project = $context->project;
        $max = $this->int($arguments, 'max_length', 6000, 200, 200000);

        $reportId = $this->string($arguments, 'report_id');
        if ($reportId !== null) {
            if (!preg_match('/^[A-Za-z0-9_\-]+$/', $reportId)) {
                throw new ToolException('Invalid report id.');
            }
            $file = $this->findReport($project->path('var/report'), $reportId);
            if ($file === null) {
                throw new ToolException("No report {$reportId} found under var/report.");
            }
            return $this->formatReport($file, $max);
        }

        $reader = new LogReader();
        $best = null;
        foreach (self::LOGS as $log) {
            $file = $project->path('var/log/' . $log);
            if (!is_file($file)) {
                continue;
            }
            $entries = $reader->lastEntries($file, 1, LogReader::ERROR_LEVELS);
            if ($entries === []) {
                continue;
            }
            $entry = end($entries);
            $time = strtotime((string) $reader->timestamp($entry)) ?: filemtime($file);
            if ($best === null || $time > $best['time']) {
                $best = ['time' => $time, 'source' => 'var/log/' . $log, 'text' => $entry];
            }
        }

        $report = $this->newestReport($project->path('var/report'));
        if ($report !== null && ($best === null || filemtime($report) > $best['time'])) {
            return $this->formatReport($report, $max);
        }
        if ($best === null) {
            return 'No errors found in var/log/exception.log, system.log, debug.log or var/report.';
        }
        return "Source: {$best['source']}\n" . LogReader::truncate($best['text'], $max);
    }

    private function newestReport(string $dir): ?string
    {
        if (!is_dir($dir)) {
            return null;
        }
        $newest = null;
        $newestTime = 0;
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getMTime() > $newestTime && $file->getFilename() !== '.htaccess') {
                $newest = $file->getPathname();
                $newestTime = $file->getMTime();
            }
        }
        return $newest;
    }

    private function findReport(string $dir, string $id): ?string
    {
        if (is_file($dir . '/' . $id)) {
            return $dir . '/' . $id;
        }
        foreach (glob($dir . '/*/' . $id) ?: [] as $file) {
            return $file;
        }
        return null;
    }

    private function formatReport(string $file, int $max): string
    {
        $raw = (string) file_get_contents($file);
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            $data = @unserialize($raw, ['allowed_classes' => false]);
        }
        $relative = 'var/report/' . ltrim(substr($file, strpos($file, 'var/report/') + 11), '/');
        $when = date('c', (int) filemtime($file));
        if (is_array($data)) {
            $message = (string) ($data[0] ?? $data['message'] ?? '');
            $trace = (string) ($data[1] ?? $data['trace'] ?? '');
            $url = (string) ($data['url'] ?? '');
            $text = "Source: {$relative} ({$when})\n" . ($url !== '' ? "URL: {$url}\n" : '') . "Message: {$message}\n\n{$trace}";
        } else {
            $text = "Source: {$relative} ({$when})\n{$raw}";
        }
        return LogReader::truncate($text, $max);
    }
}
