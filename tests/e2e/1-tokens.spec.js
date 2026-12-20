import { AxeBuilder } from '@axe-core/playwright';
import { expect, test } from '@playwright/test';

import { PASSWORD, totp } from './helpers.js';

// The token is shown once, so copying it has to work.
test('creates an API token, copies it and revokes it', async ({ page, context, baseURL }) => {
    const problems = [];
    page.on('pageerror', (error) => problems.push(error.message));
    await context.grantPermissions(['clipboard-read', 'clipboard-write'], { origin: baseURL });

    await page.goto('/admin/tokens');
    await page.getByLabel('Name').fill('Browser test');
    await page.getByLabel('Password').fill(PASSWORD);
    await page.getByLabel('Authenticator code').fill(totp(1));
    await page.getByRole('button', { name: 'Create token' }).click();

    const token = page.getByLabel('Token', { exact: true });
    await expect(token).toHaveValue(/^edict_[A-Za-z0-9_-]{43}$/);
    await page.getByRole('button', { name: 'Copy' }).click();
    await expect(page.locator('.copy-status')).toHaveText('Copied.');
    expect(await page.evaluate(() => navigator.clipboard.readText())).toBe(await token.inputValue());

    const axe = await new AxeBuilder({ page }).withTags(['wcag2a', 'wcag2aa']).analyze();
    expect(axe.violations.map((violation) => violation.id)).toEqual([]);

    await page.getByRole('button', { name: 'Revoke Browser test' }).click();
    await expect(page.getByRole('status').filter({ hasText: 'The token was revoked.' })).toBeVisible();
    await expect(page.locator('.key-list')).toHaveCount(0);
    expect(problems).toEqual([]);
});
