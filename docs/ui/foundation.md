# UI foundation (for page-building agents)

Stack: Inertia 3 + React 19 + TS strict + Tailwind 4. Visual QA page: `/ui-kit` (local env only, `routes/ui.php`). Check script: `tests/e2e/foundation.mjs`.

## Layout of `resources/js`
- `layouts/AppLayout.tsx` - shell. Use `<AppLayout title="Orders" actions={...} wide>`. Sidebar comes from server `nav.items` only; branch switcher (POST /branch/switch), user menu, bell, Ctrl+K palette, flash toasts.
- `components/ui` - Button, Card, Field/Input/Select/Textarea/Checkbox/Switch, Badge, Table (small static), Sheet (`right|start|center|bottom|responsive-bottom`), Popover/MenuItem, Toast, Tabs, EmptyState, Skeleton.
- `components/shell` - Sidebar, BranchSwitcher, UserMenu, NotificationBell, FlashBridge (`useFlash()` for one-time secrets), ErrorView, ErrorBoundary, AppProviders (`withApp`: toasts, confirm, 419 dialog, httpException -> error view).
- `components/datalist` - DataList kit. `components/form` - form kit. `components/print` - print kit.
- `lib`: `http.ts` (`api.get/post...`, `HttpError` with `errors`/`reason`, 419/401 -> session dialog), `permissions.tsx` (`usePermission()`, `<Can perm|any>`), `i18n` (`t()`, `useI18n()`, `en.ts` + `ur.ts`), `format.ts`, `notifications.ts`, `realtime.ts`, `nav.ts`.
- `pages/Errors/Error.tsx` (403/404/419/500/503), `pages/UiKit.tsx`.

## Permissions
`const { can } = usePermission(); can('orders.create')` or `<Can perm="orders.create">...</Can>`. UI hides; server still enforces - handle 403 (`HttpError.status`).

## DataList recipe (Inertia page, Spatie endpoint)
```tsx
const list = useInertiaList({ only: ['orders'], defaults: { sort: '-ordered_at' } });
<AppLayout title="Orders" wide>
  <DataList<Order> id="orders" title="Orders" list={list} rows={orders.data} meta={orders}
    rowKey={(o) => o.id} rowHref={(o) => `/lab/orders/${o.id}`} searchKey="patient_name"
    filters={[{ key:'status', type:'select', label:'Status', options }, { key:'date', type:'dateRange', label:'Ordered', fromKey:'from', toKey:'to' },
              { key:'patient_id', type:'async', label:'Patient', loader: patientLoader }, ...]}
    columns={[{ key:'order_no', header:'Order', sortKey:'order_no', required:true, cell:(o)=>o.order_no }, ...]} />
```
- Filter types: text, select, multiselect (`a,b`), dateRange (`fromKey`/`toKey`), numberRange (`minKey`/`maxKey`), boolean (`1`), async (id). Keys must be in the endpoint's Spatie allow-list (unknown -> 400).
- Column: `sortKey`, `align:'end'`, `show:'always|lg|xl'` (tablet drops lg/xl), `defaultHidden`, `required`, `card:'title|subtitle|badge|meta|hidden'`, `value()` = plain text for print/PDF.
- JSON endpoints / embedded lists: `useFetchList<T>('/lab/patients', { dataKey?, fetcher? })` returns the same controller plus `rows/meta/error`.
- Filters panel is hidden by default (button with count badge), chips + Clear all, bottom sheet on phones, saved views (localStorage; `serverViewStore()` hook when an endpoint exists), column chooser, density, sticky header, arrow/Home/End/Enter keys.

## Print
`DataList` includes `PrintButton` (orientation, browser A4 print via `usePrint`, "PDF (exact A4)" via `useServerPdf` -> POST /print/table, needs `reports.print`). Browser print uses a print-only table (repeating header, no row splitting, filter summary, "Page X of Y" via `@page` margin box, 12 mm margins). Other pages: `<PrintButton title />` + `<PrintHeader />`, mark chrome `.no-print`.

