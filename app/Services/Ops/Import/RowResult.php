<?php

namespace App\Services\Ops\Import;

/** One validated CSV row. status: new | duplicate | already_imported | error. */
final class RowResult
{
    /** @param  array<string, mixed>  $data  normalised values ready to store @param  list<string>  $errors @param  list<string>  $warnings */
    public function __construct(
        public int $line,
        public array $data = [],
        public array $errors = [],
        public array $warnings = [],
        public string $status = 'new',
        public ?string $externalId = null,
        public ?string $existingId = null,
        public string $summary = '',
    ) {}

    public function error(string $message): void
    {
        $this->errors[] = $message;
        $this->status = 'error';
    }

    public function isNew(): bool
    {
        return $this->status === 'new';
    }
}
