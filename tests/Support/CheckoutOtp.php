<?php

// Test-only CLI fixture and local Playwright router. Never deliver mail.
use App\Jobs\Mail\NinjaMailerJob;
use App\Mail\Subscription\OtpCode;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Company;
use App\Models\Product;
use App\Models\Subscription;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\Feature\ClientPortal\CreatesPayPalGateway;
use Tests\MockUnitData;

$dir = getenv('CHECKOUT_TEST_DIR');
if (!$dir || !is_dir($dir)
    || !in_array(PHP_SAPI, ['cli', 'cli-server'], true)
    || ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1') !== '127.0.0.1') {
    exit(1);
}

$root = dirname(__DIR__, 2);
if (PHP_SAPI === 'cli-server') {
    $asset = realpath($root.'/public'.parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
    if ($asset && str_starts_with($asset, $root.'/public/') && is_file($asset) && !str_ends_with($asset, '.php')) {
        return false;
    }
}

define('LARAVEL_START', microtime(true));
require $root.'/vendor/autoload.php';
require $root.'/tests/Support/network.php';
$app = require $root.'/bootstrap/app.php';
$app->afterBootstrapping(LoadConfiguration::class, static function () use ($dir) {
    $db = config('database.connections.mysql');
    if (!app()->environment(['local', 'testing', 'development']) || config('database.default') !== 'mysql'
        || !in_array($db['host'], ['127.0.0.1', 'localhost'], true)
        || config('ninja.db.multi_db_enabled') || config('mail.default') !== 'array') {
        throw new RuntimeException('Use a local MySQL database with array mail.');
    }
    config(['session.files' => "$dir/sessions", 'cache.stores.file.path' => "$dir/cache", 'database.redis.sentinel-cache' => null]);
});
$app->booted(static function () use ($dir) {
    Http::preventStrayRequests();
    Bus::fake([NinjaMailerJob::class]);
    if (is_file("$dir/advance-clock")) {
        Carbon::setTestNow(now()->addMinutes(11));
    }
});

if (PHP_SAPI === 'cli-server') {
    $kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
    $response = $kernel->handle($request = Illuminate\Http\Request::capture());
    foreach (Bus::dispatched(NinjaMailerJob::class) as $job) {
        if ($job->nmo->mailable instanceof OtpCode) {
            file_put_contents("$dir/mail", json_encode([$job->nmo->to_user->email, $job->nmo->mailable->code])."\n", FILE_APPEND | LOCK_EX);
        }
    }
    $response->send();
    $kernel->terminate($request, $response);
    return;
}

$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
if (($argv[1] ?? null) === 'archive') {
    // Only archive the contact created for this browser test.
    ClientContact::findOrFail((int) file_get_contents("$dir/source-contact"))->delete();
    return;
}

$fixture = new class {
    use MockUnitData;
    use CreatesPayPalGateway { createPayPalGateway as public; }
};
$fixture->makeTestData();
$scenario = getenv('CHECKOUT_SCENARIO');
$collectName = in_array($scenario, ['name-only', 'gateway'], true);
if ($collectName) {
    $fixture->company->update(['client_registration_fields' => [
        ['key' => 'first_name', 'visible' => true, 'required' => true],
    ]]);
}
if ($scenario === 'gateway') {
    $fixture->createPayPalGateway()->update(['require_billing_address' => false, 'require_shipping_address' => false]);
}
$owner = ['company_id' => $fixture->company->id, 'user_id' => $fixture->user->id];
$run = Str::lower(Str::random(12));
$email = $run.'-'.Str::uuid().'@example.test';
$fixture->primary_contact->forceFill(['email' => $email, 'password' => bcrypt('Checkout-Only-Password')])->saveQuietly();

$other = Company::factory()->create(['account_id' => $fixture->account->id]);
$source = ['company_id' => $other->getKey(), 'user_id' => $fixture->user->id];
$accountEmail = $run.'-'.Str::uuid().'@example.test';
$sourceContact = ClientContact::factory()->create($source + [
    'client_id' => Client::factory()->create($source)->getKey(), 'email' => $accountEmail,
]);
file_put_contents("$dir/source-contact", $sourceContact->getKey());

// The dashboard shows the current client and the balance in the client's currency.
foreach (['North' => $fixture->company, 'South' => $other] as $name => $company) {
    $settings = $company->settings;
    $settings->enable_client_portal_dashboard = true;
    $settings->name = $name;
    $company->settings = $settings;
    $company->saveQuietly();
}

if ($scenario === 'switch') {
    $fixture->client->update(['name' => 'North client']);
    $client = Client::factory()->create($source + ['name' => 'South client']);
    ClientContact::factory()->create($source + ['client_id' => $client->getKey(), 'email' => $email, 'is_primary' => true]);
}

/** @var Product $product */
$product = Product::factory()->create($owner + ['product_key' => 'Checkout item '.$run, 'price' => 25, 'quantity' => 1]);
/** @var Subscription $link */
$link = Subscription::factory()->create($owner + [
    'product_ids' => $product->hashed_id, 'name' => 'Checkout test '.$run, 'price' => 25,
    'registration_required' => $collectName, 'trial_enabled' => false, 'currency_id' => 1,
]);
$registration = $link->replicate();
$registration->name = 'Registration test '.$run;
$registration->steps = 'auth.register';
$registration->save();

echo json_encode([
    'email' => $email,
    'accountEmail' => $accountEmail,
    'link' => $link->hashed_id,
    'registration' => $registration->hashed_id,
], JSON_THROW_ON_ERROR);
