<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use UpturnStudio\Boost\Console\BoostRuntime;
use UpturnStudio\Boost\Install\Agents\AgentRegistry;
use UpturnStudio\Boost\Install\ContentSource;
use UpturnStudio\Boost\Install\Installer;
use UpturnStudio\Boost\Support\Config;

/**
 * UpturnStudio_Boost
 *
 * Interactive setup: detects the project, asks which features/agents/packages to configure,
 * then writes guidelines (CLAUDE.md/AGENTS.md/GEMINI.md), skills and MCP configs.
 */
class InstallCommand extends Command
{
    private bool $interactive = true;

    public function __construct(?string $name = null)
    {
        parent::__construct($name ?? 'boost:install');
    }

    protected function configure(): void
    {
        $this->setDescription('Install Magento Boost: AI guidelines, agent skills and MCP server config for your AI coding agents')
            ->addOption('agents', null, InputOption::VALUE_REQUIRED, 'Comma-separated agent keys: ' . implode(',', array_keys(AgentRegistry::all())))
            ->addOption('guidelines', null, InputOption::VALUE_NONE, 'Only (re)install guidelines')
            ->addOption('skills', null, InputOption::VALUE_NONE, 'Only (re)install skills')
            ->addOption('mcp', null, InputOption::VALUE_NONE, 'Only (re)install MCP config')
            ->addOption('packages', null, InputOption::VALUE_REQUIRED, 'Comma-separated third-party packages/modules whose Boost guidelines and skills to include');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $this->interactive = $input->isInteractive();
        $project = BoostRuntime::project();
        $config = Config::forProject($project);
        $installer = new Installer($project, $config);
        $env = $project->environment();

        $io->writeln([
            '',
            '<fg=red;options=bold>  __  __                        _          ____                  _   </>',
            '<fg=red;options=bold> |  \/  | __ _  __ _  ___ _ __ | |_ ___   | __ )  ___   ___  ___| |_ </>',
            '<fg=red;options=bold> | |\/| |/ _` |/ _` |/ _ \ \'_ \| __/ _ \  |  _ \ / _ \ / _ \/ __| __|</>',
            '<fg=red;options=bold> | |  | | (_| | (_| |  __/ | | | || (_) | | |_) | (_) | (_) \__ \ |_ </>',
            '<fg=red;options=bold> |_|  |_|\__,_|\__, |\___|_| |_|\__\___/  |____/ \___/ \___/|___/\__|</>',
            '<fg=red;options=bold>               |___/                                                 </>',
            '',
        ]);
        $frontend = array_filter([
            $project->usesHyva() ? 'Hyvä ' . ($project->hyvaVersion() ?? '') : null,
            $project->usesHyvaCheckout() ? 'Hyvä Checkout' : null,
            $project->usesBreeze() ? 'Breeze' : null,
            $project->usesLuma() ? 'Luma' : null,
        ]);
        $io->definitionList(
            ['Distribution' => $project->editionLabel() . ($project->isMageOs() ? ' ' . $project->mageOsVersion() . ' (Magento ' . $project->magentoVersion() . ')' : ' ' . $project->magentoVersion())],
            ['PHP' => PHP_VERSION . ' (' . PHP_BINARY . ')'],
            ['Mode' => $project->mode()],
            ['Frontend' => implode(', ', $frontend) ?: 'none detected'],
            ['Environment' => $env->label() . ' — commands look like `' . $env->magentoCommand('cache:clean') . '`'],
        );

        // 1. Features -----------------------------------------------------------------------
        $explicit = array_filter(['guidelines' => $input->getOption('guidelines'), 'skills' => $input->getOption('skills'), 'mcp' => $input->getOption('mcp')]);
        if ($explicit !== []) {
            $features = ['guidelines' => isset($explicit['guidelines']), 'skills' => isset($explicit['skills']), 'mcp' => isset($explicit['mcp'])];
        } else {
            $featureChoices = ['guidelines' => 'AI guidelines (CLAUDE.md / AGENTS.md)', 'skills' => 'Agent skills (on-demand deep guides)', 'mcp' => 'Magento Boost MCP server'];
            $default = [];
            foreach (array_keys($featureChoices) as $feature) {
                if (!$config->exists() || $config->get($feature === 'mcp' ? 'mcp_installed' : $feature)) {
                    $default[] = $feature;
                }
            }
            $selected = $this->multiselect($io, 'Which Boost features would you like to configure?', $featureChoices, $default ?: array_keys($featureChoices));
            $features = ['guidelines' => in_array('guidelines', $selected, true), 'skills' => in_array('skills', $selected, true), 'mcp' => in_array('mcp', $selected, true)];
        }
        $features['mcp_enabled'] = $features['mcp'] || (bool) $config->get('mcp_installed', false);

        // 2. Third-party guidelines/skills ------------------------------------------------
        $packages = (array) $config->get('packages', []);
        if ($input->getOption('packages') !== null) {
            $packages = array_filter(array_map('trim', explode(',', (string) $input->getOption('packages'))));
        } elseif ($features['guidelines'] || $features['skills']) {
            $thirdParty = (new ContentSource($project))->thirdParty();
            if ($thirdParty !== []) {
                $choices = [];
                foreach ($thirdParty as $name => $package) {
                    $choices[$name] = $name . ' (' . implode(', ', array_keys(array_filter(['guidelines' => $package['guidelines'], 'skills' => $package['skills']]))) . ', ' . $package['origin'] . ')';
                }
                $default = $config->exists() ? array_values(array_intersect($packages, array_keys($choices))) : array_keys($choices);
                $packages = $this->multiselect($io, 'Which third-party AI guidelines/skills would you like to include?', $choices, $default, false);
            }
        }

        // 3. Agents ---------------------------------------------------------------------------
        $agents = AgentRegistry::all();
        if ($input->getOption('agents') !== null) {
            $selectedAgents = array_values(array_intersect(array_map('trim', explode(',', (string) $input->getOption('agents'))), array_keys($agents)));
        } else {
            $default = (array) $config->get('agents', []);
            if ($default === []) {
                foreach ($agents as $key => $agent) {
                    if ($agent->detectedInProject($project->root()) || $agent->detectedOnSystem()) {
                        $default[] = $key;
                    }
                }
            }
            $choices = [];
            foreach ($agents as $key => $agent) {
                $choices[$key] = $agent->label;
            }
            $selectedAgents = $this->multiselect($io, 'Which AI agents would you like to configure?', $choices, $default ?: ['claude_code']);
        }
        if ($selectedAgents === []) {
            $io->error('No agents selected.');
            return Command::FAILURE;
        }

        // 4. Tests ----------------------------------------------------------------------------
        $features['tests'] = (bool) ($config->get('tests') ?? $installer->detectTests());

        // 5. Install --------------------------------------------------------------------------
        $installer->install($selectedAgents, [
            'guidelines' => $features['guidelines'],
            'skills' => $features['skills'],
            'mcp' => $features['mcp'] || $features['mcp_enabled'],
            'tests' => $features['tests'],
        ], $packages, $features['mcp']);

        if (isset($installer->report['guidelines'])) {
            $io->section('Guidelines → ' . implode(', ', $installer->report['guideline_files'] ?? []));
            $io->writeln('  ' . implode(', ', $installer->report['guidelines']));
        }
        if (isset($installer->report['skills'])) {
            $io->section('Skills → ' . implode(', ', $installer->report['skill_dirs'] ?? []));
            $io->writeln('  ' . (implode(', ', $installer->report['skills']) ?: 'none'));
        }
        if (isset($installer->report['mcp_files'])) {
            $io->section('MCP server "magento-boost" → ' . implode(', ', $installer->report['mcp_files']));
            $first = AgentRegistry::get($selectedAgents[0]);
            if ($first !== null) {
                $io->writeln('  <comment>' . implode(' ', array_map('escapeshellarg', $installer->mcpCommand($first))) . '</comment>');
            }
        }
        if ($installer->errors !== []) {
            $io->warning(array_merge(['Some steps failed:'], $installer->errors));
        }
        if (!$installer->assist([])->usesMagentoCli() && !$installer->assist([])->project->moduleEnabled('UpturnStudio_Boost')) {
            $io->note('UpturnStudio_Boost is not enabled, so the MCP config uses the standalone magento-boost binary. Run bin/magento module:enable UpturnStudio_Boost, then bin/magento boost:install --mcp, to switch to bin/magento boost:mcp.');
        }
        $io->success('Magento Boost installed. Restart your agent so it picks up the MCP server.');
        $io->writeln([
            '  Next steps:',
            '  • Commit boost.json and .ai/ (rules, custom guidelines and skills) so the team shares the setup.',
            '  • Add "' . $installer->assist([])->composerScript('update') . '" to composer.json scripts.post-update-cmd to keep guidelines current.',
            '  • Ask your agent to run the magento-infer-conventions skill to record this project\'s conventions.',
            '',
        ]);
        return $installer->errors === [] ? Command::SUCCESS : Command::FAILURE;
    }

    /**
     * @param array<string, string> $choices key => label
     * @param string[] $default keys
     * @return string[] selected keys
     */
    private function multiselect(SymfonyStyle $io, string $question, array $choices, array $default, bool $required = true): array
    {
        if (!$this->interactive) {
            return array_values(array_intersect($default, array_keys($choices)));
        }
        $labels = array_values($choices);
        $keys = array_keys($choices);
        $defaultIndexes = [];
        foreach ($default as $key) {
            $index = array_search($key, $keys, true);
            if ($index !== false) {
                $defaultIndexes[] = $index;
            }
        }
        $q = new \Symfony\Component\Console\Question\ChoiceQuestion(
            $question . ' <fg=gray>(comma-separated numbers' . ($required ? '' : ', or "none"') . ')</>',
            $required ? $labels : array_merge($labels, ['none']),
            $defaultIndexes === [] ? ($required ? null : (string) count($labels)) : implode(',', $defaultIndexes)
        );
        $q->setMultiselect(true);
        $answer = (array) $io->askQuestion($q);
        $selected = [];
        foreach ($answer as $label) {
            $index = array_search($label, $labels, true);
            if ($index !== false) {
                $selected[] = $keys[$index];
            }
        }
        return $selected;
    }
}
