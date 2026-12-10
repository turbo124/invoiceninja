import { readFile } from 'node:fs/promises';
import { expect, test, type Page } from '@playwright/test';

// Browser contract tests use the real checkout module and isolated Stripe/HTTP responses.
// StripeCardSurchargeTest covers the corresponding real tax/payment/allocation/ledger path.
let source: string;
let wait_source: string;
test.beforeAll(async () => {
    source = await readFile('resources/js/clients/payments/stripe-credit-card.js', 'utf8');
    wait_source = await readFile('resources/js/clients/wait.js', 'utf8');
});

type Options = { livewire?: boolean; saved?: boolean; three_ds?: boolean; failure?: boolean; disabled?: boolean; delayed?: boolean; lost_response?: boolean; expired?: boolean; declined?: boolean; processing?: boolean; in_progress?: boolean };
async function openCheckout(page: Page, options: Options = {}) {
    const calls: Array<Record<string, unknown>> = [];
    await page.route('http://surcharge.test/**', async route => {
        const url = new URL(route.request().url());
        if (url.pathname === '/surcharge') {
            const data = route.request().postDataJSON();
            calls.push(data);
            if (options.failure && calls.length === 1) {
                return route.fulfill({ status: 422, json: { message: 'Please retry the fee lookup.' } });
            }
            if (data.action === 'confirm' && calls.length === 2 && options.lost_response) return route.abort('failed');
            if (data.action === 'confirm' && calls.length === 2 && options.expired) {
                return route.fulfill({ status: 409, json: { message: 'The quote expired. Please review again.' } });
            }
            if (data.action === 'confirm' && calls.length === 2 && options.declined) {
                return route.fulfill({ status: 422, json: { message: 'Your card was declined.', requote: true } });
            }
            if (data.action === 'confirm' && calls.length === 2 && options.processing) {
                return route.fulfill({ json: { id: 'pi_test', status: 'processing', client_secret: 'pi_test_secret' } });
            }
            if (data.action === 'confirm' && calls.length === 2 && options.in_progress) {
                return route.fulfill({ status: 422, json: { message: 'Payment confirmation is already in progress.', requote: false } });
            }
            if (data.action === 'quote') {
                if (options.delayed) await new Promise(resolve => setTimeout(resolve, 300));
                const fallback = data.stripe_payment_method === 'pm_saved';
                return route.fulfill({ json: { quote_id: `quote-${calls.length}`, fee: fallback ? 5 : 2.4,
                    total: fallback ? 105 : 102.4, source: fallback ? 'invoice_ninja' : 'stripe',
                    formatted_fee: fallback ? '$5.00' : '$2.40', formatted_total: fallback ? '$105.00' : '$102.40' } });
            }
            return route.fulfill({ json: { id: 'pi_test', status: options.three_ds && !data.after_action ? 'requires_action' : 'succeeded', client_secret: 'pi_test_secret' } });
        }
        if (url.pathname === '/card.js') return route.fulfill({ contentType: 'text/javascript', body: source });
        if (url.pathname === '/wait') return route.fulfill({ contentType: 'text/javascript', body: wait_source });
        return route.fulfill({ contentType: 'text/html', body: `<!doctype html><html><head>
            <meta name="stripe-publishable-key" content="pk_test_local"><meta name="stripe-secret" content="pi_test_secret">
            <meta name="only-authorization" content=""><meta name="client-postal-code" content="1000">
            ${options.livewire ? '' : '<meta name="instant-payment" content="yes">'}
            ${options.disabled ? '' : '<meta name="stripe-card-surcharge-url" content="http://surcharge.test/surcharge">'}
            </head><body><div id="stripe-credit-card-payment">
            <form id="server-response"><input name="_token" value="csrf"><input name="company_gateway_id" value="1">
            <input name="payment_hash" value="hash"><input name="token" value=""><input name="gateway_response"><input name="store_card" value="false"></form>
            <div id="errors" hidden></div><div id="stripe--payment-container"><input id="cardholder-name" value="Cardholder"><div id="card-element"></div></div>
            <div id="save-card--container"></div><input type="radio" class="toggle-payment-with-token" data-token="pm_saved" name="payment-type">
            <input type="radio" id="toggle-payment-with-credit-card" name="payment-type">
            <div data-payment-fee>$5.00</div><div data-payment-total>$105.00</div>
            <div id="stripe-surcharge-review" data-review-label="Review payment fee" data-confirm-label="Confirm payment" hidden>
            <span data-surcharge-fee></span><span data-surcharge-total></span><p data-surcharge-processing hidden>Processing</p></div>
            <button id="pay-now"><svg class="hidden"></svg><span>Review payment fee</span></button></div>
            <script>
                window.__actions = []; window.__events = []; window.__submissions = [];
                window.Livewire = { dispatch: event => window.__events.push(event) };
                document.getElementById('server-response').submit = () => window.__submissions.push(JSON.parse(document.querySelector('[name=gateway_response]').value));
                window.Stripe = () => ({
                    elements: () => ({ create: () => ({ mount() {}, on: (event, cb) => window.__cardChanged = cb }) }),
                    createPaymentMethod: async () => ({ paymentMethod: { id: 'pm_new' } }),
                    handleCardAction: async secret => { window.__actions.push(secret); return { paymentIntent: { id: 'pi_test' } }; },
                    handleCardPayment: async () => { window.__actions.push('legacy'); return { paymentIntent: { id: 'pi_legacy' } }; }
                });
            </script><script type="module" src="/card.js"></script></body></html>` });
    });
    await page.goto('http://surcharge.test/checkout');
    await expect.poll(() => page.evaluate(() => typeof (window as any).__cardChanged)).toBe(options.disabled ? 'undefined' : 'function');
    await page.locator(options.saved ? '.toggle-payment-with-token' : '#toggle-payment-with-credit-card').click();
    return calls;
}

