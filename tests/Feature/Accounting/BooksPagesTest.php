<?php

namespace Tests\Feature\Accounting;

use App\Support\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\BuildsAccountingWorld;
use Tests\Support\BuildsLabFixtures;
use Tests\TestCase;

/** The /books Inertia pages: who may open them, what the menu shows, and that no page URL clashes with the /accounting JSON API. */
class BooksPagesTest extends TestCase
{
    use BuildsAccountingWorld, BuildsLabFixtures, RefreshDatabase;

    private array $lab;

    protected function setUp(): void
    {
        parent::setUp();
        $this->lab = $this->bootAccounting();
        config(['inertia.testing.ensure_pages_exist' => true]);
    }

    /** Same as as(), but asks for the Inertia (page) response instead of JSON. */
    private function pageAs(object $user): static
    {
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        app(CurrentTenant::class)->setBranchId(null);

        return $this->actingAs($user);
    }

    /** @return list<array{string, string}> */
    public static function pages(): array
    {
        return [
            ['/books', 'Books/Overview'], ['/books/accounts', 'Books/Accounts'], ['/books/journal', 'Books/Journal'], ['/books/journal/new', 'Books/JournalEdit'],
            ['/books/ledger', 'Books/Ledger'], ['/books/periods', 'Books/Periods'], ['/books/periods/integrity', 'Books/Integrity'], ['/books/reports', 'Books/Reports'],
            ['/books/reports/trial-balance', 'Books/Report'], ['/books/reports/income-statement', 'Books/Report'], ['/books/reports/balance-sheet', 'Books/Report'],
            ['/books/reports/cash-flow', 'Books/Report'], ['/books/reports/equity-changes', 'Books/Report'], ['/books/reports/ageing-receivables', 'Books/Report'],
            ['/books/reports/ageing-payables', 'Books/Report'], ['/books/reports/branch-pnl', 'Books/Report'], ['/books/reports/department-pnl', 'Books/Report'],
            ['/books/banks', 'Books/Banks'], ['/books/banks/payments', 'Books/Payments'],
        ];
    }

