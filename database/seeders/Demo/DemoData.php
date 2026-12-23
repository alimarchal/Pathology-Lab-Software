<?php

namespace Database\Seeders\Demo;

use Random\Engine\Mt19937;
use Random\Randomizer;

/**
 * The invented people and result values of the demo lab. Names are common first and last names put together at random (no real person);
 * phone and CNIC numbers use an all-zero block that is not handed out.
 */
final class DemoData
{
    /** [name, sex, age in years, city area]. Rows sharing a number in FAMILIES are one household. */
    public const PATIENTS = [
        ['Sana Tariq', 'female', 34, 'Gulberg'], ['Bilal Ahmad', 'male', 41, 'Model Town'], ['Hina Rafiq', 'female', 29, 'Johar Town'], ['Usman Javed', 'male', 52, 'Iqbal Town'],
        ['Ayesha Nadeem', 'female', 38, 'DHA Phase 5'], ['Kamran Saleem', 'male', 58, 'Garden Town'], ['Rabia Aslam', 'female', 45, 'Samanabad'], ['Fahad Mehmood', 'male', 33, 'Wapda Town'],
        ['Nadia Yousaf', 'female', 61, 'Cantt'], ['Imran Latif', 'male', 47, 'Township'], ['Mehwish Anwar', 'female', 26, 'Gulberg'], ['Tahir Rasheed', 'male', 66, 'Shadman'],
        ['Zainab Farooq', 'female', 31, 'Johar Town'], ['Adeel Akram', 'male', 39, 'Faisal Town'], ['Shazia Bashir', 'female', 55, 'Ichhra'], ['Hamza Iqbal', 'male', 24, 'Valencia'],
        ['Farah Naeem', 'female', 42, 'DHA Phase 3'], ['Waqas Haider', 'male', 36, 'Sabzazar'], ['Saima Khalid', 'female', 49, 'Model Town'], ['Naveed Sharif', 'male', 63, 'Mughalpura'],
        ['Iqra Shabbir', 'female', 22, 'Johar Town'], ['Junaid Qureshi', 'male', 44, 'Gulberg'], ['Uzma Riaz', 'female', 53, 'Wapda Town'], ['Asif Munir', 'male', 57, 'Garden Town'],
        ['Maria Zahid', 'female', 28, 'Cantt'], ['Rizwan Ghani', 'male', 35, 'Township'], ['Bushra Saeed', 'female', 68, 'Shadman'], ['Kashif Nawaz', 'male', 50, 'Iqbal Town'],
        ['Amna Waheed', 'female', 37, 'DHA Phase 6'], ['Salman Yaqoob', 'male', 30, 'Faisal Town'], ['Rukhsana Majeed', 'female', 59, 'Samanabad'], ['Danish Irfan', 'male', 27, 'Valencia'],
        ['Lubna Arshad', 'female', 46, 'Johar Town'], ['Yasir Habib', 'male', 54, 'Sabzazar'], ['Komal Shafiq', 'female', 25, 'Gulberg'], ['Arslan Tufail', 'male', 32, 'Model Town'],
        ['Ghazala Pervaiz', 'female', 64, 'Cantt'], ['Omer Siddique', 'male', 40, 'DHA Phase 5'], ['Hassan Tariq', 'male', 20, 'Gulberg'], ['Mahnoor Tariq', 'female', 19, 'Gulberg'],
    ];

    /** patient index => index of the family member whose phone number they share */
    public const FAMILIES = [38 => 0, 39 => 0];

    /** What the counter sells: a visit reason with its tests. */
    public const VISITS = [
        ['CBC'], ['FBS', 'HBA1C'], ['LFT'], ['RFT'], ['LIPID', 'FBS'], ['TFT'], ['URE'], ['CBC', 'CRPQ'], ['CBC', 'DENNS1'], ['HBSAGC', 'ANTIHCVC'], ['VITD'],
        ['CBC', 'LFT', 'RFT'], ['STRE'], ['ELEC'], ['CBC', 'URE'], ['PT'], ['FERR', 'CBC'], ['URIC'],
    ];

    public readonly Randomizer $rnd;

    public function __construct(int $seed = 20261224)
    {
        $this->rnd = new Randomizer(new Mt19937($seed)); // fixed seed: the same demo lab every time, global random numbers untouched
    }

    public function chance(int $percent): bool
    {
        return $this->rnd->getInt(1, 100) <= $percent;
    }

    public function pick(array $list): mixed
    {
        return $list[$this->rnd->getInt(0, count($list) - 1)];
    }

    public function between(float $low, float $high): float
    {
        return $low + ($high - $low) * $this->rnd->getInt(0, 1000) / 1000;
    }

