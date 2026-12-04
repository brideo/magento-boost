<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Frontend;

use Magento\Csp\Api\ModeConfigManagerInterface;
use Magento\Csp\Api\PolicyCollectorInterface;
use Magento\Csp\Model\Policy\FetchPolicy;
use Magento\Framework\Component\ComponentRegistrar;
use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 *
 * The storefront Content-Security-Policy: mode (report-only/enforced, report URI) and every
 * merged policy from Magento\Csp's collectors (config csp/policies/storefront*, all
 * csp_whitelist.xml files), with the modules whose csp_whitelist.xml contributes each host.
 */
class CspPolicies extends Tool
{
    public function name(): string
    {
        return 'csp-policies';
    }

    public function description(): string
    {
        return 'Show the effective storefront Content-Security-Policy: report-only vs enforced, report URI, and each directive (script-src, connect-src, img-src, frame-src ...) with self/inline/eval flags, hosts and hash count, plus which module\'s csp_whitelist.xml whitelists each host. Use before adding a third-party script, iframe, font or API call, and when the browser reports a CSP violation. Pass "host" to find who whitelists a host.';
    }

    public function properties(): array
    {
        return [
            'directive' => ['type' => 'string', 'description' => 'Only this directive, e.g. script-src.'],
            'host' => ['type' => 'string', 'description' => 'Find the directives/modules that allow this host (substring match).'],
            'area' => ['type' => 'string', 'enum' => ['frontend', 'adminhtml'], 'description' => 'Default frontend.'],
        ];
    }

    public function shouldRegister(ToolContext $context): bool
    {
        return $context->project->moduleEnabled('Magento_Csp');
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $area = $this->string($arguments, 'area', 'frontend');
        $directive = $this->string($arguments, 'directive');
        $host = $this->string($arguments, 'host');
        $om = $context->magento($area);
        $warnings = [];

        $mode = null;
        try {
            $configured = $om->get(ModeConfigManagerInterface::class)->getConfigured();
            $mode = ['report_only' => $configured->isReportOnly(), 'report_uri' => $configured->getReportUri()];
        } catch (\Throwable $e) {
            $warnings[] = 'Mode unavailable: ' . $e->getMessage();
        }

        try {
            $policies = $om->get(PolicyCollectorInterface::class)->collect([]);
        } catch (\Throwable $e) {
            throw new ToolException('Could not collect CSP policies: ' . $e->getMessage());
        }

        $sources = $this->whitelistSources($context);
        $out = [];
        foreach ($policies as $policy) {
            $id = $policy->getId();
            if ($directive !== null && $id !== $directive) {
                continue;
            }
            if ($policy instanceof FetchPolicy) {
                $hosts = [];
                foreach ($policy->getHostSources() as $h) {
                    if ($host !== null && stripos($h, $host) === false) {
                        continue;
                    }
                    $hosts[$h] = isset($sources[$id][$h]) ? implode(', ', array_unique($sources[$id][$h])) : 'config/runtime';
                }
                if ($host !== null && $hosts === []) {
                    continue;
                }
                $out[$id] = array_filter([
                    'self' => $policy->isSelfAllowed(),
                    'inline' => $policy->isInlineAllowed(),
                    'eval' => $policy->isEvalAllowed(),
                    'none' => $policy->isNoneAllowed() ?: null,
                    'schemes' => $policy->getSchemeSources() ?: null,
                    'hashes' => count($policy->getHashes()) ?: null,
                    'hosts' => $host !== null ? $hosts : (count($hosts) > 40 ? array_slice($hosts, 0, 40) + ['…' => (count($hosts) - 40) . ' more, pass host to search'] : $hosts),
                ], static fn ($v) => $v !== null);
            } elseif ($host === null) {
                $out[$id] = $policy->getValue();
            }
        }
        ksort($out);

        $script = $out['script-src'] ?? null;
        if (is_array($script) && ($script['eval'] ?? false)) {
            $warnings[] = 'script-src allows unsafe-eval (needed by Luma/Knockout and non-CSP Alpine builds).';
        }
        $result = [
            'area' => $area,
            'mode' => $mode,
            'policies' => $out === [] ? 'No matching policies.' : $out,
            'note' => 'Runtime additions (DynamicCollector, per-controller CspAwareActionInterface, nonces from $secureRenderer / $hyvaCsp) are added per request and not shown. Add hosts in your module\'s etc/csp_whitelist.xml.',
        ];
        if ($warnings !== []) {
            $result['warnings'] = $warnings;
        }
        return $result;
    }

    /** @return array<string, array<string, string[]>> directive => host => modules */
    private function whitelistSources(ToolContext $context): array
    {
        $registrar = new ComponentRegistrar();
        $map = [];
        foreach ($context->project->enabledModules() as $module) {
            $path = $registrar->getPath(ComponentRegistrar::MODULE, $module);
            $file = $path !== null ? $path . '/etc/csp_whitelist.xml' : null;
            if ($file === null || !is_file($file)) {
                continue;
            }
            $xml = @simplexml_load_file($file);
            if ($xml === false) {
                continue;
            }
            foreach ($xml->xpath('//policy') ?: [] as $policy) {
                $id = (string) $policy['id'];
                foreach ($policy->xpath('.//value[@type="host"]') ?: [] as $value) {
                    $map[$id][trim((string) $value)][] = $module;
                }
            }
        }
        return $map;
    }
}
