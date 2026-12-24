/**
 * Urdu screen font (Settings > Urdu font). Self-hosted Google Fonts under /fonts/urdu/<id>/<id>-{400,700}.woff2 (Arabic-script subset,
 * OFL). Nothing is requested until the Urdu language is on (or an Urdu text block such as the AI summary asks for it), and only the
 * chosen font is downloaded. The CSS in app.css maps `html[data-urdu-font=<id>]` to the family and its line-height set.
 */
export const URDU_FONT_IDS = ['nastaliq', 'gulzar', 'naskh', 'notosans', 'amiri', 'lateef', 'scheherazade', 'harmattan', 'vazirmatn'] as const;
/** 'system' = the lab font is switched off: the device's own Urdu font, nothing is downloaded. */
export type UrduFontId = (typeof URDU_FONT_IDS)[number] | 'system';
export const DEFAULT_URDU_FONT: UrduFontId = 'nastaliq';

/** Glyph-size correction so the faces look equally large next to the Latin UI font (Lateef and Harmattan draw small). */
const SIZE_ADJUST: Partial<Record<UrduFontId, string>> = { lateef: '125%', harmattan: '112%', scheherazade: '108%', amiri: '108%', vazirmatn: '104%' };

/**
 * Noto Nastaliq reserves 1.9em above the baseline and 0.6em below, but ordinary words fill about 1.3em and 0.35em. Browsers centre that reserved
 * space in the line, so words sat 0.2em too low beside icons, digits and Latin names. These values centre the visible words instead.
 */
const METRICS: Partial<Record<UrduFontId, Pick<FontFaceDescriptors, 'ascentOverride' | 'descentOverride'>>> = { nastaliq: { ascentOverride: '140%', descentOverride: '56%' } };

/** Google publishes these in one weight only: the browser thickens it for bold text. */
const SINGLE_WEIGHT = new Set<UrduFontId>(['gulzar']);

const requested = new Map<UrduFontId, Promise<void>>();
/** The server writes the person's font on <html data-urdu-font> (root view), so the right file is fetched the first time. */
function initial(): UrduFontId {
    const v = typeof document === 'undefined' ? undefined : document.documentElement.dataset.urduFont;
    return isUrduFontId(v) ? v : DEFAULT_URDU_FONT;
}
let current: UrduFontId = initial();

export function isUrduFontId(v: unknown): v is UrduFontId {
    return typeof v === 'string' && (v === 'system' || (URDU_FONT_IDS as readonly string[]).includes(v));
}

export function currentUrduFont(): UrduFontId {
    return current;
}

/** Download (once) and register regular + bold of one font. Resolves when both are usable; never rejects (the fallback stack keeps working). */
export function loadUrduFont(id: UrduFontId): Promise<void> {
    if (id === 'system') return Promise.resolve();
    const known = requested.get(id);
    if (known) return known;
    const job = (async () => {
        if (typeof document === 'undefined' || typeof FontFace === 'undefined') return;
        const faces = (SINGLE_WEIGHT.has(id) ? (['400'] as const) : (['400', '700'] as const)).map((weight) => {
            const face = new FontFace(`UrduUI-${id}`, `url(/fonts/urdu/${id}/${id}-${weight}.woff2) format('woff2')`, {
                weight,
                display: 'swap',
                ...METRICS[id],
                ...(SIZE_ADJUST[id] ? { sizeAdjust: SIZE_ADJUST[id] } : {}),
            } as FontFaceDescriptors);
            document.fonts.add(face);
            return face.load();
        });
        await Promise.all(faces);
    })().catch(() => undefined);
    requested.set(id, job);
    return job;
}

/** Make `id` the screen font. Always sets the CSS hook; downloads the file only when Urdu text is (about to be) shown. */
export function setUrduFont(id: UrduFontId, needed: boolean): void {
    current = id;
    if (typeof document === 'undefined') return;
    document.documentElement.dataset.urduFont = id;
    if (needed) void loadUrduFont(id);
}

/** Called by Urdu-only text blocks that can appear while the UI is English (the AI summary). */
export function ensureUrduFont(): void {
    void loadUrduFont(current);
}