    #[DataProvider('pages')]
    public function test_the_accountant_opens_every_screen_with_the_permission_flags(string $url, string $component): void
    {
        $this->pageAs($this->lab['accountant'])->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p->component($component)->where('can.view', true)->where('can.journal_post', true)->where('can.ledger_verify', true));
    }

    public function test_detail_pages_carry_the_entry_id_and_the_json_api_is_untouched(): void
    {
        $a = $this->as($this->lab['accountant']);
        $id = $a->postJson('/accounting/journal-entries', ['branch_id' => $this->lab['branch']->id, 'entry_date' => now()->toDateString(), 'description' => 'Capital', 'lines' => [
            ['account_id' => $this->role($this->lab, 'cash', $this->lab['branch']->id), 'debit' => 100], ['account_id' => $this->role($this->lab, 'capital'), 'credit' => 100],
        ]])->assertCreated()->json('data.id');

        $this->pageAs($this->lab['accountant'])->get("/books/journal/{$id}")->assertOk()->assertInertia(fn (Assert $p) => $p->component('Books/JournalShow')->where('entryId', $id));
        $this->pageAs($this->lab['accountant'])->get("/books/journal/{$id}/edit")->assertOk()->assertInertia(fn (Assert $p) => $p->component('Books/JournalEdit')->where('entryId', $id));
        $this->pageAs($this->lab['accountant'])->get('/books/journal/new')->assertOk()->assertInertia(fn (Assert $p) => $p->where('entryId', null));

        // the API of the same module still answers JSON on its own prefix
        $a->getJson('/accounting')->assertOk()->assertJsonPath('enabled', true);
        $a->getJson("/accounting/journal-entries/{$id}")->assertOk()->assertJsonPath('data.id', $id);
    }

    public function test_unknown_or_non_page_reports_are_404(): void
    {
        $a = $this->as($this->lab['accountant']);
        $a->get('/books/reports/nonsense')->assertNotFound();
        $a->get('/books/reports/general-ledger')->assertNotFound();   // the ledger has its own screen
        $a->get('/books/journal/not-a-uuid')->assertNotFound();
    }

    public function test_staff_without_accounting_permissions_cannot_open_the_books(): void
    {
        foreach (['reception', 'tech', 'path', 'store'] as $who) {
            $this->pageAs($this->lab[$who])->get('/books')->assertForbidden();
        }
        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->withHeaders(['Accept' => 'text/html'])->get('/books')->assertRedirect('/login');
    }

    public function test_a_branch_manager_reads_the_books_but_cannot_enter_or_verify(): void
    {
        $m = $this->pageAs($this->lab['manager']);
        $m->get('/books')->assertOk()->assertInertia(fn (Assert $p) => $p->where('can.view', true)->where('can.reports', true)->where('can.journal_create', false)->where('can.periods_manage', false));
        $m->get('/books/reports/trial-balance')->assertOk();
        $m->get('/books/journal/new')->assertForbidden();
        $m->get('/books/periods/integrity')->assertForbidden();
    }

    /** The journal form and the test list have a department dropdown: whoever works there reads the names, without the right to the department master. */
    public function test_department_names_are_read_by_those_whose_screens_need_them_and_nothing_more(): void
    {
        $this->pageAs($this->lab['accountant'])->getJson('/admin/api/lookups/departments')->assertOk();
        $this->pageAs($this->lab['accountant'])->getJson('/admin/api/lookups/containers')->assertForbidden();
        $this->pageAs($this->lab['reception'])->getJson('/admin/api/lookups/departments')->assertOk();
        $this->pageAs($this->lab['reception'])->getJson('/admin/api/lookups/containers')->assertForbidden();
        $this->pageAs($this->lab['reception'])->getJson('/admin/api/masters/departments')->assertForbidden();
    }

    public function test_the_menu_has_one_books_entry_without_duplicates_and_only_for_those_who_may(): void
    {
        $this->pageAs($this->lab['accountant'])->get('/dashboard')->assertInertia(function (Assert $p) {
            $p->where('nav.items', function ($items) {
                $items = collect($items);
                $acc = $items->filter(fn ($i) => str_starts_with((string) parse_url($i['href'], PHP_URL_PATH), '/books'));
                $this->assertSame(['accounting'], $acc->pluck('key')->values()->all(), 'one Books entry; its sections are links inside the page');
                $this->assertSame(['money'], $acc->pluck('group')->values()->all());
                $this->assertSame($items->pluck('key')->unique()->count(), $items->count(), 'no duplicate menu keys');
                $this->assertSame($items->pluck('href')->unique()->count(), $items->count(), 'no duplicate menu targets');

                return true;
            });
        });

        $this->pageAs($this->lab['reception'])->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('nav.items', fn ($items) => collect($items)->where('key', 'accounting')->isEmpty()));

        $this->pageAs($this->lab['manager'])->get('/dashboard')->assertInertia(fn (Assert $p) => $p->where('nav.items', fn ($items) => collect($items)->where('key', 'accounting')->count() === 1));
    }

    public function test_the_payment_list_names_the_party(): void
    {
        $cid = $this->lab['company']->id;
        $supplier = $this->asSystem(fn () => $this->ins('suppliers', ['company_id' => $cid, 'code' => 'SUP1', 'name' => 'Al-Shifa Reagents']));
        $a = $this->as($this->lab['accountant']);
        $a->postJson('/accounting/party-payments', ['branch_id' => $this->lab['branch']->id, 'party_type' => 'supplier', 'entity_id' => $supplier, 'direction' => 'pay', 'method' => 'cash', 'amount' => 500, 'paid_on' => now()->toDateString()])->assertStatus(201);

        $row = $a->getJson('/accounting/party-payments')->assertOk()->json('data.0');
        $this->assertSame('Al-Shifa Reagents', $row['party']['name']);
        $this->assertSame('supplier', $row['party']['type']);
        $this->assertSame(1, DB::table('accounting_party_payments')->count());
    }
}
