<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Console;

use Symfony\Component\Console\Application as SymfonyApplication;
use UpturnStudio\Boost\Console\Command\ExecuteToolCommand;
use UpturnStudio\Boost\Console\Command\IndexRulesCommand;
use UpturnStudio\Boost\Console\Command\InstallCommand;
use UpturnStudio\Boost\Console\Command\ListSkillsCommand;
use UpturnStudio\Boost\Console\Command\McpCommand;
use UpturnStudio\Boost\Console\Command\ToolsCommand;
use UpturnStudio\Boost\Console\Command\UpdateCommand;
use UpturnStudio\Boost\Mcp\Server;

/**
 * UpturnStudio_Boost
 *
 * The standalone `magento-boost` console application (no Magento bootstrap). The same
 * command classes are registered in bin/magento as boost:* through etc/di.xml.
 */
class Application
{
    public static function create(string $root, string $binary): SymfonyApplication
    {
        BoostRuntime::init($root, $binary);
        $app = new SymfonyApplication('Magento Boost', Server::VERSION);
        $app->addCommands([
            new InstallCommand('install'),
            new UpdateCommand('update'),
            new McpCommand('mcp'),
            new ExecuteToolCommand('execute-tool'),
            new ToolsCommand('tools'),
            new ListSkillsCommand('list-skills'),
            new IndexRulesCommand('index-rules'),
        ]);
        return $app;
    }
}
