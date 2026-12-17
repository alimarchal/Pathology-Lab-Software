<?php

namespace Tests\Unit\Lab;

use App\Services\Analyzer\AnalyzerParseException;
use App\Services\Analyzer\AnalyzerSignature;
use App\Services\Analyzer\AstmE1394Parser;
use App\Services\Analyzer\CsvResultParser;
use App\Services\Analyzer\Hl7OruR01Parser;
use PHPUnit\Framework\TestCase;

class AnalyzerParsersTest extends TestCase
{
    private function hl7(): string
    {
        return implode("\r", [
            'MSH|^~\&|CBC5|LAB|LIS|LAB|20260101120000||ORU^R01^ORU_R01|MSG00001|P|2.3.1',
            'PID|1||P12345||DOE^JOHN',
            'OBR|1|ORD1|SMP-0001|CBC^Complete Blood Count|||20260101115500',
            'OBX|1|NM|WBC^White Blood Cells||7.5|10*3/uL|4.0-10.0|N|||F',
            'OBX|2|NM|HGB^Hemoglobin||9.1|g/dL|12.0-15.0|L|||F',
            'OBX|3|ST|NOTE^Comment||Platelet clumps\\F\\seen|||||F',
            'OBX|4|ED|IMG^Histogram||binary...',
            'OBX|5|SN|CRP^CRP||<^0.5|mg/L||||F',
        ]);
    }

    public function test_hl7_oru_r01_is_parsed_into_results(): void
    {
        $m = (new Hl7OruR01Parser)->parse($this->hl7());

        $this->assertSame('hl7', $m->format);
        $this->assertSame('MSG00001', $m->controlId);
        $this->assertSame('SMP-0001', $m->firstBarcode());
        $this->assertCount(4, $m->results, 'embedded documents (ED) are ignored');
        [$wbc, $hgb, $note, $crp] = $m->results;
        $this->assertSame(['WBC', '7.5', '10*3/uL', 'N'], [$wbc->code, $wbc->value, $wbc->unit, $wbc->flag]);
        $this->assertSame('4.0-10.0', $wbc->referenceRange);
        $this->assertSame(['HGB', '9.1', 'L', 'F'], [$hgb->code, $hgb->value, $hgb->flag, $hgb->status]);
        $this->assertSame('Platelet clumps|seen', $note->value, 'HL7 escape \\F\\ is decoded');
        $this->assertSame('<0.5', $crp->value);
        $this->assertSame('SMP-0001', $wbc->barcode);
    }

    public function test_hl7_accepts_newline_separators_and_mllp_wrapping(): void
    {
        $payload = "\x0b".str_replace("\r", "\n", $this->hl7())."\x1c\r";
        $this->assertCount(4, (new Hl7OruR01Parser)->parse($payload)->results);
        $this->assertTrue((new Hl7OruR01Parser)->supports($payload));
    }

    public function test_hl7_rejects_other_message_types_and_garbage(): void
    {
        $this->expectException(AnalyzerParseException::class);
        (new Hl7OruR01Parser)->parse("MSH|^~\\&|A|B|C|D|20260101||ADT^A01|1|P|2.3\rPID|1");
    }

    public function test_hl7_without_msh_is_rejected(): void
    {
        $this->expectException(AnalyzerParseException::class);
        (new Hl7OruR01Parser)->parse("PID|1||x\rOBX|1|NM|A||1");
    }

    public function test_hl7_two_specimens_keep_their_own_barcode(): void
    {
        $payload = implode("\r", [
            'MSH|^~\&|X|L|LIS|L|20260101||ORU^R01|M2|P|2.5',
            'OBR|1||AAA1', 'OBX|1|NM|GLU||90|mg/dL', 'OBR|2||BBB2', 'OBX|1|NM|GLU||110|mg/dL',
        ]);
        $r = (new Hl7OruR01Parser)->parse($payload)->results;
        $this->assertSame(['AAA1', 'BBB2'], [$r[0]->barcode, $r[1]->barcode]);
    }

