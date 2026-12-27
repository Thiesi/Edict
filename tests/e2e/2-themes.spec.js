import { AxeBuilder } from '@axe-core/playwright';
import { expect, test } from '@playwright/test';

const THEMES = ['decree', 'broadsheet', 'quiet', 'almanac', 'terminal', 'zine', 'blueprint', 'gallery', 'station'];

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

// As on every station service: 48 px high, 10 px from the top, at the left edge of a
// centred box 1180 px wide with 16 px inside; up to 620 px, 38 px high at 16/10 px.
test('the station theme puts the network mark where every station service has it', async ({ page }) => {
    for (const [width, height] of [[1280, 48], [390, 38]]) {
        await page.setViewportSize({ width, height: 900 });
        await page.goto('/?theme=station');
        await expect(page.locator('.theme-mark')).toHaveAttribute('href', 'https://networkxxiii.de/');
        const box = await page.locator('.theme-mark img').boundingBox();
        // Without the space kept for a scroll bar, where the browser has one.
        const page_width = await page.evaluate(() => document.body.getBoundingClientRect().width);
        expect(Math.round(box.height)).toBe(height);
        expect(Math.round(box.y)).toBe(10);
        expect(box.x).toBeCloseTo(width > 620 ? (page_width - 1180) / 2 + 16 : 16, 0);
        // Beside it the theme's own word for this site, as the way home.
        await expect(page.locator('.site-title a')).toHaveAttribute('href', '/');
        await expect(page.locator('.site-title a')).toHaveText('Edict');
    }

    await page.goto('/?theme=quiet');
    await expect(page.locator('.theme-mark')).toHaveCount(0);
});
