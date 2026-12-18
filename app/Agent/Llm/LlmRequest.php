<?php

namespace App\Agent\Llm;

/** @phpstan-type Block array<string, mixed> */
final class LlmRequest
{
    /**
     * @param  list<array<string, mixed>>  $system  text blocks; the stable ones first and marked cacheable, what changes per request last
     * @param  list<array<string, mixed>>  $tools  neutral tool definitions: name, description, schema (JSON Schema)
     * @param  list<array<string, mixed>>  $messages  role + content (a string, or blocks as a provider returned them)
     */
    public function __construct(
        public readonly string $model,
        public readonly array $system,
        public readonly array $tools,
        public readonly array $messages,
        public readonly int $maxTokens,
        public readonly string $effort = 'low',
    ) {}
}
