<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Frontend;

use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\LogReader;

/**
 * UpturnStudio_Boost
 *
 * Reads var/log/browser.log, written by Controller\BrowserLogs\Index from what
 * view/frontend/web/js/browser-logger.js captures on storefront pages in developer mode
 * (Laravel Boost's browser-logs). No bootstrap.
 */
class BrowserLogs extends Tool
{
    public const LOG_FILE = 'var/log/browser.log';

    public function name(): string
    {
        return 'browser-logs';
    }

    public function description(): string
    {
        return 'Read recent JavaScript errors from real storefront page views (developer mode): uncaught exceptions, unhandled promise rejections, console.error/warn, failed script/CSS/image loads, RequireJS errors and CSP violations, with page URL, source file, line and stack. Use after changing frontend code or when something on a page "does not work", after reloading the page in the browser. Use last-error for PHP errors.';
    }

    public function properties(): array
    {
        return [
            'entries' => ['type' => 'integer', 'description' => 'Number of entries to return, newest last (default 20, max 200).'],
            'level' => ['type' => 'string', 'enum' => ['error', 'warning', 'all'], 'description' => 'Minimum level (default all).'],
            'url_contains' => ['type' => 'string', 'description' => 'Only entries from pages whose URL contains this text.'],
            'contains' => ['type' => 'string', 'description' => 'Only entries whose text contains this.'],
        ];
    }

    public function shouldRegister(ToolContext $context): bool
    {
        return $context->config->get('browser_logs', true) !== false;
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $project = $context->project;
        $file = $project->path(self::LOG_FILE);
        $count = $this->int($arguments, 'entries', 20, 1, 200);
        $level = $this->string($arguments, 'level', 'all');
        $urlContains = $this->string($arguments, 'url_contains');
        $contains = $this->string($arguments, 'contains');

        if (!is_file($file)) {
            $hint = $project->mode() === 'developer'
                ? 'Nothing captured yet. Open (or reload) a storefront page in a browser; capture needs the UpturnStudio_Boost module enabled and setup:upgrade run once so the /boost route exists.'
                : 'Browser log capture only runs in developer mode (current mode: ' . $project->mode() . ').';
            return ['log_file' => self::LOG_FILE, 'entries' => [], 'hint' => $hint];
        }

        $levels = match ($level) {
            'error' => array_merge(LogReader::ERROR_LEVELS),
            'warning' => array_merge(LogReader::ERROR_LEVELS, ['WARNING']),
            default => null,
        };
        $reader = new LogReader();
        $raw = $reader->lastEntries($file, $urlContains !== null ? min($count * 10, 2000) : $count, $levels, $contains);
        $entries = [];
        foreach ($raw as $line) {
            $entry = $this->parse($line);
            if ($urlContains !== null && stripos((string) ($entry['url'] ?? ''), $urlContains) === false) {
                continue;
            }
            $entries[] = $entry;
        }
        $entries = array_slice($entries, -$count);

        return [
            'log_file' => self::LOG_FILE,
            'entries' => $entries,
            'hint' => $entries === [] ? 'No matching entries.' : 'Oldest first. Fix the first error on a page first: later ones are often follow-ups.',
        ];
    }

    private function parse(string $line): array
    {
        if (preg_match('/^\[(?<time>[^\]]+)\]\s+[\w.-]+\.(?<level>[A-Z]+):\s(?<rest>.*)$/s', $line, $m)) {
            $rest = $m['rest'];
            $context = [];
            // Monolog LineFormatter: "message {json context} []"
            if (preg_match('/^(?<message>.*?)\s(?<ctx>\{.*\})(?:\s\[\])?\s*$/s', $rest, $c)) {
                // Magento's LineFormatter allows inline line breaks, so stacks contain raw newlines.
                $decoded = json_decode(str_replace(["\r", "\n"], ['\r', '\n'], $c['ctx']), true);
                if (is_array($decoded)) {
                    $rest = $c['message'];
                    $context = $decoded;
                }
            } else {
                $rest = preg_replace('/\s\[\]\s\[\]\s*$/', '', $rest) ?? $rest;
            }
            unset($context['user_agent']);
            $entry = ['time' => $context['time'] ?? $m['time'], 'level' => strtolower($m['level']), 'message' => LogReader::truncate($rest, 2000)];
            unset($context['time']);
            if (isset($context['stack'])) {
                $context['stack'] = LogReader::truncate((string) $context['stack'], 1500);
            }
            return $entry + $context;
        }
        return ['message' => LogReader::truncate($line, 2000)];
    }
}
