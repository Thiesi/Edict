import { AxeBuilder } from '@axe-core/playwright';
import { expect, test } from '@playwright/test';

const THEMES = ['decree', 'broadsheet', 'quiet', 'almanac', 'terminal', 'zine', 'blueprint', 'gallery', 'station'];

const write = async (page, title, lang) => {
    await page.goto('/admin/articles');
    await page.getByRole('button', { name: 'New article' }).click();
    await expect(page.locator('.ProseMirror')).toBeVisible();
    await page.getByLabel('Title').fill(title);
    await page.locator('#details').evaluate((details) => {
        details.open = true;
    });
    await page.getByLabel('Language', { exact: true }).selectOption(lang);
    await expect(page.locator('#save-status')).toContainText('Saved', { timeout: 15_000 });

    return new URL(page.url()).pathname;
};

const publish = async (page) => {
    await page.locator('#publish').click();
    await expect(page.getByRole('link', { name: 'View', exact: true })).toBeVisible();
    await page.waitForLoadState('load');
};

// Its articles go to the trash at the end, so later tests don't meet them. German comes
// last, as the editor starts the next article in the language used last.
test('pairs an article with its translation, and readers get from one to the other', async ({ page }) => {
    const problems = [];
    page.on('pageerror', (error) => problems.push(error.message));
    const axe = async () => {
        await page.evaluate(() => document.fonts.ready);
        const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
        problems.push(...result.violations.flatMap((violation) => violation.nodes.map((node) => `${page.url()} ${violation.id}: ${node.target.join(' ')}`)));
    };

    const english = await write(page, 'A pair', 'en');
    await publish(page);
    const german = await write(page, 'Ein Paar', 'de');

    const translation = page.getByLabel('Translation', { exact: true });
    const status = page.locator('#translation-status');
    await translation.selectOption({ label: 'A pair' });
    await expect(status).toHaveText('Saved.');
    // Not offered while it would be the same language, but what is set stays in sight.
    await page.getByLabel('Language', { exact: true }).selectOption('en');
    await expect(status).toContainText('same language now');
    await expect(translation.locator('option:checked')).toHaveText('A pair');
    await page.getByLabel('Language', { exact: true }).selectOption('de');
    await expect(status).toHaveText('');
    await axe();
    await expect(page.locator('#save-status')).toContainText('Saved', { timeout: 15_000 });
    await publish(page);
    await expect(translation.locator('option:checked')).toHaveText('A pair');

    for (const theme of THEMES) {
        await page.goto(`/ein-paar?theme=${theme}`);
        await expect(page.getByRole('link', { name: 'Read in English' })).toBeVisible();
        await axe();
    }
    await page.getByRole('link', { name: 'Read in English' }).click();
    await expect(page).toHaveURL(/\/a-pair$/);
    await page.getByRole('link', { name: 'Auf Deutsch lesen' }).click();
    await expect(page).toHaveURL(/\/ein-paar$/);

    for (const editor of [german, english]) {
        await page.goto(editor);
        await page.evaluate((path) => document.querySelector(`form[action="${path}"]`).submit(), `${editor}/trash`);
        await expect(page).toHaveURL(/done=trashed/);
    }
    expect(problems).toEqual([]);
});