    /**
     * Measured values of one test, by parameter code (calculated parameters are left to the formula engine).
     *
     * @param  'normal'|'abnormal'|'critical'  $kind
     * @return array<string, float|string>
     */
    public function values(string $test, string $sex, string $kind): array
    {
        $b = fn (float $l, float $h) => $this->between($l, $h);
        $n = $kind === 'normal';
        $c = $kind === 'critical';
        $male = $sex === 'male';

        return match ($test) {
            'CBC' => $this->cbc($male, $kind),
            'FBS' => ['FBS' => $n ? $b(76, 96) : $b(128, 214)],
            'RBS' => ['RBS' => $n ? $b(92, 130) : $b(210, 310)],
            'HBA1C' => ['HBA1C' => $n ? $b(4.8, 5.5) : $b(7.1, 9.6)],
            'LFT' => ['TBIL' => $n ? $b(0.4, 1.0) : $b(1.9, 4.2), 'DBIL' => $n ? $b(0.1, 0.25) : $b(0.8, 1.7), 'ALT' => $n ? $b(16, 36) : $b(88, 240), 'AST' => $n ? $b(15, 34) : $b(72, 190),
                'ALP' => $n ? $b(58, 110) : $b(140, 230), 'GGT' => $n ? $b(14, 38) : $b(75, 160), 'TP' => $b(6.8, 7.8), 'ALB' => $n ? $b(4.0, 4.8) : $b(3.0, 3.4)],
            'RFT' => ['UREA' => $n ? $b(18, 38) : $b(72, 140), 'CREAT' => $n ? $b($male ? 0.8 : 0.7, $male ? 1.2 : 1.0) : $b(2.1, 4.6), 'URIC' => $n ? $b($male ? 4 : 3, $male ? 6.4 : 5.2) : $b(8.1, 9.8),
                'NA' => $n ? $b(137, 143) : $b(130, 134), 'K' => $c ? $b(6.7, 7.2) : ($n ? $b(3.8, 4.8) : $b(5.3, 5.9)), 'CL' => $b(99, 106)],
            'ELEC' => ['NA' => $c ? $b(114, 118) : ($n ? $b(137, 143) : $b(128, 133)), 'K' => $n ? $b(3.8, 4.8) : $b(3.0, 3.3), 'CL' => $n ? $b(100, 105) : $b(90, 96), 'HCO3' => $n ? $b(23, 28) : $b(18, 21)],
            'LIPID' => ['TC' => $n ? $b(150, 188) : $b(228, 290), 'TG' => $n ? $b(85, 140) : $b(190, 320), 'HDL' => $n ? $b(52, 62) : $b(31, 38), 'LDL' => $n ? $b(75, 110) : $b(150, 195)],
            'TFT' => ['T3' => $n ? $b(95, 160) : $b(55, 75), 'T4' => $n ? $b(6, 10) : $b(2.6, 4.1), 'TSH' => $n ? $b(0.9, 3.4) : $b(9, 26)],
            'TSH' => ['TSH' => $n ? $b(0.9, 3.4) : $b(7, 19)],
            'CRPQ' => ['CRPQ' => $n ? $b(0.8, 4) : $b(24, 96)],
            'VITD' => ['VITD' => $n ? $b(32, 55) : $b(8, 18)],
            'FERR' => ['FERR' => $n ? $b(45, 140) : $b(4, 10)],
            'URIC' => ['URIC' => $n ? $b($male ? 4 : 3, $male ? 6.4 : 5.2) : $b(8, 10)],
            'PT' => ['PT-PAT' => $n ? $b(11.5, 13.2) : $b(19, 25), 'PTC' => 12.5, 'INR' => $n ? $b(0.92, 1.08) : $b(1.6, 2.2)],
            'DENNS1' => ['DENNS1' => $n ? 'Negative' : 'Positive'],
            'HBSAGC' => ['HBSAGR' => 'Non-reactive', 'HBSAGI' => $b(0.1, 0.5)],
            'ANTIHCVC' => ['HCVR' => $n ? 'Non-reactive' : 'Reactive', 'HCVI' => $n ? $b(0.05, 0.4) : $b(5, 12)],
            'URE' => ['UR-COL' => $n ? 'Pale yellow' : 'Dark yellow', 'UR-APP' => $n ? 'Clear' : 'Turbid', 'UR-SG' => $b(1.010, 1.025), 'UR-PH' => $b(5.5, 6.5), 'UR-PRO' => $n ? 'Negative' : '1+',
                'UR-GLU' => 'Negative', 'UR-KET' => 'Negative', 'UR-BIL' => 'Negative', 'UR-URO' => 'Normal', 'UR-BLD' => $n ? 'Negative' : '1+', 'UR-NIT' => $n ? 'Negative' : 'Positive',
                'UR-LEU' => $n ? 'Negative' : '2+', 'UR-PUS' => $n ? '1-3 /HPF' : '18-22 /HPF', 'UR-RBC' => $n ? '0-1 /HPF' : '4-6 /HPF', 'UR-EPI' => 'Few', 'UR-CAST' => 'Nil', 'UR-CRY' => 'Nil',
                'UR-BAC' => $n ? 'Nil' : 'Moderate', 'UR-YEA' => 'Nil'],
            'STRE' => ['ST-COL' => 'Brown', 'ST-CON' => $n ? 'Formed' : 'Loose', 'ST-MUC' => $n ? 'Absent' : 'Present', 'ST-BLD' => 'Absent', 'ST-PH' => $b(6.2, 7.2), 'ST-PUS' => $n ? '0-2 /HPF' : '8-10 /HPF',
                'ST-RBC' => 'Nil', 'ST-OVA' => $n ? 'Not seen' : 'Seen', 'ST-FAT' => 'Nil'] + ($n ? [] : ['ST-PAR' => 'Giardia lamblia cysts']),
            default => [],
        };
    }

