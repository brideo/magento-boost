<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Support;

/**
 * UpturnStudio_Boost
 *
 * boost.json at the Magento root: what was installed (agents, features, skills, packages) plus
 * optional settings. Commit it so the whole team gets the same setup from `boost:update`.
 *
 * Settings (all optional):
 *   "purpose": "B2B parts store for ...",          - one line added to the foundation guideline
 *   "mcp": {"exclude": ["php-eval"], "include": ["Vendor\\Module\\Boost\\MyTool"],
 *           "timeout": 180, "isolation": true},
 *   "php_eval": false,                              - opt in to the php-eval (tinker) tool
 *   "guidelines_exclude": ["luma"], "skills_exclude": ["mftf-testing"],
 *   "browser_logs": true,
 *   "graphql_mutations": false                      - allow run-graphql-query mutations (always rolled back)
 */
class Config
{
    private array $data = [];
    private bool $exists = false;

    public function __construct(private readonly string $file)
    {
        if (is_file($file)) {
            $decoded = json_decode((string) file_get_contents($file), true);
            if (is_array($decoded)) {
                $this->data = $decoded;
                $this->exists = true;
            }
        }
    }

    public static function forProject(Project $project): self
    {
        return new self($project->path('boost.json'));
    }

    public function exists(): bool
    {
        return $this->exists;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return Project::dig($this->data, str_replace('.', '/', $key), $default);
    }

    public function set(string $key, mixed $value): self
    {
        $this->data[$key] = $value;
        return $this;
    }

    public function all(): array
    {
        return $this->data;
    }

    /** Drop install state but keep settings the user wrote by hand. */
    public function resetInstallState(): self
    {
        foreach (['agents', 'guidelines', 'skills', 'mcp_installed', 'packages', 'version'] as $key) {
            unset($this->data[$key]);
        }
        return $this;
    }

    public function save(): void
    {
        $data = array_filter($this->data, static fn ($v) => $v !== null && $v !== []);
        ksort($data);
        file_put_contents(
            $this->file,
            json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
        );
        $this->exists = true;
    }

    // Convenience accessors with environment variable overrides -----------------------------

    public function phpEvalEnabled(): bool
    {
        $env = getenv('BOOST_PHP_EVAL');
        if ($env !== false) {
            return filter_var($env, FILTER_VALIDATE_BOOLEAN);
        }
        return (bool) $this->get('php_eval', false);
    }

    public function toolTimeout(): int
    {
        return max(1, (int) (getenv('BOOST_TOOL_TIMEOUT') ?: $this->get('mcp.timeout', 180)));
    }

    /** true = agents launch the standalone magento-boost binary instead of bin/magento boost:* (boost.json mcp.standalone or BOOST_STANDALONE). */
    public function standalone(): bool
    {
        $env = getenv("BOOST_STANDALONE");
        if ($env !== false) {
            return filter_var($env, FILTER_VALIDATE_BOOLEAN);
        }
        return (bool) $this->get("mcp.standalone", false);
    }

    public function isolation(): bool
    {
        $env = getenv('BOOST_ISOLATION');
        if ($env !== false) {
            return filter_var($env, FILTER_VALIDATE_BOOLEAN);
        }
        return (bool) $this->get('mcp.isolation', true);
    }

    public function browserLogsEnabled(): bool
    {
        return (bool) $this->get('browser_logs', true);
    }
}
