import { expect, test } from '@playwright/test';
import { expectToMatchMockup } from '../support/mockup.js';
import { storeTheme } from '../support/operator.js';

// BrowserTestOrderSeeder also creates the filled DEMO_A order of orders.html: approved with the limit price 10.38 EUR
// for 19 units, then submitted to the simulated broker, which fills it completely.
for (const theme of ['light', 'dark']) {
    test(`the status badge and execution progress of the filled DEMO_A row match orders.html in the ${theme} theme`, async ({ page }) => {
        await storeTheme(page, theme);
        await page.goto('/orders');

        // The table cells take their size from the mockup's other rows and columns, so the badge and the meter are
        // compared, each pinned to the same position on both pages, and the texts of the row are checked.
        const cell = (column) => page.locator(`tr:has(.status-filled) > td:nth-child(${column})`);
        await expect(cell(1)).toHaveText('DEMO_ADEMO');
        await expect(cell(2)).toHaveText('Filled');
        await expect(cell(3)).toHaveText('Complete, 19 of 19');
        await expect(cell(4)).toHaveText('10.38 EUR');
        for (const selector of ['.status-filled', 'tr:has(.status-filled) .meter']) {
            await expectToMatchMockup(page, 'orders.html', { theme, selector, pinned: true });
        }
    });
}
