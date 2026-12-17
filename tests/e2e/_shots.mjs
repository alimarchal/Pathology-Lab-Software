import { chromium } from 'playwright';
const BASE='http://127.0.0.1:8809';
const OUT='/tmp/claude-0/s/244965425802/scratchpad/shots';
import { mkdirSync } from 'node:fs'; mkdirSync(OUT,{recursive:true});
const b = await chromium.launch({ executablePath: '/usr/bin/google-chrome', args:['--no-sandbox'] });
const ctx = await b.newContext({ viewport:{width:1440,height:900}, locale:'en-GB', timezoneId:'Asia/Karachi' });
const page = await ctx.newPage();
page.on('console', m=>{ if(['error','warning'].includes(m.type())) console.log('CONSOLE', m.type(), m.text().slice(0,300)); });
page.on('pageerror', e=>console.log('PAGEERROR', e.message));
page.on('response', r=>{ if(r.status()>=400) console.log('HTTP', r.status(), r.url()); });
await page.goto(`${BASE}/login`);
await page.getByLabel('Email').fill('owner@main.scenario.test');
await page.getByLabel('Password').fill('Scenario#2026-pass');
await page.getByRole('button', { name: 'Continue' }).click();
await page.waitForURL((u)=>!u.pathname.includes('/login'));
const pages = process.argv.slice(2);
for (const p of pages) {
  await page.goto(`${BASE}${p}`); await page.waitForLoadState('networkidle'); await page.waitForTimeout(500);
  const name = p.replace(/[^a-z0-9]+/gi,'_');
  await page.screenshot({ path:`${OUT}/${name}.png`, fullPage:false });
  console.log('shot', p);
}
await b.close();
