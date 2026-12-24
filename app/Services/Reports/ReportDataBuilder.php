<?php

namespace App\Services\Reports;

use App\Models\Order\Order;
use App\Models\Result\NarrativeResult;
use App\Services\Analyzer\Images\ReportImageProvider;
use App\Services\Catalog\ClinicalSignoffService;
use App\Services\PreviousResultLookup;
use App\Services\Reports\Pdf\RangeBar;
use App\Services\Reports\Pdf\Sparkline;
use App\Services\Reports\Pdf\TrendChart;
use App\Services\Reports\Smart\SmartReportBuilder;
use App\Support\Lab\ReferenceRangeFootnote;
use App\Support\Lab\UnitConverter;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * Collects everything a printed report shows from the database in a fixed, small number of queries (no per-row lookups) and returns the
 * plain "document" array the Blade templates read. Only rows of the order's own company are read (company_id on every query).
 *
 * $opts: report_no, version, status (draft|final), is_partial, verify_url, generated_at, watermark, amendment_reason,
 *        signers (list, already resolved) | report_id (read report_signers) ; include_unapproved (preview);
 *        item_ids (only these order lines: one report of a split order) ; group_label (printed under the report number) ;
 *        ai (accepted AI interpretation payload, see AiAnalysisPresenter::printable; printed as the last block) ;
 *        with_history (force the history/trend data even when the template does not switch show_trend on).
 */
class ReportDataBuilder
{
    private const FLAGS = [
        'low' => ['Low', 'f-low'], 'high' => ['High', 'f-high'], 'critical_low' => ['CRITICAL LOW', 'f-crit'], 'critical_high' => ['CRITICAL HIGH', 'f-crit'],
        'abnormal' => ['Abnormal', 'f-abn'], 'borderline' => ['Borderline', 'f-border'],
    ];

    /** @var array{range_bar: bool, trend_chart: bool, smart_page: bool, previous_results: int, previous_graph: bool, result_chart: bool} switches of the report being built (labSection reads them) */
    private array $extras = ['range_bar' => false, 'trend_chart' => false, 'smart_page' => false, 'previous_results' => 0, 'previous_graph' => false, 'result_chart' => false];

    /** a test with more numeric results than this keeps the small graph per row only */
    private const CHART_MAX_RESULTS = 3;

    /** when the visit being printed was registered (the newest point of every chart) */
    private mixed $visitAt = null;

    /** @var list<array<string, mixed>> parameters of the report being built that get a trend chart on the extra page */
    private array $trendItems = [];

    private const TREND_MAX = 24;

    private string $cid = '';

    public function __construct(private readonly ReportStorage $storage, private readonly PreviousResultLookup $history, private readonly UnitConverter $units, private readonly ReportExtras $reportExtras, private readonly SmartReportBuilder $smart) {}

    /** @var array<string, array<string, string>> the two note switches of the report being built */
    private array $switches = [];

