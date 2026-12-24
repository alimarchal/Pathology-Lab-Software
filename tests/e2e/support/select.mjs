/**
 * Picks a value in the searchable dropdown (components/ui/SelectPicker): opens it, presses the option, waits until the list is closed.
 * `want` works like Playwright's selectOption: a value, { label } or { index }.
 */
export async function choose(field, want) {
    const page = field.page();
    await field.click();
    const list = page.locator('[data-select-panel] [role=listbox]').last();
    await list.waitFor();
    const options = list.locator('[role=option]');
    if (typeof want === 'object' && 'index' in want) await options.nth(want.index).click();
    else if (typeof want === 'object') await options.filter({ hasText: want.label }).first().click();
    else await list.locator(`[role=option][data-value="${String(want).replace(/["\\]/g, '\\$&')}"]`).click();
    await list.waitFor({ state: 'detached' });
}

/** The values a dropdown offers, in order. */
export async function choices(field) {
    const page = field.page();
    await field.click();
    const options = page.locator('[data-select-panel] [role=option]');
    await options.first().waitFor();
    const out = await options.evaluateAll((els) => els.map((e) => ({ v: e.dataset.value, t: e.innerText.trim() })));
    await page.keyboard.press('Escape');
    await options.first().waitFor({ state: 'detached' });
    return out;
}
