<?php

namespace Tests\Feature\Analyzer;

use App\Services\Analyzer\DropFolder;
use App\Services\Analyzer\FileDropWatcher;
use App\Services\Analyzer\Images\ImageRejectedException;
use App\Services\Analyzer\Images\ImageSanitizer;
use App\Services\Analyzer\Images\ReportImageProvider;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsAnalyzerWorld;
use Tests\TestCase;

/** Addendum 27 (5, 6): pictures from machines are untrusted input, are linked by barcode, and print only when selected. */
class AnalyzerImagesTest extends TestCase
{
    use BuildsAnalyzerWorld, RefreshDatabase;

    private function images()
    {
        return $this->asSystem(fn () => DB::table('analyzer_images')->whereNull('deleted_at')->orderBy('created_at')->get());
    }

    private function hexBytes(string $hex): string
    {
        return (string) hex2bin($hex);
    }

    public function test_an_hl7_ed_picture_is_stored_privately_linked_by_barcode_and_not_printed_unless_the_test_says_so(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $r = $this->send($this->hl7([['WBC', '7.5', 'N', 'F']], null, 'M1', [$this->edLine('WBC_HIST', $this->png())]))->assertStatus(202)->json('data');
        $this->assertSame(1, $r['images']);
        $img = $this->images()->first();
        $this->assertSame('matched', $img->match_status);
        $this->assertSame('wbc_histogram', $img->kind);
        $this->assertSame($this->order, $img->order_id);
        $this->assertFalse((bool) $img->print_on_report, 'a picture is never printed by default unless the test template says so');

        $att = $this->asSystem(fn () => DB::table('attachments')->where('id', $img->attachment_id)->first());
        $this->assertSame('analyzer_images', $att->collection);
        $this->assertStringContainsString('analyzer_image', $att->path);
        $this->assertSame('phi', $att->disk);
        $this->assertSame('image/png', $att->mime_type);
        $this->assertStringNotContainsString('base64', (string) $this->asSystem(fn () => DB::table('analyzer_messages')->value('payload')));
        $detail = $this->as($this->lab['tech'])->getJson('/lab/analyzer/messages/'.$r['message_id'])->assertOk()->json('data');
        $this->assertStringNotContainsString(base64_encode($this->png()), $detail['payload']);
        $this->assertCount(1, $detail['images']);
        $this->assertNotEmpty($detail['images'][0]['thumb_url']);
    }

    public function test_the_default_print_choice_comes_from_the_test_template(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $this->asSystem(fn () => DB::table('tests')->where('id', $this->lab['wbc']->id)->update(['print_analyzer_images' => true]));
        $this->asSystem(fn () => DB::table('tests')->where('id', $this->lab['hb']->id)->update(['print_analyzer_images' => true]));
        $this->send($this->hl7([['WBC', '7.5', 'N', 'F']], null, 'M1', [$this->edLine('WBC_HIST', $this->png())]))->assertStatus(202);
        $this->assertTrue((bool) $this->images()->first()->print_on_report);
    }

    public function test_the_print_toggle_is_audited_and_the_provider_returns_only_selected_pictures_in_report_order(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $this->send($this->hl7([['WBC', '7.5', 'N', 'F']], null, 'M1', [$this->edLine('PLT_HIST', $this->png(), 'PNG', 9), $this->edLine('WBC_HIST', $this->png(130), 'PNG', 10), $this->edLine('RBC_HIST', $this->png(140), 'PNG', 11)]))->assertStatus(202)->assertJsonPath('data.images', 3);
        $provider = app(ReportImageProvider::class);
        $itemId = $this->images()->first()->order_item_id;
        $this->assertSame([], $this->inLab($this->lab, fn () => $provider->forOrderItems([$itemId])), 'nothing is selected yet');

        foreach ($this->images() as $i) {
            $this->as($this->lab['tech'])->patchJson('/lab/analyzer/images/'.$i->id, ['print_on_report' => $i->kind !== 'rbc_histogram'])->assertOk();
        }
        $got = $this->inLab($this->lab, fn () => $provider->forOrderItems([$itemId]));
        $this->assertSame(['wbc_histogram', 'plt_histogram'], array_column($got, 'kind'), 'selected pictures only, WBC before RBC before PLT');
        $this->assertStringStartsWith('data:image/png;base64,', $got[0]['data_uri']);
        $this->assertSame([], $this->inLab($this->lab, fn () => $provider->forOrderItems([])));
        $grey = $this->inLab($this->lab, fn () => $provider->forOrderItems([$itemId], true));
        $this->assertCount(2, $grey);

        $audit = $this->asSystem(fn () => DB::table('audit_logs')->whereIn(DB::raw("new_values->>'action'"), ['analyzer_image_print_on', 'analyzer_image_print_off'])->count());
        $this->assertGreaterThanOrEqual(2, $audit);
    }

