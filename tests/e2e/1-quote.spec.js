import { AxeBuilder } from '@axe-core/playwright';
import { expect, test } from '@playwright/test';

const THEMES = ['decree', 'broadsheet', 'quiet', 'almanac', 'terminal', 'zine', 'blueprint', 'gallery', 'station'];

// The editor takes over a click's cursor a moment later, so typing must wait for it.
const clickInto = async (page, locator) => {
    await locator.click();
    await page.waitForTimeout(150);
};

// Its article goes to the trash at the end, so later tests don't meet it.
test('writes quotes with a source, which readers see in a box', async ({ page }) => {
    const problems = [];
    page.on('pageerror', (error) => problems.push(error.message));
    const axe = async () => {
        await page.evaluate(() => document.fonts.ready);
        const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
        problems.push(...result.violations.flatMap((violation) => violation.nodes.map((node) => `${page.url()} ${violation.id}: ${node.target.join(' ')}`)));
    };

    await page.goto('/admin/articles');
    await page.getByRole('button', { name: 'New article' }).click();
    const body = page.locator('.ProseMirror');
    await expect(body).toBeVisible();
    await page.getByLabel('Title').fill('Some quotes');

    // The button puts a quote below the text the cursor is in, and Enter twice leaves it.
    await clickInto(page, body);
    await page.keyboard.type('She said:');
    await page.locator('#quote-insert').click();
    await page.keyboard.type('First thought');
    await page.keyboard.press('Enter');
    await page.keyboard.type('Second thought');
    await page.keyboard.press('Enter');
    await page.keyboard.press('Enter');
    await page.keyboard.type('Back to my own words');
    const quotes = page.locator('.editor-quote');
    await expect(quotes).toHaveCount(1);
    await expect(quotes.locator('blockquote p')).toHaveText(['First thought', 'Second thought']);
    await expect(body.locator('> p').first()).toHaveText('She said:');

    // The source, with a word put in the middle: the cursor must stay where it was.
    const source = quotes.first().getByLabel('Source (optional)');
    await source.fill('Ada Lovelace');
    await source.press('Home');
    await source.pressSequentially('Dr ');
    await expect(source).toHaveValue('Dr Ada Lovelace');

    // Selected text becomes a quote where it stands.
    await clickInto(page, body.getByText('Back to my own words'));
    await page.keyboard.press('End');
    await page.keyboard.press('Shift+Home');
    await page.locator('#quote-insert').click();
    await expect(quotes).toHaveCount(2);
    await expect(quotes.nth(1).locator('blockquote')).toHaveText('Back to my own words');
    await axe();

    await expect(page.locator('#save-status')).toContainText('Saved', { timeout: 15_000 });
    await page.reload();
    await expect(source).toHaveValue('Dr Ada Lovelace');
    await page.locator('#publish').click();
    await expect(page.getByRole('link', { name: 'View', exact: true })).toBeVisible();
    await page.waitForLoadState('load');
    const editor = page.url();

    for (const theme of THEMES) {
        await page.goto(`/some-quotes?theme=${theme}`);
        await expect(page.locator('.quote')).toHaveCount(2);
        await expect(page.locator('.quote figcaption')).toHaveText(['Dr Ada Lovelace']);
        await axe();
    }
    // A new article is German unless chosen otherwise, and so is its mark.
    expect(await page.locator('.quote').first().evaluate((quote) => getComputedStyle(quote, '::before').content)).toContain('„');

    const id = new URL(editor).pathname.split('/').pop();
    await page.goto(editor);
    await page.evaluate((path) => document.querySelector(`form[action="${path}"]`).submit(), `/admin/articles/${id}/trash`);
    await expect(page).toHaveURL(/done=trashed/);
    expect(problems).toEqual([]);
});
