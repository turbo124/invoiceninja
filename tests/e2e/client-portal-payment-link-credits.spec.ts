import { expect, test as base, type Page } from '@playwright/test';
import { execFile, execFileSync } from 'node:child_process';
import { createServer } from 'node:http';
import { once } from 'node:events';
import { fileURLToPath } from 'node:url';

type Kind = 'recurring' | 'single';
const prices = { recurring: 100, single: 1 };
// The portal supports both direct and invitation-based receipt URLs.
const receiptUrls = {
    single: /\/client\/invoices?\/[^/?#]+/,
    recurring: /\/client\/recurring_invoices?\/[^/?#]+/,
};
type Setting = 'off' | 'option' | 'always';
type Scenario = {
    setting: Setting;
    credit: number;
    expired?: boolean;
    group?: Setting;
    override?: Setting;
    secondCredit?: number;
    gateway?: boolean;
};
type Buyer = {
    client: string;
    email: string;
    password: string;
};
type Customer = Buyer & {
    company: number;
    second: Buyer | null;
    links: Record<Kind, string>;
    effective: Setting;
};
type Outcome = 'pending' | 'failed' | 'complete' | 'settle';
type ProcessorResult = { id: string; status: Exclude<Outcome, 'settle'> };
type State = {
    orders: {
        id: string;
        link: string;
        client: string;
        available: number;
        checkout: {
            invoice: string;
            link: string;
            client: string;
            items: string[];
            paymentClient: string | null;
        }[];
        amount: number;
        balance: number;
        paid: boolean;
        deleted: boolean;
        applied: number;
        plan: string | null;
    }[];
    plans: { id: string; link: string; client: string; active: boolean }[];
    payments: number;
    remaining: number;
};
type Callback = {
    context: string;
    client: string;
    invoice: string;
    subscription: string;
    recurring_invoice?: string;
};
type Order = State['orders'][number];

const fixture = fileURLToPath(new URL('./payment-link-credit-fixture.php', import.meta.url));
function database<T>(input: object): T {
    return JSON.parse(
        execFileSync('php', [fixture], {
            encoding: 'utf8',
            input: JSON.stringify(input),
        })
    );
}

// Keep the local HTTP receiver responsive while the backend processes a gateway event.
async function runProcessor(input: object): Promise<ProcessorResult> {
    return new Promise((resolve, reject) => {
        const child = execFile('php', [fixture], { timeout: 20_000 }, (error, stdout) => {
            if (error) return reject(error);
            try {
                resolve(JSON.parse(stdout));
            } catch {
                reject(new Error('Processor fixture did not return payment state.'));
            }
        });
        child.stdin!.end(JSON.stringify(input));
    });
}

function expectBinding(order: Order, customer: Customer, kind: Kind, hasPayment: boolean) {
    const link = customer.links[kind];
    expect(order.amount).toBe(prices[kind]);
    expect(order.link).toBe(link);
    expect(order.client).toBe(customer.client);
    expect(order.checkout).toEqual([
        {
            invoice: order.id,
            client: customer.client,
            link,
            items: [order.id],
            paymentClient: hasPayment ? customer.client : null,
        },
    ]);
}

function expectPurchase(event: Callback, order: Order, customer: Customer, kind: Kind) {
    expectBinding(order, customer, kind, true);
    expect(order).toMatchObject({ paid: true, deleted: false, balance: 0, applied: order.amount });
    expect(event).toMatchObject({
        context: kind + '_purchase',
        client: customer.client,
        invoice: order.id,
        subscription: customer.links[kind],
    });
    if (kind === 'recurring') {
        expect(order.plan).toBeTruthy();
        expect(event.recurring_invoice).toBe(order.plan);
    } else {
        expect(order.plan).toBeNull();
        expect(event.recurring_invoice).toBeUndefined();
    }
}

// The customer signs in and pays only through the rendered checkout controls.
// Keep the merchant endpoint local and count provisioning separately from eligibility.
const test = base.extend<{
    checkout: (options: Scenario) => Promise<{
        customer: Customer;
        state: () => State;
        purchases: Callback[];
        cleanup: () => void;
        guest: () => Customer;
        processor: (kind: Kind, outcome: Outcome) => Promise<ProcessorResult>;
    }>;
}>({
    checkout: async ({ baseURL, context }, use) => {
        const origin = new URL(baseURL!);
        expect(['localhost', '127.0.0.1']).toContain(origin.hostname);
        await context.route('**/*', (route) =>
            new URL(route.request().url()).origin === origin.origin
                ? route.continue()
                : route.abort()
        );

        const purchases: Callback[] = [];
        const receiver = createServer(async (req, res) => {
            let data = '';
            for await (const chunk of req) data += chunk;
            if (req.method !== 'POST' || req.url !== '/purchase') {
                res.writeHead(404).end();
                return;
            }
            const event = JSON.parse(data).body as Callback;
            if (['single_purchase', 'recurring_purchase'].includes(event.context)) {
                purchases.push(event);
            }
            res.writeHead(200, { 'Content-Type': 'application/json' });
            res.end(JSON.stringify({ message: 'Success', status_code: 200 }));
        });
        receiver.listen(0, '127.0.0.1');
        await once(receiver, 'listening');
        try {
            const address = receiver.address();
            if (!address || typeof address === 'string') throw Error('Missing local callback port');
            await use(async (options) => {
                const callback = 'http://127.0.0.1:' + address.port + '/purchase';
                const customer = database<Customer>({
                    action: 'seed',
                    callback,
                    expired: false,
                    ...options,
                });
                expect(customer.effective).toBe(
                    options.override ?? options.group ?? options.setting
                );
                const state = () => database<State>({ action: 'state', company: customer.company });
                expect(state()).toEqual({
                    orders: [],
                    plans: [],
                    payments: 0,
                    remaining: options.credit + (options.secondCredit ?? 0),
                });
                const cleanup = () => {
                    expect(database({ action: 'cleanup', company: customer.company })).toEqual({
                        deleted: true,
                    });
                };
                const guest = () => {
                    const client = database<string>({ action: 'guest', company: customer.company });
                    expect(client).not.toBe(customer.client);
                    return { ...customer, client, email: 'guest-' + customer.email, password: '' };
                };
                const processor = (kind: Kind, outcome: Outcome) =>
                    runProcessor({
                        action: 'gateway',
                        company: customer.company,
                        callback,
                        kind,
                        outcome,
                    });
                return { customer, purchases, state, cleanup, processor, guest };
            });
        } finally {
            receiver.close();
            receiver.closeAllConnections();
        }
    },
});

test.use({ bypassCSP: false, launchOptions: { args: [] } });
test.skip(
    process.env.PLAYWRIGHT_LINK_CREDITS !== '1',
    'Requires the disposable local payment link database'
);

async function openLink(
    page: Page,
    customer: Customer,
    kind: Kind,
    mode: 'signin' | 'new' | 'existing' = 'signin'
) {
    const response = await page.goto('/client/subscriptions/' + customer.links[kind] + '/purchase');
    expect(response?.status()).toBe(200);
    await expect(page.getByRole('heading', { name: 'Test ' + kind })).toBeVisible();
    const consent = page.getByRole('button', { name: 'Got it!' });
    if (await consent.isVisible()) await consent.click();
    if (mode !== 'existing') {
        const next = page.getByRole('button', { name: 'Next', exact: true });
        await page
            .locator('input[type=email]')
            .fill(mode === 'new' ? 'guest-' + customer.email : customer.email);
        await next.click();
        if (mode === 'signin') {
            await page.locator('input[type=password]').fill(customer.password);
            await next.click();
        }
    }
    await expect(page.getByText('Payment Methods', { exact: true })).toBeVisible();
    return page.getByRole('button', { name: 'Apply Credit', exact: true });
}

async function selectCredit(
    page: Page,
    customer: Customer,
    kind: Kind,
    mode: 'signin' | 'existing' = 'signin'
) {
    const credit = await openLink(page, customer, kind, mode);
    await credit.click();
    const confirm = page.getByRole('button', { name: 'Pay with credit', exact: true });
    await expect(confirm).toBeVisible({ timeout: 15_000 });
    return confirm;
}

for (const scenario of [
    { name: 'off with a full balance', setting: 'off', credit: 100 },
    { name: 'optional without credit', setting: 'option', credit: 0 },
    { name: 'always without credit', setting: 'always', credit: 0 },
    { name: 'expired credit', setting: 'option', credit: 100, expired: true },
    { name: 'group opts out of company default', setting: 'option', group: 'off', credit: 100 },
    { name: 'client opts out of company default', setting: 'always', override: 'off', credit: 100 },
] as const) {
    test('credit hidden for ' + scenario.name, async ({ page, checkout }) => {
        const { customer, state, purchases } = await checkout(scenario);
        await expect(await openLink(page, customer, 'recurring')).toHaveCount(0);
        expect(state()).toEqual({ orders: [], plans: [], payments: 0, remaining: scenario.credit });
        expect(purchases).toEqual([]);
    });
}

test('a newly registered client sees none of another customer’s store credit', async ({
    page,
    checkout,
}) => {
    const { customer, state, purchases, guest } = await checkout({
        setting: 'always',
        credit: 100,
    });
    await expect(await openLink(page, customer, 'recurring', 'new')).toHaveCount(0);
    guest();
    expect(state()).toEqual({ orders: [], plans: [], payments: 0, remaining: 100 });
    expect(purchases).toEqual([]);
});

for (const kind of ['recurring', 'single'] as const) {
    test(
        kind + ' checkout abandoned, cleaned up and replaced by a fresh order',
        async ({ page, checkout }) => {
            const { customer, state, purchases, cleanup } = await checkout({
                setting: 'option',
                credit: 100,
            });
            await selectCredit(page, customer, kind);
            await page.goto('about:blank');
            const snapshot = state();
            expect(snapshot.orders).toHaveLength(1);
            expectBinding(snapshot.orders[0], customer, kind, false);
            expect(snapshot.orders[0]).toMatchObject({
                link: customer.links[kind],
                balance: prices[kind],
                deleted: false,
                paid: false,
                applied: 0,
                plan: null,
            });
            expect(snapshot).toMatchObject({ payments: 0, remaining: 100, plans: [] });
            expect(purchases).toEqual([]);

            cleanup();
            const closed = state();
            expect(closed.orders).toHaveLength(1);
            expect(closed.orders[0]).toMatchObject({
                id: snapshot.orders[0].id,
                deleted: true,
                paid: false,
                applied: 0,
                plan: null,
            });
            expect(closed).toMatchObject({ payments: 0, remaining: 100, plans: [] });
            expect(purchases).toEqual([]);

            // Start again through the public link. Only the new invoice may be fulfilled.
            await (await selectCredit(page, customer, kind, 'existing')).click();
            await expect(page).toHaveURL(receiptUrls[kind]);
            const fresh = state();
            expect(fresh.orders).toHaveLength(2);
            expect(fresh.orders[0]).toMatchObject({
                id: closed.orders[0].id,
                deleted: true,
                paid: false,
                applied: 0,
                plan: null,
            });
            expect(fresh.orders[1].id).not.toBe(closed.orders[0].id);
            expect(fresh.payments).toBe(1);
            expect(fresh.plans).toHaveLength(kind === 'single' ? 0 : 1);
            expect(purchases).toHaveLength(1);
            expectPurchase(purchases[0], fresh.orders[1], customer, kind);
        }
    );

    test(
        kind + ' repeat purchase needs its own invoice and payment',
        async ({ page, checkout }) => {
            const price = prices[kind];
            const { customer, state, purchases } = await checkout({
                setting: 'option',
                credit: 2 * price,
            });
            await (await selectCredit(page, customer, kind)).click();
            await expect(page).toHaveURL(receiptUrls[kind]);
            const first = state();
            expect(first).toMatchObject({ payments: 1, remaining: price });
            expect(first.orders).toHaveLength(1);
            expect(first.plans).toHaveLength(kind === 'single' ? 0 : 1);
            expect(purchases).toHaveLength(1);
            expectPurchase(purchases[0], first.orders[0], customer, kind);

            const confirm = await selectCredit(page, customer, kind, 'existing');
            const open = state();
            expect(open.orders).toHaveLength(2);
            expect(open.orders[0]).toEqual(first.orders[0]);
            expect(open.orders[1].id).not.toBe(first.orders[0].id);
            expectBinding(open.orders[1], customer, kind, false);
            expect(open.orders[1]).toMatchObject({
                balance: price,
                paid: false,
                applied: 0,
                plan: null,
            });
            expect(open).toMatchObject({ payments: 1, remaining: price, plans: first.plans });
            expect(purchases).toHaveLength(1);

            await confirm.click();
            await expect(page).toHaveURL(receiptUrls[kind]);
            const paid = state();
            expect(paid).toMatchObject({ payments: 2, remaining: 0 });
            expect(paid.orders).toHaveLength(2);
            expect(paid.orders[1].id).toBe(open.orders[1].id);
            expect(paid.plans).toHaveLength(kind === 'single' ? 0 : 2);
            if (kind === 'recurring') expect(paid.orders[1].plan).not.toBe(first.orders[0].plan);
            expect(purchases).toHaveLength(2);
            expectPurchase(purchases[0], paid.orders[0], customer, kind);
            expectPurchase(purchases[1], paid.orders[1], customer, kind);
        }
    );

    for (const setting of ['option', 'always'] as const) {
        test(kind + ' fully paid with ' + setting + ' credits', async ({ page, checkout }) => {
            const price = prices[kind];
            const { customer, state, purchases } = await checkout({ setting, credit: 100 });
            const confirm = await selectCredit(page, customer, kind);
            expect(purchases).toEqual([]);
            await confirm.click();
            await expect(page).toHaveURL(receiptUrls[kind]);
            const paid = state();
            expect(paid).toMatchObject({ payments: 1, remaining: 100 - price });
            expect(paid.orders).toHaveLength(1);
            const order = paid.orders[0];
            expect(order).toMatchObject({
                link: customer.links[kind],
                amount: price,
                balance: 0,
                applied: price,
                paid: true,
                deleted: false,
            });
            expect(paid.plans).toEqual(
                kind === 'single'
                    ? []
                    : [
                          {
                              id: order.plan,
                              link: customer.links[kind],
                              client: customer.client,
                              active: true,
                          },
                      ]
            );
            expect(purchases).toHaveLength(1);
            expectPurchase(purchases[0], order, customer, kind);
            expect((await page.reload())?.ok()).toBe(true);
            expect(state()).toEqual(paid);
            expect(purchases).toHaveLength(1);
        });
    }
}

test('a partial credit leaves the remainder due', async ({ page, checkout }) => {
    const { customer, state, purchases } = await checkout({
        setting: 'off',
        group: 'option',
        credit: 30,
    });
    await (await selectCredit(page, customer, 'recurring')).click();
    await expect(page).toHaveURL(receiptUrls.single);
    const snapshot = state();
    expect(snapshot.orders).toHaveLength(1);
    expectBinding(snapshot.orders[0], customer, 'recurring', true);
    expect(snapshot.orders[0]).toMatchObject({
        link: customer.links.recurring,
        balance: 70,
        paid: false,
        applied: 30,
        plan: null,
    });
    expect(snapshot).toMatchObject({ payments: 1, remaining: 0, plans: [] });
    expect(purchases).toEqual([]);
});

test('two normal orders keep their own prices and fulfillment', async ({ page, checkout }) => {
    const { customer, state, purchases } = await checkout({
        setting: 'off',
        group: 'off',
        override: 'option',
        credit: prices.recurring + prices.single,
    });
    await (await selectCredit(page, customer, 'single')).click();
    await expect(page).toHaveURL(receiptUrls.single);
    expect(state()).toMatchObject({ remaining: 100, plans: [], payments: 1 });
    await (await selectCredit(page, customer, 'recurring', 'existing')).click();
    await expect(page).toHaveURL(receiptUrls.recurring);
    const snapshot = state();
    expect(snapshot).toMatchObject({ remaining: 0, payments: 2 });
    expect(snapshot.orders.map((o) => [o.link, o.applied, o.paid])).toEqual([
        [customer.links.single, prices.single, true],
        [customer.links.recurring, 100, true],
    ]);
    expect(snapshot.plans).toEqual([
        {
            id: snapshot.orders[1].plan,
            active: true,
            client: customer.client,
            link: customer.links.recurring,
        },
    ]);
    expect(purchases.map((e) => [e.subscription, e.invoice, e.context])).toEqual([
        [customer.links.single, snapshot.orders[0].id, 'single_purchase'],
        [customer.links.recurring, snapshot.orders[1].id, 'recurring_purchase'],
    ]);
    expectPurchase(purchases[0], snapshot.orders[0], customer, 'single');
    expectPurchase(purchases[1], snapshot.orders[1], customer, 'recurring');
});

test('paying a smaller order in another tab leaves the open plan unpaid', async ({
    page,
    context,
    checkout,
}) => {
    const { customer, state, purchases } = await checkout({
        setting: 'option',
        credit: prices.recurring + prices.single,
    });
    const plan = await selectCredit(page, customer, 'recurring');
    const otherTab = await context.newPage();
    const single = await selectCredit(otherTab, customer, 'single', 'existing');
    const opened = state();
    expect(opened.orders).toHaveLength(2);
    expectBinding(opened.orders[0], customer, 'recurring', false);
    expectBinding(opened.orders[1], customer, 'single', false);
    expect(opened.payments).toBe(0);

    await single.click();
    await expect(otherTab).toHaveURL(receiptUrls.single);
    const first = state();
    expect(first).toMatchObject({ payments: 1, remaining: 100, plans: [] });
    expect(first.orders[0]).toMatchObject({
        id: opened.orders[0].id,
        balance: 100,
        applied: 0,
        paid: false,
        plan: null,
    });
    expect(first.orders[1]).toMatchObject({ id: opened.orders[1].id, applied: prices.single });
    expect(purchases).toHaveLength(1);
    expectPurchase(purchases[0], first.orders[1], customer, 'single');

    await plan.click();
    await expect(page).toHaveURL(receiptUrls.recurring);
    const final = state();
    expect(final).toMatchObject({ payments: 2, remaining: 0 });
    expect(final.plans).toHaveLength(1);
    expect(final.orders[0]).toMatchObject({ id: opened.orders[0].id, applied: 100 });
    expect(purchases).toHaveLength(2);
    expectPurchase(purchases[1], final.orders[0], customer, 'recurring');
});

test('two clients buying the same plan have separate orders, credits and callbacks', async ({
    page,
    browser,
    baseURL,
    checkout,
}) => {
    const { customer, state, purchases } = await checkout({
        setting: 'option',
        credit: 100,
        secondCredit: 140,
    });
    if (!customer.second) throw new Error('Expected a second customer');
    const other = { ...customer, ...customer.second };
    expect(other.client).not.toBe(customer.client);
    const second = await browser.newContext({ baseURL });
    try {
        await second.route('**/*', (route) =>
            new URL(route.request().url()).origin === new URL(baseURL!).origin
                ? route.continue()
                : route.abort()
        );
        const otherPage = await second.newPage();
        const firstCheckout = await selectCredit(page, customer, 'recurring');
        const secondCheckout = await selectCredit(otherPage, other, 'recurring');
        const opened = state();
        expect(opened.orders).toHaveLength(2);
        expectBinding(opened.orders[0], customer, 'recurring', false);
        expectBinding(opened.orders[1], other, 'recurring', false);

        await secondCheckout.click();
        await expect(otherPage).toHaveURL(receiptUrls.recurring);
        const halfway = state();
        expect(halfway).toMatchObject({ payments: 1, remaining: 140 });
        expect(halfway.orders[0]).toEqual(opened.orders[0]);
        expect(halfway.orders[1]).toMatchObject({ id: opened.orders[1].id, available: 40 });
        expect(halfway.plans).toEqual([
            {
                id: halfway.orders[1].plan,
                link: other.links.recurring,
                client: other.client,
                active: true,
            },
        ]);
        expect(purchases).toHaveLength(1);
        expectPurchase(purchases[0], halfway.orders[1], other, 'recurring');

        await firstCheckout.click();
        await expect(page).toHaveURL(receiptUrls.recurring);
        const final = state();
        expect(final).toMatchObject({ payments: 2, remaining: 40 });
        expect(final.orders[0]).toMatchObject({ id: opened.orders[0].id, available: 0 });
        expect(final.orders[1]).toEqual(halfway.orders[1]);
        expect(final.plans).toHaveLength(2);
        expect(final.plans).toContainEqual({
            id: final.orders[0].plan,
            link: customer.links.recurring,
            client: customer.client,
            active: true,
        });
        expect(purchases).toHaveLength(2);
        expectPurchase(purchases[1], final.orders[0], customer, 'recurring');
    } finally {
        await second.close();
    }
});

async function startGateway(
    page: Page,
    customer: Customer,
    kind: Kind,
    mode: 'signin' | 'new' | 'existing' = 'signin'
) {
    await expect(await openLink(page, customer, kind, mode)).toHaveCount(0);
    await page.getByRole('button', { name: 'Test processor', exact: true }).click();
    await expect(page.getByText('Waiting for processor confirmation', { exact: true })).toBeVisible(
        { timeout: 15_000 }
    );
}

for (const kind of ['single', 'recurring'] as const) {
    test(
        kind + ' gateway transaction is fulfilled once across processor retries',
        async ({ page, checkout }) => {
            const { customer, state, processor, purchases } = await checkout({
                setting: 'off',
                credit: 0,
                gateway: true,
            });
            await startGateway(page, customer, kind);
            const initial = state();
            expect(initial.orders).toHaveLength(1);
            expectBinding(initial.orders[0], customer, kind, false);
            expect(initial.orders[0]).toMatchObject({
                amount: prices[kind],
                applied: 0,
                paid: false,
                plan: null,
            });
            expect(purchases).toEqual([]);
            const result = await processor(kind, 'complete');
            expect(result.status).toBe('complete');
            const paid = state();
            expect(paid.orders[0].id).toBe(initial.orders[0].id);
            expect(paid.payments).toBe(1);
            expect(paid.plans).toHaveLength(kind === 'single' ? 0 : 1);
            expect(purchases).toHaveLength(1);
            expectPurchase(purchases[0], paid.orders[0], customer, kind);
            expect(await processor(kind, 'complete')).toEqual(result);
            expect(state()).toEqual(paid);
            expect(purchases).toHaveLength(1);
        }
    );
}

test('a guest with two gateway checkouts only receives the item they paid for', async ({
    page,
    context,
    checkout,
}) => {
    const { customer, guest, state, processor, purchases } = await checkout({
        setting: 'option',
        credit: 0,
        gateway: true,
    });
    await startGateway(page, customer, 'recurring', 'new');
    const buyer = guest();
    const other = await context.newPage();
    await startGateway(other, buyer, 'single', 'existing');
    const opened = state();
    expect(opened.orders).toHaveLength(2);
    expectBinding(opened.orders[0], buyer, 'recurring', false);
    expectBinding(opened.orders[1], buyer, 'single', false);
    expect(opened.orders[0]).toMatchObject({
        amount: 100,
        balance: 100,
        paid: false,
        plan: null,
        applied: 0,
    });
    expect(opened.orders[1]).toMatchObject({
        amount: 1,
        balance: 1,
        paid: false,
        plan: null,
        applied: 0,
    });
    expect(opened).toMatchObject({ payments: 0, remaining: 0, plans: [] });
    expect(purchases).toEqual([]);

    expect((await processor('single', 'complete')).status).toBe('complete');
    const paid = state();
    expect(paid).toMatchObject({ payments: 1, remaining: 0, plans: [] });
    expect(paid.orders).toHaveLength(2);
    expect(paid.orders[0]).toEqual(opened.orders[0]);
    expect(paid.orders[1]).toMatchObject({ id: opened.orders[1].id, applied: 1 });
    expect(purchases).toHaveLength(1);
    expectPurchase(purchases[0], paid.orders[1], buyer, 'single');
});

test('pending gateway payment starts a plan only when it settles', async ({ page, checkout }) => {
    const { customer, state, processor, purchases } = await checkout({
        setting: 'off',
        credit: 0,
        gateway: true,
    });
    await startGateway(page, customer, 'recurring');
    const pending = await processor('recurring', 'pending');
    expect(pending.status).toBe('pending');
    const waiting = state();
    expect(waiting).toMatchObject({ payments: 1, plans: [] });
    expect(waiting.orders[0]).toMatchObject({ applied: 0, plan: null });
    expectBinding(waiting.orders[0], customer, 'recurring', true);
    expect(purchases).toEqual([]);
    expect(await processor('recurring', 'settle')).toEqual({ id: pending.id, status: 'complete' });
    const settled = state();
    expect(settled.payments).toBe(1);
    expect(settled.plans).toHaveLength(1);
    expect(purchases).toHaveLength(1);
    expectPurchase(purchases[0], settled.orders[0], customer, 'recurring');
});

test('declined gateway payment leaves the order open without provisioning', async ({
    page,
    checkout,
}) => {
    const { customer, state, processor, purchases } = await checkout({
        setting: 'off',
        credit: 0,
        gateway: true,
    });
    await startGateway(page, customer, 'recurring');
    expect((await processor('recurring', 'failed')).status).toBe('failed');
    const declined = state();
    expect(declined).toMatchObject({ payments: 1, plans: [], remaining: 0 });
    expect(declined.orders[0]).toMatchObject({ balance: 100, applied: 0, paid: false, plan: null });
    expectBinding(declined.orders[0], customer, 'recurring', false);
    expect(purchases).toEqual([]);
});
