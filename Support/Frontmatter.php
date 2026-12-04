<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Support;

/**
 * UpturnStudio_Boost
 *
 * Minimal YAML frontmatter parser for guideline, skill and prompt files: flat "key: value"
 * pairs, quoted strings, inline [a, b] lists, "- item" lists and folded ">" / "|" blocks.
 * Enough for agentskills.io SKILL.md frontmatter without a YAML dependency.
 */
class Frontmatter
{
    /** @return array{0: array<string, mixed>, 1: string, 2: string} [data, body, raw frontmatter] */
    public static function parse(string $content): array
    {
        $content = str_replace("\r\n", "\n", $content);
        if (!str_starts_with($content, "---\n")) {
            return [[], $content, ''];
        }
        $end = strpos($content, "\n---", 4);
        if ($end === false) {
            return [[], $content, ''];
        }
        $raw = substr($content, 4, $end - 4);
        $body = ltrim(substr($content, $end + 4), "\n");
        return [self::parseYaml($raw), $body, $raw];
    }

    /** @return array<string, mixed> */
    public static function parseYaml(string $raw): array
    {
        $data = [];
        $lines = explode("\n", $raw);
        $count = count($lines);
        for ($i = 0; $i < $count; $i++) {
            $line = $lines[$i];
            if (trim($line) === '' || str_starts_with(ltrim($line), '#') || preg_match('/^\s/', $line)) {
                continue;
            }
            if (!preg_match('/^([A-Za-z0-9_\-]+):\s*(.*)$/', $line, $m)) {
                continue;
            }
            [$key, $value] = [$m[1], trim($m[2])];
            if ($value === '>' || $value === '|' || $value === '>-' || $value === '|-') {
                $block = [];
                while ($i + 1 < $count && (preg_match('/^\s+/', $lines[$i + 1]) || trim($lines[$i + 1]) === '')) {
                    $block[] = trim($lines[++$i]);
                }
                $data[$key] = trim(implode($value[0] === '>' ? ' ' : "\n", $block));
                continue;
            }
            if ($value === '') {
                $items = [];
                $nested = [];
                while ($i + 1 < $count && preg_match('/^\s+(.*)$/', $lines[$i + 1], $n)) {
                    $i++;
                    $inner = trim($n[1]);
                    if (str_starts_with($inner, '- ')) {
                        $items[] = self::scalar(substr($inner, 2));
                    } elseif (preg_match('/^([A-Za-z0-9_\-]+):\s*(.*)$/', $inner, $kv)) {
                        $nested[$kv[1]] = self::scalar($kv[2]);
                    }
                }
                $data[$key] = $items !== [] ? $items : ($nested !== [] ? $nested : '');
                continue;
            }
            $data[$key] = self::scalar($value);
        }
        return $data;
    }

    private static function scalar(string $value): mixed
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        if (str_starts_with($value, '[') && str_ends_with($value, ']')) {
            $inner = trim(substr($value, 1, -1));
            return $inner === '' ? [] : array_map(static fn ($v) => self::scalar($v), str_getcsv($inner, ',', '"', '\\'));
        }
        if ((str_starts_with($value, '"') && str_ends_with($value, '"')) || (str_starts_with($value, "'") && str_ends_with($value, "'"))) {
            return stripcslashes(substr($value, 1, -1));
        }
        return match (strtolower($value)) {
            'true', 'yes' => true,
            'false', 'no' => false,
            'null', '~' => null,
            default => is_numeric($value) ? $value + 0 : $value,
        };
    }

    /** Remove the given keys from a raw frontmatter block (used to strip Boost-only keys). */
    public static function withoutKeys(string $content, array $keys): string
    {
        [$data, $body, $raw] = self::parse($content);
        if ($raw === '') {
            return $content;
        }
        $lines = explode("\n", $raw);
        $out = [];
        $skipping = false;
        foreach ($lines as $line) {
            if (preg_match('/^([A-Za-z0-9_\-]+):/', $line, $m)) {
                $skipping = in_array($m[1], $keys, true);
            }
            if (!$skipping) {
                $out[] = $line;
            }
        }
        return "---\n" . implode("\n", $out) . "\n---\n\n" . $body;
    }
}
