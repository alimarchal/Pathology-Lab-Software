<?php

namespace App\Services\Ai\Providers;

final class AiRequest
{
    /** @param  array<string, mixed>  $schema  JSON schema the answer must follow */
    public function __construct(
        public readonly string $system,
        public readonly string $user,
        public readonly array $schema,
        public readonly string $schemaName = 'lab_analysis',
        public readonly int $maxTokens = 4096,
    ) {}

    public function withUser(string $user): self
    {
        return new self($this->system, $user, $this->schema, $this->schemaName, $this->maxTokens);
    }
}
