<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Support;

/**
 * UpturnStudio_Boost
 *
 * Renders Boost markdown templates. Deliberately NOT executable PHP (unlike Laravel Boost's
 * Blade), so guidelines and skills shipped by third-party modules cannot run code during
 * boost:install. Supports:
 *
 *   @if(hyva && magento>=2.4.7)      on its own line; nestable
 *   @elseif(luma)
 *   @else
 *   @endif
 *   {{ magento:setup:upgrade }}      placeholders, see Assist::placeholder()
 *   \{{ literal }}                   escaped, rendered as {{ literal }}
 */
class TemplateRenderer
{
    public function __construct(private readonly Assist $assist)
    {
    }

    public function render(string $template): string
    {
        $lines = explode("\n", str_replace("\r\n", "\n", $template));
        $out = [];
        // Each stack frame: [parentActive, thisBranchActive, anyBranchTaken]
        $stack = [];
        $active = true;
        foreach ($lines as $number => $line) {
            $trimmed = trim($line);
            if (preg_match('/^@if\s*\((.*)\)\s*$/', $trimmed, $m)) {
                $result = $active && $this->assist->evaluate($m[1]);
                $stack[] = [$active, $result, $result];
                $active = $result;
                continue;
            }
            if (preg_match('/^@elseif\s*\((.*)\)\s*$/', $trimmed, $m)) {
                $frame = array_pop($stack) ?? throw new \RuntimeException('@elseif without @if on line ' . ($number + 1));
                [$parent, , $taken] = $frame;
                $result = $parent && !$taken && $this->assist->evaluate($m[1]);
                $stack[] = [$parent, $result, $taken || $result];
                $active = $result;
                continue;
            }
            if ($trimmed === '@else') {
                $frame = array_pop($stack) ?? throw new \RuntimeException('@else without @if on line ' . ($number + 1));
                [$parent, , $taken] = $frame;
                $result = $parent && !$taken;
                $stack[] = [$parent, $result, true];
                $active = $result;
                continue;
            }
            if ($trimmed === '@endif') {
                $frame = array_pop($stack) ?? throw new \RuntimeException('@endif without @if on line ' . ($number + 1));
                $active = $frame[0];
                continue;
            }
            if ($active) {
                $out[] = $this->placeholders($line);
            }
        }
        if ($stack !== []) {
            throw new \RuntimeException('Unclosed @if in template.');
        }
        return self::tidy(implode("\n", $out));
    }

    private function placeholders(string $line): string
    {
        $line = preg_replace_callback('/(?<!\\\\)\{\{\s*(.+?)\s*\}\}/', fn ($m) => $this->assist->placeholder($m[1]), $line) ?? $line;
        return str_replace('\\{{', '{{', $line);
    }

    /** LF endings, max one blank line in a row, blank line around headings, trailing newline. */
    public static function tidy(string $markdown): string
    {
        $markdown = preg_replace("/[ \t]+\n/", "\n", $markdown) ?? $markdown;
        $lines = explode("\n", $markdown);
        $out = [];
        $inFence = false;
        foreach ($lines as $line) {
            if (preg_match('/^\s*(```|~~~)/', $line)) {
                $inFence = !$inFence;
            }
            if (!$inFence && preg_match('/^#{1,6} /', $line) && $out !== [] && end($out) !== '') {
                $out[] = '';
            }
            $out[] = $line;
        }
        $markdown = implode("\n", $out);
        $markdown = preg_replace("/\n{3,}/", "\n\n", $markdown) ?? $markdown;
        return trim($markdown) . "\n";
    }
}
