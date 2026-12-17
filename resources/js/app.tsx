import '../css/app.css';
import { createInertiaApp, type ResolvedComponent } from '@inertiajs/react';
import { withProviders } from '@/components/shell/AppProviders';
import '@/lib/i18n';

const pages = import.meta.glob<{ default: ResolvedComponent }>('./pages/**/*.tsx');

void createInertiaApp({
    title: (title) => (title ? `${title} · Pathology Lab ERP` : 'Pathology Lab ERP'),
    resolve: async (name) => {
        const loader = pages[`./pages/${name}.tsx`];
        if (!loader) throw new Error(`Page not found: ${name}`);
        return (await loader()).default;
    },
    withApp: withProviders,
});