    /** A blood count whose indices agree with each other (HCT, RBC and MCH follow from Hb, MCV and MCHC; the differential adds up to 100). @return array<string, float|string> */
    private function cbc(bool $male, string $kind): array
    {
        $anaemia = $kind === 'critical' || ($kind === 'abnormal' && $this->chance(60));
        $infection = $kind === 'abnormal' && ! $anaemia;

        $hb = $kind === 'critical' ? $this->between(5.4, 6.7) : ($anaemia ? $this->between(8.4, 10.6) : ($male ? $this->between(13.6, 16.2) : $this->between(12.3, 14.4)));
        $mcv = $anaemia ? $this->between(64, 74) : $this->between(84, 93);
        $mchc = $anaemia ? $this->between(28.5, 30.8) : $this->between(32.4, 34.4);
        $hct = $hb * 100 / $mchc;
        $rbc = $hct * 10 / $mcv;
        $wbc = $infection ? $this->between(13.2, 18.5) : $this->between(5.2, 9.4);
        $lym = $infection ? $this->between(12, 18) : $this->between(25, 36);
        $mono = $this->between(4, 7);
        $eos = $this->between(1.2, 3.6);
        $bas = $this->between(0.2, 0.8);
        [$lym, $mono, $eos, $bas] = array_map(fn ($v) => round($v, 1), [$lym, $mono, $eos, $bas]);
        $neu = round(100 - $lym - $mono - $eos - $bas, 1);

        return [
            'HB' => $hb, 'RBC' => $rbc, 'HCT' => $hct, 'MCV' => $mcv, 'MCH' => $hb * 10 / $rbc, 'MCHC' => $mchc, 'RDWCV' => $anaemia ? $this->between(16, 19) : $this->between(12, 14), 'RDWSD' => $this->between(39, 46),
            'WBC' => $wbc, 'NEUP' => $neu, 'LYMP' => $lym, 'MONP' => $mono, 'EOSP' => $eos, 'BASP' => $bas,
            'NEUA' => $wbc * $neu / 100, 'LYMA' => $wbc * $lym / 100, 'MONA' => $wbc * $mono / 100, 'EOSA' => $wbc * $eos / 100, 'BASA' => $wbc * $bas / 100,
            'PLT' => $this->between(180, 390), 'MPV' => $this->between(8.5, 11), 'PDW' => $this->between(10, 15), 'PLTCRIT' => $this->between(0.18, 0.32),
            'CBC-COM' => $anaemia ? 'Microcytic hypochromic red cells with anisocytosis.' : ($infection ? 'Neutrophilic leucocytosis.' : 'Normocytic normochromic red cells.'),
        ];
    }

    /** A drawn squiggle that stands in for a signature (nobody's real one), as PNG bytes. */
    public function scribble(): string
    {
        $img = imagecreatetruecolor(600, 220);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, imagecolorallocatealpha($img, 255, 255, 255, 127));
        imagealphablending($img, true);
        $ink = imagecolorallocate($img, 24, 44, 110);
        $dot = fn (float $x, float $y, int $size) => imagefilledellipse($img, (int) $x, (int) $y, $size, $size, $ink);

        for ($t = 0.0; $t <= 1.0; $t += 0.0006) { // loops that get smaller to the right
            $dot(60 + 430 * $t + 26 * sin(38 * $t), 110 + (62 - 44 * $t) * sin(31 * $t + 0.8) * cos(5 * $t), 5);
        }
        for ($t = 0.0; $t <= 1.0; $t += 0.002) { // the closing stroke
            $dot(90 + 450 * $t, 182 - 26 * $t - 14 * sin(3.1 * $t), 4);
        }

        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }
}
