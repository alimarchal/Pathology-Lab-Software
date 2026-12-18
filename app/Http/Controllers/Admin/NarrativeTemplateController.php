<?php

namespace App\Http\Controllers\Admin;

use App\Models\Catalog\NarrativeTemplate;
use App\Models\Catalog\NarrativeTemplateSection;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** Narrative / imaging report templates: ordered sections with default "normal" text and field types. */
class NarrativeTemplateController extends AdminController
{
    private const MODALITIES = 'ultrasound,xray,ecg,echo,doppler,ct,mri,histopathology,cytology,other';

    public function index(Request $request): JsonResponse
    {
        $page = QueryBuilder::for(NarrativeTemplate::query()->with('department:id,name')->withCount('sections'))
            ->allowedFilters(AllowedFilter::partial('name'), AllowedFilter::partial('code'), AllowedFilter::exact('modality'), AllowedFilter::exact('department_id'), AllowedFilter::exact('is_active'))
            ->allowedSorts('name', 'code', 'modality', 'sort_order')->defaultSort('sort_order')
            ->paginate($this->perPage($request))->withQueryString();

        $page->through(fn (NarrativeTemplate $t) => $this->row($t) + ['sections_count' => $t->sections_count]);

        return response()->json($page);
    }

    public function show(string $template): JsonResponse
    {
        $t = NarrativeTemplate::query()->with('department:id,name')->findOrFail($template);
        $sections = NarrativeTemplateSection::query()->where('template_id', $t->id)->orderBy('sort_order')->get();

        return response()->json(['data' => $this->row($t) + ['description' => $t->description, 'impression_default' => $t->impression_default, 'language' => $t->language,
            'sections' => $sections->map(fn ($s) => [
                'id' => $s->id, 'key' => $s->key, 'title' => $s->title, 'default_text' => $s->default_text, 'field_type' => $s->field_type, 'unit' => $s->unit,
                'options' => $s->options, 'normal_low' => $s->normal_low === null ? null : (string) $s->normal_low, 'normal_high' => $s->normal_high === null ? null : (string) $s->normal_high, 'required' => $s->required,
            ])->values()]]);
    }

