<?php

namespace App\Http\Controllers\Admin;

use App\Http\Requests\Analyzer\AcceptMapSuggestionsRequest;
use App\Http\Requests\Analyzer\CreateFromLibraryRequest;
use App\Models\Catalog\AnalyzerMachineModel;
use App\Models\Inventory\Instrument;
use App\Services\Analyzer\ConnectionTester;
use App\Services\Analyzer\MachineSeeder;
use App\Services\Analyzer\MachineSimulator;
use App\Services\Analyzer\MachineWizardService;
use App\Services\Analyzer\MapSuggester;
use App\Services\Analyzer\SetupCard;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Spatie\QueryBuilder\AllowedFilter;
use Spatie\QueryBuilder\QueryBuilder;

/** "Add machine" wizard API: searchable library, create from a model, setup card, connection check, dry-run simulator, map suggestions. Thin: the rules live in the services. */
class MachineLibraryController extends AdminController
{
    /** The wizard screen (Inertia page); the data comes from the JSON endpoints below. */
    public function wizard(): Response
    {
        return Inertia::render('Admin/Instruments/AddMachine');
    }

    public function index(Request $request, MachineSeeder $seeder): JsonResponse
    {
        Gate::authorize('viewAny', Instrument::class);
        $seeder->ensureSeeded();

        $page = QueryBuilder::for(AnalyzerMachineModel::query())
            ->allowedFilters(
                AllowedFilter::callback('search', function ($q, $v) {
                    foreach (preg_split('/\s+/', trim((string) (is_array($v) ? implode(' ', $v) : $v))) ?: [] as $w) {
                        $like = '%'.addcslashes(mb_strtolower($w), '%_\\').'%';
                        $q->whereRaw("lower(vendor || ' ' || model || ' ' || aliases) like ?", [$like]);
                    }
                }),
                AllowedFilter::exact('category'), AllowedFilter::exact('vendor'), AllowedFilter::exact('interface_type'), AllowedFilter::exact('transport'), AllowedFilter::exact('direction'),
            )
            ->allowedSorts('vendor', 'model', 'category', 'popularity')->defaultSorts('-popularity', 'vendor', 'model')
            ->paginate($this->perPage($request, 30))->withQueryString();

        $page->through(fn (AnalyzerMachineModel $m) => $this->row($m));

        return response()->json($page);
    }

    public function facets(MachineSeeder $seeder): JsonResponse
    {
        Gate::authorize('viewAny', Instrument::class);
        $seeder->ensureSeeded();

        return response()->json(['data' => [
            'categories' => DB::table('analyzer_machine_models')->selectRaw('category, count(*) as n')->groupBy('category')->orderBy('category')->pluck('n', 'category'),
            'vendors' => DB::table('analyzer_machine_models')->select('vendor')->distinct()->orderBy('vendor')->pluck('vendor'),
        ]]);
    }

    public function show(Request $request, string $machine, SetupCard $card): JsonResponse
    {
        Gate::authorize('viewAny', Instrument::class);
        $m = AnalyzerMachineModel::query()->findOrFail($machine);

        return response()->json(['data' => $this->row($m) + ['code_map' => collect($m->code_map)->map(fn ($r) => ['code' => $r[0], 'parameter_code' => $r[1], 'multiplier' => $r[3], 'label' => $r[4]])->values(), 'images' => $m->images,
            'notes' => $m->notes, 'units_note' => $m->units_note, 'links' => $m->links, 'setup' => $card->build($m, null, $request->getHost())]]);
    }

    public function store(CreateFromLibraryRequest $request, string $machine, MachineWizardService $wizard, SetupCard $card): JsonResponse
    {
        $m = AnalyzerMachineModel::query()->findOrFail($machine);
        try {
            $r = app(CurrentTenant::class)->runAs($this->companyId(), $request->validated('branch_id'), fn () => $wizard->create($m, $request->validated(), $this->companyId()));
        } catch (UniqueConstraintViolationException $e) {
            $this->uniqueViolation($e, str_contains($e->getMessage(), 'instruments_tcp_port_uq') ? 'tcp_port' : 'code');
        }
        $i = $r['instrument'];

        return $this->ok('Machine added in "manual only" mode: check it, then switch it on.', [
            'id' => $i->id, 'code' => $i->code, 'tcp_port' => $i->tcp_port, 'mapped' => $r['applied']['mapped'], 'missing' => $r['applied']['missing'], 'units' => $r['units'], 'profile_id' => $r['profile']->id, 'setup' => $card->build($m, $i, $request->getHost()),
        ], 201);
    }

    public function setup(Request $request, string $instrument, SetupCard $card): JsonResponse
    {
        $i = $this->instrument($instrument, 'viewAny');
        $m = $this->modelOf($i);

        return response()->json(['data' => $m ? $card->build($m, $i, $request->getHost()) : null]);
    }

    public function testConnection(string $instrument, ConnectionTester $tester): JsonResponse
    {
        return response()->json(['data' => $tester->run($this->instrument($instrument, 'update'))]);
    }

    public function simulate(Request $request, string $instrument, MachineSimulator $sim): JsonResponse
    {
        $i = $this->instrument($instrument, 'update');

        return response()->json(['data' => $sim->run($i, $request->boolean('with_unknown_code'))]);
    }

    public function suggestions(string $instrument, MapSuggester $suggester): JsonResponse
    {
        return response()->json(['data' => $suggester->suggest($this->instrument($instrument, 'viewAny'))]);
    }

    public function acceptSuggestions(AcceptMapSuggestionsRequest $request, string $instrument, MapSuggester $suggester): JsonResponse
    {
        $i = $this->instrument($instrument, 'update');

        return $this->ok('Codes mapped.', $suggester->accept($i, $request->validated('choices')));
    }

    private function instrument(string $id, string $ability): Instrument
    {
        $i = Instrument::allBranches()->whereIn('branch_id', app(CurrentTenant::class)->accessibleBranchIds())->findOrFail($id);
        $ability === 'viewAny' ? Gate::authorize('viewAny', Instrument::class) : Gate::authorize($ability, $i);

        return $i;
    }

    private function modelOf(Instrument $i): ?AnalyzerMachineModel
    {
        $code = $i->profile_id ? DB::table('analyzer_profiles')->forCompany()->where('id', $i->profile_id)->value('code') : null;
        if ($code === null || ! str_starts_with((string) $code, 'LIB-')) {
            return null;
        }
        $suffix = substr((string) $code, -8);

        return AnalyzerMachineModel::query()->where('vendor', $i->manufacturer)->where('model', $i->model)->get()->first(fn ($m) => substr(hash('crc32b', $m->key), 0, 8) === $suffix);
    }

    /** @return array<string, mixed> */
    private function row(AnalyzerMachineModel $m): array
    {
        return ['id' => $m->id, 'key' => $m->key, 'vendor' => $m->vendor, 'model' => $m->model, 'category' => $m->category, 'family' => $m->family, 'interface_type' => $m->interface_type, 'transport' => $m->transport,
            'direction' => $m->direction, 'baud' => $m->baud, 'serial_format' => $m->serial_format, 'code_style' => $m->code_style, 'image_support' => $m->image_support, 'has_results' => $m->has_results,
            'codes' => count($m->code_map), 'popularity' => $m->popularity, 'verify_note' => $m->verify_note];
    }
}
