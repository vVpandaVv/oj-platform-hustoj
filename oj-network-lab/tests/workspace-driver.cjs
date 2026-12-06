// Browser actions shared with the legacy ZIP upgrade test; legacy screens are left alone.
async function closeSheet(page) {
    const sheet = page.locator('[data-workspace-dialog]');
    if (await sheet.count()) await page.locator('[data-ui-view="add"]:not(:disabled)').waitFor({state: 'attached'});
    if (await sheet.isVisible()) { await page.locator('[data-ui-close]').click(); await sheet.waitFor({state: 'hidden'}); }
}
async function openView(page, view) {
    if (!await page.locator('[data-workspace-dialog]').count()) return;
    await closeSheet(page); await page.locator(`[data-ui-view="${view}"]`).click();
}
async function terminal(page) {
    if (!await page.locator('[data-workspace-dialog]').count()) return;
    await closeSheet(page); if (await page.locator('.nl-terminal-panel').isHidden()) await page.locator('[data-dock-tab="terminal"]').click();
}
async function settings(page, section) {
    if (!await page.locator('[data-workspace-dialog]').count()) return;
    await closeSheet(page); const id = await page.locator('[data-terminal-node]').inputValue();
    await page.locator(`[data-node="${id}"]`).press('Enter');
    await page.locator(`[data-setting="${section}"]`).click();
}
module.exports = {closeSheet, openView, terminal, settings};
