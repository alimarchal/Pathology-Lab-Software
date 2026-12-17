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
