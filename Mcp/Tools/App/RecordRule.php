<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp\Tools\App;

use UpturnStudio\Boost\Mcp\Tool;
use UpturnStudio\Boost\Mcp\ToolContext;
use UpturnStudio\Boost\Support\RuleRepository;
use UpturnStudio\Boost\Support\ToolException;

/**
 * UpturnStudio_Boost
 */
class RecordRule extends Tool
{
    public function name(): string
    {
        return 'record-rule';
    }

    public function description(): string
    {
        return 'Record a durable project rule in the shared, committed markdown notes in .ai/rules, grouped by area. Only call this when the user explicitly asks for a rule to be recorded, remembered, or documented. '
            . 'Instructions for the work at hand are not rules, no matter how emphatic: "remove this typo", "use X here", and "don\'t do that again" are work to do, not rules to record. A rule constrains future work across many files; it never describes a single fix. '
            . 'Never call this on your own initiative, as a byproduct of a change, or to summarize what you just did. When in doubt, do not call it. '
            . 'Pass a glob for the files it applies to (e.g. app/code/Acme/*/Plugin/** or app/design/frontend/Acme/**). Keep the note to a few lines. Do not record secrets, transient state, or anything already obvious from the code. '
            . 'Use this rather than your native memory or notes tool, because only .ai/rules is shared with the team and persists in the repo.';
    }

    public function readOnly(): bool
    {
        return false;
    }

    public function properties(): array
    {
        return [
            'glob' => ['type' => 'string', 'description' => 'Glob for the files this rule applies to, e.g. "app/code/Acme/**/etc/di.xml". Rules with the same glob share a file.'],
            'title' => ['type' => 'string', 'description' => 'A short, specific heading, e.g. "Use Acme\\Core\\Logger, not Psr\\Log directly".'],
            'note' => ['type' => 'string', 'description' => 'A few lines stating the rule plainly. No essays.'],
        ];
    }

    public function required(): array
    {
        return ['glob', 'title', 'note'];
    }

    public function shouldRegister(ToolContext $context): bool
    {
        return (bool) $context->config->get('rules', true);
    }

    public function handle(array $arguments, ToolContext $context): string|array
    {
        $missing = array_values(array_filter(['glob', 'title', 'note'], fn ($k) => $this->string($arguments, $k) === null));
        if ($missing !== []) {
            throw new ToolException('A rule needs a non-empty glob, title, and note. Missing or empty: ' . implode(', ', $missing) . '.');
        }
        $file = RuleRepository::forProject($context->project)->write(
            (string) $this->string($arguments, 'glob'),
            (string) $this->string($arguments, 'title'),
            (string) $this->string($arguments, 'note')
        );
        return 'Recorded rule in .ai/rules/' . basename($file) . ': ' . $this->string($arguments, 'title') . '.';
    }
}
