import { chromium } from 'playwright';
import AxeBuilder from '@axe-core/playwright';
const b = await chromium.launch({ executablePath: '/usr/bin/google-chrome', args:['--no-sandbox'] });
const ctx = await b.newContext({ viewport:{width:1440,height:900} }); const page = await ctx.newPage();
await page.goto('http://127.0.0.1:8809/login');
await page.getByLabel('Email').fill('owner@main.scenario.test'); await page.getByLabel('Password').fill('Scenario#2026-pass');
await page.getByRole('button',{name:'Continue'}).click(); await page.waitForURL(u=>!u.pathname.includes('/login'));
for (const p of process.argv.slice(2)) { await page.goto('http://127.0.0.1:8809'+p); await page.waitForLoadState('networkidle'); await page.waitForTimeout(400);
 const r = await new AxeBuilder({page}).withTags(['wcag2a','wcag2aa','wcag21a','wcag21aa']).analyze();
 for (const v of r.violations) for (const n of v.nodes) console.log(p, v.id, n.html.slice(0,200), n.any[0]?.message?.slice(0,150)); }
await b.close();
