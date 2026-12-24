<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\Specialist;
use PHPUnit\Framework\TestCase;

class SpecialistTest extends TestCase
{
    public function test_the_department_decides_which_specialist_reads_the_results(): void
    {
        $this->assertSame('haematology', Specialist::keyFor(['HEM Hematology']));
        $this->assertSame('chemistry', Specialist::keyFor(['CHEM Clinical Chemistry']), '"hem" inside "chemistry" is not haematology');
        $this->assertSame('endocrinology', Specialist::keyFor(['ENDO Endocrinology & Hormones']));
        $this->assertSame('microbiology', Specialist::keyFor(['MICRO Microbiology']));
        $this->assertSame('immunology', Specialist::keyFor(['IMM Immunology & Serology']));
        $this->assertSame('molecular', Specialist::keyFor(['MOL Molecular & PCR']));
        $this->assertSame('clinical', Specialist::keyFor(['URS Urine, Stool & Body Fluids']));
        $this->assertSame('clinical', Specialist::keyFor(['HEM Hematology', 'CHEM Clinical Chemistry']), 'several fields: the generalist');
        $this->assertStringContainsString('haematologist', Specialist::brief('haematology'));
        $this->assertStringContainsString('clinical pathologist', Specialist::brief(null));
        $this->assertNull(Specialist::label('nobody'));
    }
}
