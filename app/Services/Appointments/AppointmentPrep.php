<?php

namespace App\Services\Appointments;

use Illuminate\Support\Facades\DB;

/** Patient preparation text generated from the booked tests (fasting, water, medicines). Never names a test: it is safe in an SMS. */
class AppointmentPrep
{
    private const TEXT = [
        'en' => [
            'fasting' => 'Please fast for 8 to 12 hours before the sample (plain water is fine).',
            'carry' => 'Bring your ID and any previous reports or prescription.',
            'home' => 'Please keep the patient ready and the address reachable.',
            'imaging' => 'Wear loose clothes and remove metal items; arrive 10 minutes early.',
        ],
        'ur' => [
            'fasting' => 'براہ کرم نمونہ دینے سے 8 سے 12 گھنٹے پہلے کچھ نہ کھائیں (سادہ پانی پی سکتے ہیں)۔',
            'carry' => 'اپنا شناختی کارڈ اور پچھلی رپورٹس یا نسخہ ساتھ لائیں۔',
            'home' => 'براہ کرم مریض کو تیار رکھیں اور پتہ قابل رسائی رکھیں۔',
            'imaging' => 'ڈھیلے کپڑے پہنیں، دھات کی چیزیں اتار دیں اور 10 منٹ پہلے پہنچیں۔',
        ],
    ];

    /**
     * @return list<string> lines
     */
    public function lines(string $appointmentId, string $type, string $locale = 'en'): array
    {
        $t = self::TEXT[$locale] ?? self::TEXT['en'];

        $tests = DB::table('appointment_items as ai')
            ->leftJoin('package_items as pi', fn ($j) => $j->on('pi.package_id', '=', 'ai.package_id')->on('pi.company_id', '=', 'ai.company_id'))
            ->join('tests as t', fn ($j) => $j->on('t.id', '=', DB::raw('COALESCE(ai.test_id, pi.test_id)'))->on('t.company_id', '=', 'ai.company_id'))
            ->where('ai.appointment_id', $appointmentId)->distinct()->get(['t.fasting_required', 't.preparation']);

        $lines = [];
        if ($tests->contains(fn ($x) => (bool) $x->fasting_required)) {
            $lines[] = $t['fasting'];
        }
        foreach ($tests->pluck('preparation')->filter()->map(fn ($p) => trim((string) $p))->unique()->take(3) as $p) {
            $lines[] = mb_substr($p, 0, 160);
        }
        if ($type === 'imaging') {
            $lines[] = $t['imaging'];
        }
        if ($type === 'home_collection') {
            $lines[] = $t['home'];
        }
        $lines[] = $t['carry'];

        return array_values(array_unique($lines));
    }

    public function text(string $appointmentId, string $type, string $locale = 'en'): string
    {
        return implode(' ', $this->lines($appointmentId, $type, $locale));
    }
}
