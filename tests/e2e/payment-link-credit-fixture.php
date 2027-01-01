<?php

// CLI fixture for client-portal-payment-link-credits.spec.ts. The browser owns checkout.
use App\Factory\CreditFactory;
use App\Factory\GroupSettingFactory;
use App\Factory\InvoiceItemFactory;
use App\Jobs\Subscription\CleanStaleInvoiceOrder;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Company;
use App\Models\CompanyGateway;
use App\Models\Credit;
use App\Models\Gateway;
use App\Models\GatewayType;
use App\Models\Invoice;
use App\Models\Payment;
use App\Models\PaymentHash;
use App\Models\PaymentType;
use App\Models\Product;
use App\Models\RecurringInvoice;
use App\Models\Subscription;
use App\PaymentDrivers\BaseDriver;
use App\Repositories\CreditRepository;
use App\Repositories\InvoiceRepository;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\MockUnitData;

if (PHP_SAPI !== 'cli' || getenv('PLAYWRIGHT_LINK_CREDITS') !== '1') {
    exit(1);
}

$root = dirname(__DIR__, 2);
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// These fixtures persist in a disposable, single-database installation.
if (!$app->environment(['local', 'testing']) || config('ninja.db.multi_db_enabled')
    || !in_array(parse_url(config('app.url'), PHP_URL_HOST), ['localhost', '127.0.0.1'], true)
    || DB::connection()->getDatabaseName() !== 'invoiceninja_links_e2e'
    || config('mail.default') !== 'array' || config('queue.default') !== 'sync') {
    throw new RuntimeException('Use the local payment link test database, array mail and the sync queue.');
}

$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);

if ($input['action'] === 'guest') {
    $guest = ClientContact::where('company_id', $input['company'])
        ->where('email', 'like', 'guest-%@example.test')->sole();
    echo json_encode($guest->client->hashed_id, JSON_THROW_ON_ERROR);
    exit;
}

// Scope the actual maintenance job to this case, including its legacy fee sweep.
// Time is virtual only in this short-lived CLI process.
if ($input['action'] === 'cleanup') {
    $company = Company::findOrFail($input['company']);
    Invoice::addGlobalScope('fixture', fn ($q) => $q->where('invoices.company_id', $company->id));
    $abandoned = Invoice::where('is_proforma', true)->where('status_id', Invoice::STATUS_SENT)->sole();
    Carbon::setTestNow(Carbon::parse($abandoned->getRawOriginal('created_at'))->addMinutes(90));
    (new CleanStaleInvoiceOrder())->handle(app(InvoiceRepository::class));
    echo json_encode(['deleted' => (bool) $abandoned->fresh()->is_deleted], JSON_THROW_ON_ERROR);
    exit;
}

