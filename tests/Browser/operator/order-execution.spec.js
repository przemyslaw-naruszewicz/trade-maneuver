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

// BrowserTestOrderSeeder also creates the rejected DEMO_D order of orders.html, approved with the limit price 21.30 EUR
// for 9 units, which the simulated broker rejects on submission.
for (const theme of ['light', 'dark']) {
    test(`the status badge and execution progress of the rejected DEMO_D row match orders.html in the ${theme} theme`, async ({ page }) => {
        await storeTheme(page, theme);
        await page.goto('/orders');

        const cell = (column) => page.locator(`tr:has(.status-rejected) > td:nth-child(${column})`);
        await expect(cell(1)).toHaveText('DEMO_DDEMO');
        await expect(cell(2)).toHaveText('Rejected');
        await expect(cell(3)).toHaveText('None, 0 of 9');
        await expect(cell(4)).toHaveText('21.30 EUR');
        for (const selector of ['.status-rejected', 'tr:has(.status-rejected) .meter']) {
            await expectToMatchMockup(page, 'orders.html', { theme, selector, pinned: true });
        }
    });
}

// BrowserTestOrderSeeder also creates the open DEMO_B order of orders.html, approved with the limit price 7.12 EUR for
// 28 units, of which the simulated broker's step fills 12. In orders.html the row is also marked as recently changed
// and notes its change time, which a seeded order does not show, so the comparison leaves both out: the badge and the
// meter are compared on their own. The selector picks the open row with executed units on both pages.
for (const theme of ['light', 'dark']) {
    test(`the status badge and execution progress of the open DEMO_B row match orders.html in the ${theme} theme`, async ({ page }) => {
        await storeTheme(page, theme);
        await page.goto('/orders');

        const row = 'tr:has(.status-open):has(.meter-fill)';
        const cell = (column) => page.locator(`${row} > td:nth-child(${column})`);
        await expect(cell(1)).toHaveText('DEMO_BDEMO');
        await expect(cell(2)).toHaveText('Open');
        await expect(cell(3)).toHaveText('Partial, 12 of 28');
        await expect(cell(4)).toHaveText('7.12 EUR');
        for (const selector of [`${row} .status-open`, `${row} .meter`]) {
            await expectToMatchMockup(page, 'orders.html', { theme, selector, pinned: true });
        }
    });
}

// BrowserTestOrderSeeder approves the DEMO_A order of orders.html with the limit price 11.05 EUR for 18 units. The e2e
// environment configures DEMO without trading days, so no trading session is open and the order waits for one.
for (const theme of ['light', 'dark']) {
    test(`the status badge with its note and the execution progress of the approved DEMO_A row match orders.html in the ${theme} theme`, async ({ page }) => {
        await storeTheme(page, theme);
        await page.goto('/orders');

        const row = 'tr:has(.status-approved)';
        const cell = (column) => page.locator(`${row} > td:nth-child(${column})`);
        await expect(cell(1)).toHaveText('DEMO_ADEMO');
        await expect(cell(2).locator('.status')).toHaveText('Approved');
        await expect(cell(2).locator('.note')).toHaveText('Waiting for a trading session');
        await expect(cell(3)).toHaveText('None, 0 of 18');
        await expect(cell(4)).toHaveText('11.05 EUR');
        for (const selector of [`${row} .status-approved`, `${row} > td:nth-child(2) > .note`, `${row} .meter`]) {
            await expectToMatchMockup(page, 'orders.html', { theme, selector, pinned: true });
        }
    });
}

