<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\Catalog\Test;
use App\Models\Order\Order;
use App\Models\Party\Patient;
use App\Models\User;
use App\Services\Reports\ReportLifecycleService;
use App\Services\Reports\Split\ReportGrouper;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

/**
 * A visit with three departments: Hematology (CBC: Hb, Platelets), Chemistry (LFT: ALT) and Radiology (Ultrasound abdomen, narrative).
 * Catalog rows are created once per company; every call to visit() adds a new order with approved (or pending) results.
 */
trait BuildsSplitFixtures
{
    /** @var array<string, array<string, mixed>> */
    private array $splitCatalog = [];

    protected function dept(array $lab, string $code, string $name, int $sort): string
    {
        $cid = $lab['company']->id;

        return $this->asSystem(fn () => DB::table('departments')->where('company_id', $cid)->where('code', $code)->value('id')
            ?? $this->ins('departments', ['company_id' => $cid, 'code' => $code, 'name' => $name, 'sort_order' => $sort]));
    }

    /** @return array<string, mixed> test ids, parameter ids */
    protected function splitCatalog(array $lab): array
    {
        $cid = $lab['company']->id;

        return $this->splitCatalog[$cid] ??= $this->asSystem(function () use ($lab, $cid) {
            $hem = $this->dept($lab, 'HEM', 'Hematology', 1);
            $chem = $this->dept($lab, 'CHEM', 'Chemistry', 2);
            $rad = $this->dept($lab, 'RAD', 'Radiology', 3);

            $tpl = $this->ins('narrative_templates', ['company_id' => $cid, 'department_id' => $rad, 'code' => 'US-ABD', 'name' => 'Ultrasound abdomen', 'modality' => 'ultrasound']);
            $cbc = Test::factory()->state(['company_id' => $cid, 'department_id' => $hem])->create(['name' => 'Complete Blood Count', 'code' => 'CBC', 'sort_order' => 1]);
            $lft = Test::factory()->state(['company_id' => $cid, 'department_id' => $chem])->create(['name' => 'Liver Function', 'code' => 'LFT', 'sort_order' => 1]);
            $us = Test::factory()->state(['company_id' => $cid, 'department_id' => $rad])->create(['name' => 'Ultrasound Abdomen', 'code' => 'USABD', 'sort_order' => 1, 'kind' => 'imaging', 'narrative_template_id' => $tpl]);

            $unit = fn (string $code) => DB::table('units')->where('company_id', $cid)->where('code', $code)->value('id') ?? $this->ins('units', ['company_id' => $cid, 'code' => $code, 'name' => $code]);
            $param = fn (Test $t, string $code, string $name, string $unitCode, int $sort) => $this->ins('test_parameters', [
                'company_id' => $cid, 'test_id' => $t->id, 'kind' => 'parameter', 'code' => $code, 'name' => $name, 'result_type' => 'numeric', 'decimals' => 1, 'sort_order' => $sort, 'unit_id' => $unit($unitCode),
            ]);

            return [
                'dept' => ['hem' => $hem, 'chem' => $chem, 'rad' => $rad], 'tests' => ['cbc' => $cbc->id, 'lft' => $lft->id, 'us' => $us->id], 'template' => $tpl,
                'params' => ['hb' => $param($cbc, 'HB', 'Hemoglobin (Hb)', 'g/dL', 1), 'plt' => $param($cbc, 'PLT', 'Platelet count', 'thou/cumm', 2), 'alt' => $param($lft, 'ALT', 'ALT (SGPT)', 'U/L', 1)],
            ];
        });
    }

    protected function patientFor(array $lab, array $attrs = []): Patient
    {
        return $this->asSystem(fn () => Patient::factory()->forBranch($lab['branch'])->create($attrs + ['name' => 'Ayesha Khan', 'sex' => 'female', 'dob' => '1990-05-17']));
    }

    protected function secondBranch(array $lab, string $code = 'EAST'): Branch
    {
        return $this->asSystem(fn () => Branch::factory()->state(['company_id' => $lab['company']->id])->create(['code' => $code, 'name' => $code.' Branch']));
    }

