import { execFileSync } from 'node:child_process';

import { AxeBuilder } from '@axe-core/playwright';
import { expect, test } from '@playwright/test';

const THEMES = ['decree', 'broadsheet', 'quiet', 'almanac', 'terminal', 'zine', 'blueprint', 'gallery'];

// The admin is signed in, so ?theme= previews each theme without applying it.
for (const colorScheme of ['light', 'dark']) {
    test.describe(`in ${colorScheme}`, () => {
        test.use({ colorScheme });

        for (const theme of THEMES) {
            test(`${theme} meets WCAG AA on the pages readers see`, async ({ page }) => {
                const problems = [];
                const check = async (path) => {
                    await page.goto(path);
                    await expect(page.locator('body')).toHaveClass(`theme-${theme}`);
                    await page.evaluate(() => document.fonts.ready);
                    const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
                    problems.push(...result.violations.flatMap((violation) => violation.nodes.map(
                        (node) => `${path} ${violation.id}: ${node.target.join(' ')} ${node.any.map((check) => check.message).join('; ')}`,
                    )));
                };

                // The home page, then an article with whatever the earlier tests left on it.
                await check(`/?theme=${theme}`);
                const first = page.locator('.articles h2 a').first();
                const article = await first.getAttribute('href');
                // Its longest word: a short one may be a stop word, which the search ignores.
                const word = ((await first.textContent()) ?? '').split(/[^\p{L}\p{N}]+/u).sort((a, b) => b.length - a.length)[0] ?? '';
                await check(`${article}?theme=${theme}`);

                // An article with previous, next and related articles (tagged in 1-editor and 2-media).
                await check(`/published-one?theme=${theme}`);
                await expect(page.locator('.article-nav a')).toHaveCount(2);
                await expect(page.locator('.related-item')).toHaveCount(3);
                await expect(page.locator('.related .article-cover-thumb')).toHaveCount(1);
                await expect(page.locator('.article-meta .reading-time')).toHaveText(/^1 (min read|Min\. Lesezeit)$/);

                // A list with its pager, a search with results, and the sign-in page.
                await check(`/archive?theme=${theme}`);
                await check(`/search?q=${encodeURIComponent(word)}&theme=${theme}`);
                await expect(page.locator('.search-results li').first()).toBeVisible();
                await check(`/login?theme=${theme}`);
                // The error page, through an article address that doesn't exist, so the
                // preview has applied by the time the 404 is drawn.
                await check(`/no-such-article-${theme}?theme=${theme}`);
                await expect(page.locator('main h1')).toHaveText('Not found');

                expect(problems).toEqual([]);
            });
        }
    });
}

test('the theme picker shows every theme and applies one', async ({ page }) => {
    await page.goto('/admin/themes');
    await expect(page.locator('.theme-card iframe')).toHaveCount(THEMES.length);

    await page.getByRole('button', { name: 'Use Quiet' }).click();
    await expect(page.getByRole('status')).toContainText('Readers now see Quiet');
    await page.goto('/archive');
    await expect(page.locator('body')).toHaveClass('theme-quiet');

    // Back to the default, for the tests after this one.
    await page.goto('/admin/themes');
    await page.getByRole('button', { name: 'Use Decree' }).click();
    await expect(page.getByRole('status')).toContainText('Readers now see Decree');
});

// A theme from outside the release: uploaded, looked at, used and removed.
test('an uploaded theme brings its own look and mark', async ({ page }) => {
    const refused = [];
    page.on('console', (message) => {
        if (message.type() === 'error') {
            refused.push(message.text());
        }
    });
    const zip = test.info().outputPath('harbour.zip');
    execFileSync('php', ['tests/fixtures/zip.php', 'tests/fixtures/theme-harbour', zip]);

    await page.goto('/admin/themes');
    await page.getByLabel('Theme package').setInputFiles(zip);
    await page.getByRole('button', { name: 'Upload the theme' }).click();
    await expect(page.getByRole('status')).toContainText('Uploaded.');
    await expect(page.locator('.theme-card iframe')).toHaveCount(THEMES.length + 1);

    // Only the admin sees it so far, with its stylesheet, its mark and the word beside it.
    await page.goto('/?theme=harbour');
    await expect(page.locator('body')).toHaveClass('theme-harbour');
    await expect(page.locator('body')).toHaveCSS('background-color', 'rgb(16, 32, 48)');
    await expect(page.locator('.theme-mark')).toHaveAttribute('href', 'https://harbour.example/');
    expect(await page.locator('.theme-mark img').evaluate((image) => image.complete && image.naturalWidth > 0)).toBe(true);
    await expect(page.locator('.site-title a')).toHaveText('The Log');
    await expect(page.locator('.site-title a')).toHaveAttribute('href', '/');

    await page.goto('/admin/themes');
    await page.getByRole('button', { name: 'Use Harbour' }).click();
    await expect(page.getByRole('status')).toContainText('Readers now see Harbour');
    await expect(page.getByRole('button', { name: 'Remove Harbour' })).toHaveCount(0);
    await page.getByRole('button', { name: 'Use Decree' }).click();
    await page.getByRole('button', { name: 'Remove Harbour' }).click();
    await expect(page.getByRole('status')).toContainText('Removed.');
    await expect(page.locator('.theme-card iframe')).toHaveCount(THEMES.length);
    expect(refused).toEqual([]);

    await page.goto('/?theme=quiet');
    await expect(page.locator('.theme-mark')).toHaveCount(0);
});
