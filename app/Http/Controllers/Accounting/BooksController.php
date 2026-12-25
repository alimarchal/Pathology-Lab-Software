<?php

namespace App\Http\Controllers\Accounting;

use App\Http\Controllers\Controller;
use App\Models\Accounting\AccountingPeriod;
use App\Services\Accounting\Reports\ReportCatalog;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Inertia pages of the accounting UI (addendum 23). Pages live under /books so they never clash with the JSON API under /accounting.
 * Props stay tiny (permission flags, an id); every screen fetches its data from the /accounting JSON API, which stays the one place
 * that enforces permissions and branch scope.
 */
class BooksController extends Controller
{
    /** @var list<string> */
    private const FLAGS = ['view', 'reports', 'journal_create', 'journal_post', 'journal_reverse', 'chart_manage', 'periods_manage', 'banks_manage', 'payments_create', 'payments_void', 'ledger_verify'];

    private function page(Request $request, string $component, array $props = []): Response
    {
        $user = $request->user();

        return Inertia::render($component, $props + [
            'can' => collect(self::FLAGS)->mapWithKeys(fn (string $a) => [$a => $user->can("accounting.{$a}")])
                ->merge(['periods_manage' => $user->can('manage', AccountingPeriod::class), 'periods_request' => $user->can('request', AccountingPeriod::class)])->all(),
        ]);
    }

    public function overview(Request $request): Response
    {
        return $this->page($request, 'Books/Overview');
    }

    public function accounts(Request $request): Response
    {
        return $this->page($request, 'Books/Accounts');
    }

    public function journal(Request $request): Response
    {
        return $this->page($request, 'Books/Journal');
    }

    public function journalNew(Request $request): Response
    {
        return $this->page($request, 'Books/JournalEdit', ['entryId' => null]);
    }

    public function journalEdit(Request $request, string $entry): Response
    {
        return $this->page($request, 'Books/JournalEdit', ['entryId' => $entry]);
    }

    public function journalShow(Request $request, string $entry): Response
    {
        return $this->page($request, 'Books/JournalShow', ['entryId' => $entry]);
    }

    public function ledger(Request $request): Response
    {
        return $this->page($request, 'Books/Ledger');
    }

    public function periods(Request $request): Response
    {
        return $this->page($request, 'Books/Periods');
    }

    public function reports(Request $request): Response
    {
        return $this->page($request, 'Books/Reports', ['reports' => collect(ReportCatalog::REPORTS)->keys()->values()->all()]);
    }

    public function report(Request $request, string $report): Response
    {
        abort_unless(isset(ReportCatalog::REPORTS[$report]) && ! in_array($report, ['general-ledger', 'account-statement'], true), 404);

        return $this->page($request, 'Books/Report', ['report' => $report]);
    }

    public function banks(Request $request): Response
    {
        return $this->page($request, 'Books/Banks');
    }

    public function payments(Request $request): Response
    {
        return $this->page($request, 'Books/Payments');
    }

    public function integrity(Request $request): Response
    {
        return $this->page($request, 'Books/Integrity');
    }
}