    /**
     * @param  array<string, mixed>  $opts
     * @return array<string, mixed>
     */
    public function build(Order $order, array $opts = []): array
    {
        $this->switches = [];
        $cid = (string) $order->company_id;
        $approvedOnly = ! ($opts['include_unapproved'] ?? false);

        $head = DB::selectOne(
            'SELECT o.id AS order_id, o.patient_id, o.order_no, o.ordered_at, o.priority, o.branch_id, p.name AS patient_name, p.sex, p.dob, p.mrn,
                    c.name AS company_name, c.legal_name, c.address AS company_address, c.city AS company_city, c.phone AS company_phone, c.email AS company_email, c.timezone,
                    b.code AS branch_code, b.name AS branch_name, b.address AS branch_address, b.city AS branch_city, b.phone AS branch_phone, b.email AS branch_email,
                    r.name AS referrer_name, cc.name AS centre_name,
                    (SELECT min(s.collected_at) FROM samples s WHERE s.company_id = o.company_id AND s.order_id = o.id) AS collected_at,
                    (SELECT string_agg(DISTINCT pb.name, \', \') FROM sample_transfers st JOIN samples s ON s.company_id = st.company_id AND s.id = st.sample_id JOIN branches pb ON pb.company_id = st.company_id AND pb.id = st.to_branch_id
                      WHERE st.company_id = o.company_id AND s.order_id = o.id AND st.status = \'received\') AS processed_at
             FROM orders o
             JOIN patients p ON p.company_id = o.company_id AND p.id = o.patient_id
             JOIN companies c ON c.id = o.company_id
             JOIN branches b ON b.company_id = o.company_id AND b.id = o.branch_id
             LEFT JOIN referrers r ON r.company_id = o.company_id AND r.id = o.referrer_id
             LEFT JOIN collection_centres cc ON cc.company_id = o.company_id AND cc.id = o.collection_centre_id
             WHERE o.company_id = ? AND o.id = ?',
            [$cid, $order->getKey()],
        );

        abort_if($head === null, 404);

        $tz = $head->timezone ?: 'UTC';
        $at = fn ($v) => $v === null ? '' : CarbonImmutable::parse($v)->setTimezone($tz)->format('d-M-Y H:i');
        $orderedAt = CarbonImmutable::parse($head->ordered_at);

        $items = DB::select(
            'SELECT oi.id AS item_id, t.id AS test_id, t.name AS test_name, t.kind, t.sort_order AS test_sort, t.method_id AS test_method_id,
                    t.report_template_id, d.id AS department_id, d.name AS department, d.sort_order AS dept_sort, st.name AS sample_type,
                    m.name AS test_method, rt.layout AS template_layout, rt.branding_profile_id
             FROM order_items oi
             JOIN tests t ON t.company_id = oi.company_id AND t.id = oi.test_id
             JOIN departments d ON d.company_id = t.company_id AND d.id = t.department_id
             LEFT JOIN sample_types st ON st.company_id = t.company_id AND st.id = t.sample_type_id
             LEFT JOIN methods m ON m.company_id = t.company_id AND m.id = t.method_id
             LEFT JOIN report_templates rt ON rt.company_id = t.company_id AND rt.id = t.report_template_id
             WHERE oi.company_id = ? AND oi.order_id = ? AND oi.item_type = \'test\' AND oi.status <> \'cancelled\'
             ORDER BY d.sort_order, d.name, t.sort_order, t.name',
            [$cid, $order->getKey()],
        );

        if (isset($opts['item_ids'])) {
            $only = array_flip($opts['item_ids']);
            $items = array_values(array_filter($items, fn ($i) => isset($only[$i->item_id])));
        }

        $itemIds = array_map(fn ($i) => $i->item_id, $items);
        $statuses = $approvedOnly ? ['approved', 'amended'] : ['entered', 'verified', 'approved', 'amended'];

        $results = $itemIds === [] ? [] : DB::select(
            'SELECT r.id, r.order_item_id, r.value_text, r.value_numeric, r.unit_snapshot, r.flag, r.ref_low, r.ref_high, r.ref_text, r.remarks, r.approved_at, r.approved_by, r.verified_by,
                    tp.id AS parameter_id, tp.code AS parameter_code, r.reference_range_id, tp.parent_id, tp.name AS parameter_name, tp.decimals, tp.sort_order AS param_sort, tp.is_reportable,
                    rm.name AS range_method, pr.value_text AS prev_text, pr.value_numeric AS prev_numeric, pr.unit_snapshot AS prev_unit, COALESCE(pr.approved_at, pr.entered_at) AS prev_at
             FROM results r
             JOIN test_parameters tp ON tp.company_id = r.company_id AND tp.id = r.parameter_id
             LEFT JOIN reference_ranges rr ON rr.company_id = r.company_id AND rr.id = r.reference_range_id
             LEFT JOIN methods rm ON rm.company_id = rr.company_id AND rm.id = rr.method_id
             LEFT JOIN results pr ON pr.company_id = r.company_id AND pr.id = r.previous_result_id
             WHERE r.company_id = ? AND r.order_item_id IN ('.$this->in($itemIds).') AND r.status IN ('.$this->in($statuses).')
             ORDER BY tp.sort_order, tp.name',
            [$cid, ...$itemIds, ...$statuses],
        );

        $headings = [];
        $parentIds = array_values(array_unique(array_filter(array_map(fn ($r) => $r->parent_id, $results))));

        if ($parentIds !== []) {
            foreach (DB::select('SELECT id, name FROM test_parameters WHERE company_id = ? AND id IN ('.$this->in($parentIds).')', [$cid, ...$parentIds]) as $h) {
                $headings[$h->id] = $h->name;
            }
        }

        $narratives = $itemIds === [] ? [] : DB::select(
            'SELECT n.id, n.order_item_id, n.sections, n.impression, n.recommendation, n.approved_at, n.approved_by, n.verified_by, nt.modality
             FROM narrative_results n
             LEFT JOIN narrative_templates nt ON nt.company_id = n.company_id AND nt.id = n.narrative_template_id
             WHERE n.company_id = ? AND n.order_item_id IN ('.$this->in($itemIds).') AND n.status IN ('.$this->in($statuses).')',
            [$cid, ...$itemIds, ...$statuses],
        );

        $images = [];
        $narrativeIds = array_map(fn ($n) => $n->id, $narratives);

        if ($narrativeIds !== []) {
            $rows = DB::select(
                'SELECT attachable_id, disk, path, caption FROM attachments
                 WHERE company_id = ? AND attachable_type = ? AND collection = \'images\' AND deleted_at IS NULL AND attachable_id IN ('.$this->in($narrativeIds).')
                 ORDER BY sort_order, created_at',
                [$cid, (new NarrativeResult)->getMorphClass(), ...$narrativeIds],
            );

            foreach ($rows as $a) {
                if (count($images[$a->attachable_id] ?? []) < 4 && ($uri = $this->storage->dataUri($a->disk, $a->path, 900, 700)) !== null) {
                    $images[$a->attachable_id][] = ['uri' => $uri, 'caption' => $a->caption];
                }
            }
        }

        $testIds = array_values(array_unique(array_map(fn ($i) => $i->test_id, $items)));
        $templateIds = array_values(array_unique(array_filter(array_map(fn ($i) => $i->report_template_id, $items))));
        $notes = $testIds === [] ? [] : DB::select(
            'SELECT test_id, report_template_id, placement, body FROM print_notes
             WHERE company_id = ? AND is_active AND deleted_at IS NULL AND (test_id IN ('.$this->in($testIds).')'.($templateIds === [] ? '' : ' OR report_template_id IN ('.$this->in($templateIds).')').')
             ORDER BY sort_order, created_at',
            [$cid, ...$testIds, ...$templateIds],
        );

        $byItem = [];
        foreach ($results as $r) {
            $byItem[$r->order_item_id][] = $r;
        }

        $narByItem = [];
        foreach ($narratives as $n) {
            $narByItem[$n->order_item_id] = $n;
        }

        $si = $this->units->systemFor($cid) === 'si';
        $sections = [];
        $reportedAt = null;
        $approverIds = [];
        $layoutJson = null;
        $brandingProfileId = null;

        foreach ($items as $it) {
            $layoutJson ??= $it->template_layout;
            $brandingProfileId ??= $it->branding_profile_id;
        }

        $layout = is_string($layoutJson) ? (json_decode($layoutJson, true) ?: []) : [];
        $history = [];
        $this->extras = $this->reportExtras->resolve($cid, (string) $head->branch_id, $layout);
        $this->trendItems = [];
        $this->visitAt = $orderedAt;
        $this->cid = $cid;

        if ($layout['show_trend'] ?? false) {
            $this->extras['previous_results'] = 0; // this template prints its own, wider history column
        }

        if (($layout['show_trend'] ?? false) || ($opts['with_history'] ?? false) || $this->extras['trend_chart'] || $this->extras['previous_results'] > 0 || $this->extras['result_chart']) {
            // up to 5 earlier RELEASED values per parameter, older orders only (a re-rendered report never changes), in ONE query
            $paramIds = array_values(array_unique(array_map(fn ($r) => $r->parameter_id, $results)));
            $history = $this->history->historyForPatient($head->patient_id, $paramIds, $head->order_id, PreviousResultLookup::HISTORY_LIMIT, $orderedAt, true, $cid)->all();
        }

        // pictures marked "print on report": one lookup for every lab line of the visit, grouped per line
        $pictures = $this->analyzerImages(array_values(array_map(fn ($i) => $i->item_id, array_filter($items, fn ($i) => $i->kind === 'lab'))));

        foreach ($items as $it) {
            $tests = $this->notesFor($notes, $it);

            if ($it->kind === 'lab') {
                $rows = $byItem[$it->item_id] ?? [];

                if ($rows === []) {
                    continue;
                }

                [$section, $latest] = $this->labSection($it, $rows, $headings, $tests, $tz, $history, $si ? $cid : null);

                if ($section === null) {
                    continue; // nothing with a value on this line: a test without printed parameters never prints (no empty title)
                }

                // analyzer pictures a person marked "print on report" (CBC histograms, scattergram ...) for THIS line only, so a split report prints its own
                $section['analyzer_images'] = $pictures[$it->item_id] ?? [];
                $sections[] = $section;
                $reportedAt = $this->later($reportedAt, $latest);

                foreach ($rows as $r) {
                    $approverIds[] = $r->approved_by ?? $r->verified_by;
                }
            } elseif (isset($narByItem[$it->item_id])) {
                $n = $narByItem[$it->item_id];
                $section = $this->narrativeSection($it, $n, $images[$n->id] ?? [], $tests);

                if ($section === null) {
                    continue; // every section empty or still an unconfirmed default: nothing to print
                }

                $sections[] = $section;
                $reportedAt = $this->later($reportedAt, $n->approved_at);
                $approverIds[] = $n->approved_by ?? $n->verified_by;
            }
        }

        $sections = $this->decorate($sections);
        $smartDoc = null;

        if ($this->extras['smart_page']) {
            // approved numbers only; no AI text ever goes in (the AI block is a separate switch and prints on its own)
            $smartDoc = $this->smart->build($cid, (string) $head->patient_id, $sections, ['sex' => strtolower((string) $head->sex), 'dob' => $head->dob, 'order_date' => $orderedAt]);
        }

        $generated = $opts['generated_at'] ?? CarbonImmutable::now($tz);
        $generated = $generated instanceof CarbonInterface ? CarbonImmutable::instance($generated)->setTimezone($tz) : CarbonImmutable::parse($generated)->setTimezone($tz);
        $partial = (bool) ($opts['is_partial'] ?? false);
        $status = $opts['status'] ?? 'final';
        $version = (int) ($opts['version'] ?? 1);

        $watermark = $opts['watermark'] ?? match (true) {
            $status !== 'final' || $partial => 'PRELIMINARY',
            $version > 1 => 'AMENDED',
            default => null,
        };

        $reportNo = $opts['report_no'] ?? strtoupper($head->branch_code).'-'.$head->order_no.($version > 1 ? '-R'.$version : '');

        return [
            'meta' => [
                'report_no' => $reportNo, 'version' => $version, 'status' => $status, 'is_partial' => $partial, 'generated_at' => $generated,
                'watermark' => $watermark, 'amendment_reason' => $opts['amendment_reason'] ?? null, 'verify_url' => $opts['verify_url'] ?? null,
                'group_label' => $opts['group_label'] ?? null,
                'branding_profile_id' => $brandingProfileId, 'layout' => $layout, 'extras' => $this->extras,
            ],
            'trends' => $this->trendItems,
            'smart' => $smartDoc,
            'lab' => [
                'name' => $head->company_name, 'legal_name' => $head->legal_name, 'branch_name' => $head->branch_name,
                'address' => $head->branch_address ?: $head->company_address, 'city' => $head->branch_city ?: $head->company_city,
                'phone' => $head->branch_phone ?: $head->company_phone, 'email' => $head->branch_email ?: $head->company_email,
            ],
            'patient' => [
                'name' => $head->patient_name, 'sex_label' => ucfirst($head->sex), 'mrn' => $head->mrn,
                'age_text' => $this->ageText(CarbonImmutable::parse($head->dob), $orderedAt),
            ],
            'order' => [
                'order_no' => $head->order_no, 'registered_at' => $at($head->ordered_at), 'collected_at' => $at($head->collected_at) ?: '-',
                'reported_at' => $reportedAt !== null ? $at($reportedAt) : $generated->format('d-M-Y H:i'),
                'ref_by' => $head->referrer_name, 'collected_at_place' => $head->centre_name ?: $head->branch_name, 'priority' => $head->priority,
                'processed_at' => $head->processed_at ?: null,
            ],
            'sections' => $sections,
            'ai' => $opts['ai'] ?? null,
            'portal' => $opts['portal'] ?? null,
            'range_source' => ReferenceRangeFootnote::forRanges($cid, array_map(fn ($r) => $r->reference_range_id, $results), $this->showRangeSource($cid, $head->branch_id)),
            // discreet footer "Some reference ranges in this report have not been clinically reviewed": true only while one of the ranges printed is still needs_review
            'ranges_unreviewed' => $this->switchedOn($cid, $head->branch_id, 'reports.show_unreviewed_note') && app(ClinicalSignoffService::class)->anyUnreviewed($cid, array_map(fn ($r) => $r->reference_range_id, $results)),
            'signers' => $opts['signers'] ?? [],
            'approver_ids' => array_values(array_unique(array_filter($approverIds))),
        ];
    }

    /** @return array<string, list<array<string, mixed>>> order_item_id => pictures */
    private function analyzerImages(array $orderItemIds): array
    {
        if ($orderItemIds === []) {
            return [];
        }

        try {
            $by = [];

            foreach (app(ReportImageProvider::class)->forOrderItems($orderItemIds) as $img) {
                $by[(string) $img['order_item_id']][] = $img;
            }

            return $by;
        } catch (\Throwable $e) {
            report($e); // a broken picture must never stop a report

            return [];
        }
    }

    private function later(mixed $a, mixed $b): mixed
    {
        if ($b === null) {
            return $a;
        }

        return $a === null || CarbonImmutable::parse($b)->greaterThan(CarbonImmutable::parse($a)) ? $b : $a;
    }

    /** @return list<array{label: ?string, body: string, table: ?array}> */
    private function notesFor(array $notes, object $it): array
    {
        $out = [];

        foreach (['header', 'after_results', 'footer'] as $placement) {
            foreach ($notes as $n) {
                if ($n->placement === $placement && ($n->test_id === $it->test_id || ($n->test_id === null && $n->report_template_id !== null && $n->report_template_id === $it->report_template_id))) {
                    array_push($out, ...NoteParser::parse($n->body));
                }
            }
        }

        return $out;
    }

    /** @return array{0: array<string, mixed>|null, 1: mixed} */
    private function labSection(object $it, array $rows, array $headings, array $notes, string $tz, array $history = [], ?string $siCompany = null): array
    {
        $out = [];
        $lastHeading = null;
        $latest = null;
        $remarks = [];

        foreach ($rows as $r) {
            if (! $r->is_reportable) {
                continue;
            }

            // a row prints only with a value (a number, text, or an explicit 'Not detected' / 'Negative'); blank never prints, and its heading never appears alone
            if (trim((string) ($r->value_text ?? $this->num($r->value_numeric, $r->decimals))) === '') {
                continue;
            }

            $latest = $this->later($latest, $r->approved_at);
            $conv = $siCompany === null ? null : $this->toSi($siCompany, $r);
            $r = $conv['r'] ?? $r;

            if ($r->parent_id !== null && isset($headings[$r->parent_id]) && $lastHeading !== $r->parent_id) {
                $out[] = ['type' => 'heading', 'text' => $headings[$r->parent_id]];
                $lastHeading = $r->parent_id;
            } elseif ($r->parent_id === null) {
                $lastHeading = null;
            }

            [$word, $class] = self::FLAGS[$r->flag] ?? ['', ''];
            // earlier values in the unit this row is printed in (they may have been reported in another one)
            $p = $this->units->alongside($this->cid, $r->parameter_code, (object) ['value_text' => $r->prev_text, 'value_numeric' => $r->prev_numeric, 'unit' => $r->prev_unit], $r->unit_snapshot, $r->decimals);
            $prev = $p->value_text !== null || $p->value_numeric !== null
                ? ['value' => (string) ($p->value_text ?? $this->num($p->value_numeric, $r->decimals)), 'date' => CarbonImmutable::parse($r->prev_at)->setTimezone($tz)->format('d-M-y')]
                : null;

            $hist = [];

            foreach (array_reverse($history[$r->parameter_id] ?? []) as $h) { // oldest -> newest, as a trend reads
                $h = $this->units->alongside($this->cid, $r->parameter_code, $h, $r->unit_snapshot, $r->decimals);

                $hist[] = [
                    'value' => (string) ($h->value_text ?? $this->num($h->value_numeric, $r->decimals)), 'numeric' => $h->value_numeric === null ? null : (float) $h->value_numeric,
                    'flag' => $h->flag, 'date' => CarbonImmutable::parse($h->at)->setTimezone($tz)->format('d-M-y'), 'order_id' => $h->order_id, 'ordered_at' => $h->ordered_at,
                ];
            }

            $barUnit = (string) ($r->unit_snapshot ?? '');
            $rangeBar = $this->extras['range_bar'] && $r->value_numeric !== null ? RangeBar::dataUri((float) $r->value_numeric, $r->ref_low === null ? null : (float) $r->ref_low, $r->ref_high === null ? null : (float) $r->ref_high, $r->flag) : null;

            if ($this->extras['trend_chart'] && $r->value_numeric !== null && count($this->trendItems) < self::TREND_MAX) {
                $this->addTrend($this->cid, $r, $history[$r->parameter_id] ?? [], $tz, $barUnit);
            }

            $out[] = [
                'code' => $r->parameter_code ?? null, 'range_bar' => $rangeBar, 'history' => $hist, 'low' => $r->ref_low === null ? null : (float) $r->ref_low, 'high' => $r->ref_high === null ? null : (float) $r->ref_high, 'numeric' => $r->value_numeric === null ? null : (float) $r->value_numeric,
                'type' => 'param', 'name' => $r->parameter_name, 'method' => $r->range_method ?: $it->test_method, 'value' => (string) ($r->value_text ?? $this->num($r->value_numeric, $r->decimals)),
                'flag' => $r->flag, 'flag_word' => $word, 'flag_class' => $class, 'ref' => $this->refText($r), 'unit' => $r->unit_snapshot ?? '', 'prev' => $prev,
            ];

            if ($r->remarks) {
                $remarks[] = $r->parameter_name.': '.$r->remarks;
            }
        }

        if ($out === []) {
            return [null, $latest];
        }

        if ($remarks !== []) {
            $notes[] = ['label' => 'Comments', 'body' => implode("\n", $remarks), 'table' => null];
        }

        [$out, $visits] = $this->withPreviousVisits($out, $tz);

        $isSemen = (bool) preg_match('/semen|seminal/i', $it->test_name);

        return [[
            'layout' => $isSemen ? 'semen' : 'lab', 'title' => mb_strtoupper($it->test_name), 'department' => $it->department,
            'sample_type' => $it->sample_type, 'rows' => $out, 'notes' => $notes, 'visits' => $visits,
            'charts' => $isSemen ? [] : $this->resultCharts($out, $tz),
        ], $latest];
    }

    /**
     * The patient's last one or two visits with this test, as columns beside today's result (one date per column, so every row stays one line high), and
     * a small graph per numeric row. Only values of older, released reports arrive here, already in the unit of the row.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{0: list<array<string, mixed>>, 1: list<string>} rows with `earlier` (oldest visit first, null = not done then) and `graph`; the dates of the columns
     */
    private function withPreviousVisits(array $rows, string $tz): array
    {
        $max = $this->extras['previous_results'];
        $seen = [];

        foreach ($max > 0 ? $rows : [] as $r) {
            foreach ($r['history'] ?? [] as $h) {
                $seen[$h['order_id']] = $h['ordered_at'];
            }
        }

        if ($seen === []) {
            return [$rows, []];
        }

        asort($seen);
        $orders = array_slice($seen, -$max, null, true);

        foreach ($rows as $i => $r) {
            if ($r['type'] !== 'param') {
                continue;
            }

            $byOrder = array_column($r['history'], null, 'order_id');
            $earlier = array_map(fn ($id) => $byOrder[$id] ?? null, array_keys($orders));
            $rows[$i]['earlier'] = $earlier;
            $rows[$i]['graph'] = $this->extras['previous_graph'] && $r['numeric'] !== null
                ? Sparkline::dataUri([...array_map(fn ($h) => $h['numeric'] ?? null, $earlier), $r['numeric']], $r['low'], $r['high'], 15.0, 4.0)
                : null;
        }

        return [$rows, array_values(array_map(fn ($at) => CarbonImmutable::parse($at)->setTimezone($tz)->format('d-M-y'), $orders))];
    }

    /**
     * The line chart under a test with one to three numeric results (sugar, thyroid ...): its points, oldest first and today last. Only the values already
     * read for the history columns, in the unit of the row. A result without a reference limit is drawn only when no other one has a limit, and the same
     * measurement in a second unit ("HbA1c (NGSP)" and "HbA1c (IFCC)") once.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return list<array{name: string, unit: string, low: ?float, high: ?float, ref: string, points: list<array{value: float, text: string, flag: ?string, at: int, date: string}>}>
     */
    private function resultCharts(array $rows, string $tz): array
    {
        $numeric = array_values(array_filter($rows, fn ($r) => $r['type'] === 'param' && $r['numeric'] !== null));

        if (! $this->extras['result_chart'] || $numeric === [] || count($numeric) > self::CHART_MAX_RESULTS) {
            return [];
        }

        $point = fn (float $v, string $text, ?string $flag, mixed $at) => ['value' => $v, 'text' => $text, 'flag' => $flag, 'at' => CarbonImmutable::parse($at)->getTimestamp(), 'date' => CarbonImmutable::parse($at)->setTimezone($tz)->format('d-M-y')];
        $charts = [];

        foreach ($numeric as $r) {
            $points = array_values(array_map(fn ($h) => $point($h['numeric'], $h['value'], $h['flag'], $h['ordered_at']), array_filter($r['history'], fn ($h) => $h['numeric'] !== null)));
            $stem = mb_strtolower(trim((string) preg_replace('/\s*\(.*$/u', '', $r['name'])));

            if ($points === [] || isset($charts[$stem])) {
                continue;
            }

            $charts[$stem] = ['name' => $r['name'], 'unit' => $r['unit'], 'low' => $r['low'], 'high' => $r['high'], 'ref' => $r['ref'], 'points' => [...$points, $point($r['numeric'], $r['value'], $r['flag'], $this->visitAt ?? now())]];
        }

        $limited = array_filter($charts, fn ($c) => $c['low'] !== null || $c['high'] !== null);

        return array_values($limited !== [] ? $limited : array_slice($charts, 0, 1));
    }

    /**
     * Trend of one parameter for the extra page: earlier RELEASED values (already limited to older orders) in this row's unit; a point whose unit has no
     * defined conversion is left out, never guessed. Needs at least one earlier numeric point (two dots make a trend).
     *
     * @param  list<object>  $history  newest first
     */
    private function addTrend(string $cid, object $r, array $history, string $tz, string $unit): void
    {
        $points = [];

        foreach (array_reverse($history) as $h) {
            if ($h->value_numeric === null) {
                continue;
            }

            $v = $this->units->convertBetween($cid, (string) ($r->parameter_code ?? ''), $h->unit, $unit, (float) $h->value_numeric);

            if ($v !== null) {
                $points[] = ['value' => round($v, 4), 'flag' => $h->flag, 'at' => CarbonImmutable::parse($h->at)->getTimestamp(), 'label' => CarbonImmutable::parse($h->at)->setTimezone($tz)->format('d-M-y')];
            }
        }

        if ($points === []) {
            return;
        }

        $now = ['value' => (float) $r->value_numeric, 'flag' => $r->flag, 'at' => CarbonImmutable::parse($r->approved_at ?? now())->getTimestamp(), 'label' => 'This report'];
        $all = [...$points, $now];
        $low = $r->ref_low === null ? null : (float) $r->ref_low;
        $high = $r->ref_high === null ? null : (float) $r->ref_high;
        $chart = TrendChart::dataUri($all, $low, $high);

        if ($chart === null) {
            return;
        }

        $this->trendItems[] = [
            'name' => $r->parameter_name, 'unit' => $unit, 'chart' => $chart, 'low' => $low, 'high' => $high,
            'points' => array_map(fn ($p) => ['label' => $p['label'], 'value' => $this->num($p['value'], $r->decimals), 'colour' => TrendChart::colour($p['flag'])], $all),
        ];
    }

    /**
     * SI display: value, range and unit converted for companies whose unit_system is `si` (stored data is never changed).
     *
     * @return array{r: object, from: ?string}|null
     */
    private function toSi(string $cid, object $r): ?array
    {
        $from = $r->unit_snapshot;
        $d = $this->units->display($cid, $r->parameter_code, $from, $r->value_numeric, 'si');

        if ($d['unit'] === $from) {
            return null;
        }

        $c = clone $r;
        $c->unit_snapshot = $d['unit'];

        if ($r->value_numeric !== null) {
            $c->value_numeric = $d['value'];
            $c->value_text = $this->trim((string) $d['value']);
        }

        foreach (['ref_low', 'ref_high'] as $k) {
            if ($r->$k !== null) {
                $c->$k = $this->units->display($cid, $r->parameter_code, $from, $r->$k, 'si')['value'];
            }
        }

        if ($r->ref_low !== null || $r->ref_high !== null) {
            $c->ref_text = null; // rebuilt from the converted bounds
        }

        return ['r' => $c, 'from' => $from];
    }

    private function showRangeSource(string $cid, ?string $branchId): bool
    {
        return $this->switchedOn($cid, $branchId, 'reports.show_range_source');
    }

    /** A yes/no setting by explicit company id (reports are also made outside a signed-in request); the branch row wins, then the stock default. */
    private function switchedOn(string $cid, ?string $branchId, string $key): bool
    {
        $keys = ['reports.show_range_source', 'reports.show_unreviewed_note'];
        $rows = $this->switches[$cid.$branchId] ??= DB::table('settings')->where('company_id', $cid)->whereIn('key', $keys)
            ->where(fn ($q) => $q->whereNull('branch_id')->when($branchId, fn ($w) => $w->orWhere('branch_id', $branchId)))->orderByRaw('branch_id IS NULL DESC')->pluck('value', 'key')->all();

        return isset($rows[$key]) ? (bool) json_decode((string) $rows[$key], true) : (bool) ((config('lab.defaults') ?? [])[$key] ?? false);
    }

    private function refText(object $r): string
    {
        if ($r->ref_text !== null && $r->ref_text !== '') {
            return $r->ref_text;
        }

        $low = $r->ref_low !== null ? $this->trim($r->ref_low) : null;
        $high = $r->ref_high !== null ? $this->trim($r->ref_high) : null;

        return match (true) {
            $low !== null && $high !== null => "{$low} - {$high}",
            $high !== null => "< {$high}",
            $low !== null => "> {$low}",
            default => '',
        };
    }

    private function num(mixed $v, mixed $decimals): string
    {
        return $v === null ? '' : ($decimals !== null ? number_format((float) $v, (int) $decimals, '.', '') : $this->trim($v));
    }

    private function trim(mixed $v): string
    {
        $s = (string) $v;

        return str_contains($s, '.') ? rtrim(rtrim($s, '0'), '.') : $s;
    }

    /**
     * @param  list<array{uri: string, caption: ?string}>  $images
     * @return array<string, mixed>|null
     */
    private function narrativeSection(object $it, object $n, array $images, array $notes): ?array
    {
        $sections = is_string($n->sections) ? (json_decode($n->sections, true) ?: []) : [];
        $byKey = [];
        foreach ($sections as $s) {
            $byKey[$s['key'] ?? ''] = $s;
        }

        $modality = $n->modality ?? 'other';
        $isCulture = isset($byKey['sensitivity']) || isset($byKey['organisms']);

        if ($isCulture) {
            return $this->cultureSection($it, $n, $sections, $notes);
        }

        $histo = in_array($modality, ['histopathology', 'cytology'], true);
        $blocks = [];

        foreach ($sections as $s) {
            $value = $s['value'] ?? null; // a template's default text is a proposal, never a result: only a typed or confirmed value prints
            $type = $s['field_type'] ?? 'text';

            if (! empty($s['is_default'])) {
                continue; // unconfirmed default text is not a result and never prints
            }

            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            if ($type === 'table') {
                $tbl = $this->tableValue($value);

                if ($tbl !== null) {
                    $blocks[] = ['type' => 'table', 'title' => $s['title'] ?? '', 'head' => $tbl['head'], 'rows' => $tbl['rows']];
                }

                continue;
            }

            $text = is_array($value) ? implode(', ', array_map('strval', $value)) : $this->plain((string) $value);

            if ($type === 'measurement') {
                $blocks[] = ['type' => 'measure', 'title' => $s['title'] ?? '', 'text' => trim($text.' '.($s['unit'] ?? ''))];
            } else {
                $blocks[] = ['type' => 'text', 'title' => $s['title'] ?? '', 'text' => $text];
            }
        }

        $impression = $n->impression ? $this->plain($n->impression) : null;
        $recommendation = $n->recommendation ? $this->plain($n->recommendation) : null;

        if ($blocks === [] && ($impression === null || $impression === '') && ($recommendation === null || $recommendation === '') && $images === []) {
            return null;
        }

        return [
            'layout' => $histo ? 'histopath' : 'imaging', 'title' => mb_strtoupper($it->test_name), 'department' => $it->department, 'page_break_before' => $histo,
            'blocks' => $blocks, 'impression' => $impression === '' ? null : $impression, 'impression_label' => $histo ? 'Diagnosis' : 'Impression',
            'recommendation' => $recommendation === '' ? null : $recommendation, 'images' => $images, 'notes' => $notes,
        ];
    }

    /** @return array<string, mixed>|null */
    private function cultureSection(object $it, object $n, array $sections, array $notes): ?array
    {
        $facts = [];
        $organisms = [];
        $single = ['name' => null, 'colony_count' => null, 'sensitivity' => []];

        foreach ($sections as $s) {
            $key = $s['key'] ?? '';
            $value = $s['value'] ?? null;

            if (! empty($s['is_default'])) {
                continue; // unconfirmed default text never prints
            }

            if ($value === null || $value === '' || $value === []) {
                continue;
            }

            if ($key === 'organisms' && is_array($value)) {
                foreach ($value as $o) {
                    if (is_array($o) && ! empty($o['name'])) {
                        $organisms[] = ['name' => (string) $o['name'], 'colony_count' => $o['colony_count'] ?? null, 'sensitivity' => $this->sirRows($o['sensitivity'] ?? [])];
                    }
                }
            } elseif ($key === 'organism') {
                $single['name'] = $this->plain((string) $value);
            } elseif ($key === 'colony_count') {
                $single['colony_count'] = $this->plain((string) $value);
            } elseif ($key === 'sensitivity') {
                $single['sensitivity'] = $this->sirRows($value);
            } elseif (! is_array($value)) {
                $facts[] = ['label' => $s['title'] ?? $key, 'value' => $this->plain((string) $value)];
            }
        }

        if ($single['name'] !== null) {
            $organisms[] = $single;
        }

        $comment = $n->impression ? $this->plain($n->impression) : null;

        if ($facts === [] && $organisms === [] && ($comment === null || $comment === '')) {
            return null;
        }

        return [
            'layout' => 'culture', 'title' => mb_strtoupper($it->test_name), 'department' => $it->department, 'page_break_before' => false,
            'facts' => $facts, 'organisms' => $organisms, 'impression_label' => 'Comments', 'impression' => $comment === '' ? null : $comment, 'notes' => $notes,
        ];
    }

    /** @return list<array{0: string, 1: string, 2: string}> */
    private function sirRows(mixed $value): array
    {
        $rows = is_array($value) && isset($value['rows']) ? $value['rows'] : $value;
        $out = [];

        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && array_is_list($row) && isset($row[0])) {
                $out[] = [(string) $row[0], strtoupper((string) ($row[1] ?? '')), (string) ($row[2] ?? '')];
            } elseif (is_array($row) && isset($row['antibiotic'])) {
                $out[] = [(string) $row['antibiotic'], strtoupper((string) ($row['result'] ?? $row['sir'] ?? '')), (string) ($row['mic'] ?? '')];
            }
        }

        return $out;
    }