// Emulate only the processor in the dedicated local gateway fixture. The portal
// built the order. The test cannot supply the amount, checkout or transaction ID.
if ($input['action'] === 'gateway') {
    $gateway = CompanyGateway::where('company_id', $input['company'])->sole();
    if ($gateway->gateway->provider !== 'Custom' || $gateway->getConfigField('name') !== 'Test processor') {
        throw new RuntimeException('Expected the local test processor.');
    }
    $link = Subscription::where('company_id', $gateway->company_id)->where('name', 'Test '.$input['kind'])->sole();
    $invoice = Invoice::where('company_id', $gateway->company_id)->where('is_deleted', false)
        ->where('subscription_id', $link->id)->sole();
    $checkout = PaymentHash::where('fee_invoice_id', $invoice->id)->sole();
    $context = $checkout->data->billing_context;
    if ($link->webhook_configuration['post_purchase_url'] !== $input['callback']
        || !preg_match('#^http://127\.0\.0\.1:\d+/purchase$#D', $input['callback'])
        || $context->invoice_id !== $invoice->hashed_id || $context->client_id !== $invoice->client->hashed_id
        || $context->subscription_id !== $link->hashed_id || count($checkout->invoices()) !== 1
        || $checkout->invoices()[0]->invoice_id !== $invoice->hashed_id
        || (float) $checkout->amount_with_fee() !== (float) $link->price
        || (float) $invoice->amount !== (float) $link->price) {
        throw new RuntimeException('The browser order does not match the local payment link.');
    }

    if ($input['outcome'] === 'settle') {
        $payment = $checkout->payment()->where('company_id', $gateway->company_id)
            ->where('client_id', $invoice->client_id)->where('status_id', Payment::STATUS_PENDING)->sole();
        $payment->service()->completePendingPayment();
    } else {
        $status = match ($input['outcome']) {
            'complete' => Payment::STATUS_COMPLETED,
            'pending' => Payment::STATUS_PENDING,
            'failed' => Payment::STATUS_FAILED,
        };
        $payment = (new BaseDriver($gateway, $invoice->client))->setPaymentHash($checkout)->createPayment([
            'amount' => $link->price,
            'payment_type' => PaymentType::CREDIT_CARD_OTHER,
            'gateway_type_id' => GatewayType::CREDIT_CARD,
            'transaction_reference' => 'link-test-'.$invoice->id,
        ], $status);
    }
    echo json_encode([
        'id' => $payment->hashed_id,
        'status' => match ((int) $payment->fresh()->status_id) {
            Payment::STATUS_PENDING => 'pending',
            Payment::STATUS_FAILED => 'failed',
            Payment::STATUS_COMPLETED => 'complete',
        },
    ], JSON_THROW_ON_ERROR);
    exit;
}

if ($input['action'] === 'state') {
    $company = Company::findOrFail($input['company']);
    $invoices = Invoice::withTrashed()->where('company_id', $company->id)->orderBy('id')->get();
    $plans = RecurringInvoice::withTrashed()->where('company_id', $company->id)->get();
    $payments = Payment::withTrashed()->where('company_id', $company->id)->get();
    echo json_encode([
        'orders' => $invoices->map(fn (Invoice $invoice) => [
            'id' => $invoice->hashed_id,
            'link' => $invoice->encodePrimaryKey($invoice->subscription_id),
            'client' => $invoice->client->hashed_id,
            'available' => (float) $invoice->client->service()->getCreditBalance(),
            'checkout' => PaymentHash::where('fee_invoice_id', $invoice->id)->get()->map(
                fn (PaymentHash $checkout) => [
                    'invoice' => $checkout->data->billing_context->invoice_id,
                    'link' => $checkout->data->billing_context->subscription_id,
                    'client' => $checkout->data->billing_context->client_id,
                    'items' => collect($checkout->invoices())->pluck('invoice_id'),
                    'paymentClient' => $checkout->payment?->client->hashed_id,
                ]
            ),
            'amount' => (float) $invoice->amount,
            'balance' => (float) $invoice->balance,
            'paid' => (int) $invoice->status_id === Invoice::STATUS_PAID,
            'deleted' => $invoice->trashed() || $invoice->is_deleted,
            'plan' => $invoice->recurring_id ? $invoice->encodePrimaryKey($invoice->recurring_id) : null,
            'applied' => (float) $invoice->payments()->wherePivotNull('deleted_at')
                ->where('payments.status_id', Payment::STATUS_COMPLETED)->sum('paymentables.amount'),
        ]),
        'plans' => $plans->map(fn (RecurringInvoice $plan) => [
            'id' => $plan->hashed_id,
            'link' => $plan->encodePrimaryKey($plan->subscription_id),
            'client' => $plan->client->hashed_id,
            'active' => (int) $plan->status_id === RecurringInvoice::STATUS_ACTIVE && !$plan->trashed(),
        ]),
        'payments' => $payments->count(),
        'remaining' => (float) Credit::where('company_id', $company->id)->sum('balance'),
    ], JSON_THROW_ON_ERROR);
    exit;
}

if ($input['action'] !== 'seed' || !preg_match('#^http://127\.0\.0\.1:\d+/purchase$#D', $input['callback'])) {
    throw new InvalidArgumentException('Expected a local checkout fixture.');
}

