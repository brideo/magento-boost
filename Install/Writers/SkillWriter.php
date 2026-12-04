<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Install\Writers;

use UpturnStudio\Boost\Support\Assist;
use UpturnStudio\Boost\Support\Frontmatter;
use UpturnStudio\Boost\Support\TemplateRenderer;

/**
 * UpturnStudio_Boost
 *
 * Installs skills into an agent's skills directory (.claude/skills/<name>/SKILL.md etc.).
 * Markdown files are rendered for this project's environment; Boost-only frontmatter keys
 * (when, order) are stripped; other files are copied as-is. Skills Boost installed earlier but
 * no longer selects are removed; skills Boost never installed are never touched.
 */
class SkillWriter
{
    private const BOOST_KEYS = ['when', 'order'];

    public function __construct(private readonly Assist $assist)
    {
    }

    /**
     * @param array<string, array{dir: string, source: string}> $skills
     * @param string[] $previouslyInstalled
     */
    public function sync(string $targetDir, array $skills, array $previouslyInstalled): void
    {
        foreach ($previouslyInstalled as $name) {
            if (!isset($skills[$name]) && self::validName($name) && is_dir($targetDir . '/' . $name)) {
                self::removeDir($targetDir . '/' . $name);
            }
        }
        foreach ($skills as $name => $skill) {
            if (!self::validName($name)) {
                continue;
            }
            $this->install($skill['dir'], $targetDir . '/' . $name);
        }
    }

    /** Whether a skill applies to this project (its "when:" condition). */
    public function applies(string $skillDir): bool
    {
        [$meta] = Frontmatter::parse((string) file_get_contents($skillDir . '/SKILL.md'));
        if (!isset($meta['name'], $meta['description'])) {
            return false;
        }
        return $this->assist->evaluate(isset($meta['when']) ? (string) $meta['when'] : null);
    }

    private function install(string $source, string $target): void
    {
        if (is_dir($target) || is_link($target)) {
            self::removeDir($target);
        }
        mkdir($target, 0775, true);
        $renderer = new TemplateRenderer($this->assist);
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($source, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            $relative = substr($item->getPathname(), strlen($source) + 1);
            $destination = $target . '/' . $relative;
            if ($item->isDir()) {
                if (!is_dir($destination)) {
                    mkdir($destination, 0775, true);
                }
                continue;
            }
            if ($item->getExtension() === 'md') {
                $content = (string) file_get_contents($item->getPathname());
                if (basename($relative) === 'SKILL.md') {
                    $content = Frontmatter::withoutKeys($content, self::BOOST_KEYS);
                    [, $body, $raw] = Frontmatter::parse($content);
                    $content = "---\n" . trim($raw) . "\n---\n\n" . $renderer->render($body);
                } else {
                    $content = $renderer->render($content);
                }
                file_put_contents($destination, $content);
            } else {
                copy($item->getPathname(), $destination);
                @chmod($destination, fileperms($item->getPathname()) & 0777);
            }
        }
    }

    public static function validName(string $name): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9\-]{0,63}$/', $name);
    }

    private static function removeDir(string $dir): void
    {
        if (is_link($dir) || is_file($dir)) {
            unlink($dir);
            return;
        }
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $item->isDir() && !$item->isLink() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($dir);
    }
}
