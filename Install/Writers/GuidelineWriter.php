<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Install\Writers;

/**
 * UpturnStudio_Boost
 *
 * Writes the composed guidelines into CLAUDE.md / AGENTS.md / GEMINI.md between
 * <magento-boost-guidelines> tags. Re-running replaces only that block; anything the team
 * wrote outside it is preserved.
 */
class GuidelineWriter
{
    public const OPEN = '<magento-boost-guidelines>';
    public const CLOSE = '</magento-boost-guidelines>';

    public const NEW = 'new';
    public const REPLACED = 'replaced';
    public const NOOP = 'noop';

    public function write(string $file, string $guidelines): string
    {
        if (trim($guidelines) === '') {
            return self::NOOP;
        }
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $handle = fopen($file, 'c+');
        if ($handle === false) {
            throw new \RuntimeException("Cannot open {$file} for writing.");
        }
        $attempts = 0;
        while (!flock($handle, LOCK_EX | LOCK_NB)) {
            if (++$attempts > 3) {
                fclose($handle);
                throw new \RuntimeException("{$file} is locked by another process.");
            }
            usleep(100000 * $attempts + random_int(0, 50000));
        }
        $existing = (string) stream_get_contents($handle);
        $block = self::OPEN . "\n" . trim($guidelines) . "\n\n" . self::CLOSE;
        $pattern = '/' . preg_quote(self::OPEN, '/') . '.*?' . preg_quote(self::CLOSE, '/') . '/s';
        if (preg_match($pattern, $existing)) {
            $content = (string) preg_replace_callback($pattern, static fn () => $block, $existing, 1);
            $status = self::REPLACED;
        } else {
            $existing = rtrim($existing);
            $content = $existing === '' ? $block : $existing . "\n\n===\n\n" . $block;
            $status = self::NEW;
        }
        $content = rtrim($content) . "\n";
        ftruncate($handle, 0);
        rewind($handle);
        fwrite($handle, $content);
        fflush($handle);
        flock($handle, LOCK_UN);
        fclose($handle);
        return $status;
    }
}