for (const livewire of [false, true]) {
    for (const saved of [false, true]) {
        test(`reviews and confirms ${saved ? 'saved' : 'new'} card in ${livewire ? 'Livewire' : 'classic'} checkout`, async ({ page }) => {
            const calls = await openCheckout(page, { livewire, saved });
            await page.locator('#pay-now').click();
            await expect(page.locator('#stripe-surcharge-review')).toBeVisible();
            await expect(page.locator('[data-surcharge-fee]')).toHaveText(saved ? '$5.00' : '$2.40');
            await expect(page.locator('[data-payment-total]')).toHaveText(saved ? '$105.00' : '$102.40');
            expect(calls).toHaveLength(1);
            expect(calls[0].stripe_payment_method).toBe(saved ? 'pm_saved' : 'pm_new');
            expect(await page.evaluate(() => (window as any).__submissions)).toEqual([]);
            await page.getByRole('button', { name: 'Confirm payment' }).click();
            await expect.poll(() => page.evaluate(() => (window as any).__submissions.length)).toBe(1);
            expect(calls[1]).toMatchObject({ action: 'confirm', quote_id: 'quote-1' });
        });
    }
}

test('changing cards clears acceptance and requires another review', async ({ page }) => {
    const calls = await openCheckout(page);
    await page.locator('#pay-now').click();
    await expect(page.locator('#stripe-surcharge-review')).toBeVisible();
    await page.locator('.toggle-payment-with-token').click();
    await expect(page.locator('#stripe-surcharge-review')).toBeHidden();
    await page.locator('#pay-now').click();
    await expect(page.locator('[data-surcharge-fee]')).toHaveText('$5.00');
    expect(calls.map(call => call.action)).toEqual(['quote', 'quote']);
});

test('3DS completes before submitting success', async ({ page }) => {
    const calls = await openCheckout(page, { three_ds: true });
    await page.locator('#pay-now').click();
    await page.getByRole('button', { name: 'Confirm payment' }).click();
    await expect.poll(() => page.evaluate(() => (window as any).__submissions.length)).toBe(1);
    expect(calls[2]).toMatchObject({ action: 'confirm', after_action: true });
    expect(await page.evaluate(() => (window as any).__actions)).toEqual(['pi_test_secret']);
});

test('failed fee lookup can be retried without charging', async ({ page }) => {
    const calls = await openCheckout(page, { failure: true });
    await page.locator('#pay-now').click();
    await expect(page.locator('#errors')).toHaveText('Please retry the fee lookup.');
    expect(await page.evaluate(() => (window as any).__submissions)).toEqual([]);
    await page.locator('#pay-now').click();
    await expect(page.locator('#stripe-surcharge-review')).toBeVisible();
    expect(calls.map(call => call.action)).toEqual(['quote', 'quote']);
});

