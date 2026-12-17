<?php

namespace App\Support\Lab;

/**
 * Where a reference range comes from (addendum 18). Nothing here names a paper, table or page: the seeded data files only support the
 * honest statements below, and `verified_from_primary_source` stays false until a pathologist confirms the primary document.
 *
 * Seeding rule (`classify`):
 *  - SEMEN test (and the semen leukocyte test) -> who (the data file and checklist state "WHO 6th edition lower reference limits")
 *  - water arsenic / water bacteriology    -> who (WHO drinking-water guideline values; no table or page recorded)
 *  - therapeutic-drug, toxicology-confirmation and trace-metal categories, plus the listed numeric analytes that have no number
 *    (clotting-factor assays, CSF lactate/LDH, 24-hour copper ... ) -> manufacturer_insert_required (text-only "per manufacturer insert" range)
 *  - immunoassay / kit / PCR departments (ENDO, TM, IMM, MOL), troponin, NT-proBNP, vitamins, ferritin, C-peptide
 *                                        -> manufacturer_insert_required (cut-offs depend on the reagent and analyser)
 *  - everything else                     -> unverified (compiled from standard laboratory references, source not traced)
 * The types ifcc, clsi, textbook, lab_defined and population_study exist for the pathologist to assign after checking a real source.
 */
final class RangeProvenance
{
    public const TYPES = ['ifcc', 'clsi', 'who', 'textbook', 'manufacturer_insert_required', 'lab_defined', 'population_study', 'unverified'];

    /** short label printed in badges and the report footnote */
    private const LABELS = [
        'ifcc' => 'IFCC', 'clsi' => 'CLSI', 'who' => 'WHO', 'textbook' => 'Textbook',
        'manufacturer_insert_required' => 'Manufacturer insert required', 'lab_defined' => 'Lab-defined',
        'population_study' => 'Population study', 'unverified' => 'Unverified',
    ];

    private const ASSAY_DEPARTMENTS = ['endo', 'tm', 'imm', 'mol'];

    private const ASSAY_TESTS = ['tropi', 'tropt', 'tropq', 'probnp', 'ckmbm', 'ferr', 'cpep', 'b12', 'vitd', 'folate',
        // catalog expansion: assay-specific analytes outside the assay departments (their range is a text-only "per manufacturer insert" note, no number)
        'bnp', 'ipf', 'rethe', 'facv', 'facx', 'facii', 'adamts13', 'fviiiinh', 'fdp', 'gal3', 'rcf', 'biotin', 'ace', 'csf-lac', 'csf-ldh', 'csf-alb', 'csf-ph', 'csf-sg',
        'uphos', 'umg', 'ualcohol', 'uprospot', 'umetspot', 'unmetspot', 'ualbspot', 'u24cu', 'u24amy', 'u24pbg', 'qfit'];

    /** therapeutic-drug monitoring, toxicology confirmation and trace-metal categories are method / laboratory specific */
    private const ASSAY_CATEGORIES = ['chem-tdm', 'tox-conf', 'tox-hm'];

    /** tests whose bounds are WHO limits / guideline values (the citation names the publication only, never a page) */
    private const WHO_TESTS = ['semen', 'slpc', 'watars', 'watcult'];

    public const UNVERIFIED_NOTE = 'Compiled from standard clinical-laboratory references; not traced to a specific publication. Pathologist to verify.';

    public const ASSAY_NOTE = 'Assay-specific: use the reagent/analyser manufacturer insert or the lab-established range for your method.';

    public const WHO_WATER_NOTE = 'WHO Guidelines for Drinking-water Quality (guideline values). Edition and table not recorded here; verify against the publication and the national standard.';

    public const WHO_SEMEN_NOTE = 'WHO laboratory manual for the examination and processing of human semen, 6th edition, lower reference limits. Table/page not recorded here; verify against the manual.';

    /** @return array{source_type: string, citation: string, source_year: int|null} */
    public static function classify(string $testCode, string $categoryCode): array
    {
        $test = mb_strtolower($testCode);
        $dept = explode('-', mb_strtolower($categoryCode))[0];

        if (in_array($test, self::WHO_TESTS, true)) {
            return str_starts_with($test, 'wat')
                ? ['source_type' => 'who', 'citation' => self::WHO_WATER_NOTE, 'source_year' => null]
                : ['source_type' => 'who', 'citation' => self::WHO_SEMEN_NOTE, 'source_year' => 2021];
        }

        if (in_array($dept, self::ASSAY_DEPARTMENTS, true) || in_array(mb_strtolower($categoryCode), self::ASSAY_CATEGORIES, true) || in_array($test, self::ASSAY_TESTS, true)) {
            return ['source_type' => 'manufacturer_insert_required', 'citation' => self::ASSAY_NOTE, 'source_year' => null];
        }

        return ['source_type' => 'unverified', 'citation' => self::UNVERIFIED_NOTE, 'source_year' => null];
    }

    public static function label(string $type): string
    {
        return self::LABELS[$type] ?? $type;
    }

    /** Badge text for the range editor and print, e.g. "WHO 2021 (not verified)". */
    public static function badge(string $type, ?int $year, bool $verified): string
    {
        return self::label($type).($year !== null ? " {$year}" : '').($verified || $type === 'unverified' ? '' : ' (not verified)');
    }
}
