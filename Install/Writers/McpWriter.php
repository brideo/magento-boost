<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Install\Writers;

use UpturnStudio\Boost\Install\Agents\Agent;

/**
 * UpturnStudio_Boost
 *
 * Adds the "magento-boost" server to an agent's MCP config without clobbering anything else:
 * JSON files are decoded and re-encoded with other keys intact; JSONC files (comments, trailing
 * commas) get the entry inserted as text; Codex's TOML gets its [mcp_servers.magento-boost]
 * table replaced.
 */
class McpWriter
{
    public const SERVER_KEY = 'magento-boost';

    /** @param string[] $command */
    public function write(string $root, Agent $agent, array $command): string
    {
        $file = $root . '/' . $agent->mcpConfigFile;
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $entry = $agent->serverEntry($command);
        if ($agent->mcpFormat === Agent::MCP_TOML) {
            $this->writeToml($file, $agent->mcpConfigKey, $entry);
        } else {
            $this->writeJson($file, $agent, $entry);
        }
        return $agent->mcpConfigFile;
    }

    private function writeJson(string $file, Agent $agent, array $entry): void
    {
        $existing = is_file($file) ? (string) file_get_contents($file) : '';
        $existing = preg_replace('/^\xEF\xBB\xBF/', '', $existing) ?? $existing;
        $flags = JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE;

        if (trim($existing) === '' || trim($existing) === '{}') {
            $data = $agent->defaultConfig;
            $data[$agent->mcpConfigKey] = [self::SERVER_KEY => $entry];
            file_put_contents($file, json_encode($data, $flags) . "\n");
            return;
        }
        $decoded = json_decode($existing, true);
        if (is_array($decoded)) {
            $servers = $decoded[$agent->mcpConfigKey] ?? [];
            $servers = is_array($servers) ? $servers : [];
            $servers[self::SERVER_KEY] = $entry;
            $decoded[$agent->mcpConfigKey] = $servers;
            file_put_contents($file, json_encode($decoded, $flags) . "\n");
            return;
        }
        // JSONC: edit as text so comments survive.
        $snippet = json_encode([self::SERVER_KEY => $entry], $flags);
        $inner = trim(substr((string) $snippet, 1, -1));
        if (str_contains($existing, '"' . self::SERVER_KEY . '"')) {
            throw new \RuntimeException("{$agent->mcpConfigFile} is JSONC and already contains \"" . self::SERVER_KEY . "\"; edit it by hand: {$snippet}");
        }
        $keyPattern = '/"' . preg_quote($agent->mcpConfigKey, '/') . '"\s*:\s*\{/';
        if (preg_match($keyPattern, $existing, $m, PREG_OFFSET_CAPTURE)) {
            $insertAt = $m[0][1] + strlen($m[0][0]);
            $after = substr($existing, $insertAt);
            $comma = preg_match('/^\s*\}/', $after) ? '' : ',';
            $content = substr($existing, 0, $insertAt) . "\n    " . $inner . $comma . $after;
        } else {
            $brace = strpos($existing, '{');
            if ($brace === false) {
                throw new \RuntimeException("Cannot parse {$agent->mcpConfigFile}.");
            }
            $after = substr($existing, $brace + 1);
            $comma = preg_match('/^\s*\}/', $after) ? '' : ',';
            $content = substr($existing, 0, $brace + 1) . "\n  \"{$agent->mcpConfigKey}\": {\n    {$inner}\n  }{$comma}" . $after;
        }
        file_put_contents($file, $content);
    }

    private function writeToml(string $file, string $key, array $entry): void
    {
        $existing = is_file($file) ? (string) file_get_contents($file) : '';
        $table = $key . '.' . self::SERVER_KEY;
        // Remove our table and its sub-tables, up to the next table header.
        $pattern = '/^\[' . preg_quote($table, '/') . '(\.[^\]]+)?\]\R(?:(?!^\[).*\R?)*/m';
        $existing = rtrim((string) preg_replace($pattern, '', $existing));
        $lines = ['[' . $table . ']'];
        $lines[] = 'command = ' . self::tomlString((string) $entry['command']);
        $lines[] = 'args = [' . implode(', ', array_map([self::class, 'tomlString'], (array) ($entry['args'] ?? []))) . ']';
        $content = ($existing === '' ? '' : $existing . "\n\n") . implode("\n", $lines) . "\n";
        file_put_contents($file, $content);
    }

    private static function tomlString(string $value): string
    {
        return '"' . str_replace(['\\', '"', "\n"], ['\\\\', '\\"', '\\n'], $value) . '"';
    }
}
