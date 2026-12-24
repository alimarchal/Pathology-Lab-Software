<?php

namespace Tests\Feature\Reports;

use App\Models\Platform\Setting;
use App\Services\Reports\Print\DocumentPrinter;
use App\Services\Reports\ReportRenderer;
use App\Services\Reports\SampleReports;
use App\Support\Fonts\UrduFonts;
use Tests\Feature\Access\AccessTestCase;

/** Google Urdu fonts: Settings choice (company + personal), permissions, audit, and every choice renders a bilingual PDF. */
class UrduFontTest extends AccessTestCase
{
    public function test_every_font_choice_renders_the_bilingual_ai_report_and_invoice(): void
    {
        foreach (UrduFonts::ids() as $id) {
            $doc = SampleReports::withAi(SampleReports::make('cbc'), true);
            $doc['patient']['name'] = 'عائشہ خان (Ayesha Khan)';
            $style = SampleReports::style(['urdu_font' => $id, 'urdu_css' => UrduFonts::pdfCss($id), 'urdu_lh' => UrduFonts::meta(UrduFonts::pdfId($id))['pdf_lh']]);
            $out = app(ReportRenderer::class)->render($doc, $style);

            $this->assertStringStartsWith('%PDF', $out['pdf'], $id);
            $this->assertGreaterThanOrEqual(1, $out['pages']);
            $this->assertFileExists(resource_path('fonts/urdu/'.UrduFonts::pdfId($id).'-regular.ttf'));
            $this->assertFileExists(public_path('fonts/urdu/'.$id.'/'.$id.'-400.woff2'));
            $this->assertFileExists(public_path('fonts/urdu/'.$id.'/LICENSE.txt'));
        }

        $inv = app(DocumentPrinter::class)->invoice(['lab' => ['name' => 'شفا لیب'], 'invoice_no' => 'INV-1', 'patient' => ['name' => 'عائشہ خان'], 'items' => [['description' => 'خون کا معائنہ', 'qty' => 1, 'unit_price' => 800, 'total' => 800]], 'total' => 800]);
        $this->assertStringStartsWith('%PDF', $inv['pdf']);
    }

    public function test_the_default_is_nastaliq_and_unshapeable_choices_print_with_a_safe_face(): void
    {
        $this->assertSame('nastaliq', UrduFonts::DEFAULT);
        $this->assertSame('lateef', UrduFonts::pdfId('nastaliq'));
        $this->assertSame('amiri', UrduFonts::pdfId('amiri'));
        $this->assertSame('nastaliq', UrduFonts::normalise('nonsense'));
    }

    public function test_company_choice_needs_settings_update_and_is_audited_personal_choice_follows_the_lab_switch(): void
    {
        $lab = $this->createLab();
        $desk = $this->staff($lab, 'Receptionist');

        $this->signIn($desk)->putJson('/settings/urdu-font', ['font' => 'amiri'])->assertForbidden();

        $this->signIn($lab['owner'])->putJson('/settings/urdu-font', ['font' => 'scheherazade', 'user_override' => true])->assertOk();
        $this->assertSame('scheherazade', UrduFonts::forUser($lab['owner']));
        $this->putJson('/settings/urdu-font', ['font' => 'comic'])->assertStatus(422);

        $this->signIn($desk)->putJson('/settings/urdu-font/me', ['font' => 'vazirmatn'])->assertOk();
        $props = $this->get('/dashboard')->viewData('page')['props'];
        $this->assertSame('vazirmatn', $props['urdu_font']);

        $this->putJson('/settings/urdu-font/me', ['font' => null])->assertOk();
        $this->assertSame('scheherazade', $this->get('/dashboard')->viewData('page')['props']['urdu_font']);

        $this->signIn($lab['owner'])->putJson('/settings/urdu-font', ['font' => 'scheherazade', 'user_override' => false])->assertOk();
        $this->signIn($desk)->putJson('/settings/urdu-font/me', ['font' => 'amiri'])->assertStatus(409);

        $this->assertSame(1, Setting::query()->withoutGlobalScopes()->where('key', UrduFonts::KEY)->whereNull('branch_id')->count());
        $this->assertDatabaseHas('audit_logs', ['event' => 'custom']);
    }

    public function test_switching_the_lab_font_off_uses_the_device_font_on_screens_only(): void
    {
        $lab = $this->createLab();
        $desk = $this->staff($lab, 'Receptionist');
        $this->signIn($desk)->putJson('/settings/urdu-font/me', ['font' => 'vazirmatn'])->assertOk();

        $this->signIn($lab['owner'])->putJson('/settings/urdu-font', ['font' => 'amiri', 'enabled' => false])->assertOk();
        $this->assertSame('amiri', UrduFonts::companyOrDefault(), 'printed documents keep the lab font');

        $this->signIn($desk);
        $this->get('/dashboard')->assertSee('data-urdu-font="system"', false);
        $this->assertSame('system', $this->get('/dashboard')->viewData('page')['props']['urdu_font']);
        $this->putJson('/settings/urdu-font/me', ['font' => 'amiri'])->assertStatus(409);
        $this->putJson('/settings/urdu-font', ['font' => 'amiri', 'enabled' => true])->assertForbidden();

        $this->signIn($lab['owner'])->putJson('/settings/urdu-font', ['font' => 'amiri', 'enabled' => true])->assertOk();
        $this->signIn($desk);
        $this->assertSame('vazirmatn', $this->get('/dashboard')->viewData('page')['props']['urdu_font'], 'the personal choice is back');
    }

    public function test_settings_page_opens_for_everyone_and_lists_every_font(): void
    {
        $lab = $this->createLab();
        $props = $this->signIn($this->staff($lab, 'Receptionist'))->get('/settings/urdu-font')->assertOk()->viewData('page')['props'];
        $this->assertCount(8, $props['catalog']);
        $this->assertFalse($props['can_company']);
    }
}
