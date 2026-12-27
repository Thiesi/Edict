import { AxeBuilder } from '@axe-core/playwright';
import { expect, test } from '@playwright/test';

// Its article goes to the trash at the end, so later tests don't meet it.
test('shows what changed since publishing, and discards it', async ({ page }) => {
    await page.goto('/admin/articles');
    await page.getByRole('button', { name: 'New article' }).click();
    const body = page.locator('.ProseMirror');
    await expect(body).toBeVisible();
    await page.getByLabel('Title').fill('Changing my mind');
    await body.click();
    await page.waitForTimeout(150);
    await page.keyboard.type('The first version of this text');
    await page.locator('#publish').click();
    await expect(page.getByRole('link', { name: 'View', exact: true })).toBeVisible();
    await page.waitForLoadState('load');
    const editor = page.url();
    const link = page.getByRole('link', { name: 'What changed' });
    await expect(link).toBeHidden();

    // A letter typed and taken back is no change.
    const saved = () => page.waitForResponse((response) => response.url().endsWith('/autosave') && response.ok());
    let save = saved();
    await page.getByLabel('Title').fill('Changing my minds');
    await save;
    await expect(link).toBeVisible();
    save = saved();
    await page.getByLabel('Title').fill('Changing my mind');
    await save;
    await expect(link).toBeHidden();

    save = saved();
    await body.click();
    await page.waitForTimeout(150);
    await page.keyboard.press('End');
    await page.keyboard.type(' is longer');
    await save;
    // Unsaved words are saved on the way there.
    await page.getByLabel('Teaser').fill('Now with a teaser');
    await link.click();
    await expect(page.getByRole('heading', { name: 'What changed' })).toBeVisible();
    await expect(page.locator('.changes-text ins')).toHaveText('is longer');
    await expect(page.locator('.changes-fields ins')).toHaveText('Now with a teaser');
    const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(result.violations.flatMap((violation) => violation.nodes.map((node) => `${violation.id}: ${node.target.join(' ')}`))).toEqual([]);

    await page.goto('/admin/articles');
    await page.getByRole('link', { name: 'changes pending: see what changed in Changing my mind' }).click();
    await page.getByLabel('Discard for good').check();
    await page.getByRole('button', { name: 'Discard changes' }).click();
    await expect(page.getByText('Changes discarded.')).toBeVisible();
    await expect(page.locator('.ProseMirror')).toHaveText('The first version of this text');
    await expect(page.locator('#restore-banner')).toBeHidden();
    await expect(link).toBeHidden();

    const id = new URL(editor).pathname.split('/').pop();
    await page.evaluate((path) => document.querySelector(`form[action="${path}"]`).submit(), `/admin/articles/${id}/trash`);
    await expect(page).toHaveURL(/done=trashed/);
});
