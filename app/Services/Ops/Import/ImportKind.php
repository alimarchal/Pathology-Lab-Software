<?php

namespace App\Services\Ops\Import;

/** One importable thing. The engine reads the file, maps columns, calls validate() per row (no writes) and, when committing, commit() per new row. */
interface ImportKind
{
    public function key(): string;

    public function label(): string;

    /** Permission a person needs to run it from the web wizard. */
    public function permission(): string;

    /** @return array<string, array{label: string, required: bool, aliases: list<string>, hint: string}> field => definition */
    public function fields(): array;

    /** @return list<list<string>> header row + example rows of the downloadable template */
    public function template(): array;

    /** Entity name used in import_external_ids (idempotency). */
    public function entity(): string;

    public function prepare(ImportContext $ctx): void;

    /** @param  array<string, ?string>  $row mapped field => cell */
    public function validate(array $row, int $line, ImportContext $ctx): RowResult;

    /** Create the entity for a validated NEW row; returns its id. Runs inside the engine's transaction. */
    public function commit(RowResult $row, ImportContext $ctx): string;

    /** Called once after all rows (inside the transaction): e.g. opening balances post ONE entry from every row. @param  list<RowResult>  $rows @return array<string, mixed> extra report values */
    public function finish(array $rows, ImportContext $ctx): array;
}
