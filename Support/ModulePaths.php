<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Support;

use Magento\Framework\Component\ComponentRegistrar;

/**
 * UpturnStudio_Boost
 *
 * Module name => directory, without bootstrapping Magento. Composer's autoload "files" run
 * every module's registration.php (and app/etc/NonComposerComponentRegistration.php for
 * app/code), so ComponentRegistrar is already populated once vendor/autoload.php is loaded.
 */
class ModulePaths
{
    /** @return array<string, string> */
    public static function all(): array
    {
        if (!class_exists(ComponentRegistrar::class)) {
            return [];
        }
        $paths = (new ComponentRegistrar())->getPaths(ComponentRegistrar::MODULE);
        ksort($paths);
        return $paths;
    }

    /**
     * Which modules declare each table in etc/db_schema.xml (first = creator, rest extend it).
     *
     * @return array<string, string[]>
     */
    public static function schemaOwners(Project $project): array
    {
        $owners = [];
        $order = array_flip(array_keys($project->modules()));
        foreach (self::all() as $module => $path) {
            $file = $path . '/etc/db_schema.xml';
            if (!is_file($file)) {
                continue;
            }
            $xml = (string) file_get_contents($file);
            if (preg_match_all('/<table\s[^>]*name="([^"]+)"/', $xml, $m)) {
                foreach ($m[1] as $table) {
                    $owners[$table][] = $module;
                }
            }
        }
        foreach ($owners as &$modules) {
            usort($modules, static fn ($a, $b) => ($order[$a] ?? PHP_INT_MAX) <=> ($order[$b] ?? PHP_INT_MAX));
        }
        unset($modules);
        return $owners;
    }
}
