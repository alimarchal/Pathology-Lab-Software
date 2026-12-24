<?php

namespace App\Services\Ai;

/** What may leave the server (`data`), its hash, and the private lookup from the identifiers the model sees back to our rows (`index`, never sent). */
final class DeidentifiedPayload
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, array<string, mixed>>  $index  ref => [parameter_id, base_code, flag, value_numeric, value_text, test_id, test_code, ...]
     * @param  list<string>  $orderedTestCodes
     */
    public function __construct(
        public readonly array $data,
        public readonly string $hash,
        public readonly array $index,
        public readonly array $orderedTestCodes,
        public readonly string $specialist = Specialist::DEFAULT,
    ) {}
}
