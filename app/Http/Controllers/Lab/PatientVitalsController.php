<?php

namespace App\Http\Controllers\Lab;

use App\Http\Controllers\Controller;
use App\Models\Party\Patient;
use App\Services\Lab\LabAudit;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Height and weight measured at the counter or by a nurse. Only used by the optional plain-language report page (BMI / BMR), which prints them
 * only when a recent row exists. Rows are append-only history; nothing is estimated.
 */
class PatientVitalsController extends Controller
{
    public function index(Patient $patient): JsonResponse
    {
        $rows = DB::table('patient_vitals')->where('company_id', $patient->company_id)->where('patient_id', $patient->getKey())->orderByDesc('measured_at')->limit(10)
            ->get(['id', 'height_cm', 'weight_kg', 'measured_at'])->map(fn ($r) => [
                'id' => $r->id, 'height_cm' => $r->height_cm === null ? null : (float) $r->height_cm, 'weight_kg' => $r->weight_kg === null ? null : (float) $r->weight_kg,
                'measured_at' => CarbonImmutable::parse($r->measured_at)->toIso8601String(),
            ])->all();

        return response()->json(['data' => $rows]);
    }

    public function store(Request $request, Patient $patient, LabAudit $audit): JsonResponse
    {
        $d = $request->validate([
            'height_cm' => ['nullable', 'numeric', 'between:30,250', 'required_without:weight_kg'],
            'weight_kg' => ['nullable', 'numeric', 'between:1,400', 'required_without:height_cm'],
        ]);

        $id = (string) Str::uuid7();
        DB::table('patient_vitals')->insert([
            'id' => $id, 'company_id' => $patient->company_id, 'patient_id' => $patient->getKey(), 'height_cm' => $d['height_cm'] ?? null, 'weight_kg' => $d['weight_kg'] ?? null,
            'measured_at' => now(), 'recorded_by' => $request->user()->getKey(), 'created_at' => now(),
        ]);
        $audit->custom((string) $patient->company_id, $patient->registered_branch_id ? (string) $patient->registered_branch_id : null, 'vitals_recorded', 'patient', (string) $patient->getKey(), null, ['height_cm' => $d['height_cm'] ?? null, 'weight_kg' => $d['weight_kg'] ?? null]);

        return response()->json(['data' => ['id' => $id]], 201);
    }
}
