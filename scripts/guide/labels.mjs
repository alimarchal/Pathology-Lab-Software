/** The app's own dictionaries (resources/js/lib/i18n), so the guide always calls a button by the name it has on screen. */
import { existsSync } from 'node:fs';
import { registerHooks } from 'node:module';
import { join } from 'node:path';
import { pathToFileURL } from 'node:url';

export const ROOT = join(import.meta.dirname, '../..');

registerHooks({
    resolve(name, context, next) {
        if (!name.startsWith('@/')) return next(name, context);
        const file = join(ROOT, 'resources/js', name.slice(2));
        return next(pathToFileURL([`${file}.ts`, `${file}/index.ts`].find(existsSync) ?? file).href, context);
    },
});

const load = (lang) => import(pathToFileURL(join(ROOT, `resources/js/lib/i18n/${lang}.ts`)).href).then((m) => m[lang]);
export const labels = { en: await load('en'), ur: await load('ur') };
