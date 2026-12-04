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
use UpturnStudio\Boost\Install\Installer;
use UpturnStudio\Boost\Support\Config;

/**
 * UpturnStudio_Boost
 *
 * Re-renders guidelines and skills from boost.json without prompting - for composer's
 * post-update-cmd, so guidance tracks the installed Magento/Hyvä/package versions.
 */
class UpdateCommand extends Command
{
    public function __construct(?string $name = null)
    {
        parent::__construct($name ?? 'boost:update');
    }

    protected function configure(): void
    {
        $this->setDescription('Update the Magento Boost guidelines and skills to match the installed packages (uses boost.json)')
            ->addOption('ignore-skills', null, InputOption::VALUE_NONE, 'Only update guidelines')
            ->addOption('mcp', null, InputOption::VALUE_NONE, 'Also rewrite the MCP configs');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $project = BoostRuntime::project();
        $config = Config::forProject($project);
        if (!$config->exists() || (array) $config->get('agents', []) === []) {
            // Never fail a composer run because Boost was not set up yet.
            $io->writeln('<comment>Magento Boost is not set up yet; run `' . (new Installer($project, $config))->assist([])->boostCommand('install') . '`.</comment>');
            return Command::SUCCESS;
        }
        $installer = new Installer($project, $config);
        $skills = !$input->getOption('ignore-skills') && ((array) $config->get('skills', []) !== [] || is_dir($project->path('.ai/skills')));
        $installer->install(
            (array) $config->get('agents'),
            [
                'guidelines' => (bool) $config->get('guidelines', true),
                'skills' => $skills,
                'mcp' => (bool) $config->get('mcp_installed', false),
                'tests' => (bool) $config->get('tests', false),
            ],
            (array) $config->get('packages', []),
            (bool) $input->getOption('mcp')
        );
        foreach ($installer->errors as $error) {
            $io->warning($error);
        }
        $io->writeln('<info>Magento Boost guidelines' . ($skills ? ' and skills' : '') . ' updated.</info>');
        return Command::SUCCESS;
    }
}
