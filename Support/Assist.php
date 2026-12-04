<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Support;

/**
 * UpturnStudio_Boost
 *
 * The Magento equivalent of Laravel Boost's GuidelineAssist: answers the conditions used in
 * guideline/skill/prompt frontmatter ("when:") and @if() blocks, and renders {{ }}
 * placeholders so commands match the project's environment.
 *
 * Conditions (combine with &&, || and a leading !):
 *   mcp, skills, php_eval, browser_logs, tests      features chosen at install time
 *   always
 *   edition:mage-os | edition:adobe-commerce | edition:magento-open-source
 *   cloud, b2b, hyva, luma, breeze, hyva-checkout, n98, graphql, multi-store
 *   package:vendor/name     package:hyva-themes/magento2-theme-module>=1.3
 *   direct:vendor/name      only when the project requires it directly
 *   module:Magento_GraphQl  enabled in app/etc/config.php
 *   magento>=2.4.7  php>=8.3  hyva>=1.3  mage-os>=2.0
 *   env:warden | env:ddev | env:herd | env:docker-magento | env:lando | env:valet | env:native
 *   mode:developer | mode:production
 *   file:relative/path      exists relative to the Magento root
 *   bin:phpstan             vendor/bin/phpstan exists
 *
 * Placeholders:
 *   {{ magento:cache:clean config }}   -> ddev magento cache:clean config
 *   {{ composer:require vendor/x }}    {{ php:-v }}   {{ bin:phpunit -c dev/tests/unit }}
 *   {{ mysql }} {{ php_version }} {{ magento_version }} {{ mage_os_version }} {{ edition }}
 *   {{ environment }} {{ mode }} {{ hyva_version }} {{ purpose }} {{ search_engine }}
 *   {{ frontend_themes }} {{ boost:<cmd> }} (bin/magento boost:<cmd>, or magento-boost <cmd> when the module is disabled)
 */
class Assist
{
    /** @param array<string, bool> $features */
    public function __construct(
        public readonly Project $project,
        private readonly array $features = [],
        private readonly ?Config $config = null
    ) {
    }

    public function feature(string $name): bool
    {
        return (bool) ($this->features[$name] ?? false);
    }

    public function evaluate(string|bool|null $expression): bool
    {
        if ($expression === null || $expression === true || $expression === '') {
            return true;
        }
        if ($expression === false) {
            return false;
        }
        foreach (explode('||', $expression) as $any) {
            $all = true;
            foreach (explode('&&', $any) as $atom) {
                $atom = trim($atom);
                $negate = str_starts_with($atom, '!');
                $result = $this->atom(ltrim($atom, '! '));
                if ($negate ? $result : !$result) {
                    $all = false;
                    break;
                }
            }
            if ($all) {
                return true;
            }
        }
        return false;
    }

    private function atom(string $atom): bool
    {
        $p = $this->project;
        if (preg_match('/^(magento|php|hyva|mage-os)\s*(>=|<=|==|!=|>|<)\s*([\d.]+(?:-p\d+)?)$/', $atom, $m)) {
            $current = match ($m[1]) {
                'magento' => $p->magentoVersion(),
                'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION,
                'hyva' => $p->hyvaVersion(),
                'mage-os' => $p->mageOsVersion(),
            };
            if ($current === null) {
                return false;
            }
            $normalise = static fn (string $v) => preg_replace('/-p(\d+)$/', '.$1', $v) ?? $v;
            return version_compare($normalise($current), $normalise($m[3]), $m[2]);
        }
        if (str_contains($atom, ':')) {
            [$type, $value] = explode(':', $atom, 2);
            $value = trim($value);
            return match ($type) {
                'edition' => $p->edition() === $value,
                'package', 'direct' => $this->packageCondition($value, $type === 'direct'),
                'module' => $p->moduleEnabled($value),
                'env' => $p->environment()->type() === $value,
                'mode' => $p->mode() === $value,
                'file' => str_contains($value, '*') ? (glob($p->path($value)) ?: []) !== [] : file_exists($p->path($value)),
                'bin' => $p->hasBinary($value),
                'feature' => $this->feature($value),
                default => false,
            };
        }
        return match ($atom) {
            'always' => true,
            'mcp', 'skills', 'php_eval', 'browser_logs', 'tests', 'guidelines' => $this->feature($atom),
            'cloud' => $p->isCloud(),
            'b2b' => $p->hasB2B(),
            'hyva' => $p->usesHyva(),
            'luma' => $p->usesLuma(),
            'breeze' => $p->usesBreeze(),
            'hyva-checkout' => $p->usesHyvaCheckout(),
            'adobe-commerce' => $p->isAdobeCommerce(),
            'mage-os' => $p->isMageOs(),
            'n98' => $p->usesN98(),
            'graphql' => $p->moduleEnabled('Magento_GraphQl'),
            'purpose' => trim((string) ($this->config?->get('purpose', '') ?? '')) !== '',
            default => $this->feature($atom),
        };
    }

