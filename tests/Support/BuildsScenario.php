<?php

namespace Tests\Support;

use App\Models\Branch;
use App\Models\User;
use Database\Seeders\MultiBranchScenarioSeeder;
use Illuminate\Support\Facades\DB;

/** The 10-branch + outsider scenario (see MultiBranchScenarioSeeder) with the demo test catalogue added to both companies. */
trait BuildsScenario
{
    use BuildsLabFixtures, BuildsReportFixtures;

    /** @var array{main: array<string, mixed>, outsider: array<string, mixed>} */
    protected array $sc;

    protected function buildScenario(): void
    {
        config(['inertia.testing.ensure_pages_exist' => false]);
        $this->sc = (new MultiBranchScenarioSeeder)->build();

        foreach (['main', 'outsider'] as $k) {
            $this->sc[$k]['cat'] = $this->catalog(['company' => $this->sc[$k]['company']]);
        }
    }

    protected function scUser(string $company, string $role, ?int $branch = null): User
    {
        return $branch === null ? $this->sc[$company]['users'][$role] : $this->sc[$company]['users'][$role][$branch];
    }

    protected function scBranch(string $company, int $i): Branch
    {
        return $this->sc[$company]['branches'][$i];
    }

    /** A lab array (company + branch) the Builds* helpers understand. */
    protected function scLab(string $company, int $i): array
    {
        return ['company' => $this->sc[$company]['company'], 'branch' => $this->scBranch($company, $i), 'owner' => $this->sc[$company]['users']['owner']] + $this->sc[$company]['cat'];
    }

    protected function scPatient(string $company, int $branch, string $name): string
    {
        return $this->patient($this->scLab($company, $branch), ['name' => $name])->id;
    }

    /** Open shift + one paid order of $tests ('hb','glu',...) at branch $i by that branch's receptionist; returns ids. */
    protected function scOrder(string $company, int $i, string $patientId, array $tests = ['hb', 'glu'], bool $pay = true): array
    {
        $lab = $this->scLab($company, $i);
        $rec = $this->scUser($company, 'rec', $i);

        if (! DB::table('cashier_shifts')->where('user_id', $rec->id)->where('status', 'open')->exists()) {
            $this->as($rec)->postJson('/lab/shifts/open', ['opening_cash' => 0])->assertSuccessful();
        }

        $body = ['patient_id' => $patientId, 'collect_now' => true, 'items' => array_map(fn ($t) => ['type' => 'test', 'id' => $lab[$t]->id], $tests)];
        $price = ['hb' => 300, 'wbc' => 250, 'glu' => 200, 'lip' => 900];
        $r = $this->as($rec)->postJson('/lab/orders', $body + ($pay ? ['payments' => [['method' => 'cash', 'amount' => array_sum(array_map(fn ($t) => $price[$t], $tests))]]] : []));
        $r->assertCreated();
        $d = $r->json('data');

        return ['order' => $d['order']['id'], 'order_no' => $d['order']['order_no'], 'invoice' => $d['invoice']['id'], 'invoice_no' => $d['invoice']['invoice_no'],
            'samples' => array_column($d['samples'], 'id'), 'barcodes' => array_column($d['samples'], 'barcode')];
    }
}
