<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Console\Command;

use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use UpturnStudio\Boost\Console\BoostRuntime;
use UpturnStudio\Boost\Mcp\ToolExecutor;
use UpturnStudio\Boost\Mcp\ToolResult;

/**
 * UpturnStudio_Boost
 *
 * Hidden: runs one tool in this (fresh) process and prints {"isError":..,"content":[..]} as the
 * last line of stdout. Also handy for testing a tool by hand:
 *   php bin/magento-boost execute-tool last-error
 *   php bin/magento-boost execute-tool database-query --json '{"query":"SELECT 1"}'
 */
class ExecuteToolCommand extends Command
{
    public function __construct(?string $name = null)
    {
        parent::__construct($name ?? 'boost:execute-tool');
    }

    protected function configure(): void
    {
        $this->setDescription('Run a single Boost MCP tool (internal; used by the MCP server)')
            ->setHidden(true)
            ->addArgument('tool', InputArgument::REQUIRED, 'Tool name, e.g. database-schema')
            ->addArgument('arguments', InputArgument::OPTIONAL, 'Base64-encoded JSON arguments', '')
            ->addOption('json', null, \Symfony\Component\Console\Input\InputOption::VALUE_REQUIRED, 'Plain JSON arguments (for manual testing)')
            ->addOption('pretty', null, \Symfony\Component\Console\Input\InputOption::VALUE_NONE, 'Print the tool text only, pretty-printed (for manual testing)');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $name = (string) $input->getArgument('tool');
        $encoded = (string) $input->getArgument('arguments');
        $json = $input->getOption('json');
        if (is_string($json) && $json !== '') {
            $arguments = json_decode($json, true);
        } elseif ($encoded !== '') {
            $decoded = base64_decode($encoded, true);
            $arguments = $decoded === false ? null : json_decode($decoded, true);
        } else {
            $arguments = [];
        }
        if (!is_array($arguments)) {
            $this->emit($output, ToolResult::error('Invalid arguments: expected a JSON object.'), false);
            return Command::FAILURE;
        }

        [$context, $registry] = BoostRuntime::mcp();
        $tool = $registry->get($name);
        if ($tool === null) {
            $this->emit($output, ToolResult::error("Tool not registered or not allowed: {$name}"), false);
            return Command::FAILURE;
        }
        $result = ToolExecutor::runInProcess($tool, $arguments, $context);
        $this->emit($output, $result, (bool) $input->getOption('pretty'));
        return Command::SUCCESS;
    }

    private function emit(OutputInterface $output, ToolResult $result, bool $pretty): void
    {
        if ($pretty) {
            $decoded = json_decode($result->text, true);
            $text = is_array($decoded) ? json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $result->text;
            $output->writeln(($result->isError ? 'ERROR: ' : '') . $text, OutputInterface::OUTPUT_RAW);
            return;
        }
        // Raw write: no decoration, guaranteed single line, always the last line.
        fwrite(STDOUT, "\n" . json_encode($result->toArray(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE) . "\n");
    }
}
