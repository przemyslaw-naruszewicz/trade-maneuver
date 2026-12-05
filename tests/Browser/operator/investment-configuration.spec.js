import { expect, test } from '@playwright/test';
import { expectToMatchMockup } from '../support/mockup.js';
import { storeTheme } from '../support/operator.js';

// BrowserTestOrderSeeder creates the investment configuration of investment-configuration.html: demo-eur with
// DEMO-ACC-001, 200.00 EUR, 0.50 %, and demo-analytics, and the e2e registry also holds demo-analytics-2. These tests
// save nothing: the save with invalid input is refused.
const orderAmountField = 'div:has(> label[for="order-amount"])';
const toleranceField = 'div:has(> label[for="limit-price-tolerance"])';

// The mockup pages also show elements of other tasks, so only the elements this task builds are compared.
const screenElements = {
    'page title': '.page-title',
    'read-only values': 'dl:has(.read-only-value)',
    'order amount field': orderAmountField,
    'limit price tolerance field': toleranceField,
    'authorized analytics applications': 'fieldset',
    'Save changes button': '.btn-primary:has-text("Save changes")',
};

async function expectSeededValues(page) {
    await expect(page.getByLabel('Order amount')).toHaveValue('200.00');
    await expect(page.getByLabel('Limit price tolerance')).toHaveValue('0.50');
    await expect(page.getByLabel('demo-analytics', { exact: true })).toBeChecked();
    await expect(page.getByLabel('demo-analytics-2', { exact: true })).not.toBeChecked();
}

test('the screen shows the seeded investment configuration', async ({ page }) => {
    await page.goto('/investment-configuration');

    await expect(page.locator('dl:has(.read-only-value) dd')).toHaveText(['demo-eur', 'EUR', 'DEMO-ACC-001']);
    await expectSeededValues(page);
});

for (const theme of ['light', 'dark']) {
    for (const [element, selector] of Object.entries(screenElements)) {
        test(`the screen's ${element} matches investment-configuration.html in the ${theme} theme`, async ({ page }) => {
            await storeTheme(page, theme);
            await page.goto('/investment-configuration');
            await expectSeededValues(page);

            await expectToMatchMockup(page, 'investment-configuration.html', { theme, selector });
        });
    }

    test(`the start page's Investment configuration navigation entry matches start.html in the ${theme} theme`, async ({ page }) => {
        await storeTheme(page, theme);
        await page.goto('/');

        await expectToMatchMockup(page, 'start.html', { theme, selector: '.nav-link:has-text("Investment configuration")' });
    });

    test(`saving 0.00 EUR and 7.50 % shows the field errors of investment-configuration-errors.html in the ${theme} theme and saves nothing`, async ({ page }) => {
        await storeTheme(page, theme);
        await page.goto('/investment-configuration');
        await page.getByLabel('Order amount').fill('0.00');
        await page.getByLabel('Limit price tolerance').fill('7.50');

        await page.getByRole('button', { name: 'Save changes' }).click();

        await expect(page.locator('#order-amount-error')).toHaveText('Enter an amount greater than zero.');
        await expect(page.locator('#limit-price-tolerance-error')).toHaveText('Enter a value from 0 % to 5 %.');
        await page.getByLabel('Limit price tolerance').blur();
        await expectToMatchMockup(page, 'investment-configuration-errors.html', { theme, selector: orderAmountField });
        await expectToMatchMockup(page, 'investment-configuration-errors.html', { theme, selector: toleranceField });

        await page.reload();
        await expectSeededValues(page);
    });
}
