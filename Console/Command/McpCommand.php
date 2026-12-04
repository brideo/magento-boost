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
use UpturnStudio\Boost\Mcp\Server;

/**
 * UpturnStudio_Boost
 *
 * Starts the stdio MCP server. Normally launched by the agent from .mcp.json etc.
 */
class McpCommand extends Command
{
    public function __construct(?string $name = null)
    {
        parent::__construct($name ?? 'boost:mcp');
    }

    protected function configure(): void
    {
        $this->setDescription('Start the Magento Boost MCP server on stdio (usually launched by your AI agent from its MCP config)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        ini_set('display_errors', 'stderr');
        [$context, $registry, $executor] = BoostRuntime::mcp();
        $server = new Server($context, $registry, $executor);
        $server->serve(STDIN, STDOUT);
        return Command::SUCCESS;
    }
}
