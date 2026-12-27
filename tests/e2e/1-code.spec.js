import { AxeBuilder } from '@axe-core/playwright';
import { expect, test } from '@playwright/test';

const THEMES = ['decree', 'broadsheet', 'quiet', 'almanac', 'terminal', 'zine', 'blueprint', 'gallery', 'station'];

// The editor takes over a click's cursor a moment later, so typing must wait for it.
const clickInto = async (page, locator) => {
    await locator.click();
    await page.waitForTimeout(150);
};

// Its article goes to the trash at the end, so later tests don't meet it.
test('writes code blocks, which readers see in colour and can copy', async ({ page, context, baseURL }) => {
    const problems = [];
    page.on('pageerror', (error) => problems.push(error.message));
    await page.addInitScript(() => {
        document.addEventListener('securitypolicyviolation', (event) => console.error(`CSP ${event.violatedDirective} ${event.blockedURI}`));
    });
    page.on('console', (message) => message.text().startsWith('CSP') && problems.push(message.text()));
    await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: baseURL });
    const axe = async () => {
        await page.evaluate(() => document.fonts.ready);
        const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
        problems.push(...result.violations.flatMap((violation) => violation.nodes.map((node) => `${page.url()} ${violation.id}: ${node.target.join(' ')}`)));
    };

    await page.goto('/admin/articles');
    await page.getByRole('button', { name: 'New article' }).click();
    const body = page.locator('.ProseMirror');
    await expect(body).toBeVisible();
    await page.getByLabel('Title').fill('Some code');

    // The button puts a block below the text the cursor is in.
    await clickInto(page, body);
    await page.keyboard.type('Run this:');
    await page.locator('#code-insert').click();
    await page.keyboard.type('# a comment');
    await page.keyboard.press('Enter');
    // In code, a slash opens no menu.
    await page.keyboard.type('echo "hi" /etc');
    await expect(page.locator('.slash-menu')).toHaveCount(0);
    const blocks = page.locator('.editor-code');
    await expect(blocks).toHaveCount(1);
    await expect(blocks.first().locator('[class*="hljs-"]')).toHaveCount(0);
    await blocks.first().getByLabel('Language of this code').selectOption({ label: 'Shell script' });
    await expect(blocks.first().locator('.hljs-comment')).toHaveText('# a comment');

    // Selected lines become one block, and lose nothing.
    await clickInto(page, blocks.first().locator('code'));
    await page.keyboard.press('Control+End');
    await page.keyboard.press('ArrowDown');
    await page.keyboard.type('line <one>');
    await page.keyboard.press('Enter');
    await page.keyboard.type('line two');
    await page.keyboard.press('Shift+ArrowUp');
    await page.keyboard.press('Shift+Home');
    await page.locator('#bubble-menu').getByRole('button', { name: 'Code block' }).click();
    await expect(blocks).toHaveCount(2);
    await expect(blocks.nth(1).locator('code')).toHaveText('line <one>\nline two');
    await axe();

    await expect(page.locator('#save-status')).toContainText('Saved', { timeout: 15_000 });
    await page.reload();
    await expect(blocks.first().getByLabel('Language of this code')).toHaveValue('bash');
    await expect(blocks.first().locator('.hljs-string')).toHaveText('"hi"');
    await page.locator('#publish').click();
    await expect(page.getByRole('link', { name: 'View', exact: true })).toBeVisible();
    await page.waitForLoadState('load');
    const editor = page.url();

    for (const theme of THEMES) {
        await page.goto(`/some-code?theme=${theme}`);
        await expect(page.locator('.code-language').first()).toHaveText('Shell script');
        await expect(page.locator('.code-block .hljs-comment')).toHaveText('# a comment');
        await axe();
    }
    const copy = page.locator('.code-copy');
    await copy.nth(1).click();
    // In the article's language, which is German unless chosen otherwise.
    await expect(copy.nth(1)).toHaveText('Kopiert');
    await expect(copy.nth(1)).toHaveText('Kopieren');
    // Windows puts its own line ends on the clipboard.
    expect((await page.evaluate(() => navigator.clipboard.readText())).replaceAll('\r', '')).toBe('line <one>\nline two');

    await page.goto(editor);
    const id = new URL(editor).pathname.split('/').pop();
    await page.evaluate((path) => document.querySelector(`form[action="${path}"]`).submit(), `/admin/articles/${id}/trash`);
    await expect(page).toHaveURL(/done=trashed/);
    expect(problems).toEqual([]);
});