test('card edits discard an in-flight quote', async ({ page }) => {
    const calls = await openCheckout(page, { delayed: true });
    await page.locator('#pay-now').click();
    await expect.poll(() => calls.length).toBe(1);
    await page.evaluate(() => (window as any).__cardChanged());
    await expect(page.locator('#pay-now')).toBeEnabled();
    await expect(page.locator('#stripe-surcharge-review')).toBeHidden();
    expect(calls[0].action).toBe('quote');
});

test('opt-out retains the legacy card confirmation', async ({ page }) => {
    await openCheckout(page, { disabled: true });
    await page.locator('#pay-now').click();
    await expect.poll(() => page.evaluate(() => (window as any).__submissions.length)).toBe(1);
    expect(await page.evaluate(() => (window as any).__actions)).toEqual(['legacy']);
});


test('lost confirmation response retries the same accepted quote', async ({ page }) => {
    const calls = await openCheckout(page, { lost_response: true });
    await page.locator('#pay-now').click();
    await page.getByRole('button', { name: 'Confirm payment' }).click();
    await expect(page.locator('#errors')).toBeVisible();
    await page.getByRole('button', { name: 'Confirm payment' }).click();
    await expect.poll(() => page.evaluate(() => (window as any).__submissions.length)).toBe(1);
    expect(calls[1].quote_id).toBe(calls[2].quote_id);
});

test('expired quote returns to fee review before another confirmation', async ({ page }) => {
    const calls = await openCheckout(page, { expired: true });
    await page.locator('#pay-now').click();
    await page.getByRole('button', { name: 'Confirm payment' }).click();
    await expect(page.getByRole('button', { name: 'Review payment fee' })).toBeVisible();
    await expect(page.locator('#stripe-surcharge-review')).toBeHidden();
    await page.locator('#pay-now').click();
    await expect(page.locator('#stripe-surcharge-review')).toBeVisible();
    expect(calls.map(call => call.action)).toEqual(['quote', 'confirm', 'quote']);
});

test('card decline displays the reason and requires a new quote', async ({ page }) => {
    const calls = await openCheckout(page, { declined: true });
    await page.locator('#pay-now').click();
    await page.getByRole('button', { name: 'Confirm payment' }).click();
    await expect(page.locator('#errors')).toHaveText('Your card was declined.');
    await expect(page.getByRole('button', { name: 'Review payment fee' })).toBeVisible();
    expect(await page.evaluate(() => (window as any).__submissions)).toEqual([]);
    await page.locator('#pay-now').click();
    await page.getByRole('button', { name: 'Confirm payment' }).click();
    await expect.poll(() => page.evaluate(() => (window as any).__submissions.length)).toBe(1);
    expect(calls.map(call => call.action)).toEqual(['quote', 'confirm', 'quote', 'confirm']);
});

test('processing confirmation waits without showing failure or submitting success', async ({ page }) => {
    const calls = await openCheckout(page, { processing: true });
    await page.locator('#pay-now').click();
    await page.getByRole('button', { name: 'Confirm payment' }).click();
    await expect(page.locator('[data-surcharge-processing]')).toBeVisible();
    await expect(page.locator('#errors')).toBeHidden();
    expect(await page.evaluate(() => (window as any).__submissions)).toEqual([]);
    await page.getByRole('button', { name: 'Confirm payment' }).click();
    await expect.poll(() => page.evaluate(() => (window as any).__submissions.length)).toBe(1);
    expect(calls[1].quote_id).toBe(calls[2].quote_id);
});

test('a concurrent confirmation response retains the quote for retry', async ({ page }) => {
    const calls = await openCheckout(page, { in_progress: true });
    await page.locator('#pay-now').click();
    await page.getByRole('button', { name: 'Confirm payment' }).click();
    await expect(page.locator('#errors')).toBeVisible();
    await expect(page.locator('#stripe-surcharge-review')).toBeVisible();
    await page.getByRole('button', { name: 'Confirm payment' }).click();
    await expect.poll(() => page.evaluate(() => (window as any).__submissions.length)).toBe(1);
    expect(calls[1].quote_id).toBe(calls[2].quote_id);
});
