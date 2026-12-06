'use strict';
// Shared driver for native acceptance runs; production saves/reviews the design before group selection.
exports.openDeployment = async function (page, name, problems = '', pagePaths = []) {
    await page.locator('[data-stage="design"]').click();
    const form = page.locator('[data-field="create-form"][aria-busy="false"]');
    await form.locator('[data-field="name"]').fill(name);
    await form.locator('[data-field="problem-ids"]').fill(problems);
    if (pagePaths.length) await form.locator('[data-target-pages="create"] textarea').fill(pagePaths.join('\n'));
    if (await form.locator('[data-field="name"]').inputValue() !== name) throw Error('The loaded design did not retain its name');
    await form.getByRole('button', {name:'저장 후 검토',exact:true}).click();
    await page.locator('[data-action="open-deploy"]').click();
    return page.locator('[data-field="deploy-dialog"]');
};
exports.confirmDeployment = async function (dialog) {
    await dialog.locator('[data-action="review-deploy"]').click();
    await dialog.locator('[data-action="confirm-deploy"]').click();
};
