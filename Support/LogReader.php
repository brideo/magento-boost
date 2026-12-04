<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Support;

/**
 * UpturnStudio_Boost
 *
 * Reads the last N entries of a Monolog log file (Magento's var/log/*.log use the PSR-3 line
 * format "[2026-09-08T21:20:35.060187+00:00] main.CRITICAL: message {context} []"), handling
 * multi-line entries (stack traces) and JSON-formatted logs. Reads from the end of the file
 * in growing chunks, so multi-GB logs are fine. Ported from Laravel Boost's ReadsLogs.
 */
class LogReader
{
    public const ERROR_LEVELS = ['ERROR', 'CRITICAL', 'ALERT', 'EMERGENCY'];

    private const TIMESTAMP = '\[\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:?\d{2})?\]';
    private const MIN_CHUNK = 65536;
    private const MAX_CHUNK = 4194304;

    /** @return string[] the last $count entries, oldest first */
    public function lastEntries(string $file, int $count, ?array $levels = null, ?string $contains = null): array
    {
        if (!is_file($file) || !is_readable($file)) {
            throw new ToolException("Log file not found or not readable: {$file}");
        }
        $size = filesize($file) ?: 0;
        if ($size === 0) {
            return [];
        }
        $chunk = self::MIN_CHUNK;
        $entries = [];
        while (true) {
            $read = min($chunk, $size);
            $content = $this->tail($file, $read);
            if ($read < $size) {
                // Drop the first, probably partial, line.
                $newline = strpos($content, "\n");
                $content = $newline === false ? '' : substr($content, $newline + 1);
            }
            $entries = $this->split($content);
            if ($levels !== null) {
                $entries = array_values(array_filter($entries, fn ($e) => in_array($this->level($e), $levels, true)));
            }
            if ($contains !== null && $contains !== '') {
                $entries = array_values(array_filter($entries, static fn ($e) => stripos($e, $contains) !== false));
            }
            if (count($entries) >= $count || $read >= $size || $chunk >= self::MAX_CHUNK) {
                break;
            }
            $chunk *= 4;
        }
        return array_slice($entries, -$count);
    }

    /** @return string[] */
    public function split(string $content): array
    {
        $content = trim($content);
        if ($content === '') {
            return [];
        }
        $firstLine = strtok($content, "\n");
        if (is_string($firstLine) && str_starts_with(ltrim($firstLine), '{') && json_decode($firstLine) !== null) {
            return array_values(array_filter(array_map('trim', explode("\n", $content))));
        }
        $parts = preg_split('/(?=^' . self::TIMESTAMP . ')/m', $content) ?: [];
        return array_values(array_filter(array_map('trim', $parts), static fn ($p) => $p !== ''));
    }

    public function level(string $entry): ?string
    {
        if (str_starts_with($entry, '{')) {
            $decoded = json_decode($entry, true);
            if (is_array($decoded)) {
                $level = $decoded['level_name'] ?? $decoded['level'] ?? null;
                if (is_numeric($level)) {
                    return (int) $level >= 400 ? 'ERROR' : 'INFO';
                }
                return is_string($level) ? strtoupper($level) : null;
            }
        }
        if (preg_match('/^' . self::TIMESTAMP . '[^\r\n]*?\.(?<level>[A-Z]+):/', $entry, $m)) {
            return $m['level'];
        }
        return null;
    }

    public function timestamp(string $entry): ?string
    {
        if (preg_match('/^\[([^\]]+)\]/', $entry, $m)) {
            return $m[1];
        }
        return null;
    }

    private function tail(string $file, int $bytes): string
    {
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new ToolException("Cannot open {$file}");
        }
        fseek($handle, -$bytes, SEEK_END);
        $content = (string) stream_get_contents($handle);
        fclose($handle);
        return $content;
    }

    public static function truncate(string $text, int $max): string
    {
        if (mb_strlen($text) <= $max) {
            return $text;
        }
        return mb_substr($text, 0, $max) . "\n... [truncated " . (mb_strlen($text) - $max) . ' characters]';
    }
}