    private function packageCondition(string $value, bool $direct): bool
    {
        $constraint = null;
        if (preg_match('/^([^<>=!]+)(>=|<=|==|>|<)([\d.]+)$/', $value, $m)) {
            [$value, $constraint] = [$m[1], [$m[2], $m[3]]];
        }
        if (!$this->project->hasPackage($value)) {
            return false;
        }
        if ($direct && !$this->project->isDirectDependency($value)) {
            return false;
        }
        if ($constraint !== null) {
            $version = $this->project->packageVersion($value);
            return $version !== null && version_compare($version, $constraint[1], $constraint[0]);
        }
        return true;
    }

    public function placeholder(string $expression): string
    {
        $expression = trim($expression);
        $env = $this->project->environment();
        if (preg_match('/^(magento|composer|php|bin|boost):(.*)$/s', $expression, $m)) {
            $args = trim($m[2]);
            return match ($m[1]) {
                'magento' => $env->magentoCommand($args),
                'composer' => $env->composerCommand($args),
                'php' => $env->phpCommand($args),
                'bin' => $this->bin($args),
                'boost' => $this->boostCommand($args),
            };
        }
        $p = $this->project;
        return match ($expression) {
            'magento' => $env->magentoCommand(),
            'composer' => $env->composerCommand(),
            'mysql' => $env->mysqlCommand(),
            'boost' => $this->boostCommand(),
            'php_version' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
            'magento_version' => (string) ($p->magentoVersion() ?? '2.4.x'),
            'magento_minor' => (string) (preg_match('/^(\d+\.\d+\.\d+)/', (string) $p->magentoVersion(), $mm) ? $mm[1] : '2.4'),
            'mage_os_version' => (string) ($p->mageOsVersion() ?? ''),
            'edition' => $p->editionLabel(),
            'environment' => $env->label(),
            'mode' => $p->mode(),
            'hyva_version' => (string) ($p->hyvaVersion() ?? ''),
            'search_engine' => (string) ($p->searchEngine() ?? 'opensearch'),
            'purpose' => (string) ($this->config?->get('purpose', '') ?? ''),
            'frontend_themes' => $this->frontendThemes(),
            default => '{{ ' . $expression . ' }}',
        };
    }

    private function bin(string $args): string
    {
        $parts = preg_split('/\s+/', $args, 2) ?: [''];
        return $this->project->environment()->binCommand($parts[0], $parts[1] ?? '');
    }

    /**
     * Boost commands go through bin/magento (bin/magento boost:update), like php artisan boost:*.
     * The standalone binary is only used before the module is enabled or when boost.json sets
     * mcp.standalone.
     */
    public function usesMagentoCli(): bool
    {
        return $this->project->moduleEnabled("UpturnStudio_Boost") && !($this->config?->standalone() ?? false);
    }

    /** The command for a Boost subcommand: "update" => bin/magento boost:update (or magento-boost update). */
    public function boostCommand(string $args = ""): string
    {
        $args = trim($args);
        if ($this->usesMagentoCli()) {
            return $this->project->environment()->magentoCommand($args === "" ? "list boost" : "boost:" . $args);
        }
        return trim($this->project->environment()->phpCommand($this->boostBinaryRelative()) . " " . $args);
    }

    /** As typed in composer.json scripts, which run on the host PHP: "@php bin/magento boost:update". */
    public function composerScript(string $args): string
    {
        return $this->usesMagentoCli() ? "@php bin/magento boost:" . $args : "@php " . $this->boostBinaryRelative() . " " . $args;
    }

    public function boostBinaryRelative(): string
    {
        $vendorBin = $this->project->vendorDir() . '/bin/magento-boost';
        if (is_file($vendorBin)) {
            return ltrim(substr($vendorBin, strlen($this->project->root())), '/');
        }
        $self = dirname(__DIR__) . '/bin/magento-boost';
        $root = $this->project->root();
        return str_starts_with($self, $root . '/') ? substr($self, strlen($root) + 1) : $self;
    }

    private function frontendThemes(): string
    {
        $themes = [];
        foreach ($this->project->themes() as $theme) {
            if ($theme['area'] === 'frontend' && !in_array($theme['code'], ['Magento/blank'], true)) {
                $themes[] = $theme['code'] . ' (' . $theme['family'] . ')';
            }
        }
        return $themes === [] ? 'none' : implode(', ', $themes);
    }
}
