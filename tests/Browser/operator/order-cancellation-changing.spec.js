import { expect, test } from '@playwright/test';

// This test cancels the seeded approved DEMO_A order, so it runs after the other panel tests, which expect it to be
// approved. An approved order has not reached the broker, so its cancellation ends it at once.
// The approved DEMO_A order is the only one at 11.05 EUR.
const approvedDemoA = 'tr:has(.status-approved):has-text("11.05 EUR")';
const confirmation = 'tr.inline-confirm:has(p:text-is("Cancel the approved order for DEMO_A?"))';
const livewireUpdate = /\/livewire[^/]*\/update$/;

test('Cancel order on the approved DEMO_A order lists it as cancelled', async ({ page }) => {
    await page.goto('/orders');
    await page.locator(approvedDemoA).getByRole('button', { name: 'Cancel the order for DEMO_A' }).click();
    await expect(page.locator(confirmation)).toBeVisible();

    const update = page.waitForResponse(livewireUpdate);
    await page.locator(confirmation).getByRole('button', { name: 'Cancel order' }).click();
    await update;

    await expect(page.locator(confirmation)).toHaveCount(0);
    await expect(page.locator(approvedDemoA)).toHaveCount(0);
    const cancelled = page.locator('#terminal-orders + * tr:has(.status-cancelled):has-text("11.05 EUR")');
    await expect(cancelled.locator('td:nth-child(1)')).toHaveText('DEMO_ADEMO');
    await expect(cancelled.locator('.status')).toHaveText('Cancelled');
    await expect(cancelled.locator('td:nth-child(3)')).toHaveText('None, 0 of 18');
});
