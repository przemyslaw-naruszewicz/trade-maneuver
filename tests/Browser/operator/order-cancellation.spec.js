import { expect, test } from '@playwright/test';
import { expectToMatchMockup } from '../support/mockup.js';
import { storeTheme } from '../support/operator.js';

// BrowserTestOrderSeeder creates the two DEMO_E orders of orders.html: one approved with the limit price 14.05 EUR for
// 14 units, of which one step of the simulated broker fills 5 before the operator cancels it, so that it stays
// cancelling; and one approved with the limit price 14.20 EUR for 14 units, of which the simulated broker fills 5 at its
// first step and cancels the rest on its own at its second. These tests open and close cancel confirmations, which
// changes no order.
const openRow = 'tr:has(.status-open):has(.meter-fill)';
const unfilledOpenRow = 'tr:has(.status-open):not(:has(.meter-fill))';
const approvedRow = 'tr:has(.status-approved)';
const confirmation = (question) => `tr.inline-confirm:has(p:text-is("${question}"))`;
const openQuestion = 'Cancel the open order for DEMO_B?';
const approvedQuestion = 'Cancel the approved order for DEMO_A?';
const livewireUpdate = /\/livewire[^/]*\/update$/;

// Each Cancel button names its order for assistive technology.
async function openCancellation(page, row, symbol, question) {
    await page.locator(row).getByRole('button', { name: `Cancel the order for ${symbol}` }).click();
    await expect(page.locator(confirmation(question))).toBeVisible();
}

for (const theme of ['light', 'dark']) {
    test(`the status badge with its reason and the execution progress of the cancelling DEMO_E row match orders.html in the ${theme} theme`, async ({ page }) => {
        await storeTheme(page, theme);
        await page.goto('/orders');

        const row = 'tr:has(.status-cancelling)';
        const cell = (column) => page.locator(`${row} > td:nth-child(${column})`);
        await expect(cell(1)).toHaveText('DEMO_EDEMO');
        await expect(cell(2).locator('.status')).toHaveText('Cancelling');
        await expect(cell(2).locator('.note')).toHaveText('Reason: operator');
        await expect(cell(3)).toHaveText('Partial, 5 of 14');
        await expect(cell(4)).toHaveText('14.05 EUR');
        await expect(cell(6)).toHaveText('');
        for (const selector of [`${row} .status-cancelling`, `${row} > td:nth-child(2) > .note`, `${row} .meter`]) {
            await expectToMatchMockup(page, 'orders.html', { theme, selector, pinned: true });
        }
    });

    test(`the status badge and execution progress of the DEMO_E row that the broker cancelled match orders.html in the ${theme} theme`, async ({ page }) => {
        await storeTheme(page, theme);
        await page.goto('/orders');

        const row = 'tr:has(.status-cancelled)';
        const cell = (column) => page.locator(`${row} > td:nth-child(${column})`);
        await expect(cell(1)).toHaveText('DEMO_EDEMO');
        await expect(cell(2)).toHaveText('Cancelled');
        await expect(cell(3)).toHaveText('Partial, 5 of 14');
        await expect(cell(4)).toHaveText('14.20 EUR');
        for (const selector of [`${row} .status-cancelled`, `${row} .meter`]) {
            await expectToMatchMockup(page, 'orders.html', { theme, selector, pinned: true });
        }
    });

    test(`the Cancel buttons of the open DEMO_B and DEMO_C rows and the approved DEMO_A row match orders.html in the ${theme} theme`, async ({ page }) => {
        await storeTheme(page, theme);
        await page.goto('/orders');

        for (const [row, symbol] of [[openRow, 'DEMO_B'], [unfilledOpenRow, 'DEMO_C'], [approvedRow, 'DEMO_A']]) {
            await expect(page.locator(`${row} > td:nth-child(1)`)).toHaveText(`${symbol}DEMO`);
            await expect(page.locator(`${row} > td:last-child > .btn`)).toHaveText('Cancel');
            await expectToMatchMockup(page, 'orders.html', { theme, selector: `${row} > td:last-child > .btn`, pinned: true });
        }
    });

    test(`the cancel confirmations of the open DEMO_B and the approved DEMO_A orders match order-actions.html in the ${theme} theme`, async ({ page }) => {
        await storeTheme(page, theme);
        await page.goto('/orders');
        await openCancellation(page, openRow, 'DEMO_B', openQuestion);
        await openCancellation(page, approvedRow, 'DEMO_A', approvedQuestion);

        await expect(page.locator(confirmation(openQuestion))).toContainText('Trade Maneuver requests cancellation at the broker. 12 of 28 are already executed and stay executed.');
        await expect(page.locator(confirmation(approvedQuestion))).toContainText('It has not been submitted, so it never reaches the broker.');
        // While its confirmation is open, the order's row has no Cancel button, as in the mockup.
        await expect(page.locator(`${openRow} > td:last-child`)).toHaveText('');
        await expect(page.locator(`${approvedRow} > td:last-child`)).toHaveText('');
        for (const question of [openQuestion, approvedQuestion]) {
            await expectToMatchMockup(page, 'order-actions.html', { theme, selector: `${confirmation(question)} > td` });
        }
    });
}

test('Keep order closes the cancel confirmation and leaves the order unchanged', async ({ page }) => {
    await page.goto('/orders');
    await openCancellation(page, approvedRow, 'DEMO_A', approvedQuestion);

    const update = page.waitForResponse(livewireUpdate);
    await page.locator(confirmation(approvedQuestion)).getByRole('button', { name: 'Keep order' }).click();
    await update;

    await expect(page.locator(confirmation(approvedQuestion))).toHaveCount(0);
    await expect(page.locator(`${approvedRow} .status`)).toHaveText('Approved');
    await expect(page.locator(`${approvedRow} > td:last-child > .btn`)).toHaveText('Cancel');
});

test('after 30 seconds, an update keeps the open cancel confirmation', async ({ page }) => {
    await page.clock.install();
    await page.goto('/orders');
    await openCancellation(page, openRow, 'DEMO_B', openQuestion);
    const lastUpdate = page.locator('.live-status');
    const lastUpdateBefore = await lastUpdate.textContent();
    // The server renders the last update time to the second, and Playwright's clock does not move the server's.
    await page.waitForTimeout(1100);

    const update = page.waitForResponse(livewireUpdate);
    await page.clock.runFor(30 * 1000);
    await update;

    await expect(lastUpdate).not.toHaveText(lastUpdateBefore);
    await expect(page.locator(confirmation(openQuestion))).toBeVisible();
    await expect(page.locator(confirmation(openQuestion)).getByRole('button', { name: 'Cancel order' })).toBeVisible();
});
