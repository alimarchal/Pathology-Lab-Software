<?php

// Tiny DSL for the narrative template data files. No DB access here; NarrativeTemplateSeeder consumes the arrays.
// Every template is seeded with review_status = 'needs_review': wording is a conservative starting point, NOT signed off by a radiologist /
// pathologist (docs/catalog-review-checklist.md, "Narrative template sign-off"). Default text is the usual "normal" wording, but it is only a
// PROPOSAL: the report editor flags every untouched default as "Default - confirm" and approval is blocked until the reporter confirms it (one
// section at a time or "Confirm all as normal", audited). Three hard rules (docs/catalog-domain-review-2.md, owner decision):
//   1. a REQUIRED field never has a default (rhythm, adequacy, category, culture result, parasite statement, cardiac activity ...: it must be chosen);
//   2. a negative / viability / "normal" statement that decides the diagnosis (parasites seen, cardiac activity, rhythm) is never a default;
//   3. `impression` is a template's *normal impression*: it is never prefilled, only inserted by the logged "Insert normal impression" action,
//      and templates where a normal impression is unsafe (ECG, PBF, obstetric, cytology, culture) carry none.
// No patient data, measurements or numeric normal limits are seeded.

if (! function_exists('tsec')) {
    /** text section (free text, pre-filled with $default = the "normal" wording) */
    function tsec(string $key, string $title, ?string $default = null, bool $required = false): array
    {
        return ['key' => $key, 'title' => $title, 'default' => $default, 'type' => 'text', 'unit' => null, 'options' => null, 'required' => $required];
    }

    /** measurement section (numeric entry with a unit; no normal limits are seeded) */
    function tmeas(string $key, string $title, string $unit, bool $required = false): array
    {
        return ['key' => $key, 'title' => $title, 'default' => null, 'type' => 'measurement', 'unit' => $unit, 'options' => null, 'required' => $required];
    }

    /** pick-list section; $default must be one of $options (or null) */
    function tsel(string $key, string $title, array $options, ?string $default = null, bool $required = false): array
    {
        return ['key' => $key, 'title' => $title, 'default' => $default, 'type' => 'select', 'unit' => null, 'options' => $options, 'required' => $required];
    }

    /**
     * template definition.
     * $o keys: impression (default impression text), recommendation (default recommendation text), desc (description), dept (department code), tests (test codes to link)
     *
     * @param  list<array>  $sections
     */
    function ttpl(string $code, string $name, string $modality, array $sections, array $o = []): array
    {
        return ['code' => $code, 'name' => $name, 'modality' => $modality, 'sections' => $sections,
            'impression' => $o['impression'] ?? null, 'recommendation' => $o['recommendation'] ?? null, 'desc' => $o['desc'] ?? null,
            'dept' => array_key_exists('dept', $o) ? $o['dept'] : 'RAD', 'tests' => $o['tests'] ?? []];
    }

    /** radiology / imaging test definition: code, name, category, kind, TAT hours, extra (alias[], sex, fast, prep) */
    function rtest(string $code, string $name, string $cat, string $kind, int $tat, array $o = []): array
    {
        return ['code' => $code, 'name' => $name, 'cat' => $cat, 'kind' => $kind, 'tat' => $tat] + $o;
    }
}
