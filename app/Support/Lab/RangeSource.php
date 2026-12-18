<?php

namespace App\Support\Lab;

/**
 * What a lab declares as the source of a reference range it typed or imported. The lab names the source in words ("In-house verified",
 * "Tietz 7th ed. table X", the insert of a reagent); this class only maps those words to one of the provenance types and builds the
 * citation text. It never decides that a range is verified: that is the lab's explicit declaration (verified_by + verified_date).
 *
 * A manufacturer insert adopted by the lab is stored as `lab_defined`: `manufacturer_insert_required` is the seeded "no number yet" placeholder.
 */
final class RangeSource
{
    /** @var array<string, string> regex => provenance type, first match wins */
    private const RULES = [
        '/\bifcc\b/i' => 'ifcc',
        '/\bclsi\b|\bep28\b|\bc28-a/i' => 'clsi',
        '/\bwho\b|world health/i' => 'who',
        '/\b(population|cohort|multicentre|multicenter|study)\b/i' => 'population_study',
        '/\b(tietz|textbook|harrison|henry|wallach|williamson|fischbach|ed\.|edition|table)\b/i' => 'textbook',
    ];

    /** types a lab may assign to a numeric range (never the seeded placeholders) */
    public const ASSIGNABLE = ['ifcc', 'clsi', 'who', 'textbook', 'lab_defined', 'population_study'];

    public static function infer(string $sourceName): string
    {
        foreach (self::RULES as $re => $type) {
            if (preg_match($re, $sourceName)) {
                return $type;
            }
        }

        return 'lab_defined';
    }

    /** A four-digit year (1900-2100) named in the source, e.g. "WHO 2021" */
    public static function year(string $sourceName): ?int
    {
        return preg_match('/\b(19\d\d|20\d\d|2100)\b/', $sourceName, $m) ? (int) $m[1] : null;
    }

    /** "Source name. Note. Verified by NAME on DATE." (the database has no separate verified_by name column) */
    public static function citation(string $name, ?string $note = null, ?string $verifiedBy = null, ?string $verifiedDate = null): string
    {
        $parts = [rtrim(trim($name), '.')];
        if (($note = trim((string) $note)) !== '') {
            $parts[] = rtrim($note, '.');
        }
        if ($verifiedBy !== null && $verifiedBy !== '') {
            $parts[] = 'Verified by '.$verifiedBy.($verifiedDate ? ' on '.$verifiedDate : '');
        }

        return implode('. ', $parts).'.';
    }
}
