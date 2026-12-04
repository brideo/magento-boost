<?php
/**
 * UpturnStudio_Boost
 */
declare(strict_types=1);

namespace UpturnStudio\Boost\Mcp;

/**
 * UpturnStudio_Boost
 *
 * A tools/call result: {content: [{type: text, text}], isError}. Array results are sent as
 * JSON text, like Laravel MCP's Response::json().
 */
class ToolResult
{
    private function __construct(public readonly string $text, public readonly bool $isError)
    {
    }

    public static function from(string|array $value): self
    {
        if (is_array($value)) {
            $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR);
            return new self($json === false ? '{}' : $json, false);
        }
        return new self($value, false);
    }

    public static function error(string $message): self
    {
        return new self($message, true);
    }

    public function toArray(): array
    {
        return [
            'content' => [['type' => 'text', 'text' => $this->text]],
            'isError' => $this->isError,
        ];
    }

    public static function fromArray(array $data): self
    {
        $text = (string) ($data['content'][0]['text'] ?? '');
        return new self($text, (bool) ($data['isError'] ?? false));
    }
}
