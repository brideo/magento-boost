<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Install;

use UpturnStudio\Boost\Install\Agents\Agent;
use UpturnStudio\Boost\Install\Agents\AgentRegistry;
use UpturnStudio\Boost\Install\Writers\GuidelineWriter;
use UpturnStudio\Boost\Install\Writers\McpWriter;
use UpturnStudio\Boost\Install\Writers\SkillWriter;
use UpturnStudio\Boost\Support\Assist;
use UpturnStudio\Boost\Support\Config;
use UpturnStudio\Boost\Support\Frontmatter;
use UpturnStudio\Boost\Support\Project;
use UpturnStudio\Boost\Support\RuleRepository;

/**
 * UpturnStudio_Boost
 *
 * Performs an installation for a set of choices. Shared by boost:install and boost:update.
 */
class Installer
{
    /** @var array<string, string[]> feature => messages */
    public array $report = [];
    /** @var string[] */
    public array $errors = [];

    public function __construct(
        private readonly Project $project,
        private readonly Config $config
    ) {
    }

    public function assist(array $features): Assist
    {
        return new Assist($this->project, $features + [
            'php_eval' => $this->config->phpEvalEnabled(),
            'browser_logs' => $this->config->browserLogsEnabled(),
        ], $this->config);
    }

    /** Projects with real unit tests get the "write tests" guideline by default. */
    public function detectTests(): bool
    {
        if (!$this->project->hasBinary('phpunit')) {
            return false;
        }
        $count = 0;
        foreach (glob($this->project->path('app/code/*/*/Test/Unit'), GLOB_ONLYDIR) ?: [] as $dir) {
            $count += count(glob($dir . '/*Test.php') ?: []) + count(glob($dir . '/*/*Test.php') ?: []);
            if ($count >= 6) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param string[] $agentKeys
     * @param array{guidelines: bool, skills: bool, mcp: bool, tests: bool} $features
     * @param string[] $packages
     */
    public function install(array $agentKeys, array $features, array $packages, bool $updateMcp = true): void
    {
        $agents = array_values(array_filter(array_map([AgentRegistry::class, 'get'], $agentKeys)));
        $assist = $this->assist($features);
        $source = new ContentSource($this->project);
        $root = $this->project->root();

        if ($features['guidelines']) {
            $composer = new GuidelineComposer($source, $assist, (array) $this->config->get('guidelines_exclude', []));
            $guidelines = $composer->resolve($packages);
            $composed = $composer->compose($guidelines);
            $this->report['guidelines'] = array_keys($guidelines);
            foreach ($composer->failures() as $key => $error) {
                $this->errors[] = "Guideline {$key}: {$error}";
            }
            $written = [];
            foreach ($agents as $agent) {
                $file = $agent->guidelinesPath($root);
                if (isset($written[$file])) {
                    continue;
                }
                try {
                    (new GuidelineWriter())->write($root . '/' . $file, $composed);
                    $written[$file] = true;
                } catch (\Throwable $e) {
                    $this->errors[] = "{$agent->label} guidelines ({$file}): " . $e->getMessage();
                }
            }
            // Claude Code reads CLAUDE.md; when the guidelines went to AGENTS.md, bridge with an import.
            if (in_array('claude_code', $agentKeys, true) && !is_file($root . '/CLAUDE.md') && isset($written['AGENTS.md'])) {
                file_put_contents($root . '/CLAUDE.md', "@AGENTS.md\n");
                $written['CLAUDE.md (imports AGENTS.md)'] = true;
            }
            $this->report['guideline_files'] = array_keys($written);
            if ($this->config->get('rules', true) && !is_file($root . '/.ai/rules/index.md')) {
                RuleRepository::forProject($this->project)->writeIndex();
            }
        }

        if ($features['skills']) {
            $writer = new SkillWriter($assist);
            $exclude = (array) $this->config->get('skills_exclude', []);
            $skills = [];
            foreach ($source->skillDirs($packages) as $name => $skill) {
                if (!in_array($name, $exclude, true) && $writer->applies($skill['dir'])) {
                    $skills[$name] = $skill;
                }
            }
            $previous = (array) $this->config->get('skills', []);
            $dirs = [];
            foreach ($agents as $agent) {
                if (isset($dirs[$agent->skillsDir])) {
                    continue;
                }
                try {
                    $writer->sync($root . '/' . $agent->skillsDir, $skills, $previous);
                    $dirs[$agent->skillsDir] = true;
                } catch (\Throwable $e) {
                    $this->errors[] = "{$agent->label} skills ({$agent->skillsDir}): " . $e->getMessage();
                }
            }
            $this->report['skills'] = array_keys($skills);
            $this->report['skill_dirs'] = array_keys($dirs);
            $this->config->set('skills', array_keys($skills));
        }

        if ($features['mcp'] && $updateMcp) {
            $files = [];
            foreach ($agents as $agent) {
                try {
                    $files[] = (new McpWriter())->write($root, $agent, $this->mcpCommand($agent));
                } catch (\Throwable $e) {
                    $this->errors[] = "{$agent->label} MCP ({$agent->mcpConfigFile}): " . $e->getMessage();
                }
            }
            $this->report['mcp_files'] = $files;
        }

        $this->config->set('agents', $agentKeys);
        $this->config->set('guidelines', $features['guidelines']);
        $this->config->set('mcp_installed', $features['mcp']);
        $this->config->set('tests', $features['tests']);
        $this->config->set('packages', array_values($packages));
        $this->config->save();
    }

    /** @return string[] the command that launches the MCP server for this agent */
    public function mcpCommand(Agent $agent): array
    {
        $assist = $this->assist([]);
        if ($assist->usesMagentoCli()) {
            return $this->project->environment()->mcpCommand('bin/magento', $agent->absolutePaths, ['boost:mcp']);
        }
        $script = $assist->boostBinaryRelative();
        if (str_starts_with($script, '/')) {
            // Outside the project (symlinked path repository): can't be relative.
            $env = $this->project->environment();
            return $env->isContainerised() ? $env->mcpCommand($script) : [$env->sitePhp() ?? PHP_BINARY, $script, 'mcp'];
        }
        return $this->project->environment()->mcpCommand($script, $agent->absolutePaths);
    }

    /** @return array<string, array{name: string, description: string, source: string}> */
    public function availableSkills(array $packages, array $features): array
    {
        $assist = $this->assist($features);
        $writer = new SkillWriter($assist);
        $skills = [];
        foreach ((new ContentSource($this->project))->skillDirs($packages) as $name => $skill) {
            [$meta] = Frontmatter::parse((string) file_get_contents($skill['dir'] . '/SKILL.md'));
            $skills[$name] = [
                'name' => $name,
                'description' => (string) ($meta['description'] ?? ''),
                'source' => $skill['source'],
                'applies' => $writer->applies($skill['dir']),
            ];
        }
        return $skills;
    }
}
