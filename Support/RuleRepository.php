<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Support;

/**
 * UpturnStudio_Boost
 *
 * Project rules in .ai/rules/*.md (committed, shared with the team), each file scoped by a
 * `paths:` glob in its frontmatter, plus a generated .ai/rules/index.md. Ported from Laravel
 * Boost's RuleRepository.
 */
class RuleRepository
{
    public function __construct(private readonly string $directory)
    {
    }

    public static function forProject(Project $project): self
    {
        return new self($project->path('.ai/rules'));
    }

    public function write(string $glob, string $title, string $note): string
    {
        if (!is_dir($this->directory)) {
            mkdir($this->directory, 0775, true);
        }
        $file = $this->findByGlob($glob);
        if ($file === null) {
            $file = $this->directory . '/' . $this->uniqueSlug($glob) . '.md';
            $heading = ucwords(str_replace(['-', '_'], ' ', basename($file, '.md')));
            file_put_contents($file, "---\npaths:\n  - \"{$glob}\"\n---\n# {$heading}\n");
        }
        $content = rtrim((string) file_get_contents($file));
        file_put_contents($file, $content . "\n\n## " . trim($title) . "\n" . trim($note) . "\n");
        $this->writeIndex();
        return $file;
    }

    /** @return array<string, string[]> file => globs */
    public function all(): array
    {
        $rules = [];
        foreach (glob($this->directory . '/*.md') ?: [] as $file) {
            if (basename($file) === 'index.md') {
                continue;
            }
            [$meta] = Frontmatter::parse((string) file_get_contents($file));
            $paths = $meta['paths'] ?? [];
            $rules[$file] = is_array($paths) ? array_map('strval', $paths) : [(string) $paths];
        }
        ksort($rules);
        return $rules;
    }

    public function writeIndex(): string
    {
        if (!is_dir($this->directory)) {
            mkdir($this->directory, 0775, true);
        }
        $rows = [];
        foreach ($this->all() as $file => $globs) {
            foreach ($globs as $glob) {
                $rows[] = '| ' . $glob . ' | .ai/rules/' . basename($file) . ' |';
            }
        }
        $index = "# Project Rules Index\n\nBefore planning or editing, check every row for a glob matching the file's path and read every matching rule file. A file may match multiple rows.\n\n";
        $index .= $rows === [] ? "No rules recorded yet.\n" : "| Applies to | Rule file |\n| --- | --- |\n" . implode("\n", $rows) . "\n";
        $file = $this->directory . '/index.md';
        file_put_contents($file, $index);
        return $file;
    }

    private function findByGlob(string $glob): ?string
    {
        foreach ($this->all() as $file => $globs) {
            if ($globs === [$glob]) {
                return $file;
            }
        }
        return null;
    }

    private function uniqueSlug(string $glob): string
    {
        $segments = array_values(array_filter(explode('/', $glob), static fn ($s) => $s !== '' && !str_contains($s, '*')
            && !in_array($s, ['app', 'code', 'design', 'frontend', 'view', 'etc'], true)));
        $base = strtolower((string) preg_replace('/[^A-Za-z0-9]+/', '-', implode('-', array_slice($segments, -2)) ?: 'general'));
        $base = trim($base, '-') ?: 'general';
        $slug = $base;
        $i = 2;
        while (is_file($this->directory . '/' . $slug . '.md')) {
            $slug = $base . '-' . $i++;
        }
        return $slug;
    }
}
