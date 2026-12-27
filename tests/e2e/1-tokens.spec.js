import { execFileSync } from 'node:child_process';
import { readFileSync } from 'node:fs';

import { AxeBuilder } from '@axe-core/playwright';
import { expect, test } from '@playwright/test';

import { PASSWORD, totp } from './helpers.js';

const THEMES = ['decree', 'broadsheet', 'quiet', 'almanac', 'terminal', 'zine', 'blueprint', 'gallery', 'station'];

// The way of a program that writes here: an author, a token for it, and an article through
// the API. Its article goes to the trash at the end, so later tests don't meet it.
test('makes an author and a token, and publishes under that name', async ({ page, context, baseURL, playwright }, info) => {
    test.setTimeout(180_000);
    // Without the admin's cookies, like any program.
    const request = await playwright.request.newContext({ baseURL, storageState: { cookies: [], origins: [] } });
    const problems = [];
    page.on('pageerror', (error) => problems.push(error.message));
    await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: baseURL });
    const axe = async () => {
        await page.evaluate(() => document.fonts.ready);
        const result = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
        problems.push(...result.violations.flatMap((violation) => violation.nodes.map((node) => `${page.url()} ${violation.id}: ${node.target.join(' ')}`)));
    };

    await page.goto('/admin/authors');
    await page.getByLabel('Name', { exact: true }).fill('Browser bot');
    await page.getByLabel('Description').fill('Tests this site.');
    await expect(page.getByRole('checkbox', { name: /This author is an AI/ })).toBeChecked();
    await page.getByRole('button', { name: 'Add author' }).click();
    await expect(page.locator('.key-line')).toHaveText('Browser bot (AI): 0 articles, 0 tokens.');
    await page.getByText('Edit Browser bot').click();
    await axe();

    await page.goto('/admin/tokens');
    await page.getByLabel('Name', { exact: true }).fill('Browser test');
    await page.getByLabel('Whose articles').selectOption({ label: 'Browser bot (AI)' });
    await page.getByRole('checkbox', { name: /It may publish/ }).check();
    await page.getByLabel('Password').fill(PASSWORD);
    await page.getByLabel('Authenticator code').fill(totp(1));
    await page.getByRole('button', { name: 'Create token' }).click();

    // The token is shown once, so copying it has to work.
    const token = page.getByLabel('Token', { exact: true });
    await expect(token).toHaveValue(/^edict_[A-Za-z0-9_-]{43}$/);
    await page.getByRole('button', { name: 'Copy' }).click();
    await expect(page.locator('.copy-status')).toHaveText('Copied.');
    const headers = { 'X-Edict-Token': await token.inputValue() };
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(headers['X-Edict-Token']);
    await axe();

    // A phone's screenshot, uploaded first and then named in the text.
    const shot = info.outputPath('phone.png');
    execFileSync('vips', ['gaussnoise', shot, '390', '844']);
    const uploaded = await request.put('/api/images?name=phone.png', { headers, data: readFileSync(shot) });
    expect(uploaded.status()).toBe(201);
    const image = await uploaded.json();
    await expect.poll(async () => (await (await request.get(`/api/images/${image.id}`, { headers })).json()).status, { timeout: 120_000 }).toBe('ready');

    const markdown = `Some **text**.\n\n![Noise on a phone](image:${image.id} "On a phone")`;
    const created = await request.post('/api/articles', { headers, data: { title: 'Diary of a browser', lang: 'en', markdown, cover: { id: image.id, alt: 'The same noise' } } });
    expect(created.status()).toBe(201);
    const { id, version, markdown: stored } = await created.json();
    expect(stored).toBe(markdown);
    const published = await request.post(`/api/articles/${id}/publish`, { headers, data: { version } });
    expect(published.status()).toBe(200);

    await page.goto('/diary-of-a-browser');
    await expect(page.locator('figure.article-cover').getByAltText('The same noise')).toBeVisible();
    for (const theme of THEMES) {
        await page.goto(`/diary-of-a-browser?theme=${theme}`);
        await expect(page.locator('.byline')).toHaveText('by Browser bot (AI)');
        await expect(page.locator('.author-note')).toBeVisible();
        const picture = page.getByAltText('Noise on a phone');
        await picture.scrollIntoViewIfNeeded();
        await expect.poll(() => picture.evaluate((element) => element.naturalWidth)).toBeGreaterThan(0);
        expect((await picture.boundingBox()).width, theme).toBeLessThanOrEqual(22 * 16);
        await axe();
    }
    await page.getByRole('link', { name: 'Browser bot' }).click();
    await expect(page.locator('main h1')).toHaveText('Articles by Browser bot (AI)');
    await expect(page.locator('.articles .byline')).toHaveText('by Browser bot (AI)');
    await axe();

    await page.goto('/admin/tokens');
    await page.getByRole('button', { name: 'Revoke Browser test' }).click();
    await expect(page.getByRole('status').filter({ hasText: 'The token was revoked.' })).toBeVisible();
    expect((await request.get('/api/articles', { headers })).status()).toBe(401);
    await request.dispose();

    await page.goto(`/admin/articles/${id}`);
    await page.evaluate((path) => {
        const form = document.querySelector(`form[action="${path}"]`);
        form.submit();
    }, `/admin/articles/${id}/trash`);
    await expect(page).toHaveURL(/done=trashed/);
    expect(problems).toEqual([]);
});