    private function astm(): string
    {
        return implode("\r", [
            'H|\^&|||Sysmex^XN|||||LIS||P|1|20260101120000',
            'P|1||P12345||DOE^JOHN',
            'O|1|SMP-0002||^^^CBC|R',
            'R|1|^^^WBC|7.5|10*3/uL|4.0-10.0|N||F',
            'R|2|^^^HGB|9.1|g/dL|12.0-15.0|L||F',
            'R|3|^^^PLT|250|10*3/uL||H||P',
            'C|1|I|clump',
            'L|1|N',
        ]);
    }

    public function test_astm_e1394_result_records_are_parsed(): void
    {
        $m = (new AstmE1394Parser)->parse($this->astm());

        $this->assertSame('astm', $m->format);
        $this->assertSame('SMP-0002', $m->firstBarcode());
        $this->assertCount(3, $m->results);
        $this->assertSame(['WBC', '7.5', '10*3/uL', 'N', 'F'], [$m->results[0]->code, $m->results[0]->value, $m->results[0]->unit, $m->results[0]->flag, $m->results[0]->status]);
        $this->assertSame('P', $m->results[2]->status, 'preliminary status is preserved for the ingestion rules');
    }

    public function test_astm_low_level_framing_is_stripped(): void
    {
        $framed = "\x05\x021H|\\^&|||X\r\x03A1\r\n\x022O|1|SMP-9||^^^GLU\r\x03B2\r\n\x023R|1|^^^GLU|95|mg/dL||N||F\r\x03C3\r\n\x04";
        $m = (new AstmE1394Parser)->parse($framed);
        $this->assertSame('SMP-9', $m->firstBarcode());
        $this->assertSame('95', $m->results[0]->value);
        $this->assertTrue((new AstmE1394Parser)->supports($framed));
    }

    public function test_astm_without_header_is_rejected(): void
    {
        $this->expectException(AnalyzerParseException::class);
        (new AstmE1394Parser)->parse("R|1|^^^WBC|7.5\rL|1|N");
    }

    public function test_format_detection_does_not_confuse_the_protocols(): void
    {
        $this->assertFalse((new AstmE1394Parser)->supports($this->hl7()));
        $this->assertFalse((new Hl7OruR01Parser)->supports($this->astm()));
        $this->assertTrue((new CsvResultParser)->supports("barcode,code,value\nA,B,1"));
    }

    public function test_csv_fallback_parses_rows_and_requires_the_columns(): void
    {
        $m = (new CsvResultParser)->parse("barcode,code,value,unit,flag,run_id\nSMP-1,WBC,7.5,10*3/uL,,RUN9\nSMP-1,HGB,\"9,1\",g/dL,L,RUN9\n,,,\n");
        $this->assertCount(2, $m->results);
        $this->assertSame('RUN9', $m->runId);
        $this->assertSame('9,1', $m->results[1]->value);

        $this->expectException(AnalyzerParseException::class);
        (new CsvResultParser)->parse("barcode,code\nA,B");
    }

    public function test_signature_roundtrip_and_tampering(): void
    {
        $t = 1_800_000_000;
        $sig = AnalyzerSignature::sign('s3cret', $t, 'body');
        $this->assertTrue(AnalyzerSignature::verify('s3cret', (string) $t, 'body', $sig, $t + 10));
        $this->assertFalse(AnalyzerSignature::verify('s3cret', (string) $t, 'body!', $sig, $t + 10), 'body tampering');
        $this->assertFalse(AnalyzerSignature::verify('other', (string) $t, 'body', $sig, $t + 10), 'wrong secret');
        $this->assertFalse(AnalyzerSignature::verify('s3cret', (string) ($t + 1), 'body', $sig, $t + 10), 'timestamp is part of the signature');
        $this->assertFalse(AnalyzerSignature::verify('s3cret', (string) $t, 'body', $sig, $t + 301), 'replay window');
        $this->assertFalse(AnalyzerSignature::verify('s3cret', (string) $t, 'body', 'zz', $t), 'malformed signature');
        $this->assertFalse(AnalyzerSignature::verify('s3cret', 'abc', 'body', $sig, $t), 'malformed timestamp');
    }
}
