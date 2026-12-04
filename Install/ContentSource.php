<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Install;

use UpturnStudio\Boost\Support\ModulePaths;
use UpturnStudio\Boost\Support\Project;

/**
 * UpturnStudio_Boost
 *
 * Where guidelines and skills come from, in precedence order (later wins on the same key):
 *   1. Boost's own resources/guidelines and resources/skills
 *   2. Third-party packages and modules that ship resources/boost/{guidelines,skills} - only
 *      direct composer dependencies and app/code modules, and only the ones selected at install
 *   3. The project's .ai/guidelines and .ai/skills (same relative path = override; an empty
 *      guideline file disables the built-in one)
 */
class ContentSource
{
    public function __construct(private readonly Project $project)
    {
    }

    public function builtInDir(string $type): string
    {
        return dirname(__DIR__) . '/resources/' . $type;
    }

    /**
     * Third-party packages/modules that ship Boost content.
     *
     * @return array<string, array{name: string, path: string, guidelines: bool, skills: bool, origin: string}>
     */
    public function thirdParty(): array
    {
        $found = [];
        foreach ($this->project->packages() as $name => $package) {
            if (!$package['direct'] || $package['path'] === null || $name === 'upturnstudio/magento-boost') {
                continue;
            }
            $this->collect($found, $name, $package['path'], 'composer');
        }
        $appCode = $this->project->path('app/code') . '/';
        foreach (ModulePaths::all() as $module => $path) {
            if (str_starts_with($path, $appCode) && $module !== 'UpturnStudio_Boost') {
                $this->collect($found, $module, $path, 'app/code');
            }
        }
        ksort($found);
        return $found;
    }

    private function collect(array &$found, string $name, string $path, string $origin): void
    {
        $guidelines = is_dir($path . '/resources/boost/guidelines');
        $skills = is_dir($path . '/resources/boost/skills');
        if ($guidelines || $skills) {
            $found[$name] = ['name' => $name, 'path' => $path, 'guidelines' => $guidelines, 'skills' => $skills, 'origin' => $origin];
        }
    }

    /**
     * @param string[] $selectedPackages
     * @return array<string, array{file: string, source: string}> guideline key => file
     */
    public function guidelineFiles(array $selectedPackages): array
    {
        $files = [];
        foreach ($this->scan($this->builtInDir('guidelines')) as $key => $file) {
            $files[$key] = ['file' => $file, 'source' => 'boost'];
        }
        $thirdParty = $this->thirdParty();
        foreach ($selectedPackages as $package) {
            if (!isset($thirdParty[$package]) || !$thirdParty[$package]['guidelines']) {
                continue;
            }
            foreach ($this->scan($thirdParty[$package]['path'] . '/resources/boost/guidelines') as $key => $file) {
                $files[$package . '/' . $key] = ['file' => $file, 'source' => $package];
            }
        }
        foreach ($this->scan($this->project->path('.ai/guidelines')) as $key => $file) {
            if (isset($files[$key])) {
                // Same path as a built-in/third-party guideline: override (empty file = disable).
                $files[$key] = ['file' => $file, 'source' => 'project override'];
                continue;
            }
            $files['.ai/' . $key] = ['file' => $file, 'source' => 'project'];
        }
        return $files;
    }

    /**
     * @param string[] $selectedPackages
     * @return array<string, array{dir: string, source: string}> skill name => directory
     */
    public function skillDirs(array $selectedPackages): array
    {
        $dirs = [];
        $add = static function (string $base, string $source) use (&$dirs): void {
            foreach (glob($base . '/*/SKILL.md') ?: [] as $skillFile) {
                $dirs[basename(dirname($skillFile))] = ['dir' => dirname($skillFile), 'source' => $source];
            }
        };
        $add($this->builtInDir('skills'), 'boost');
        $thirdParty = $this->thirdParty();
        foreach ($selectedPackages as $package) {
            if (isset($thirdParty[$package]) && $thirdParty[$package]['skills']) {
                $add($thirdParty[$package]['path'] . '/resources/boost/skills', $package);
            }
        }
        $add($this->project->path('.ai/skills'), 'project');
        ksort($dirs);
        return $dirs;
    }

    /** @return array<string, string> key (relative path without .md) => file */
    private function scan(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if ($file->isFile() && $file->getExtension() === 'md') {
                $relative = substr($file->getPathname(), strlen($dir) + 1, -3);
                $files[str_replace(DIRECTORY_SEPARATOR, '/', $relative)] = $file->getPathname();
            }
        }
        ksort($files);
        return $files;
    }
}
