<?php

namespace App\Services\Analyzer;

interface AnalyzerParser
{
    /** 'hl7' | 'astm' | 'file' (matches analyzer_messages.protocol). */
    public function format(): string;

    /** Cheap sniff so an endpoint without a configured protocol can pick the parser. */
    public function supports(string $payload): bool;

    /** @throws AnalyzerParseException on structurally invalid input (never on an unknown analyte) */
    public function parse(string $payload): ParsedMessage;
}
