<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Install;

use UpturnStudio\Boost\Support\Assist;
use UpturnStudio\Boost\Support\Frontmatter;
use UpturnStudio\Boost\Support\TemplateRenderer;

/**
 * UpturnStudio_Boost
 *
 * Selects the guidelines that apply to this project (frontmatter "when:"), renders them for
 * its environment and concatenates them with "=== key rules ===" headers.
 */
class GuidelineComposer
{
    /** @var array<string, string> key => error */
    private array $failures = [];

    public function __construct(
        private readonly ContentSource $source,
        private readonly Assist $assist,
        private readonly array $exclude = []
    ) {
    }

    /** @return array<string, array{content: string, source: string, order: int}> */
    public function resolve(array $selectedPackages): array
    {
        $renderer = new TemplateRenderer($this->assist);
        $guidelines = [];
        foreach ($this->source->guidelineFiles($selectedPackages) as $key => $entry) {
            if (in_array($key, $this->exclude, true)) {
                continue;
            }
            $raw = (string) file_get_contents($entry['file']);
            if (trim($raw) === '') {
                continue; // empty override disables
            }
            [$meta, $body] = Frontmatter::parse($raw);
            try {
                if (!$this->assist->evaluate(isset($meta['when']) ? (string) $meta['when'] : null)) {
                    continue;
                }
                $content = trim($renderer->render($body));
            } catch (\Throwable $e) {
                $this->failures[$key] = $e->getMessage();
                continue;
            }
            if ($content === '') {
                continue;
            }
            $order = (int) ($meta['order'] ?? (str_starts_with($key, '.ai/') ? 5 : 100));
            $guidelines[$key] = ['content' => $content, 'source' => $entry['source'], 'order' => $order];
        }
        uksort($guidelines, static function ($a, $b) use ($guidelines) {
            return [$guidelines[$a]['order'], $a] <=> [$guidelines[$b]['order'], $b];
        });
        return $guidelines;
    }

    public function compose(array $guidelines): string
    {
        $parts = [];
        foreach ($guidelines as $key => $guideline) {
            $parts[] = "=== {$key} rules ===\n\n" . $guideline['content'];
        }
        return TemplateRenderer::tidy(implode("\n\n", $parts));
    }

    /** @return array<string, string> */
    public function failures(): array
    {
        return $this->failures;
    }
}
