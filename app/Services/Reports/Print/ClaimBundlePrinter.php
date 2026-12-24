<?php

namespace App\Services\Reports\Print;

use App\Services\Reports\Pdf\PdfFactory;
use App\Services\Reports\Pdf\Text;
use App\Support\Fonts\UrduFonts;
use Carbon\Carbon;
use Mpdf\Output\Destination;

/** A4 claim bundle for an insurer: a cover letter (totals, period, who to pay and how) followed by the line detail of every claim. Pure renderer over SubmissionService::bundle(). */
class ClaimBundlePrinter
{
    public function __construct(private readonly PdfFactory $factory) {}

    /** @return array{pdf: string, pages: int} */
    public function render(array $b, ?string $bankNote = null): array
    {
        $s = $b['submission'];
        $accent = '#0B5FA5';
        $day = fn (mixed $v) => (string) $v === '' ? '' : Text::e(Carbon::parse($v)->format('d-M-Y'));
        $mpdf = $this->factory->make(['margin_top' => 16, 'margin_bottom' => 18, 'margin_left' => 14, 'margin_right' => 14, 'margin_footer' => 6]);
        $mpdf->SetHTMLFooter('<table width="100%" style="font-size:7.5pt;color:#555;border-top:0.2mm solid #bbb;"><tr><td style="border:0;">'.Text::e($b['company']).' - claim batch '.Text::e($s->submission_no).' - confidential patient information</td><td align="right" style="border:0;">Page {PAGENO} of {nbpg}</td></tr></table>');

        $period = $s->period_from || $s->period_to ? ' for services '.$day($s->period_from).' to '.$day($s->period_to) : '';
        $h = '<style>body{font-size:9.5pt;} th{background:#e8f1f9;border-bottom:0.4mm solid '.$accent.';padding:1.5mm;text-align:left;font-size:8.5pt;} td{padding:1.4mm;border-bottom:0.15mm solid #ccc;} tr{page-break-inside:avoid;}'.UrduFonts::pdfCss().'</style>'
            .'<b style="font-size:17pt;color:'.$accent.';">'.Text::e($b['company']).'</b><br><span style="color:#555;">Claim submission '.Text::e($s->submission_no).'</span><br><br>'
            .'To: <b>'.Text::e($s->insurer_name).'</b>'.($s->contact_person ? '<br>Attention: '.Text::e($s->contact_person) : '').'<br><br>'
            .'Dear Sir / Madam,<br><br>We submit '.(int) $s->claim_count.' claim(s)'.$period.' totalling <b>'.number_format((float) $s->total_amount, 2).'</b> for the diagnostic services listed on the following pages. '
            .'Please acknowledge receipt and quote the claim numbers when you remit payment.'.($s->cover_note ? '<br><br>'.nl2br(Text::e($s->cover_note)) : '').($bankNote ? '<br><br>'.nl2br(Text::e($bankNote)) : '')
            .'<br><br><table width="100%" style="border-collapse:collapse;"><thead><tr><th>Claim</th><th>Date</th><th>Patient</th><th>Member no</th><th align="right">Amount</th></tr></thead><tbody>';
        foreach ($b['claims'] as $c) {
            $h .= '<tr><td>'.Text::e($c['claim_no']).'</td><td>'.$day($c['service_date']).'</td><td>'.Text::e($c['patient']).'</td><td>'.Text::e($c['member_no']).'</td><td align="right">'.number_format((float) $c['total'], 2).'</td></tr>';
        }
        $h .= '<tr><td colspan="4" align="right"><b>Total</b></td><td align="right"><b>'.number_format((float) $s->total_amount, 2).'</b></td></tr></tbody></table><br><br>Yours faithfully,<br><br><br>______________________<br>Authorised signatory';

        $mpdf->WriteHTML($h);
        $mpdf->AddPage();
        $d = '<b style="font-size:13pt;color:'.$accent.';">Claim detail</b><br><br>';
        foreach ($b['claims'] as $c) {
            $d .= '<table width="100%" style="border-collapse:collapse;margin-bottom:5mm;'.(count($c['lines']) <= 20 ? 'page-break-inside:avoid;' : '').'"><tr><td colspan="2" style="background:#f3f6f9;"><b>'.Text::e($c['claim_no']).'</b> &nbsp; '.$day($c['service_date']).' &nbsp; Order '.Text::e($c['order_no']).'<br>'
                .'<span style="font-size:8.5pt;">'.Text::e($c['patient']).' ('.(str_starts_with(strtoupper((string) $c['mrn']), 'MRN') ? '' : 'MRN ').Text::e($c['mrn']).') - member '.Text::e($c['member_no']).', policy '.Text::e($c['policy_no']).($c['approval_code'] ? ', pre-auth '.Text::e($c['approval_code']) : '').'</span></td></tr>';
            foreach ($c['lines'] as $l) {
                $d .= '<tr><td>'.Text::e($l['description']).'</td><td align="right" width="30mm">'.number_format((float) $l['amount'], 2).'</td></tr>';
            }
            $d .= '<tr><td align="right"><b>Claim total</b></td><td align="right"><b>'.number_format((float) $c['total'], 2).'</b></td></tr></table>';
        }
        $mpdf->WriteHTML($d);

        return ['pdf' => $mpdf->Output('', Destination::STRING_RETURN), 'pages' => $mpdf->page];
    }
}
