<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\Frontend;

use Magento\Customer\CustomerData\SectionPool;
use Magento\Customer\CustomerData\SectionPoolInterface;
use Magento\Framework\ObjectManager\ConfigInterface as ObjectManagerConfig;
use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;

/**
 * UpturnStudio_Boost
 *
 * Private content (customer-data) sections: the section sources registered on
 * SectionPoolInterface (sectionSourceMap) and the merged etc/frontend/sections.xml invalidation
 * map (which POST actions reload which sections). Used by Luma's customer-data.js and Hyvä's
 * private-content-loaded alike.
 */
class CustomerDataSections extends Tool
{
    public function name(): string
    {
        return 'customer-data-sections';
    }

    public function description(): string
    {
        return 'List private-content (customer-data) sections with their PHP source class (sectionSourceMap) and the sections.xml invalidation map: which controller actions (e.g. checkout/cart/add) reload which sections. Use when a minicart, header greeting, wishlist count or other customer-specific value does not refresh, or when adding a new section or AJAX action. Pass "section" or "action" to filter.';
    }

    public function properties(): array
    {
        return [
            'section' => ['type' => 'string', 'description' => 'Only actions that invalidate this section (e.g. cart).'],
            'action' => ['type' => 'string', 'description' => 'Only actions containing this text (e.g. checkout/cart).'],
        ];
    }

    public function shouldRegister(ToolContext $context): bool
    {
        return $context->project->moduleEnabled('Magento_Customer');
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $om = $context->magento('frontend');
        $sectionFilter = $this->string($arguments, 'section');
        $actionFilter = $this->string($arguments, 'action');

        $config = $om->get(ObjectManagerConfig::class);
        $sources = [];
        foreach ([SectionPoolInterface::class, SectionPool::class] as $type) {
            $args = (array) ($config->getArguments($type) ?? []);
            foreach ((array) ($args['sectionSourceMap'] ?? []) as $name => $class) {
                $sources[$name] = is_array($class) ? (string) ($class['instance'] ?? $class['value'] ?? reset($class)) : (string) $class;
            }
        }
        ksort($sources);

        $invalidations = (array) $om->get('SectionInvalidationConfigData')->get('sections');
        $actions = [];
        foreach ($invalidations as $action => $sections) {
            $list = is_array($sections) ? array_values($sections) : [(string) $sections];
            if ($actionFilter !== null && stripos((string) $action, $actionFilter) === false) {
                continue;
            }
            if ($sectionFilter !== null && !in_array($sectionFilter, $list, true) && !in_array('*', $list, true)) {
                continue;
            }
            $actions[(string) $action] = implode(', ', $list);
        }
        ksort($actions);

        return [
            'sections' => $sectionFilter !== null ? array_intersect_key($sources, [$sectionFilter => true]) : $sources,
            'invalidated_by' => $actions,
            'notes' => [
                'Actions not listed invalidate nothing; a POST that changes customer state needs an entry in your module\'s etc/frontend/sections.xml.',
                '"*" means all sections. Sections are fetched from /customer/section/load.',
            ],
        ];
    }
}