## Forms
`useApiForm()` (JSON, 422 -> `errors`, business `reason`), Inertia `useForm` works with the same `<Input error>`. Components: `AsyncSelect` (+ `patientLoader`, `endpointLoader`), `MoneyInput` (emits "1250.50"), `PhoneInput`, `DateField/TimeField/DateTimeField`, `FormSection`, `Form`, `FormAlert`, `PatientQuickCreateSheet`, `useConfirm()` (`{reason:{required:true}}`), `useToast().promise()` for optimistic toasts.

## Notifications
Bell polls `/lab/notifications/unread-count` every ~25 s (paused when tab hidden); list/mark-read via `/lab/notifications[/read]`; deep links via `registerNotificationLink(event, fn)`. If `realtime:true` and `window.Echo` exists, `lib/realtime.ts` subscribes (Echo not bundled).

## i18n / RTL
English default, Urdu via account menu (`localStorage.locale`, sets `lang`/`dir`). Add keys to `lib/i18n/en.ts` and `ur.ts` (tsc enforces). Use logical Tailwind classes (`ms-/me-/ps-/pe-/start-/end-/text-start`), `rtl:` for icons, `.ltr-iso` for MRNs/numbers.

## Backend needs (not done, no backend edits allowed)
1. Server-rendered error pages: in `bootstrap/app.php` `withExceptions`, render `Inertia::render('Errors/Error', ['status'=>$code])` for 403/404/419/500/503 on non-JSON web requests (client fallback exists).
2. Search endpoints for referrers and tests (`/lab/referrers/search`, `/lab/tests/search`, shape `{data:[{id,name}]}`) for async filters.
3. Optional saved-views endpoint (`GET/POST/DELETE /ui/views`) - see `serverViewStore`.
4. Real account pages (`/account/password`, `/account/two-factor` Inertia components) - user menu links already point there.

## Households and repeat-test awareness (addendum 26)
- `components/counter/PatientFinder.tsx`: the counter patient search (combobox + one `listbox` of option cards per household). Phone, MRN or name; the whole family shows as cards (relation, age/sex, MRN, last visit, balance). `PatientCardBody` is the shared card body. Keyboard: type, ArrowDown into the cards, arrows move, Enter picks, Escape back to the box. Reuse it (with `onSelect`, `onAddFamily`, `onNewPatient`) for any new "pick a patient" screen, e.g. the appointment drawer.
- `components/counter/FamilyMemberSheet.tsx`: "Add family member" (name, sex, age, relation, guardian); the phone, address and city come from the household on the server.
- `components/counter/RepeatBadge.tsx`: `useRepeatCheck(patientId, basket)` (ONE request for all lines), `RepeatBadge` (red / amber / grey line under a basket row), `PreviousResultSheet` (one click). Contract: `docs/api/lab-contracts.md`, "Households and repeat-test awareness". It warns, it never blocks.
- Patient page: tabs Overview / Family (`?tab=family`), plus a "Recent tests" card. Test editor: "Repeat warning (days)".
- Strings: `lib/i18n/household.ts` (`hh.*`, English + Urdu). Gate: `tests/e2e/household.mjs`, screenshots in `docs/screenshots/household/`.

