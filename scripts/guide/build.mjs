/**
 * Builds the Help dialog and the printed manuals from docs/guides/client/user-guide-{en,ur}.md.
 *
 *   node scripts/guide/build.mjs             # resources/help/{en,ur}.json and docs/guides/client/Lab-User-Manual-*.pdf
 *   node scripts/guide/build.mjs --no-pdf    # only the texts of the dialog (page numbers stay as they were)
 *
 * {{key}} becomes the label the app itself uses (resources/js/lib/i18n), pictures and their numbers come from scripts/guide/shoot.mjs, the
 * permission, address and search words of a topic from resources/help/map.json. Stops when the two languages do not have the same topics,
 * pictures and labels, or when a label is gone. The PDF is printed by Chrome (Playwright), so Urdu is real Nastaliq.
 */
import { existsSync, mkdtempSync, readFileSync, readdirSync, rmSync, writeFileSync } from 'node:fs';
import { tmpdir } from 'node:os';
import { join } from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { labels, ROOT } from './labels.mjs';
import { SHOTS } from './shots.mjs';

const OUT = join(ROOT, 'resources/help');
const DOCS = join(ROOT, 'docs/guides/client');
const LANG = {
    en: { file: 'Lab-User-Manual-English.pdf', title: 'User manual', line: 'From the first patient to the closed day, step by step.', contents: 'Contents', months: null },
    ur: { file: 'Lab-User-Manual-Urdu.pdf', title: 'صارف کی کتاب', line: 'پہلے مریض سے دن کے حساب تک، قدم بہ قدم۔', contents: 'فہرست', months: ['جنوری', 'فروری', 'مارچ', 'اپریل', 'مئی', 'جون', 'جولائی', 'اگست', 'ستمبر', 'اکتوبر', 'نومبر', 'دسمبر'] },
};
const map = JSON.parse(readFileSync(join(OUT, 'map.json'), 'utf8'));
const shots = new Map(SHOTS.map((s) => [s.id, s]));
const stop = (message) => { console.error(message); process.exit(1); };

