<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Console;

use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Mcp\ToolExecutor;
use UpturnStudio\Boost\Mcp\ToolRegistry;
use UpturnStudio\Boost\Support\Config;
use UpturnStudio\Boost\Support\Project;

/**
 * UpturnStudio_Boost
 *
 * Resolves the Magento root and the magento-boost binary whether the commands run from the
 * standalone binary or from bin/magento (where BP is defined and the ObjectManager built the
 * command).
 */
class BoostRuntime
{
    private static ?string $root = null;
    private static ?string $binary = null;

    public static function init(string $root, string $binary): void
    {
        self::$root = $root;
        self::$binary = $binary;
    }

    public static function root(): string
    {
        if (self::$root !== null) {
            return self::$root;
        }
        if (defined('BP')) {
            return self::$root = (string) BP;
        }
        $env = getenv('BOOST_MAGENTO_ROOT');
        return self::$root = is_string($env) && $env !== '' ? $env : (string) getcwd();
    }

    /** Absolute path of bin/magento-boost inside this module. */
    public static function binary(): string
    {
        return self::$binary ??= dirname(__DIR__) . '/bin/magento-boost';
    }

    public static function project(): Project
    {
        return new Project(self::root());
    }

    /** @return array{0: ToolContext, 1: ToolRegistry, 2: ToolExecutor} */
    public static function mcp(): array
    {
        $project = self::project();
        $context = new ToolContext($project, Config::forProject($project));
        $registry = new ToolRegistry($context);
        return [$context, $registry, new ToolExecutor($context, $registry, self::binary())];
    }
}
