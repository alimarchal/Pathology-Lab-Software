import { shellEn } from '@/lib/i18n/shell.en';
import { stgEn } from '@/lib/i18n/stg.en';
import { dashEn } from '@/lib/i18n/dash.en';
import { accEn } from '@/lib/i18n/acc.en';
import { finEn } from '@/lib/i18n/fin.en';
import { integrationsEn } from '@/lib/i18n/integrations.en';
import { aiEn } from '@/lib/i18n/ai.en';
import { machinesEn } from '@/lib/i18n/machines.en';
import { analyzerEn } from '@/lib/i18n/analyzer.en';
import { adminEn } from '@/lib/i18n/admin.en';
import { counterEn } from '@/lib/i18n/counter';
/** English dictionary (source of truth for keys). Add a key here, then translate it in ur.ts (tsc enforces completeness). */
import { aptEn } from '@/lib/i18n/apt.en';
import { iaEn } from '@/lib/i18n/ia.en';
import { urdufontEn } from '@/lib/i18n/urdufont.en';
import { insEn } from '@/lib/i18n/ins.en';
import { xferEn } from '@/lib/i18n/xfer.en';
import { misEn } from '@/lib/i18n/mis.en';
import { ptEn } from '@/lib/i18n/pt.en';
import { dpEn } from '@/lib/i18n/dp.en';
import { dscEn } from '@/lib/i18n/dsc.en';
import { helpEn } from '@/lib/i18n/help.en';
import { rxEn } from '@/lib/i18n/rx.en';
import { snoEn } from '@/lib/i18n/sno.en';
import { qaEn } from '@/lib/i18n/qa.en';
import { rngEn } from '@/lib/i18n/rng.en';
import { opsEn } from '@/lib/i18n/ops.en';
import { csoEn } from '@/lib/i18n/cso.en';
import { uxEn } from '@/lib/i18n/ux.en';
import { uiEn } from '@/lib/i18n/ui.en';
import { ndEn } from '@/lib/i18n/nd.en';
import { setEn } from '@/lib/i18n/set.en';
import { householdEn } from '@/lib/i18n/household';
import { labEn } from '@/lib/i18n/lab.en';

