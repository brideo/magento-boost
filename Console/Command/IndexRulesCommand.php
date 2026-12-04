<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use UpturnStudio\Boost\Console\BoostRuntime;
use UpturnStudio\Boost\Support\RuleRepository;

/**
 * UpturnStudio_Boost
 */
class IndexRulesCommand extends Command
{
    public function __construct(?string $name = null)
    {
        parent::__construct($name ?? 'boost:index-rules');
    }

    protected function configure(): void
    {
        $this->setDescription('Regenerate .ai/rules/index.md from the rule files in .ai/rules');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $project = BoostRuntime::project();
        foreach (glob($project->path('.ai/rules/*.md')) ?: [] as $file) {
            if (preg_match('/^(<{7}|>{7})/m', (string) file_get_contents($file))) {
                $output->writeln("<error>{$file} contains git conflict markers; resolve them first.</error>");
                return Command::FAILURE;
            }
        }
        $file = RuleRepository::forProject($project)->writeIndex();
        $output->writeln("<info>Wrote {$file}</info>");
        return Command::SUCCESS;
    }
}