    public function store(Request $request): JsonResponse
    {
        $d = $request->validate($this->rules(null));
        $this->assertNoRequiredDefaults($d);

        try {
            $t = DB::transaction(function () use ($d) {
                $t = NarrativeTemplate::query()->create(collect($d)->except('sections')->all());
                $this->syncSections($t, $d['sections'] ?? []);

                return $t;
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e);
        }

        return $this->ok('Template created.', ['id' => $t->id], 201);
    }

    public function update(Request $request, string $template): JsonResponse
    {
        $t = NarrativeTemplate::query()->findOrFail($template);
        $d = $request->validate($this->rules($t));
        $this->assertNoRequiredDefaults($d);

        try {
            DB::transaction(function () use ($t, $d) {
                $t->fill(collect($d)->except('sections')->all());
                if ($t->isDirty()) {
                    $t->version++;
                }
                $t->save();
                if (array_key_exists('sections', $d)) {
                    $this->syncSections($t, $d['sections']);
                }
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e);
        }

        return $this->ok('Template saved.', ['id' => $t->id, 'version' => $t->version]);
    }

    public function destroy(string $template): JsonResponse
    {
        $t = NarrativeTemplate::query()->findOrFail($template);

        if (DB::table('tests')->forCompany()->where('narrative_template_id', $t->id)->whereNull('deleted_at')->exists()) {
            return response()->json(['message' => 'Tests use this template. Deactivate it instead of deleting.', 'reason' => 'in_use'], 409);
        }

        $t->delete();

        return $this->ok('Template deleted.');
    }

    /** Sections are replaced in order; rows already used by saved reports are kept by key (never orphaning narrative results). */
    private function syncSections(NarrativeTemplate $t, array $sections): void
    {
        $existing = NarrativeTemplateSection::query()->where('template_id', $t->id)->get()->keyBy('key');
        $keep = [];

        foreach (array_values($sections) as $i => $s) {
            $attrs = [
                'title' => $s['title'], 'default_text' => $s['default_text'] ?? null, 'field_type' => $s['field_type'],
                'unit' => in_array($s['field_type'], ['measurement', 'table'], true) ? ($s['unit'] ?? null) : null,
                'options' => $s['field_type'] === 'select' ? array_values($s['options'] ?? []) : null,
                'normal_low' => $s['normal_low'] ?? null, 'normal_high' => $s['normal_high'] ?? null, 'required' => (bool) ($s['required'] ?? false), 'sort_order' => $i + 1,
            ];

            if ($attrs['field_type'] === 'select' && empty($attrs['options'])) {
                throw ValidationException::withMessages(["sections.{$i}.options" => ['A select field needs at least one option.']]);
            }

            $row = $existing->get($s['key']);
            $row ? $row->fill($attrs)->save() : NarrativeTemplateSection::query()->create($attrs + ['template_id' => $t->id, 'key' => $s['key']]);
            $keep[] = $s['key'];
        }

        foreach ($existing as $key => $row) {
            if (! in_array($key, $keep, true)) {
                $row->delete();
            }
        }
    }

    /** Clinical rule: a required field must be chosen / written by the reporter, so it never carries default text. */
    private function assertNoRequiredDefaults(array $d): void
    {
        foreach ($d['sections'] ?? [] as $i => $s) {
            if (! empty($s['required']) && trim((string) ($s['default_text'] ?? '')) !== '') {
                throw ValidationException::withMessages(["sections.{$i}.default_text" => 'A required section cannot have default text: the reporter must enter or choose it.']);
            }
        }
    }

    /** @return array<string, mixed> */
    private function rules(?NarrativeTemplate $t): array
    {
        $req = $t ? 'sometimes' : 'required';

        return [
            'department_id' => ['nullable', 'uuid', Rule::exists('departments', 'id')->where('company_id', $this->companyId())->whereNull('deleted_at')],
            'code' => [$req, 'string', 'max:30', 'regex:/^[A-Za-z0-9_.\/-]+$/'], 'name' => [$req, 'string', 'max:200'], 'modality' => [$req, 'in:'.self::MODALITIES],
            'description' => ['nullable', 'string', 'max:1000'], 'impression_default' => ['nullable', 'string', 'max:2000'], 'language' => ['sometimes', 'in:en,ur,en_ur'],
            'sort_order' => ['sometimes', 'integer', 'between:0,10000'], 'is_active' => ['sometimes', 'boolean'],
            'sections' => ['sometimes', 'array', 'max:80'], 'sections.*.key' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9_]+$/', 'distinct'],
            'sections.*.title' => ['required', 'string', 'max:150'], 'sections.*.default_text' => ['nullable', 'string', 'max:4000'],
            'sections.*.field_type' => ['required', 'in:text,rich_text,measurement,select,table'], 'sections.*.unit' => ['nullable', 'string', 'max:20'],
            'sections.*.options' => ['nullable', 'array', 'max:40'], 'sections.*.options.*' => ['string', 'max:120'],
            'sections.*.normal_low' => ['nullable', 'numeric'], 'sections.*.normal_high' => ['nullable', 'numeric', 'gte:sections.*.normal_low'], 'sections.*.required' => ['sometimes', 'boolean'],
        ];
    }

    /** @return array<string, mixed> */
    private function row(NarrativeTemplate $t): array
    {
        return ['id' => $t->id, 'code' => $t->code, 'name' => $t->name, 'modality' => $t->modality, 'department_id' => $t->department_id, 'department' => $t->department?->name, 'sort_order' => $t->sort_order, 'version' => $t->version, 'is_active' => $t->is_active];
    }
}