    public static function maliciousProvider(): array
    {
        $png = "\x89PNG\r\n\x1a\n";

        return [
            'svg' => ['<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"><rect width="50" height="50"/></svg>'],
            'html' => ['<html><script>alert(1)</script></html>'],
            'php in png name' => ["<?php system('id'); ?>"],
            'gif' => ["GIF89a\x40\x00\x40\x00".str_repeat("\0", 64)],
            'pdf' => ["%PDF-1.4\n".str_repeat('x', 100)],
            'png magic but garbage' => [$png.str_repeat("\x01", 40)],
            'empty' => [''],
        ];
    }

    #[DataProvider('maliciousProvider')]
    public function test_malicious_pictures_are_rejected_and_nothing_is_stored(string $bytes): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $r = $this->send($this->hl7([['WBC', '7.5', 'N', 'F']], null, 'M1', [$this->edLine('WBC_HIST', $bytes)]))->assertStatus(202)->json('data');
        $this->assertSame(0, $r['images']);
        $this->assertSame(1, $r['created'], 'a bad picture never blocks the numeric results');
        $this->assertCount(0, $this->images());
        $this->assertSame(0, $this->asSystem(fn () => DB::table('attachments')->where('collection', 'analyzer_images')->count()));
    }

    public function test_oversized_dimension_bombs_and_files_are_rejected_before_decoding(): void
    {
        $san = new ImageSanitizer;
        config(['analyzer.image.max_bytes' => 300]);
        try {
            $san->clean($this->png(400, 400));
            $this->fail('over the byte cap');
        } catch (ImageRejectedException) {
            $this->addToAssertionCount(1);
        }
        config(['analyzer.image.max_bytes' => 5 * 1024 * 1024]);

        // a 1x1-pixel-sized-looking PNG header claiming 60000 x 60000: rejected from the header, never decoded
        $bomb = "\x89PNG\r\n\x1a\n".pack('N', 13).'IHDR'.pack('NNCCCCC', 60000, 60000, 8, 2, 0, 0, 0).pack('N', 0).str_repeat("\0", 20);
        $this->expectException(ImageRejectedException::class);
        $san->clean($bomb);
    }

    public function test_jpeg_exif_is_stripped_and_bmp_becomes_png(): void
    {
        $san = new ImageSanitizer;
        $im = imagecreatetruecolor(64, 48);
        ob_start();
        imagejpeg($im, null, 80);
        $jpg = (string) ob_get_clean();
        $exif = "\xFF\xE1".pack('n', 2 + 6 + 20)."Exif\0\0".'GPS-SECRET-LOCATION';
        $withExif = substr($jpg, 0, 2).$exif.substr($jpg, 2).'TRAILING-PAYLOAD';
        $this->assertStringContainsString('GPS-SECRET', $withExif);
        $clean = $san->clean($withExif);
        $this->assertSame('image/jpeg', $clean['mime']);
        $this->assertStringNotContainsString('GPS-SECRET', $clean['bytes']);
        $this->assertStringNotContainsString('TRAILING-PAYLOAD', $clean['bytes']);

        ob_start();
        imagebmp($im);
        $bmp = (string) ob_get_clean();
        $this->assertStringStartsWith('BM', $bmp);
        $out = $san->clean($bmp);
        $this->assertSame('image/png', $out['mime']);
        $this->assertStringStartsWith("\x89PNG", $out['bytes']);
    }

    public function test_a_picture_with_an_unknown_barcode_waits_unmatched_and_a_person_links_it(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $this->send($this->hl7([['WBC', '7.5', 'N', 'F']], 'NOSUCHTUBE', 'M1', [$this->edLine('WBC_HIST', $this->png())]))->assertStatus(202);
        $img = $this->images()->first();
        $this->assertSame('unmatched', $img->match_status);
        $this->as($this->lab['tech'])->patchJson('/lab/analyzer/images/'.$img->id, ['print_on_report' => true])->assertStatus(409)->assertJsonPath('reason', 'image_unmatched');

        $list = $this->as($this->lab['tech'])->getJson('/lab/analyzer/images?filter[match_status]=unmatched')->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->as($this->lab['tech'])->patchJson('/lab/analyzer/images/'.$img->id, ['order_id' => $this->order, 'order_item_id' => $this->itemId('wbc')])->assertOk()->assertJsonPath('data.match_status', 'matched');
        $this->assertSame($this->order, $this->images()->first()->order_id);
        $this->as($this->lab['tech'])->deleteJson('/lab/analyzer/images/'.$img->id)->assertOk();
        $this->assertCount(0, $this->images());
    }

    public function test_the_same_picture_delivered_twice_is_stored_once(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $png = $this->png();
        $this->send($this->hl7([['WBC', '7.5', 'N', 'F']], null, 'M1', [$this->edLine('WBC_HIST', $png)]))->assertStatus(202);
        $this->send($this->hl7([['WBC', '7.5', 'N', 'F']], null, 'M2', [$this->edLine('WBC_HIST', $png)]))->assertStatus(202);
        $this->assertCount(1, $this->images());
    }

    public function test_rp_references_are_never_fetched_and_the_file_drop_folder_supplies_the_picture(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $line = 'OBX|9|RP|WBC_HIST||http://169.254.169.254/latest/meta-data/||||||F';
        $r = $this->send($this->hl7([['WBC', '7.5', 'N', 'F']], null, 'M1', [$line]))->assertStatus(202)->json('data');
        $this->assertSame(0, $r['images'], 'URLs are ignored, nothing is fetched');
        $this->assertCount(0, $this->images());
    }

    public function test_the_file_drop_watcher_links_by_barcode_archives_good_files_and_quarantines_bad_ones(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $inbox = DropFolder::ensure($this->instrument);
        $dir = dirname($inbox);
        file_put_contents($dir.'/inbox/'.$this->barcode.'__wbc_histogram.png', $this->png());
        file_put_contents($dir.'/inbox/'.$this->barcode.'__scattergram.svg', '<svg/>');
        file_put_contents($dir.'/inbox/evil.png', '<html>no</html>');
        file_put_contents($dir.'/inbox/run.csv', "barcode,code,value\n{$this->barcode},WBC,6.1\n");

        $stats = app(FileDropWatcher::class)->scan($this->instrument);
        $this->assertSame(2, $stats['processed'], json_encode([$stats, glob($dir.'/*/*')]));
        $this->assertSame(2, $stats['failed']);
        $this->assertCount(1, $this->images());
        $this->assertSame('wbc_histogram', $this->images()->first()->kind);
        $this->assertSame('matched', $this->images()->first()->match_status);
        $this->assertSame('file', $this->images()->first()->source);
        $this->assertFileDoesNotExist($dir.'/inbox/evil.png');
        $this->assertNotEmpty(glob($dir.'/failed/*evil.png'));
        $this->assertCount(2, glob($dir.'/processed/*'));
        $this->assertSame('6.1', rtrim(rtrim($this->results()[$this->lab['params']['wbc']]->value_text, '0'), '.'));
    }

    public function test_an_off_instrument_folder_is_left_alone(): void
    {
        $this->bootAnalyzer('off');
        $inbox = DropFolder::ensure($this->instrument);
        $dir = dirname($inbox);
        file_put_contents($dir.'/inbox/'.$this->barcode.'.png', $this->png());
        $stats = app(FileDropWatcher::class)->scan($this->instrument);
        $this->assertSame(0, $stats['processed']);
        $this->assertFileExists($dir.'/inbox/'.$this->barcode.'.png');
    }

    public function test_device_snapshots_ecg_ultrasound_microscope_use_the_same_path_by_order_number(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $orderNo = $this->asSystem(fn () => (string) DB::table('orders')->where('id', $this->order)->value('order_no'));
        foreach (['ECG' => 'ecg', 'USG' => 'ultrasound', 'MICROSCOPE' => 'microscope'] as $code => $kind) {
            $this->send($this->hl7([], $orderNo, 'D'.$code, [$this->edLine($code, $this->png(100 + strlen($code)), 'PNG', 1)]))->assertStatus(202);
        }
        $kinds = $this->images()->pluck('kind')->all();
        sort($kinds);
        $this->assertSame(['ecg', 'microscope', 'ultrasound'], $kinds);
        $this->assertSame(['matched'], $this->images()->pluck('match_status')->unique()->values()->all());
    }

    public function test_pictures_and_their_files_are_invisible_to_another_company(): void
    {
        $this->bootAnalyzer('auto_import_direct');
        $this->send($this->hl7([['WBC', '7.5', 'N', 'F']], null, 'M1', [$this->edLine('WBC_HIST', $this->png())]))->assertStatus(202);
        $img = $this->images()->first();
        $other = $this->bootLab('Neighbour Lab');
        $this->as($other['tech'])->getJson('/lab/analyzer/images')->assertOk()->assertJsonCount(0, 'data');
        $this->as($other['tech'])->patchJson('/lab/analyzer/images/'.$img->id, ['print_on_report' => true])->assertNotFound();
        $this->as($other['tech'])->deleteJson('/lab/analyzer/images/'.$img->id)->assertNotFound();
        $this->assertCount(1, $this->images());
        $this->assertSame([], $this->inLab($other, fn () => app(ReportImageProvider::class)->forOrderItems([$img->order_item_id])));
    }
}
