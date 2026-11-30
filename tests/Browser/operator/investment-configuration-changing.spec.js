import { expect, test } from '@playwright/test';
import { expectToMatchMockup } from '../support/mockup.js';

// This test saves the seeded investment configuration, so it runs after the other panel tests, which expect the
// seeded values: 200.00 EUR and 0.50 %.
const livewireUpdate = /\/livewire[^/]*\/update$/;

async function save(page) {
    const update = page.waitForResponse(livewireUpdate);
    await page.getByRole('button', { name: 'Save changes' }).click();
    await update;
}

test('after a save in one page, a save from a page opened before it says that the investment configuration changed', async ({ context }) => {
    const first = await context.newPage();
    const second = await context.newPage();
    for (const page of [first, second]) {
        await page.goto('/investment-configuration');
        await expect(page.getByLabel('Order amount')).toHaveValue('200.00');
    }

    await first.getByLabel('Order amount').fill('250.00');
    await save(first);
    await second.getByLabel('Limit price tolerance').fill('1.00');
    await save(second);

    const notice = second.locator('.notice[role="alert"]');
    await expect(notice.locator('p')).toHaveText('This investment configuration changed after you opened it, so nothing was saved. Reload to see the current values.');
    await expectToMatchMockup(second, 'investment-configuration-errors.html', { theme: 'light', selector: '.notice[role="alert"]' });

    await second.getByRole('button', { name: 'Switch theme' }).click();
    await expect(second.locator('html')).toHaveAttribute('data-theme', 'dark');
    await expectToMatchMockup(second, 'investment-configuration-errors.html', { theme: 'dark', selector: '.notice[role="alert"]' });

    await second.getByRole('link', { name: 'Reload' }).click();
    await expect(second.getByLabel('Order amount')).toHaveValue('250.00');
    await expect(second.getByLabel('Limit price tolerance')).toHaveValue('0.50');
});
