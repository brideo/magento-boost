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

/**
 * UpturnStudio_Boost
 *
 * Lists the MCP tools enabled for this project.
 */
class ToolsCommand extends Command
{
    public function __construct(?string $name = null)
    {
        parent::__construct($name ?? 'boost:tools');
    }

    protected function configure(): void
    {
        $this->setDescription('List the MCP tools Magento Boost exposes for this project');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        [, $registry] = BoostRuntime::mcp();
        $table = new Table($output);
        $table->setHeaders(['Tool', 'Read-only', 'Description']);
        foreach ($registry->all() as $tool) {
            $description = $tool->description();
            $table->addRow([$tool->name(), $tool->readOnly() ? 'yes' : 'no', mb_strimwidth($description, 0, 90, '…')]);
        }
        $table->render();
        return Command::SUCCESS;
    }
}