$fixture = new class {
    use MockUnitData;
};
$fixture->makeTestData();
$company = $fixture->company;
$settings = $company->settings;
$settings->use_credits_payment = $input['setting'];
$settings->enable_client_portal = true;
$settings->enable_client_portal_password = false;
$settings->currency_id = '1';
$settings->language_id = '1';
$company->settings = $settings;
$company->calculate_taxes = false;
$company->save();
$client = $fixture->client;
if (isset($input['group'])) {
    $group = GroupSettingFactory::create($company->id, $fixture->user->id);
    $group->name = 'Payment link customers';
    $group->settings = (object) ['use_credits_payment' => $input['group']];
    $group->save();
    $client->group_settings_id = $group->id;
}
$client->settings = (object) (isset($input['override']) ? ['use_credits_payment' => $input['override']] : []);
$client->save();
function seedBuyer(ClientContact $contact, int $balance, bool $expired): array
{
    $contact->email = Str::uuid().'@example.test';
    $password = Str::random(25);
    $contact->password = bcrypt($password);
    $contact->saveQuietly();
    $login = ['client' => $contact->client->hashed_id, 'email' => $contact->email, 'password' => $password];
    if ($balance === 0) {
        return $login;
    }

    $item = InvoiceItemFactory::create();
    $item->product_key = 'Store credit';
    $item->quantity = 1;
    $item->cost = $balance;
    $credit = CreditFactory::create($contact->company_id, $contact->user_id);
    $credit->client_id = $contact->client_id;
    $credit->line_items = [$item];
    $credit->due_date = $expired ? today()->subDay()->toDateString() : null;
    $credit = (new CreditRepository())->save([], $credit)->service()->markSent()->save();
    if ((float) $credit->balance !== (float) $balance) {
        throw new RuntimeException('Unexpected initial credit balance.');
    }

    return $login;
}

$owner = ['company_id' => $company->id, 'user_id' => $fixture->user->id];
$primary = seedBuyer($fixture->primary_contact, $input['credit'], $input['expired']);
$second = null;
if (isset($input['secondCredit'])) {
    $other = Client::factory()->create($owner + ['settings' => (object) []]);
    $contact = ClientContact::factory()->create($owner + ['client_id' => $other->id, 'is_primary' => true]);
    $second = seedBuyer($contact, $input['secondCredit'], false);
}

if ($input['gateway'] ?? false) {
    $gateway = new CompanyGateway();
    $gateway->company_id = $company->id;
    $gateway->user_id = $fixture->user->id;
    $gateway->gateway_key = Gateway::where('provider', 'Custom')->sole()->key;
    $gateway->setConfig(['name' => 'Test processor', 'text' => 'Waiting for processor confirmation']);
    $gateway->fees_and_limits = [];
    $gateway->save();
}

$links = [];
foreach (['recurring' => 100, 'single' => 1] as $type => $price) {
    $product = Product::factory()->create($owner + [
        'product_key' => 'Test '.$type, 'notes' => $type, 'price' => $price,
        'quantity' => 1, 'tax_rate1' => 0, 'tax_rate2' => 0, 'tax_rate3' => 0,
    ]);
    $field = $type === 'recurring' ? 'recurring_product_ids' : 'product_ids';
    $link = Subscription::factory()->create($owner + [
        $field => $product->hashed_id, 'name' => 'Test '.$type, 'price' => $price,
        'currency_id' => 1, 'trial_enabled' => false, 'auto_bill' => 'off',
        'webhook_configuration' => [
            'post_purchase_url' => $input['callback'], 'post_purchase_rest_method' => 'post',
            'post_purchase_headers' => [],
        ],
    ]);
    $links[$type] = $link->hashed_id;
}

echo json_encode($primary + [
    'company' => $company->id, 'second' => $second,
    'links' => $links, 'effective' => $client->fresh()->getSetting('use_credits_payment'),
], JSON_THROW_ON_ERROR);