const escape = (s) => s.replaceAll('&', '&amp;').replaceAll('<', '&lt;').replaceAll('>', '&gt;').replaceAll('"', '&quot;');
/** A button name without its counters: "Confirm section ({n})" is "Confirm section" here. */
const label = (key, lang) => (labels[lang][key] ?? stop(`user-guide-${lang}.md: there is no label ${key} in resources/js/lib/i18n`)).replace(/\s*\(?\{\w+\}\)?/g, '').trim();
/** English words and numbers keep their order inside Urdu lines. Tags are left alone. */
const isolate = (html) => html.replace(/<bdi.*?<\/bdi>|<code.*?<\/code>|<[^>]+>|&[a-z]+;|[A-Za-z0-9](?:(?:[A-Za-z0-9 .,:+%/'-]|&amp;)*[A-Za-z0-9%+])?/g, (m) => (m[0] === '<' || m[0] === '&' ? m : `<bdi dir="ltr">${m}</bdi>`));

function inline(text, lang, { titles, print }) {
    const html = escape(text)
        .replace(/ &gt; /g, ' › ')
        .replace(/`([^`]+)`/g, '<code dir="ltr">$1</code>')
        .replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>')
        .replace(/\[\]\(#([\w-]+)\)/g, (_, id) => `<a href="#${id}">${escape(titles[id] ?? stop(`user-guide-${lang}.md: link to unknown topic ${id}`))}</a>`)
        // people read the printed Urdu manual beside an English screen too
        .replace(/\{\{([^}]+)\}\}/g, (_, key) => `<strong>${escape(label(key, lang))}</strong>${print && lang === 'ur' && label(key, 'ur') !== label(key, 'en') ? ` (<bdi dir="ltr">${escape(label(key, 'en'))}</bdi>)` : ''}`);
    return lang === 'ur' ? isolate(html) : html;
}

function figure(caption, id, lang, ctx) {
    const shot = shots.get(id) ?? stop(`user-guide-${lang}.md: there is no picture ${id} in shots.mjs`);
    const file = join(OUT, 'pictures', `${lang}-${id}.webp`);
    if (!existsSync(file)) {
        ctx.missing.add(`${lang}-${id}`);
        return '';
    }
    const { width, height, version } = webp(file);
    const src = ctx.print ? pathToFileURL(file).href : `/help/picture?id=${lang}-${id}&amp;v=${version}`;
    const text = inline(caption, lang, ctx);
    const marks = shot.marks.map((m, i) => `<li><span class="n">${i + 1}</span><span>${inline(m[lang], lang, ctx)}</span></li>`).join('');
    const img = `<img src="${src}" alt="${escape(caption)}" width="${width}" height="${height}" loading="${ctx.print ? 'eager' : 'lazy'}" decoding="async">`;
    return `<figure class="fig${shot.phone ? ' phone' : ''}">${ctx.print ? img : `<button type="button" data-zoom>${img}</button>`}<figcaption>${text}</figcaption>${marks ? `<ol class="legend">${marks}</ol>` : ''}</figure>`;
}

/** Size from the file header (VP8, VP8L or VP8X) and a short hash for the address. */
function webp(file) {
    const b = readFileSync(file);
    const kind = b.toString('latin1', 12, 16);
    const [width, height] = kind === 'VP8X' ? [b.readUIntLE(24, 3) + 1, b.readUIntLE(27, 3) + 1] : kind === 'VP8L' ? [(b.readUInt32LE(21) & 0x3fff) + 1, ((b.readUInt32LE(21) >> 14) & 0x3fff) + 1] : [b.readUInt16LE(26) & 0x3fff, b.readUInt16LE(28) & 0x3fff];
    let hash = 5381;
    for (const x of b) hash = ((hash * 33) ^ x) >>> 0;
    return { width, height, version: hash.toString(16) };
}

/** The small part of Markdown the guide uses: paragraphs, lists, a note (>), a table, a picture on its own line. */
function render(body, lang, ctx) {
    return body.trim().split(/\n{2,}/).map((block) => {
        const lines = block.split('\n');
        const picture = /^!\[(.+)\]\(([\w-]+)\)$/.exec(block);
        if (picture) return figure(picture[1], picture[2], lang, ctx);
        const items = (mark) => lines.map((l) => `<li>${inline(l.replace(mark, ''), lang, ctx)}</li>`).join('');
        if (lines.every((l) => /^\d+\. /.test(l))) return `<ol>${items(/^\d+\. /)}</ol>`;
        if (lines.every((l) => l.startsWith('- '))) return `<ul>${items(/^- /)}</ul>`;
        if (lines[0].startsWith('> ')) return `<aside>${inline(lines.map((l) => l.replace(/^> ?/, '')).join(' '), lang, ctx)}</aside>`;
        if (lines[0].startsWith('|')) {
            const cells = (l, tag) => `<tr>${l.replace(/^\||\|$/g, '').split('|').map((c) => `<${tag}>${inline(c.trim(), lang, ctx)}</${tag}>`).join('')}</tr>`;
            return `<table><thead>${cells(lines[0], 'th')}</thead><tbody>${lines.slice(2).map((l) => cells(l, 'td')).join('')}</tbody></table>`;
        }
        return `<p>${inline(lines.join(' '), lang, ctx)}</p>`;
    }).join('\n');
}

function read(lang) {
    const text = readFileSync(join(DOCS, `user-guide-${lang}.md`), 'utf8').replace(/<!--[\s\S]*?-->/g, '');
    const chapters = [];
    const topics = [];
    for (const part of text.split(/^(?=###? )/m)) {
        const head = /^(###?) (.+) \{#([\w-]+)\}\n/.exec(part);
        if (!head) continue;
        const [line, level, title, id] = head;
        if (level === '##') chapters.push({ id, title });
        else topics.push({ id, chapter: chapters.at(-1).id, title, body: part.slice(line.length) });
    }
    return { text, chapters, topics, titles: Object.fromEntries(topics.map((t) => [t.id, t.title])) };
}

const guide = { en: read('en'), ur: read('ur') };
// both languages tell the same story
const shape = (g) => g.topics.map((t) => ({ id: t.id, pictures: [...t.body.matchAll(/^!\[.+\]\(([\w-]+)\)$/gm)].map((m) => m[1]).join(), labels: [...new Set([...t.body.matchAll(/\{\{([^}]+)\}\}/g)].map((m) => m[1]))].sort().join() }));
const [a, b] = [shape(guide.en), shape(guide.ur)];
for (let i = 0; i < Math.max(a.length, b.length); i++) if (JSON.stringify(a[i]) !== JSON.stringify(b[i])) stop(`The two languages differ:\n  en ${JSON.stringify(a[i])}\n  ur ${JSON.stringify(b[i])}`);
for (const { id } of a) if (!map.topics[id]) stop(`resources/help/map.json: topic ${id} is missing`);
for (const id of [...Object.keys(map.topics), ...Object.values(map.pages)]) if (!guide.en.titles[id]) stop(`resources/help/map.json: there is no topic ${id} in the guide`);
const used = new Set(a.flatMap((t) => t.pictures.split(',')).filter(Boolean));
for (const f of readdirSync(join(OUT, 'pictures'))) if (f.endsWith('.webp') && !used.has(f.replace(/^(en|ur)-|\.webp$/g, ''))) rmSync(join(OUT, 'pictures', f));

const STYLE = (lang) => `
@font-face{font-family:Nastaliq;font-weight:400;src:url(${pathToFileURL(join(ROOT, 'public/fonts/urdu/nastaliq/nastaliq-400.woff2')).href})}
@font-face{font-family:Nastaliq;font-weight:700;src:url(${pathToFileURL(join(ROOT, 'public/fonts/urdu/nastaliq/nastaliq-700.woff2')).href})}
@page{size:A4;margin:16mm 16mm 18mm}
*{box-sizing:border-box}
body{margin:0;color:#1d1d1f;font:${lang === 'ur' ? "11pt/2.15 Nastaliq,'Helvetica Neue',Arial" : "10.5pt/1.6 'Helvetica Neue',Arial"},sans-serif}
bdi,code,.n{font-family:'Helvetica Neue',Arial,sans-serif;font-size:.9em;line-height:1.3}
section{break-before:page}
.cover{height:255mm;display:flex;flex-direction:column;justify-content:center;break-before:auto}
.cover h1{margin:0;font-size:34pt;line-height:${lang === 'ur' ? 2 : 1.2}}.cover p{font-size:14pt;color:#515154}.cover small{color:#6e6e73}
h2{margin:0 0 .4em;font-size:19pt;line-height:${lang === 'ur' ? 1.9 : 1.25}}.chapter{margin:0;color:#6e6e73;font-size:.9em}
.toc h3{margin:.7em 0 0;font-size:1em}.toc a{display:flex;justify-content:space-between;color:inherit;text-decoration:none;border-bottom:.5pt dotted #aaa;line-height:${lang === 'ur' ? 1.95 : 1.65}}.toc{columns:2;column-gap:10mm}.toc div{break-inside:avoid-column}
p,ol,ul,aside,table,figure{margin:.7em 0}li{margin:.25em 0}a{color:#0062cc;text-decoration:none}
code{padding:.05em .35em;border:.5pt solid #bbb;border-radius:3pt}
aside{padding:.5em 1em;border-inline-start:3pt solid #b45309;background:#fdf3e3;break-inside:avoid}
table{width:100%;border-collapse:collapse;break-inside:avoid}th,td{padding:.35em .7em;border-bottom:.5pt solid #ccc;text-align:start;vertical-align:top}th{background:#f2f2f4}
figure{border:.75pt solid #ccc;border-radius:6pt;overflow:hidden;break-inside:avoid}img{display:block;width:100%;height:auto;max-height:108mm;object-fit:contain}.phone img{max-height:105mm;width:auto;margin:auto}
figcaption{padding:.5em 1em 0;font-weight:700;font-size:.92em}
.legend{list-style:none;display:grid;grid-template-columns:1fr 1fr;gap:0 1.5em;margin:0;padding:.3em 1em .7em;font-size:.92em}.legend li{display:flex;gap:.6em;align-items:baseline}
.n{flex:none;display:inline-grid;place-items:center;width:1.7em;height:1.7em;border-radius:50%;background:#b91c1c;color:#fff;font-weight:700}
`;

function manual(lang, missing, pages) {
    const { chapters, topics, titles } = guide[lang];
    const L = LANG[lang];
    const ctx = { titles, missing, print: true };
    const today = new Date();
    const date = L.months ? isolate(`${L.months[today.getMonth()]} ${today.getFullYear()}`) : today.toLocaleDateString('en-GB', { month: 'long', year: 'numeric' });
    const version = readFileSync(join(ROOT, 'VERSION'), 'utf8').trim();
    const text = (s) => (lang === 'ur' ? isolate(escape(s)) : escape(s));
    const toc = chapters.map((c) => `<div><h3>${text(c.title)}</h3>${topics.filter((t) => t.chapter === c.id).map((t) => `<a href="#${t.id}"><span>${text(t.title)}</span><bdi>${pages?.[t.id] ?? ''}</bdi></a>`).join('')}</div>`).join('');
    const body = topics.map((t) => `<section id="${t.id}"><p class="chapter">${text(chapters.find((c) => c.id === t.chapter).title)}</p><h2>${text(t.title)}</h2>${render(t.body, lang, ctx)}</section>`).join('');
    return `<!doctype html><html lang="${lang}" dir="${lang === 'ur' ? 'rtl' : 'ltr'}"><head><meta charset="utf-8"><title>${L.title}</title><style>${STYLE(lang)}</style></head><body><section class="cover"><h1>${L.title}</h1><p>${L.line}</p><small>${text(`${version}`)} · ${date}</small></section><section><h2>${L.contents}</h2><div class="toc">${toc}</div></section>${body}</body></html>`;
}

/** Page of every topic, from the named destinations Chrome writes for the links of the contents page. */
function destinations(pdf) {
    const s = pdf.toString('latin1');
    const objects = new Map([...s.matchAll(/(?:^|\n)(\d+) 0 obj\s([\s\S]*?)endobj/g)].map((m) => [m[1], m[2]]));
    const order = [];
    const walk = (ref) => { const o = objects.get(ref) ?? ''; if (/\/Type\s*\/Pages/.test(o)) for (const k of o.match(/\/Kids\s*\[([^\]]*)\]/)[1].matchAll(/(\d+) 0 R/g)) walk(k[1]); else order.push(ref); };
    walk(/\/Pages (\d+) 0 R/.exec(s)[1]);
    const found = {};
    for (const m of s.matchAll(/\/([\w-]+)\s*\[(\d+) 0 R\s*\/XYZ/g)) found[m[1]] = order.indexOf(m[2]) + 1;
    return { found, count: order.length };
}

async function print() {
    const { chromium } = await import('playwright');
    const browser = await chromium.launch({ channel: 'chrome' });
    const dir = mkdtempSync(join(tmpdir(), 'lab-guide-'));
    const result = {};
    for (const lang of ['en', 'ur']) {
        const page = await browser.newPage();
        let pages;
        // twice: learn the page of every topic, then print again with the numbers in the contents
        for (let pass = 0; pass < 2; pass++) {
            const file = join(dir, `${lang}.html`);
            // pictures go in as data: a page opened from disk may not read them back from a canvas, and the PDF would keep them unpacked
            writeFileSync(file, manual(lang, new Set(), pages).replace(/src="([^"]+\.webp)"/g, (all, src) => {
                const path = src.startsWith('file:') ? fileURLToPath(src) : join(dir, src);
                return existsSync(path) ? `src="data:image/webp;base64,${readFileSync(path).toString('base64')}"` : all;
            }));
            await page.goto(pathToFileURL(file).href);
            await page.evaluate(async () => {
                await document.fonts.ready;
                // JPEG goes into the PDF as it is; WebP would be unpacked and make the file many times larger
                for (const img of document.images) {
                    await img.decode();
                    const c = Object.assign(document.createElement('canvas'), { width: img.naturalWidth, height: img.naturalHeight });
                    c.getContext('2d').drawImage(img, 0, 0);
                    try { img.src = c.toDataURL('image/jpeg', 0.82); await img.decode(); } catch { /* a picture that cannot be read back stays as it is */ }
                }
            });
            const pdf = await page.pdf({ preferCSSPageSize: true, printBackground: true, displayHeaderFooter: true, headerTemplate: '<span></span>', footerTemplate: '<div style="width:100%;text-align:center;font:8px Helvetica,Arial;color:#64748b"><span class="pageNumber"></span></div>' });
            const { found, count } = destinations(pdf);
            pages = found;
            if (pass) {
                writeFileSync(join(DOCS, LANG[lang].file), pdf);
                const ids = guide[lang].topics.map((t) => t.id);
                result[lang] = Object.fromEntries(ids.map((id, i) => [id, { page: found[id] || stop(`${lang} manual: no page for ${id}`), pages: (found[ids[i + 1]] ?? count + 1) - found[id] }]));
                console.log(`wrote docs/guides/client/${LANG[lang].file}: ${count} pages, ${(pdf.length / 1048576).toFixed(1)} MB`);
            }
        }
        await page.close();
    }
    await browser.close();
    rmSync(dir, { recursive: true });
    return result;
}

const old = (lang) => { const f = join(OUT, `${lang}.json`); return existsSync(f) ? Object.fromEntries(JSON.parse(readFileSync(f, 'utf8')).topics.map((t) => [t.id, { page: t.page, pages: t.pages }])) : {}; };
const places = process.argv.includes('--no-pdf') ? { en: old('en'), ur: old('ur') } : await print();
const missing = new Set();
for (const lang of ['en', 'ur']) {
    const { chapters, topics, titles } = guide[lang];
    const other = guide[lang === 'en' ? 'ur' : 'en'].titles;
    const list = topics.map(({ id, chapter, title, body }) => {
        const { words = '', ...rest } = map.topics[id];
        return { id, chapter, title, words: `${words} ${other[id]}`.trim(), page: 1, pages: 1, ...places[lang][id], ...rest, html: render(body, lang, { titles, missing, print: false }) };
    });
    writeFileSync(join(OUT, `${lang}.json`), `${JSON.stringify({ pages: map.pages, chapters, topics: list })}\n`);
    console.log(`wrote resources/help/${lang}.json: ${list.length} topics`);
}
if (missing.size) console.log(`pictures not made yet (node scripts/guide/shoot.mjs): ${[...missing].join(', ')}`);