// BrowserTestOrderSeeder also creates the expired DEMO_B order of orders.html: approved with the limit price 6.60 EUR
// for 30 units, of which two steps of the simulated broker fill 16 before its signal validity ends and the simulated
// broker cancels the rest.
for (const theme of ['light', 'dark']) {
    test(`the status badge and execution progress of the expired DEMO_B row match orders.html in the ${theme} theme`, async ({ page }) => {
        await storeTheme(page, theme);
        await page.goto('/orders');

        const row = 'tr:has(.status-expired)';
        const cell = (column) => page.locator(`${row} > td:nth-child(${column})`);
        await expect(cell(1)).toHaveText('DEMO_BDEMO');
        await expect(cell(2)).toHaveText('Expired');
        await expect(cell(3)).toHaveText('Partial, 16 of 30');
        await expect(cell(4)).toHaveText('6.60 EUR');
        for (const selector of [`${row} .status-expired`, `${row} .meter`]) {
            await expectToMatchMockup(page, 'orders.html', { theme, selector, pinned: true });
        }
    });
}

// BrowserTestOrderSeeder also creates the lapsed DEMO_A order of orders.html, at the proposed limit price of 10.30 EUR
// for 19 units, whose signal validity ends before the operator decides.
for (const theme of ['light', 'dark']) {
    test(`the status badge and execution progress of the lapsed DEMO_A row match orders.html in the ${theme} theme`, async ({ page }) => {
        await storeTheme(page, theme);
        await page.goto('/orders');

        const row = 'tr:has(.status-lapsed)';
        const cell = (column) => page.locator(`${row} > td:nth-child(${column})`);
        await expect(cell(1)).toHaveText('DEMO_ADEMO');
        await expect(cell(2)).toHaveText('Lapsed');
        await expect(cell(3)).toHaveText('None, 0 of 19');
        await expect(cell(4)).toHaveText('10.30 EUR');
        for (const selector of [`${row} .status-lapsed`, `${row} .meter`]) {
            await expectToMatchMockup(page, 'orders.html', { theme, selector, pinned: true });
        }
    });
}

// BrowserTestOrderSeeder also creates the open DEMO_C order of orders.html, approved with the limit price 27.40 EUR for
// 7 units, which the simulated broker never fills. The selector picks the open row with no executed units on both
// pages.
for (const theme of ['light', 'dark']) {
    test(`the status badge and execution progress of the open DEMO_C row with no fill match orders.html in the ${theme} theme`, async ({ page }) => {
        await storeTheme(page, theme);
        await page.goto('/orders');

        const row = 'tr:has(.status-open):not(:has(.meter-fill))';
        const cell = (column) => page.locator(`${row} > td:nth-child(${column})`);
        await expect(cell(1)).toHaveText('DEMO_CDEMO');
        await expect(cell(2)).toHaveText('Open');
        await expect(cell(3)).toHaveText('None, 0 of 7');
        await expect(cell(4)).toHaveText('27.40 EUR');
        for (const selector of [`${row} .status-open`, `${row} .meter`]) {
            await expectToMatchMockup(page, 'orders.html', { theme, selector, pinned: true });
        }
    });
}

// BrowserTestOrderSeeder also creates the submitting DEMO_F order of orders.html, approved with the limit price 16.58 EUR
// for 12 units, whose submission response the simulated broker loses. The time submission started depends on the run,
// so an assertion checks its note, which stays out of the comparison.
for (const theme of ['light', 'dark']) {
    test(`the status badge and execution progress of the submitting DEMO_F row match orders.html in the ${theme} theme`, async ({ page }) => {
        await storeTheme(page, theme);
        await page.goto('/orders');

        const row = 'tr:has(.status-submitting)';
        const cell = (column) => page.locator(`${row} > td:nth-child(${column})`);
        await expect(cell(1)).toHaveText('DEMO_FDEMO');
        await expect(cell(2).locator('.status')).toHaveText('Submitting');
        await expect(cell(2).locator('.note')).toHaveText(/^Since \d\d:\d\d:\d\d UTC$/);
        await expect(cell(3)).toHaveText('None, 0 of 12');
        await expect(cell(4)).toHaveText('16.58 EUR');
        for (const selector of [`${row} .status-submitting`, `${row} .meter`]) {
            await expectToMatchMockup(page, 'orders.html', { theme, selector, pinned: true });
        }
    });
}
