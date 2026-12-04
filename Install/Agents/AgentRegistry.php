<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Install\Agents;

/**
 * UpturnStudio_Boost
 *
 * The supported agents. Formats follow each tool's own conventions (and Laravel Boost's
 * table): AGENTS.md is the shared instructions file; Claude Code uses CLAUDE.md when present.
 */
class AgentRegistry
{
    /** @return array<string, Agent> */
    public static function all(): array
    {
        $agents = [
            new Agent(
                'claude_code', 'Claude Code', 'AGENTS.md', '.mcp.json', 'mcpServers', '.claude/skills',
                ['.claude', 'CLAUDE.md', '.mcp.json'], ['claude'], [],
                preferredGuidelinesFile: 'CLAUDE.md'
            ),
            new Agent(
                'codex', 'OpenAI Codex', 'AGENTS.md', '.codex/config.toml', 'mcp_servers', '.agents/skills',
                ['.codex'], ['codex'], ['~/.codex'], Agent::MCP_TOML
            ),
            new Agent(
                'copilot', 'GitHub Copilot (VS Code)', 'AGENTS.md', '.vscode/mcp.json', 'servers', '.github/skills',
                ['.github/copilot-instructions.md', '.vscode'], [], [], mcpShape: 'vscode'
            ),
            new Agent(
                'cursor', 'Cursor', 'AGENTS.md', '.cursor/mcp.json', 'mcpServers', '.cursor/skills',
                ['.cursor', '.cursorrules'], ['cursor'], ['/Applications/Cursor.app', '/opt/cursor', '~/.local/bin/cursor']
            ),
            new Agent(
                'gemini', 'Gemini CLI', 'GEMINI.md', '.gemini/settings.json', 'mcpServers', '.agents/skills',
                ['.gemini', 'GEMINI.md'], ['gemini'], ['~/.gemini']
            ),
            new Agent(
                'junie', 'Junie (PhpStorm)', 'AGENTS.md', '.junie/mcp/mcp.json', 'mcpServers', '.junie/skills',
                ['.junie'], [], ['/Applications/PhpStorm.app', '~/.local/share/JetBrains/Toolbox/apps/phpstorm'],
                absolutePaths: true
            ),
            new Agent(
                'kiro', 'Kiro', 'AGENTS.md', '.kiro/settings/mcp.json', 'mcpServers', '.kiro/skills',
                ['.kiro'], ['kiro'], ['/Applications/Kiro.app']
            ),
            new Agent(
                'opencode', 'OpenCode', 'AGENTS.md', 'opencode.json', 'mcp', '.agents/skills',
                ['opencode.json', 'opencode.jsonc'], ['opencode'], [],
                mcpShape: 'opencode', defaultConfig: ['$schema' => 'https://opencode.ai/config.json']
            ),
            new Agent(
                'zed', 'Zed', 'AGENTS.md', '.zed/settings.json', 'context_servers', '.agents/skills',
                ['.zed'], ['zed', 'zeditor'], ['/Applications/Zed.app']
            ),
        ];
        $byKey = [];
        foreach ($agents as $agent) {
            $byKey[$agent->key] = $agent;
        }
        return $byKey;
    }

    public static function get(string $key): ?Agent
    {
        return self::all()[$key] ?? null;
    }
}
