<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Install\Agents;

/**
 * UpturnStudio_Boost
 *
 * One AI coding agent ("code environment"): where its instructions file, MCP config and skills
 * live, and how to detect it. Mirrors Laravel Boost's agent table.
 */
class Agent
{
    public const MCP_JSON = 'json';
    public const MCP_TOML = 'toml';

    /**
     * @param string[] $projectMarkers files/dirs relative to the project root
     * @param string[] $systemCommands commands on PATH
     * @param string[] $systemPaths absolute paths (~ expanded)
     * @param string $mcpShape "standard" {command,args} | "vscode" {type,command,args} | "opencode" | "zed"
     */
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $guidelinesFile,
        public readonly string $mcpConfigFile,
        public readonly string $mcpConfigKey,
        public readonly string $skillsDir,
        public readonly array $projectMarkers = [],
        public readonly array $systemCommands = [],
        public readonly array $systemPaths = [],
        public readonly string $mcpFormat = self::MCP_JSON,
        public readonly string $mcpShape = 'standard',
        public readonly bool $absolutePaths = false,
        public readonly array $defaultConfig = [],
        public readonly ?string $preferredGuidelinesFile = null
    ) {
    }

    /** CLAUDE.md when it already exists (Laravel Boost behaviour), else the default. */
    public function guidelinesPath(string $root): string
    {
        $preferred = $this->preferredGuidelinesFile !== null ? $root . '/' . $this->preferredGuidelinesFile : null;
        if ($preferred !== null && is_file($preferred)) {
            // A CLAUDE.md that imports AGENTS.md (which Boost creates) means: keep writing AGENTS.md.
            $content = (string) file_get_contents($preferred);
            if (preg_match('/^@' . preg_quote($this->guidelinesFile, '/') . '\s*$/m', $content) && !str_contains($content, '<magento-boost-guidelines>')) {
                return $this->guidelinesFile;
            }
            return $this->preferredGuidelinesFile;
        }
        return $this->guidelinesFile;
    }

    public function detectedInProject(string $root): bool
    {
        foreach ($this->projectMarkers as $marker) {
            if (file_exists($root . '/' . $marker)) {
                return true;
            }
        }
        return false;
    }

    public function detectedOnSystem(): bool
    {
        foreach ($this->systemPaths as $path) {
            $path = str_starts_with($path, '~/') ? (getenv('HOME') ?: '') . substr($path, 1) : $path;
            if ($path !== '' && file_exists($path)) {
                return true;
            }
        }
        foreach ($this->systemCommands as $command) {
            $check = PHP_OS_FAMILY === 'Windows' ? 'where ' . escapeshellarg($command) . ' 2>nul' : 'command -v ' . escapeshellarg($command) . ' 2>/dev/null';
            @exec($check, $out, $code);
            if (($code ?? 1) === 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * The MCP server entry for this agent's config file.
     *
     * @param string[] $command [binary, ...args]
     */
    public function serverEntry(array $command): array
    {
        $binary = array_shift($command);
        return match ($this->mcpShape) {
            'vscode' => ['type' => 'stdio', 'command' => $binary, 'args' => $command],
            'opencode' => ['type' => 'local', 'enabled' => true, 'command' => array_merge([$binary], $command)],
            'factory' => ['type' => 'stdio', 'command' => $binary, 'args' => $command],
            default => ['command' => $binary, 'args' => $command],
        };
    }
}