## Information architecture (addendum 23)
- **Sidebar** = server `nav.items` (`app/Support/Access/NavBuilder.php`): Front desk, Laboratory, Finance, Accounting, Store, Insights, Settings. At most 7 entries per group; an entry exists only when the user holds its permission; Dashboard lives in Insights. Worklist and Results are ONE entry (the worklist opens the result sheet). `Shifts and day close` falls back to `Day close` for people who only hold `shifts.view_all`.
- **Settings** is one hub page of cards (`app/Support/Access/SettingsHub.php`, used by `GET /settings`, the sidebar rule and `nav.hub`). Catalog read access alone never adds Settings to a menu (`earn` permission per card). Never add a sidebar entry for something that is a hub card, and never a hub card for a daily screen.
- **One label per screen.** The sidebar label, the page `<h1>` (`AppLayout title`) and the palette entry use the same i18n key: `nav.i.<key>` for sidebar pages, `ad.settings.i.<key>` for hub cards. The e2e fails when they differ (EN and Urdu).
- **Breadcrumbs** are derived (`crumbsFor` in `lib/nav.ts`, rendered by `AppLayout`): `Settings / <card> [/ <detail title>]` and `Accounting / <screen>`. Pass `crumbs` to `AppLayout` only for detail pages that need their own trail (`BooksPage` does).
- **In-area switches are links**, not state tabs: `SubNav` (`components/admin/kit.tsx`, `perm` may be `a|b`) for Samples / Collection / Transfers (`SamplesTabs`), Analyzer queue / messages (`AnalyzerTabs`), Inventory, Catalog and Billing. Every page must be reachable from the sidebar, a hub card, or a link on one of those pages (`tests/e2e/navigation.mjs` orphan check).
- **Ctrl+K** lists the sidebar entries and the hub cards (not the personal Security cards, which are account actions).
- **Transfers badge**: `nav.items[].badge` (tubes on the road to my branch plus requested tubes I still have to hand over); the sidebar prints it, a dot in the icon rail.
- **Dashboard cards**: Front desk today (appointments, no-shows, home visits pending), tubes to receive / to send, repeat tests today; all numbers come from the single live statement in `DashboardService`.
- **Patient**: "Do not send WhatsApp" switch (`PUT /patients/{id}/whatsapp-preference`) and the read-only "opted out (STOP)" notice; both badges show next to the patient's flags.
- **LTR inside RTL**: `lib/i18n/iso.tsx` (`tIso(key, vars, ['phone'])`, `ltr()`) keeps phone numbers, amounts and dates in reading order inside Urdu sentences (PatientFinder).
- **AI patient summary**: `components/ai/PatientSummary.tsx` inside the analysis card (order screen and analysis page): write (EN/UR), edit, approve; only an approved summary reaches the patient.
- Gates: `tests/Feature/Access/NavigationIaTest.php` (nav payload per default role, no duplicate/orphan entry, every link opens), `tests/e2e/navigation.mjs` (fresh login per role, EN and Urdu, six sizes at 100/125/150% zoom, A4 print, axe, menu-only tasks, orphan crawl; screenshots `docs/screenshots/ui/ia-*.png`).

## UX benchmark pass (docs/ui/benchmark.md)
- **Global patient search**: the header box, `/` (outside fields) and Ctrl+K open `CommandPalette`; with `patients.view` it queries `/lab/patients/search` (phone, MRN, name, CNIC; one hit per patient, `household=0`) and lists patients above pages. Enter opens the patient, Ctrl+Enter opens `/orders/create?patient=<id>`. Empty result offers "Register new patient".
- **Recent patients**: `lib/recentPatients.ts` (`rememberPatient`, `useRecentPatients`, `clearRecentPatients`): id, name, MRN only, per user, 30 days, cleared at sign-out. `PatientFinder` shows chips through `onPickRecent`.
- **New order** has `components/counter/StepBar.tsx` (Patient, Tests, Pay). Tests/details appear after a patient; discount and payment after the first test.
- **`components/lab/PatientBanner.tsx`**: name + MRN + date of birth, used on the result sheet, narrative report and (as a DOB row) the order page. Use it on every new lab screen.
- **One primary action**: on the result sheet the primary button follows the stage (Submit, Verify, Approve); section buttons are secondary.
- **Not performed** (`components/lab/NotPerformed.tsx`, `PUT /lab/orders/{order}/results/items/{item}/parameters/{parameter}/not-performed` with `{not_performed, reason}`; table `result_skips`): a switched-off parameter has no result row, so it never blocks verification or approval, is never prefilled and never prints. A typed or machine value removes the switch. `row.not_performed` on the sheet payload carries the reason.
- **Print rule** (`ReportDataBuilder`): a parameter prints only with a value (including "Not detected"); a heading, test or category with nothing printed is omitted; narrative sections print only when they hold a typed or confirmed value. Gate: `tests/Feature/Results/NotPerformedAndPrintRulesTest.php`, `tests/e2e/ux-benchmark.mjs`.