    /**
     * @param  array{branch?: Branch, ordered_at?: CarbonInterface, hb?: string, plt?: string, alt?: string, approver?: User, radiologist?: User, radiology?: string|null, chemistry?: string|null, haematology?: string|null, order_no?: string}  $o
     *                                                                                                                                                                                                                                                 radiology / chemistry / haematology: 'approved' (default) | 'pending' | null (not ordered)
     * @return array{order: Order, items: array<string, string>}
     */
    protected function visit(array $lab, Patient $patient, array $o = []): array
    {
        $cid = $lab['company']->id;
        $cat = $this->splitCatalog($lab);
        $branch = $o['branch'] ?? $lab['branch'];
        $approver = $o['approver'] ?? $lab['owner'];
        $rad = $o['radiologist'] ?? $approver;
        $at = $o['ordered_at'] ?? now()->subHour();

        return $this->asSystem(function () use ($cid, $cat, $branch, $approver, $rad, $at, $o, $patient) {
            $order = Order::factory()->forBranch($branch)->create(['patient_id' => $patient->id, 'order_no' => $o['order_no'] ?? 'ORD-26-'.str_pad((string) random_int(1, 999999), 6, '0', STR_PAD_LEFT), 'ordered_at' => $at]);
            $items = [];
            $approvedAt = (clone $at)->addMinutes(20);

            $line = function (string $key, string $state, int $price) use ($cid, $order, $cat, &$items) {
                return $items[$key] = $this->ins('order_items', ['company_id' => $cid, 'order_id' => $order->id, 'item_type' => 'test', 'test_id' => $cat['tests'][$key], 'list_price' => $price, 'status' => $state === 'approved' ? 'approved' : 'in_progress']);
            };

            $num = function (string $item, string $param, string $value, float $low, float $high, string $state, string $unit) use ($cid, $approver, $approvedAt, $at) {
                $flag = (float) $value < $low ? 'low' : ((float) $value > $high ? 'high' : 'normal');
                $this->ins('results', [
                    'company_id' => $cid, 'order_item_id' => $item, 'parameter_id' => $param, 'value_text' => $value, 'value_numeric' => $value, 'unit_snapshot' => $unit, 'flag' => $flag,
                    'ref_low' => $low, 'ref_high' => $high, 'status' => $state === 'approved' ? 'approved' : 'entered', 'entered_by' => $approver->id, 'entered_at' => (clone $at)->addMinutes(5),
                    'verified_by' => $state === 'approved' ? $approver->id : null, 'verified_at' => $state === 'approved' ? (clone $at)->addMinutes(10) : null,
                    'approved_by' => $state === 'approved' ? $approver->id : null, 'approved_at' => $state === 'approved' ? $approvedAt : null,
                ]);
            };

            if (! array_key_exists('haematology', $o) || $o['haematology'] !== null) {
                $s = $o['haematology'] ?? 'approved';
                $i = $line('cbc', $s, 500);
                $num($i, $cat['params']['hb'], $o['hb'] ?? '12.5', 12, 15, $s, 'g/dL');
                $num($i, $cat['params']['plt'], $o['plt'] ?? '250', 150, 410, $s, 'thou/cumm');
            }

            if (! array_key_exists('chemistry', $o) || $o['chemistry'] !== null) {
                $s = $o['chemistry'] ?? 'approved';
                $i = $line('lft', $s, 400);
                $num($i, $cat['params']['alt'], $o['alt'] ?? '30', 7, 56, $s, 'U/L');
            }

            if (! array_key_exists('radiology', $o) || $o['radiology'] !== null) {
                $s = $o['radiology'] ?? 'approved';
                $i = $line('us', $s, 1500);

                if ($s === 'approved') {
                    $this->ins('narrative_results', [
                        'company_id' => $cid, 'order_item_id' => $i, 'narrative_template_id' => $cat['template'], 'template_version' => 1,
                        'sections' => json_encode([['key' => 'findings', 'title' => 'Findings', 'field_type' => 'text', 'value' => 'Liver is normal in size and echotexture.']]),
                        'impression' => 'Normal ultrasound of the abdomen.', 'status' => 'approved',
                        'entered_by' => $rad->id, 'entered_at' => (clone $at)->addMinutes(5), 'verified_by' => $rad->id, 'verified_at' => (clone $at)->addMinutes(10), 'approved_by' => $rad->id, 'approved_at' => $approvedAt,
                    ]);
                }
            }

            return ['order' => $order, 'items' => $items];
        });
    }

    protected function setSplit(array $lab, ?string $mode, ?Branch $branch = null, ?string $departmentId = null): void
    {
        $this->asSystem(fn () => app(ReportGrouper::class)->put($lab['company']->id, $branch?->id, $departmentId, $mode));
    }

    protected function releasedPriorVisit(array $lab, Patient $patient, array $o): array
    {
        $x = $this->visit($lab, $patient, $o);
        $this->inLab($lab, fn () => app(ReportLifecycleService::class)->finalizeAll($x['order'], $lab['owner']), $o['branch'] ?? null);

        return $x;
    }
}
