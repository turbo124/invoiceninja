import { expect, test as base, type Page } from '@playwright/test';
import { execFileSync, spawn } from 'node:child_process';
import { existsSync, mkdirSync, mkdtempSync, readFileSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

type Checkout = {
    email: string;
    accountEmail: string;
    url: string;
    registrationUrl: string;
    dashboardUrl: string;
    mail: () => [string, string][];
    expireCode: () => void;
    archiveSource: () => void;
};

type Scenario = 'default' | 'name-only' | 'gateway' | 'switch';

const test = base.extend<{ checkout: Checkout; scenario: Scenario }>({
    scenario: ['default', { option: true }],
    checkout: async ({ page, scenario }, use) => {
        const socket = createServer();
        await new Promise<void>(resolve => socket.listen(0, '127.0.0.1', resolve));
        const address = socket.address();
        if (!address || typeof address === 'string') throw new Error('Could not reserve local test port');
        await new Promise<void>(resolve => socket.close(() => resolve()));
        const origin = 'http://127.0.0.1:' + address.port;
        const directory = mkdtempSync(join(tmpdir(), 'checkout-otp-'));
        mkdirSync(join(directory, 'sessions'));
        const env = {
            ...process.env, APP_ENV: 'local', APP_URL: origin, CHECKOUT_TEST_DIR: directory,
            CHECKOUT_SCENARIO: scenario,
            APP_CONFIG_CACHE: join(directory, 'config.php'), APP_ROUTES_CACHE: join(directory, 'routes.php'),
            CACHE_DRIVER: 'file', LIMITER_DRIVER: 'file', SESSION_DRIVER: 'file', SESSION_DOMAIN: 'null', SESSION_SAME_SITE: 'lax',
            SESSION_SECURE_COOKIE: 'false', NINJA_ENVIRONMENT: 'selfhost', MULTI_DB_ENABLED: 'false',
            QUEUE_CONNECTION: 'sync', MAIL_MAILER: 'array', BCRYPT_ROUNDS: '4',
        };
        const fixture = 'tests/Support/CheckoutOtp.php';
        const server = spawn('php', ['-S', '127.0.0.1:' + address.port, '-t', 'public', fixture], { env });
        let logs = '';
        server.stderr.on('data', chunk => { logs = (logs + chunk).slice(-1500); });
        try {
            const data = JSON.parse(execFileSync('php', [fixture], { env, encoding: 'utf8' }));
            const file = join(directory, 'mail');
            const mail = () => existsSync(file)
                ? readFileSync(file, 'utf8').trim().split('\n').map(row => JSON.parse(row))
                : [];
            await page.route('**/*', route => new URL(route.request().url()).origin === origin ? route.continue() : route.abort());
            const purchase = (id: string) => origin + '/client/subscriptions/' + id + '/purchase';
            await use({
                ...data, url: purchase(data.link), registrationUrl: purchase(data.registration) + '/v3',
                dashboardUrl: origin + '/client/dashboard', mail,
                expireCode: () => writeFileSync(join(directory, 'advance-clock'), ''),
                archiveSource: () => execFileSync('php', [fixture, 'archive'], { env }),
            });
        } finally {
            if (server.exitCode !== null) console.error(logs);
            server.kill('SIGTERM');
            rmSync(directory, { recursive: true, force: true });
        }
    },
});

const nextButton = (page: Page) => page.getByRole('button', { name: 'Next', exact: true });
const paymentMethods = (page: Page) => page.getByRole('heading', { name: /payment methods/i });

const registrationModes = ['registration only', 'login or register'] as const;

async function submitV3Email(
    page: Page,
    checkout: Checkout,
    email: string,
    mode: (typeof registrationModes)[number] = 'login or register',
) {
    const response = await page.goto(mode === 'registration only' ? checkout.registrationUrl : checkout.url + '/v3');
    expect(response?.ok()).toBe(true);
    const next = nextButton(page);
    if (mode === 'login or register') await next.click();
    await page.locator('input[type=email]').fill(email);
    await next.click();
}

async function expectV2Checkout(page: Page) {
    // The heading can briefly appear before the login response replaces the code form.
    await expect(page.locator('input[maxlength="1"]')).toHaveCount(0);
    await expect(page.locator('form[wire\\:submit="handleEmail"]')).toHaveCount(0);
    await expect(page.getByRole('heading', { name: /^(Checkout|Finaliser la commande)$/ })).toBeVisible();
}

async function expectProfile(page: Page, email: string) {
    await page.locator('[data-ref="client-profile-dropdown"]').click();
    await page.locator('[data-ref="client-profile-dropdown-settings"]').click();
    await expect(page.locator('#contact_email_address')).toHaveValue(email);
    await expect(page.locator('#contact_first_name')).toHaveValue('Mae');
}

for (const version of ['V1', 'V3 registration only']) {
    test(version + ' verifies the account mailbox before creating a local contact', async ({ checkout, page }) => {
        const url = version === 'V1'
            ? checkout.url + '?email=' + encodeURIComponent(checkout.email)
            : checkout.registrationUrl;
        await page.goto(url);
        const email = page.locator('input[type=email]');
        if (version === 'V1') await expect(email).toHaveValue(checkout.email);
        await email.fill(checkout.accountEmail);
        const next = nextButton(page);
        await next.click();
        const input = page.locator('input[wire\\:model="registrationCode"]');
        await expect(input).toBeVisible();
        expect(checkout.mail()).toHaveLength(1);
        const [recipient, code] = checkout.mail()[0];
        expect(recipient).toBe(checkout.accountEmail);
        await page.getByRole('button', { name: /resend code/i }).click();
        await expect(page.getByRole('alert')).toContainText('Try again in');
        expect(checkout.mail()).toHaveLength(1);
        await input.fill('000000');
        await next.click();
        await expect(page.getByRole('alert')).toContainText('The code is not correct');
        await input.fill(code);
        await next.click();
        await expect(paymentMethods(page)).toBeVisible();
        expect(checkout.mail()).toHaveLength(1);
    });
}

test.describe('V3 registration with a name-only form', () => {
    test.use({ scenario: 'name-only' });

    test('keeps the entered name through email verification and a retry', async ({ checkout, page }) => {
        await submitV3Email(page, checkout, checkout.accountEmail, 'registration only');
        const next = nextButton(page);
        const name = page.locator('input[name=first_name]');
        await name.fill('Mae');
        await expect(page.locator('input[type=email]')).toHaveCount(0);
        await next.click();
        const input = page.locator('input[wire\\:model="registrationCode"]');
        await expect(input).toBeVisible();
        await expect(name).toHaveValue('Mae');
        const [recipient, code] = checkout.mail()[0];
        expect(recipient).toBe(checkout.accountEmail);
        await input.fill('000000');
        await next.click();
        await expect(page.getByRole('alert')).toContainText('The code is not correct');
        await expect(name).toHaveValue('Mae');
        await input.fill(code);
        await next.click();
        await expect(paymentMethods(page)).toBeVisible();
        expect(checkout.mail()).toHaveLength(1);
    });

    for (const mode of registrationModes) {
        test(mode + ' saves the initial email without a payment gateway', async ({ checkout, page }) => {
            const guest = 'guest-' + checkout.email;
            await submitV3Email(page, checkout, guest, mode);
            await page.locator('input[name=first_name]').fill('Mae');
            await expect(page.locator('input[type=email]')).toHaveCount(0);
            await nextButton(page).click();
            await expect(paymentMethods(page)).toBeVisible();
            expect(checkout.mail()).toHaveLength(0);
            await page.goto(checkout.dashboardUrl);
            await expectProfile(page, guest);
        });
    }

    for (const action of ['initial email', 'code submission', 'resend']) {
        test('can correct an archived email on ' + action, async ({ checkout, page }) => {
            const next = nextButton(page);
            const code = page.locator('input[wire\\:model="registrationCode"]');
            const initial = action === 'initial email';
            if (initial) checkout.archiveSource();
            await submitV3Email(page, checkout, checkout.accountEmail, 'registration only');
            if (!initial) {
                await page.locator('input[name=first_name]').fill('Mae');
                await next.click();
                await expect(code).toBeVisible();
                checkout.archiveSource();
                if (action === 'code submission') {
                    await code.fill(checkout.mail()[0][1]);
                    await next.click();
                } else {
                    await page.getByRole('button', { name: /resend code/i }).click();
                }
            }
            await expect(page.getByRole('alert')).toContainText('only for new customers');
            await expect(code).toHaveCount(0);
            const guest = 'guest-' + checkout.email;
            await page.locator('input[type=email]').fill(guest);
            await next.click();
            await page.locator('input[name=first_name]').fill('Mae');
            await next.click();
            await expect(paymentMethods(page)).toBeVisible();
            expect(checkout.mail()).toHaveLength(initial ? 0 : 1);
            await page.goto(checkout.dashboardUrl);
            await expectProfile(page, guest);
        });
    }
});

test.describe('V3 registration with a gateway email field', () => {
    test.use({ scenario: 'gateway' });

    for (const mode of registrationModes) {
        test(mode + ' handles a correction to an existing local email', async ({ checkout, page }) => {
            const typo = 'typo-' + checkout.email;
            await submitV3Email(page, checkout, typo, mode);
            await page.locator('input[name=first_name]').fill('Mae');
            await page.locator('input[name=last_name]').fill('Test');
            const email = page.locator('input[name=email]');
            await expect(email).toHaveValue(typo);
            await email.fill(checkout.email);
            await nextButton(page).click();
            if (mode === 'registration only') {
                await expect(page.getByText(/only for new customers/)).toBeVisible();
                await expect(email).toBeEditable();
                await expect(paymentMethods(page)).toHaveCount(0);
            } else {
                await expect(page.locator('input[type=email]')).toHaveValue(checkout.email);
                await page.locator('input[type=password]').fill('Checkout-Only-Password');
                await nextButton(page).click();
                await expect(paymentMethods(page)).toBeVisible();
            }
            expect(checkout.mail()).toHaveLength(0);
        });
    }
});

test('V2 sends to the stored mailbox and keeps the code usable after an early resend', async ({ checkout, page }) => {
    const response = await page.goto(checkout.url + '/v2');
    expect(response?.ok()).toBe(true);
    const form = page.locator('form[wire\\:submit="handleEmail"]');
    await form.locator('input[type=text]').fill(checkout.email.toUpperCase());
    await form.locator('button').click();
    const digits = page.locator('input[maxlength="1"]');
    await expect(digits).toHaveCount(6);
    expect(checkout.mail()).toHaveLength(1);
    const [address, code] = checkout.mail()[0];
    expect(address).toBe(checkout.email);
    await page.getByRole('button', { name: /resend code/i }).click();
    await expect(page.getByRole('alert')).toContainText('Try again in');
    expect(checkout.mail()).toHaveLength(1);
    await digits.first().focus();
    await page.keyboard.type('000000');
    await expect(page.getByRole('alert')).toHaveText('The code is not correct');
    await expect(digits.first()).toBeFocused();
    for (const digit of await digits.all()) await expect(digit).toHaveValue('');
    await page.keyboard.type(code);
    await expectV2Checkout(page);
    await page.reload();
    await expectV2Checkout(page);
});

test('V2 guest can paste the code after correcting a prefilled address', async ({ checkout, page, context }) => {
    await page.goto(checkout.url + '/v2?email=' + encodeURIComponent(checkout.email));
    const form = page.locator('form[wire\\:submit="handleEmail"]');
    const email = form.locator('input[type=text]');
    await expect(email).toHaveValue(checkout.email);
    const guest = 'guest-' + checkout.email;
    await email.fill(guest);
    await form.locator('button').click();
    const digit = page.locator('input[maxlength="1"]').first();
    await expect(digit).toBeVisible();
    expect(checkout.mail()[0][0]).toBe(guest);
    await context.grantPermissions(['clipboard-read', 'clipboard-write']);
    await page.evaluate(code => navigator.clipboard.writeText(code), checkout.mail()[0][1]);
    await digit.press('ControlOrMeta+v');
    await expectV2Checkout(page);
});

for (const version of ['V1', 'V2', 'V3 registration only', 'V3 login or register']) {
    test(version + ' accepts a replacement code after expiry', async ({ checkout, page }) => {
        const next = nextButton(page);
        const firstDigit = page.locator('input[maxlength="1"]').first();
        const code = page.locator('input[wire\\:model="registrationCode"], input[wire\\:model="otp"]');
        if (version === 'V2') {
            await page.goto(checkout.url + '/v2');
            const form = page.locator('form[wire\\:submit="handleEmail"]');
            await form.locator('input[type=text]').fill(checkout.accountEmail);
            await form.locator('button').click();
            await expect(firstDigit).toBeVisible();
        } else {
            if (version === 'V1') {
                await page.goto(checkout.url);
                await page.locator('input[type=email]').fill(checkout.accountEmail);
                await next.click();
            } else {
                const mode = version === 'V3 login or register' ? 'login or register' : 'registration only';
                await submitV3Email(page, checkout, checkout.accountEmail, mode);
            }
            await expect(code).toBeVisible();
        }

        const submit = async (value: string) => {
            if (version === 'V2') {
                await firstDigit.pressSequentially(value);
            } else {
                await code.fill(value);
                await next.click();
            }
        };
        expect(checkout.mail()).toHaveLength(1);
        checkout.expireCode();
        await submit(checkout.mail()[0][1]);
        await expect(page.getByRole('alert')).toContainText('The code is not correct');
        await page.getByRole('button', { name: /resend code/i }).click();
        await expect(page.getByRole('alert')).toHaveCount(0);
        expect(checkout.mail().map(([email]) => email)).toEqual([checkout.accountEmail, checkout.accountEmail]);
        await submit(checkout.mail()[1][1]);
        if (version === 'V2') await expectV2Checkout(page);
        else await expect(paymentMethods(page)).toBeVisible();
    });
}

for (const version of ['V1', 'V2']) {
    test(version + ' keeps French and euros when the prefilled email is edited', async ({ checkout, page }) => {
        const query = new URLSearchParams({ email: checkout.email, first_name: 'Mae', locale: 'fr', currency_id: '3' });
        const guest = 'guest-' + checkout.email;
        const v2 = version === 'V2';
        await page.goto(checkout.url + (v2 ? '/v2' : '') + '?' + query);
        const email = page.locator(v2 ? 'form[wire\\:submit="handleEmail"] input[type=text]' : 'input[type=email]');
        await expect(email).toHaveValue(checkout.email);
        await email.fill(guest);
        if (v2) {
            await page.locator('form[wire\\:submit="handleEmail"] button').click();
            const digit = page.locator('input[maxlength="1"]').first();
            await expect(digit).toBeVisible();
            expect(checkout.mail()[0][0]).toBe(guest);
            await digit.pressSequentially(checkout.mail()[0][1]);
            await expectV2Checkout(page);
        } else {
            await page.getByRole('button', { name: /^(Next|Suivant)$/ }).click();
            await expect(page.getByRole('heading', { name: /Payment Methods|Moyen de paiement/i })).toBeVisible();
            expect(checkout.mail()).toHaveLength(0);
        }
        // Open a new page without the query string to check the persisted client settings.
        await page.goto(checkout.dashboardUrl);
        await expect(page.locator('[data-ref="meta-title"]')).toHaveText('Tableau de bord');
        await expect(page.getByText('Solde', { exact: true }).locator('..')).toContainText('€');
        await expectProfile(page, guest);
    });
}

test.describe('V3 checkout with contacts in both companies', () => {
    test.use({ scenario: 'switch' });

    test('switches companies in both directions after password login', async ({ checkout, page }) => {
        await submitV3Email(page, checkout, checkout.email);
        await page.locator('input[type=password]').fill('Checkout-Only-Password');
        await nextButton(page).click();
        await expect(paymentMethods(page)).toBeVisible();
        await page.goto(checkout.dashboardUrl);
        await expect(page.getByRole('heading', { name: 'North client' })).toBeVisible();
        for (const [from, to] of [['North', 'South'], ['South', 'North']]) {
            // Alpine hides the initially rendered menu when the new dashboard is ready.
            const target = page.locator('a[href*="/switch_company/"]').filter({ hasText: to + ' client' });
            await expect(target).toBeAttached();
            await expect(target).toBeHidden();
            await page.getByRole('button', { name: from, exact: true }).click();
            await expect(target).toBeVisible();
            await target.click();
            await expect(page.getByRole('heading', { name: to + ' client' })).toBeVisible();
        }
        expect(checkout.mail()).toHaveLength(0);
    });
});

for (const method of ['existing password', 'account mailbox verification', 'new guest']) {
    test('V3 checkout with ' + method, async ({ checkout, page }) => {
        const next = nextButton(page);
        const email = method === 'new guest' ? 'guest-' + checkout.email
            : method === 'existing password' ? checkout.email : checkout.accountEmail;
        await submitV3Email(page, checkout, email);
        if (method === 'account mailbox verification') {
            const input = page.locator('input[wire\\:model="otp"]');
            await expect(input).toBeVisible();
            await page.getByRole('button', { name: /resend code/i }).click();
            await expect(page.getByRole('alert')).toContainText('Try again in');
            expect(checkout.mail()).toHaveLength(1);
            expect(checkout.mail()[0][0]).toBe(checkout.accountEmail);
            await input.fill(checkout.mail()[0][1]);
            await next.click();
        } else if (method === 'existing password') {
            await page.locator('input[type=password]').fill('Checkout-Only-Password');
            await next.click();
        }
        await expect(paymentMethods(page)).toBeVisible();
        if (method !== 'account mailbox verification') expect(checkout.mail()).toHaveLength(0);
    });
}
