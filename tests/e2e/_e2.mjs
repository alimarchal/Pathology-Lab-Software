import { chromium } from 'playwright';
const BASE='http://127.0.0.1:8809';
const b = await chromium.launch({ executablePath: '/usr/bin/google-chrome', args:['--no-sandbox'] });
const page = await b.newPage();
await page.goto(`${BASE}/login`);
await page.getByLabel('Email').fill('owner@main.scenario.test');
await page.getByLabel('Password').fill('Scenario#2026-pass');
await page.getByRole('button', { name: 'Continue' }).click();
await page.waitForURL((u)=>!u.pathname.includes('/login'));
const call = (m,u,bd)=>page.evaluate(async ([m,u,bd])=>{const x=decodeURIComponent((document.cookie.match(/XSRF-TOKEN=([^;]+)/)??[])[1]??'');const r=await fetch(u,{method:m,headers:{Accept:'application/json','Content-Type':'application/json','X-XSRF-TOKEN':x,'X-Requested-With':'XMLHttpRequest'},body:bd?JSON.stringify(bd):undefined});return {status:r.status,json:await r.json().catch(()=>null)}},[m,u,bd]);
for (const u of process.argv.slice(2)) { const r = await call('GET', u); console.log(u, r.status, JSON.stringify(r.json).slice(0, 1800)); }
await b.close();