    /** @return array{head: list<string>, rows: list<list<string>>}|null */
    private function tableValue(mixed $value): ?array
    {
        if (is_array($value) && isset($value['rows'])) {
            return ['head' => array_map('strval', $value['columns'] ?? []), 'rows' => array_map(fn ($r) => array_map('strval', (array) $r), $value['rows'])];
        }

        if (is_array($value) && $value !== [] && is_array($value[0] ?? null)) {
            return ['head' => [], 'rows' => array_map(fn ($r) => array_map('strval', $r), $value)];
        }

        return null;
    }

    /** Rich text from the editor -> plain text with paragraph breaks (the PDF never renders user HTML). */
    private function plain(string $s): string
    {
        $s = preg_replace(['#</p>\s*#i', '#<br\s*/?>#i', '#</li>\s*#i'], "\n", $s) ?? $s;

        return trim(html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** @param  list<array<string, mixed>>  $sections */
    private function decorate(array $sections): array
    {
        // long narrative / culture reports start on a fresh page when they follow a table section
        foreach ($sections as $i => &$s) {
            if ($i > 0 && in_array($s['layout'], ['histopath', 'culture'], true)) {
                $s['page_break_before'] = true;
            }
        }

        return $sections;
    }

    private function ageText(CarbonImmutable $dob, CarbonImmutable $at): string
    {
        $d = $dob->diff($at);

        return match (true) {
            $d->y >= 2 => $d->y.' Years',
            $d->y === 1 => '1 Year'.($d->m > 0 ? ', '.$d->m.' Months' : ''),
            $d->m >= 1 => $d->m.' Months'.($d->d > 0 ? ', '.$d->d.' Days' : ''),
            default => max(0, $d->days).' Days',
        };
    }

    /** @param  list<string>  $values */
    private function in(array $values): string
    {
        return implode(',', array_fill(0, max(1, count($values)), '?'));
    }
}