export const en = {
    'common.cancel': 'Cancel',
    'common.clear': 'Clear',
    'common.close': 'Close',
    'common.confirm': 'Confirm',
    'common.dismiss': 'Dismiss',
    'common.error': 'Something went wrong. Please try again.',
    'common.loadError': 'Could not load. Check your connection and retry.',
    'common.loading': 'Loading',
    'common.retry': 'Retry',
    'common.save': 'Save',
    'common.yes': 'Yes',

    'shell.skip': 'Skip to content',
    'shell.menu': 'Open menu',
    'toast.region': 'Notifications',
    'theme.dark': 'Switch to dark mode',
    'theme.light': 'Switch to light mode',

    'nav.main': 'Main navigation',
    'nav.dashboard': 'Dashboard',
    'nav.patients': 'Patients',
    'nav.orders': 'Orders',
    'nav.samples': 'Samples',
    'nav.results': 'Results',
    'nav.reports': 'Reports',
    'nav.billing': 'Billing',
    'nav.inventory': 'Inventory',
    'nav.catalog': 'Catalog',
    'nav.settings': 'Settings',
    'nav.users': 'Users & Access',
    'nav.roles': 'Roles',
    'nav.branches': 'Branches',
    'nav.portal': 'My reports',
    'nav.group.front_desk': 'Front desk',
    'nav.group.lab': 'Laboratory',
    'nav.group.finance': 'Finance',
    'nav.group.store': 'Store',
    'nav.group.setup': 'Setup',
    'nav.group.admin': 'Administration',
    'nav.group.portal': 'Portal',

    'branch.all': 'All branches',
    'branch.switch': 'Switch branch',
    'branch.switched': 'Now working in {name}',

    'user.menu': 'Account menu',
    'user.password': 'Change password',
    'user.twofactor': 'Two-factor authentication',
    'user.logout': 'Sign out',

    'palette.title': 'Command palette',
    'palette.open': 'Open command palette',
    'palette.placeholder': 'Find patient or page…',
    'palette.search': 'Search pages and actions',
    'palette.searchAll': 'Patient phone, MRN, name or CNIC, or a page',
    'palette.goto': 'Go to',
    'palette.actions': 'Actions',
    'palette.newOrder': 'New order',
    'palette.newPatient': 'Register patient',
    'palette.none': 'No results for “{q}”',

    'notif.title': 'Notifications',
    'notif.bell': 'Notifications',
    'notif.bell.unread': 'Notifications, {n} unread',
    'notif.markAll': 'Mark all read',
    'notif.empty': 'You are all caught up',
    'notif.new': 'You have a new notification',
    'notif.unread': 'Unread',
    'notif.event.critical_result': 'Critical result',
    'notif.event.result_ready_to_verify': 'Ready to verify',
    'notif.event.result_ready_to_approve': 'Ready to approve',
    'notif.event.sample_rejected': 'Sample rejected',
    'notif.event.sample_transfer_sent': 'Samples on the way to my branch',
    'notif.event.sample_transfer_refused': 'Sample transfer refused',
    'notif.event.result_ready_processing': 'Result ready at the other branch',
    'notif.event.stock_alert': 'Stock alert',
    'notif.event.invoice_due': 'Invoice due',
    'notif.event.shift_reminder': 'Shift reminder',
    'notif.event.approval_requested': 'Approval requested',
    'notif.event.approval_decided': 'Approval decided',

    'error.403.title': 'You do not have access',
    'error.403.body': 'Your role does not allow this page. Ask a lab administrator if you need it.',
    'error.404.title': 'Page not found',
    'error.404.body': 'The page you are looking for does not exist or was moved.',
    'error.419.title': 'Session expired',
    'error.419.body': 'For your security the page timed out. Reload to continue.',
    'error.500.title': 'Something went wrong',
    'error.500.body': 'An unexpected error occurred. It has been logged. Please try again.',
    'error.503.title': 'Down for maintenance',
    'error.503.body': 'The system is being updated. Please try again in a few minutes.',
    'error.reload': 'Reload page',
    'error.back': 'Go back',
    'error.home': 'Home',
    'session.expired.title': 'Your session has expired',
    'session.expired.body': 'You were signed out because the session timed out.',
    'session.expired.hint': 'Sign in again to continue. If you have unsaved work, choose "Stay here" to copy it first.',
    'session.expired.stay': 'Stay here',
    'session.expired.signin': 'Sign in again',

    'filters.button': 'Filters',
    'filters.panel': 'Filters',
    'filters.active': 'Active filters',
    'filters.apply': 'Apply filters',
    'filters.clear': 'Clear all',
    'filters.remove': 'Remove filter {name}',
    'filters.any': 'Any',
    'filters.today': 'Today',
    'filters.week': 'This week',
    'filters.month': 'This month',
    'filters.from': 'from',
    'filters.to': 'to',
    'filters.min': 'min',
    'filters.max': 'max',
    'views.title': 'Views',
    'views.none': 'No saved views yet. Set filters, then save them here.',
    'views.name': 'View name',
    'views.save': 'Save',
    'views.saved': 'View saved',
    'views.delete': 'Delete view {name}',
    'columns.title': 'Columns',
    'columns.reset': 'Reset columns',
    'list.search': 'Search',
    'list.density': 'Toggle compact rows',
    'list.sort': 'sort',
    'list.empty': 'Nothing here yet',
    'list.emptyFiltered': 'No results for these filters',
    'list.emptyFilteredHint': 'Try removing a filter or widening the date range.',
    'list.errorTitle': 'Could not load this list',
    'list.noRows': 'No rows',
    'list.range': '{from}–{to} of {total}',
    'list.pagination': 'Pagination',
    'list.perPage': 'Rows per page',
    'list.pageOf': 'Page {page} of {pages}',
    'list.first': 'First page',
    'list.prev': 'Previous page',
    'list.next': 'Next page',
    'list.last': 'Last page',

    'print.button': 'Print',
    'print.menu': 'Print options',
    'print.orientation': 'Orientation',
    'print.auto': 'Auto',
    'print.portrait': 'Portrait',
    'print.landscape': 'Landscape',
    'print.browser': 'Print this view',
    'print.pdf': 'PDF (exact A4)',
    'print.pdf.working': 'Preparing PDF…',
    'print.pdf.done': 'PDF ready',
    'print.filters': 'Filters',
    'print.noFilters': 'none',
    'print.generated': 'Generated {date} by {user}',
    'print.printedBy': 'Printed on {when} by {user}',
    'print.pageNote': 'Page numbers are shown at the foot of each sheet',
    'print.sig.prepared': 'Prepared by',
    'print.sig.checked': 'Checked by',
    'print.sig.authorized': 'Authorized signature',

    'async.placeholder': 'Type to search…',
    'async.minChars': 'Type at least {n} characters',
    'async.none': 'No matches',
    'combo.choose': 'Choose...',
    'confirm.reason': 'Reason',
    'confirm.reasonMin': 'Please give a reason (at least {n} characters).',
    'confirm.sure': 'Are you sure?',

    'patient.quick.title': 'Register patient',
    'patient.quick.desc': 'Quick registration. You can complete the profile later.',
    'patient.quick.save': 'Register',
    'patient.quick.createAnyway': 'Create anyway',
    'patient.quick.duplicate': 'A patient with the same name and date of birth is already registered',
    'patient.quick.useExisting': 'Use this patient',
    'patient.name': 'Full name',
    'patient.sex': 'Sex',
    'patient.male': 'Male',
    'patient.female': 'Female',
    'patient.other': 'Other',
    'patient.ageYears': 'Age (years)',
    'patient.dob': 'Date of birth',
    'patient.dobHint': 'Enter the date of birth or the age.',
    'patient.phone': 'Phone',
    'patient.city': 'City',
    ...labEn,
    ...analyzerEn,
    ...machinesEn,
    ...counterEn,
    ...adminEn,
    ...aiEn,
    ...householdEn,
    ...aptEn,
    ...xferEn,
    ...misEn,
    ...ptEn,
    ...dpEn,
    ...rxEn,
    ...dscEn,
    ...helpEn,
    ...snoEn,
    ...qaEn,
    ...rngEn,
    ...opsEn,
    ...csoEn,
    ...uxEn,
    ...uiEn,
    ...ndEn,
    ...integrationsEn,
    ...accEn,
    ...finEn,
    ...iaEn,
    ...urdufontEn,
    ...insEn,
    ...setEn,
    ...shellEn,
    ...stgEn,
    ...dashEn,
} as const;

export type MessageKey = keyof typeof en;
