<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use UpturnStudio\Boost\Console\BoostRuntime;
use UpturnStudio\Boost\Install\Installer;
use UpturnStudio\Boost\Support\Config;

/**
 * UpturnStudio_Boost
 */
class ListSkillsCommand extends Command
{
    public function __construct(?string $name = null)
    {
        parent::__construct($name ?? 'boost:list-skills');
    }

    protected function configure(): void
    {
        $this->setDescription('List the Magento Boost skills available to this project and whether they apply');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $project = BoostRuntime::project();
        $config = Config::forProject($project);
        $installer = new Installer($project, $config);
        $installed = (array) $config->get('skills', []);
        $table = new Table($output);
        $table->setHeaders(['Skill', 'Source', 'Applies', 'Installed']);
        foreach ($installer->availableSkills((array) $config->get('packages', []), ['mcp' => true, 'skills' => true]) as $skill) {
            $table->addRow([$skill['name'], $skill['source'], $skill['applies'] ? 'yes' : '-', in_array($skill['name'], $installed, true) ? 'yes' : '-']);
        }
        $table->render();
        return Command::SUCCESS;
    }
}
