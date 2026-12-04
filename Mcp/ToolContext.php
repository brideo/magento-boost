<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp;

use Magento\Framework\App\Area;
use Magento\Framework\App\AreaList;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\ObjectManager\ConfigLoaderInterface;
use Magento\Framework\ObjectManagerInterface;
use UpturnStudio\Boost\Support\Config;
use UpturnStudio\Boost\Support\Database;
use UpturnStudio\Boost\Support\Project;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * What a tool gets to work with. The Magento application is only bootstrapped when a tool
 * first asks for the ObjectManager - log, database and file tools never pay that cost and
 * keep working when Magento cannot boot.
 *
 * Tools run one per process (see ToolExecutor), so setting the area code once is safe.
 */
class ToolContext
{
    private ?ObjectManagerInterface $objectManager = null;
    private ?string $area = null;
    private ?Database $database = null;

    public function __construct(
        public readonly Project $project,
        public readonly Config $config
    ) {
    }

    public function database(): Database
    {
        return $this->database ??= new Database($this->project);
    }

    /**
     * The Magento ObjectManager with the given area's configuration loaded. Use it like a
     * service locator - this is a developer tool, not application code.
     */
    public function magento(string $area = 'global'): ObjectManagerInterface
    {
        if ($this->objectManager === null) {
            $this->objectManager = $this->bootstrap();
        }
        if ($area !== 'global' && $this->area === null) {
            $this->area = $area;
            try {
                $this->objectManager->get(State::class)->setAreaCode($area);
            } catch (\Throwable) {
                // already set
            }
            $this->objectManager->configure($this->objectManager->get(ConfigLoaderInterface::class)->load($area));
            try {
                $this->objectManager->get(AreaList::class)->getArea($area)->load(Area::PART_CONFIG);
            } catch (\Throwable) {
                // Some areas (e.g. global, crontab) have no Area object; config is enough.
            }
        } elseif ($area !== 'global' && $this->area !== $area) {
            throw new ToolException("This tool call already loaded the {$this->area} area; Magento cannot switch areas within one process.");
        }
        return $this->objectManager;
    }

    public function isBootstrapped(): bool
    {
        return $this->objectManager !== null;
    }

    private function bootstrap(): ObjectManagerInterface
    {
        $bootstrapFile = $this->project->path('app/bootstrap.php');
        if (!is_file($bootstrapFile)) {
            throw new ToolException('app/bootstrap.php not found - is this a Magento root?');
        }
        if (!$this->project->isInstalled()) {
            throw new ToolException('Magento is not installed (app/etc/env.php has no db connection). Run setup:install first.');
        }
        try {
            if (!defined('BP')) {
                require $bootstrapFile;
            }
            $params = $_SERVER;
            $params[Bootstrap::INIT_PARAM_FILESYSTEM_DIR_PATHS] = $params[Bootstrap::INIT_PARAM_FILESYSTEM_DIR_PATHS] ?? [];
            $bootstrap = Bootstrap::create($this->project->root(), $params);
            $objectManager = $bootstrap->getObjectManager();
        } catch (\Throwable $e) {
            throw new ToolException(
                'Magento failed to bootstrap: ' . get_class($e) . ': ' . $e->getMessage()
                . "\nTools that do not need the application (last-error, read-log-entries, database-query, database-schema) still work - use them to diagnose this."
            );
        }
        return $objectManager;
    }
}
