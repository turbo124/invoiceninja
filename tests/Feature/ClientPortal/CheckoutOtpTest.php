<?php

namespace Tests\Feature\ClientPortal;

use App\Jobs\Mail\NinjaMailerJob;
use App\Jobs\Mail\NinjaMailerObject;
use App\Livewire\BillingPortal\Authentication\Login;
use App\Livewire\BillingPortal\Authentication\Register;
use App\Livewire\BillingPortal\Authentication\RegisterOrLogin;
use App\Livewire\BillingPortalPurchase;
use App\Livewire\BillingPortalPurchasev2;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Company;
use App\Models\CompanyGateway;
use App\Models\Gateway;
use App\Models\Product;
use App\Models\Subscription;
use App\Services\ClientPortal\CheckoutOtp;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\MockUnitData;
use Tests\TestCase;

class CheckoutOtpTest extends TestCase
{
    use CreatesPayPalGateway;
    use DatabaseTransactions;
    use MockUnitData;

    private const EMAIL = 'buyer@example.test';
    private CheckoutOtp $service;
    private Subscription $sub;

    protected function setUp(): void
    {
        parent::setUp();
        $this->makeTestData();
        $this->freezeSecond();
        Bus::fake([NinjaMailerJob::class]);
        $this->primary_contact->forceFill(['email' => self::EMAIL])->saveQuietly();
        $owner = ['company_id' => $this->company->id, 'user_id' => $this->user->id];
        $product = Product::factory()->create($owner + ['price' => 25]);
        $this->sub = Subscription::factory()->create($owner + [
            'product_ids' => $product->hashed_id, 'registration_required' => false,
        ]);
        $this->service = new CheckoutOtp();
    }

    private function mail(): NinjaMailerObject
    {
        return Bus::dispatched(NinjaMailerJob::class)->last()->nmo;
    }

    private function addContact(Company $company, string $email): ClientContact
    {
        $owner = ['company_id' => $company->id, 'user_id' => $this->user->id];
        return ClientContact::factory()->create($owner + [
            'client_id' => Client::factory()->create($owner)->id, 'email' => $email,
        ]);
    }

    public static function v3Components(): array
    {
        return [[Login::class], [RegisterOrLogin::class]];
    }

    #[DataProvider('v3Components')]
    public function testV3CompanyContactCanCorrectAMistakeAndLogIn(string $component): void
    {
        $form = Livewire::test($component, ['subscription_id' => $this->sub->hashed_id, 'context' => []])
            ->set('state.otp', true)->set('email', strtoupper(self::EMAIL))
            ->call('initial')->assertHasNoErrors()->assertSet('state.otp_form', true);

        $this->assertSame(self::EMAIL, $this->mail()->to_user->email);
        $form->set('otp', '000000')->call('handleOtp')->assertHasErrors('checkout')
            ->assertNotDispatched('purchase.next');
        $this->assertGuest('contact');
        $form->set('otp', $this->mail()->mailable->code)->call('handleOtp')
            ->assertHasNoErrors()->assertDispatched('update-csrf')->assertDispatched('purchase.next');
        $this->assertAuthenticatedAs($this->primary_contact, 'contact');
    }

    public function testV2GuestCanCorrectPrefilledEmailAndOnlyCreateTheVerifiedContact(): void
    {
        $form = Livewire::test(BillingPortalPurchasev2::class, [
            'subscription_id' => $this->sub->id, 'db' => config('database.default'),
            'request_data' => ['email' => self::EMAIL],
        ])->assertSet('email', self::EMAIL);
        $count = Client::count();
        $form->set('email', str_repeat('a', 60).'@'.str_repeat('b', 40).'.test')
            ->call('handleEmail')->assertHasErrors(['email' => 'max'])->assertSet('otpChallenge', null);
        Bus::assertNotDispatched(NinjaMailerJob::class);
        $this->assertSame($count, Client::count());
        $form->set('email', 'guest@example.test')
            ->call('handleEmail')->assertHasNoErrors();
        $this->assertSame('guest@example.test', $this->mail()->to_user->email);
        $form->call('handleLogin', $this->mail()->mailable->code)
            ->assertHasNoErrors()->assertSet('authenticated', true);
        $this->assertSame('guest@example.test', auth('contact')->user()->email);
        $this->assertSame(self::EMAIL, $this->primary_contact->fresh()->email);
    }

    public static function proofChanges(): array
    {
        return ['expired' => [false], 'session rotated' => [true]];
    }

    #[DataProvider('proofChanges')]
    public function testV3RegistrationRequiresFreshProofAndSignsInOnlyTheNewLocalContact(bool $rotate): void
    {
        $email = 'sibling@example.test';
        $source = $this->addContact(Company::factory()->create(['account_id' => $this->account->id]), $email);
        $this->company->client_registration_fields = [['key' => 'email', 'visible' => true, 'required' => true]];
        $this->company->save();
        $this->createPayPalGateway()->update(['require_billing_address' => false, 'require_shipping_address' => false]);
        $this->sub->forceFill(['registration_required' => true])->save();
        $data = ['first_name' => 'Ada', 'last_name' => 'Lovelace', 'email' => $email];
        $form = Livewire::test(RegisterOrLogin::class, ['subscription_id' => $this->sub->hashed_id, 'context' => []])
            ->set('email', $email)->call('initial')->assertSet('state.otp_form', true);
        $form->set('otp', $this->mail()->mailable->code)->call('handleOtp')
            ->assertHasNoErrors()->assertSet('state.register_form', true);
        $this->assertGuest('contact');

        if ($rotate) {
            $this->travel(1)->minute();
            session()->regenerate();
        } else {
            $this->travel(10)->minutes();
        }
        $form->call('register', $data)->assertHasNoErrors()
            ->assertSet('state.register_form', false)->assertSet('state.otp_form', true);
        Bus::assertDispatchedTimes(NinjaMailerJob::class, 2);
        $this->assertGuest('contact');
        $form->set('otp', $this->mail()->mailable->code)->call('handleOtp')
            ->assertSet('state.register_form', true)->assertSet('state.otp_form', false)
            ->call('register', $data)->assertHasNoErrors()->assertDispatched('purchase.next');
        $local = auth('contact')->user();
        $this->assertSame($this->company->id, $local->company_id);
        $this->assertSame($email, $local->email);
        $this->assertNotSame($source->id, $local->id);
        $this->assertFalse(session()->has('billing_portal.checkout_registration'));
    }

    #[TestWith([RegisterOrLogin::class])]
    #[TestWith([Register::class])]
    public function testV3CorrectingAGatewayEmailToALocalContactUsesTheConfiguredFlow(string $component): void
    {
        $this->company->update(['client_registration_fields' => [
            ['key' => 'first_name', 'visible' => true, 'required' => true],
        ]]);
        $this->createPayPalGateway()->update(['require_billing_address' => false, 'require_shipping_address' => false]);
        $this->sub->forceFill(['registration_required' => true])->save();
        $count = Client::count();

        $form = Livewire::test($component, ['subscription_id' => $this->sub->hashed_id, 'context' => []])
            ->set('email', 'typo@example.test')->call('initial')
            ->assertSet('state.register_form', true)->assertSeeHtml('name="email"')
            ->call('register', ['first_name' => 'Mae', 'last_name' => 'Test', 'email' => self::EMAIL])
            ->assertNotDispatched('purchase.next');

        $this->assertGuest('contact');
        $this->assertSame($count, Client::count());
        Bus::assertNotDispatched(NinjaMailerJob::class);
        if ($component === Register::class) {
            $form->assertHasErrors('email');
            return;
        }

        $form->assertHasNoErrors()->assertSet('state.register_form', false)->assertSet('state.login_form', true)
            ->set('password', 'password')->call('handlePassword')->assertDispatched('purchase.next');
        $this->assertAuthenticatedAs($this->primary_contact, 'contact');
    }

    #[TestWith([RegisterOrLogin::class])]
    #[TestWith([Register::class])]
    public function testV3RegistrationWithoutAGatewayKeepsTheInitialEmail(string $component): void
    {
        $this->company->update(['client_registration_fields' => [
            ['key' => 'first_name', 'visible' => true, 'required' => true],
        ]]);
        $this->sub->forceFill(['registration_required' => true, 'trial_enabled' => true])->save();

        Livewire::test($component, ['subscription_id' => $this->sub->hashed_id, 'context' => []])
            ->set('email', 'trial@example.test')->call('initial')
            ->assertSet('state.register_form', true)->assertDontSeeHtml('name="email"')
            ->call('register', ['first_name' => 'Mae'])->assertHasNoErrors()->assertDispatched('purchase.next');

        $contact = auth('contact')->user()->fresh();
        $this->assertSame('trial@example.test', $contact->email);
        $this->assertSame('Mae', $contact->first_name);
        Bus::assertNotDispatched(NinjaMailerJob::class);
    }

    #[TestWith(['inactive'])]
    #[TestWith(['archived before submit'])]
    #[TestWith(['archived before resend'])]
    public function testRegisterOnlyAllowsEmailCorrectionOnANameOnlyForm(string $scenario): void
    {
        $email = 'former@example.test';
        $other = Company::factory()->create(['account_id' => $this->account->id]);
        $source = $this->addContact($other, $email);
        if ($scenario === 'inactive') {
            $source->client->forceFill(['is_deleted' => true])->saveQuietly();
        }
        $this->company->update(['client_registration_fields' => [
            ['key' => 'first_name', 'visible' => true, 'required' => true],
        ]]);
        $count = Client::count();

        $form = Livewire::test(Register::class, ['subscription_id' => $this->sub->hashed_id, 'context' => []])
            ->set('email', $email)->call('initial')->assertSet('state.register_form', true)
            ->call('register', ['first_name' => 'Mae']);
        if ($scenario === 'inactive') {
            $form->assertHasErrors('checkout');
            Bus::assertNotDispatched(NinjaMailerJob::class);
        } else {
            $form->assertHasNoErrors()->assertSeeHtml('wire:model="registrationCode"');
            $source->delete();
            if ($scenario === 'archived before submit') {
                $form->set('registrationCode', $this->mail()->mailable->code)->call('register', ['first_name' => 'Mae']);
            } else {
                $form->call('resendRegistrationCode');
            }
            $form->assertHasErrors('email');
            Bus::assertDispatchedTimes(NinjaMailerJob::class, 1);
        }
        $form->assertSeeHtml('wire:model="email"')->assertSet('state.register_form', false)
            ->assertSet('registrationChallenge', null);
        $this->assertGuest('contact');
        $this->assertSame($count, Client::count());

        $form->set('email', 'new@example.test')->call('initial')
            ->call('register', ['first_name' => 'Mae'])->assertHasNoErrors()->assertDispatched('purchase.next');
        $this->assertSame('new@example.test', auth('contact')->user()->email);
    }

    #[TestWith([BillingPortalPurchase::class, 'authenticate'])]
    #[TestWith([Register::class, 'initial'])]
    public function testRegistrationCanResendAfterExpiry(string $component, string $action): void
    {
        $email = 'sibling@example.test';
        $this->addContact(Company::factory()->create(['account_id' => $this->account->id]), $email);
        $this->company->update(['client_registration_fields' => []]);
        $attributes = $component === Register::class
            ? ['subscription_id' => $this->sub->hashed_id, 'context' => []]
            : ['subscription' => $this->sub->id, 'db' => $this->company->db, 'hash' => 'test'];
        $form = Livewire::test($component, $attributes)->set('email', $email)->call($action)
            ->assertHasNoErrors()->assertSeeHtml('wire:click="resendRegistrationCode"');
        $challenge = $form->get('registrationChallenge');
        $this->travel(1)->minute();
        $form->call($action)->assertHasErrors('checkout')->assertSet('registrationChallenge', $challenge);
        Bus::assertDispatchedTimes(NinjaMailerJob::class, 1);

        $this->travel(9)->minutes();
        $form->set('registrationCode', $this->mail()->mailable->code)->call($action)->assertHasErrors('checkout')
            ->call('resendRegistrationCode')->assertHasNoErrors();
        $this->assertGuest('contact');
        $this->assertNotSame($challenge, $form->get('registrationChallenge'));
        Bus::assertDispatchedTimes(NinjaMailerJob::class, 2);
        $form->set('registrationCode', $this->mail()->mailable->code)->call($action)->assertHasNoErrors();
        $this->assertSame($email, auth('contact')->user()->email);
        $this->assertSame($this->company->id, auth('contact')->user()->company_id);
    }

    public function testV3KeepsVerifiedEmailWhenRegistrationOnlyAsksForAName(): void
    {
        $email = 'sibling@example.test';
        $source = $this->addContact(Company::factory()->create(['account_id' => $this->account->id]), $email);
        $this->company->update(['client_registration_fields' => [
            ['key' => 'first_name', 'visible' => true, 'required' => true],
        ]]);
        $this->sub->forceFill(['registration_required' => true])->save();

        // This gateway requires no additional registration fields.
        $gateway = new CompanyGateway();
        $gateway->company_id = $this->company->id;
        $gateway->user_id = $this->user->id;
        $gateway->gateway_key = Gateway::where('provider', 'Custom')->sole()->key;
        $gateway->setConfig(['name' => 'Test processor', 'text' => 'Confirm']);
        $gateway->fees_and_limits = [];
        $gateway->save();

        $form = Livewire::test(RegisterOrLogin::class, ['subscription_id' => $this->sub->hashed_id, 'context' => []])
            ->set('email', $email)->call('initial')->assertSet('state.otp_form', true);
        $form->set('otp', $this->mail()->mailable->code)->call('handleOtp')
            ->assertHasNoErrors()->assertSet('state.register_form', true)
            ->assertDontSeeHtml('name="email"')
            ->call('register', ['first_name' => 'Mae'])->assertHasNoErrors()->assertDispatched('purchase.next');

        $local = auth('contact')->user()->fresh();
        $this->assertSame($this->company->id, $local->company_id);
        $this->assertNotSame($source->id, $local->id);
        $this->assertSame($email, $local->email);
    }

    #[TestWith([RegisterOrLogin::class, null])]
    #[TestWith([RegisterOrLogin::class, '   '])]
    #[TestWith([RegisterOrLogin::class, 'invalid'])]
    #[TestWith([Register::class, null])]
    public function testV3CannotRegisterWithoutAValidEmail(string $component, ?string $email): void
    {
        $this->company->update(['client_registration_fields' => []]);
        $clients = Client::count();
        $contacts = ClientContact::count();

        Livewire::test($component, ['subscription_id' => $this->sub->hashed_id, 'context' => []])
            ->set('email', $email)->call('register', [])
            ->assertHasErrors('email')->assertNotDispatched('purchase.next');

        $this->assertGuest('contact');
        $this->assertSame($clients, Client::count());
        $this->assertSame($contacts, ClientContact::count());
    }

    public function testV3CannotCreateAGuestWithoutAnEmailWhenThereAreNoRegistrationFields(): void
    {
        $this->company->update(['client_registration_fields' => []]);
        $clients = Client::count();
        $contacts = ClientContact::count();

        Livewire::test(RegisterOrLogin::class, ['subscription_id' => $this->sub->hashed_id, 'context' => []])
            ->call('registerForm')->assertHasErrors('email')->assertNotDispatched('purchase.next');

        $this->assertGuest('contact');
        $this->assertSame($clients, Client::count());
        $this->assertSame($contacts, ClientContact::count());
    }

    public function testLockContentionLeavesTheCodeAvailableForOneSuccessfulRetry(): void
    {
        $id = $this->service->send($this->sub, self::EMAIL, CheckoutOtp::LOGIN);
        $verify = fn () => $this->service->verify($this->sub, self::EMAIL, CheckoutOtp::LOGIN, $id, $this->mail()->mailable->code);
        $box = hash_hmac('sha256', self::EMAIL, config('app.key'));
        Cache::lock("checkout-otp:$box:lock", 15)->get(fn () => $this->denied($verify));
        $this->assertTrue($verify()->is($this->primary_contact));
        $this->denied($verify);
    }

    private function denied(callable $action): void
    {
        try {
            $action();
            $this->fail('Expected rejection');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('checkout', $e->errors());
        }
    }

    public function testStoredRecipientAndSingleUse(): void
    {
        $id = $this->service->send($this->sub, strtoupper(self::EMAIL), CheckoutOtp::LOGIN);
        $this->assertSame(self::EMAIL, $this->mail()->to_user->email);
        $verify = fn () => $this->service->verify($this->sub, self::EMAIL, CheckoutOtp::LOGIN, $id, $this->mail()->mailable->code);
        $this->assertSame($this->primary_contact->id, $verify()->id);
        $this->denied($verify);
    }

    public function testCollationOnlyMatchSendsNothing(): void
    {
        $candidate = ClientContact::where('company_id', $this->company->id)->where('email', 'buyér@example.test')->first();
        $this->assertTrue($candidate?->is($this->primary_contact), 'Requires the default accent-insensitive collation.');
        $count = Client::count();
        foreach ([CheckoutOtp::V2, CheckoutOtp::REGISTER, CheckoutOtp::LOGIN] as $flow) {
            $this->denied(fn () => $this->service->send($this->sub, 'buyér@example.test', $flow));
        }
        Bus::assertNotDispatched(NinjaMailerJob::class);
        $this->assertGuest('contact');
        $this->assertSame($count, Client::count());
    }

    public function testResendKeepsFailuresAndFifthFailureBlocksUntilCooldownEnds(): void
    {
        $send = fn () => $this->service->send($this->sub, self::EMAIL, CheckoutOtp::V2);
        $id = $send();
        $this->denied($send);
        foreach (['000000', 'invalid', 123456, '12345'] as $input) {
            $this->denied(fn () => $this->service->verify($this->sub, self::EMAIL, CheckoutOtp::V2, $id, $input));
        }
        Carbon::setTestNow(now()->addMinute());
        $id = $this->service->send($this->sub, strtoupper(self::EMAIL), CheckoutOtp::LOGIN);
        $this->denied(fn () => $this->service->verify($this->sub, self::EMAIL, CheckoutOtp::LOGIN, $id, null));
        $this->denied(fn () => $this->service->verify($this->sub, self::EMAIL, CheckoutOtp::LOGIN, $id, $this->mail()->mailable->code));
        Carbon::setTestNow(now()->addSeconds(599));
        $this->denied($send);
        Carbon::setTestNow(now()->addSecond());
        $this->assertNotNull($send());
        Bus::assertDispatchedTimes(NinjaMailerJob::class, 3);
    }

    public function testCodeLifetimesAndBinding(): void
    {
        foreach ([CheckoutOtp::V2 => 120, CheckoutOtp::REGISTER => 600] as $flow => $ttl) {
            $id = $this->service->send($this->sub, self::EMAIL, $flow);
            $code = $this->mail()->mailable->code;
            $verify = fn () => $this->service->verify($this->sub, self::EMAIL, $flow, $id, $code);
            $this->sub->id++;
            $this->denied($verify);
            $this->sub->id--;
            Carbon::setTestNow(now()->addSeconds($ttl));
            $this->denied($verify);
        }
    }

    public function testGuestAndAccountOnlyRegistrationStaySeparate(): void
    {
        $guest = 'guest@example.test';
        $id = $this->service->send($this->sub, $guest, CheckoutOtp::V2);
        $this->assertSame($guest, $this->mail()->to_user->email);
        $this->assertNull($this->service->verify($this->sub, $guest, CheckoutOtp::V2, $id, $this->mail()->mailable->code));

        $other = Company::factory()->create(['account_id' => $this->account->id]);
        $this->sub->company()->associate($other->fresh());
        $id = $this->service->send($this->sub, self::EMAIL, CheckoutOtp::REGISTER);
        $code = $this->mail()->mailable->code;
        $source = $this->service->verify($this->sub, self::EMAIL, CheckoutOtp::REGISTER, $id, $code);
        $this->assertSame($this->company->id, $source->company_id);
        $this->assertNotSame($this->sub->company_id, $source->company_id);
    }

    public function testMailboxSendWindowsAndReplacement(): void
    {
        $send = fn () => $this->service->send($this->sub, self::EMAIL, CheckoutOtp::REGISTER);
        $old = $send();
        $oldCode = $this->mail()->mailable->code;
        Carbon::setTestNow(now()->addSeconds(59));
        $this->denied($send);
        Carbon::setTestNow(now()->addSecond());
        $new = $send();
        $this->assertNotSame($old, $new);
        $this->denied(fn () => $this->service->verify($this->sub, self::EMAIL, CheckoutOtp::REGISTER, $old, $oldCode));
        foreach (range(1, 3) as $i) {
            Carbon::setTestNow(now()->addMinute());
            $send();
        }
        Carbon::setTestNow(now()->addMinute());
        $this->denied($send);
        Bus::assertDispatchedTimes(NinjaMailerJob::class, 5);
        Carbon::setTestNow(now()->addMinutes(55));
        $this->assertNotNull($send());
    }

    public function testIpLimitOnSendAndVerifyAreIndependent(): void
    {
        $send = fn () => $this->service->send($this->sub, self::EMAIL, CheckoutOtp::V2);
        $id = $send();
        $code = $this->mail()->mailable->code;
        for ($i = 0; $i < 10; $i++) {
            $this->denied(fn () => $this->service->verify($this->sub, self::EMAIL, CheckoutOtp::V2, null, null));
        }
        $verify = fn () => $this->service->verify($this->sub, self::EMAIL, CheckoutOtp::V2, $id, $code);
        $this->denied($verify);
        $this->assertNotNull($this->service->send($this->sub, 'other@example.test', CheckoutOtp::V2));
        Carbon::setTestNow(now()->addMinute());
        $this->assertSame($this->primary_contact->id, $verify()->id);
    }

    public function testIpSendLimitIsSharedAcrossDifferentMailboxes(): void
    {
        foreach (range(1, 10) as $i) {
            $this->service->send($this->sub, "guest$i@example.test", CheckoutOtp::V2);
        }
        $send = fn () => $this->service->send($this->sub, self::EMAIL, CheckoutOtp::V2);
        $this->denied($send);
        Bus::assertDispatchedTimes(NinjaMailerJob::class, 10);
        Carbon::setTestNow(now()->addMinute());
        $this->assertNotNull($send());
    }

    public function testSessionAndPurposeAreBoundToChallenge(): void
    {
        $id = $this->service->send($this->sub, self::EMAIL, CheckoutOtp::V2);
        $code = $this->mail()->mailable->code;
        $this->denied(fn () => $this->service->verify($this->sub, self::EMAIL, CheckoutOtp::LOGIN, $id, $code));
        $original = session()->getId();
        session()->setId(str_repeat('x', 40));
        $verify = fn () => $this->service->verify($this->sub, self::EMAIL, CheckoutOtp::V2, $id, $code);
        $this->denied($verify);
        session()->setId($original);
        $this->assertSame($this->primary_contact->id, $verify()->id);
    }

    public function testDuplicateMailboxStaysBoundToTheSelectedContact(): void
    {
        $this->addContact($this->company, self::EMAIL);
        $id = $this->service->send($this->sub, self::EMAIL, CheckoutOtp::V2);
        $sent = $this->mail();
        ClientContact::query()->whereKey($sent->to_user->id)->forceDelete();
        $this->denied(fn () => $this->service->verify($this->sub, self::EMAIL, CheckoutOtp::V2, $id, $sent->mailable->code));
    }

    public function testClientMustStillBeActiveAtVerification(): void
    {
        $id = $this->service->send($this->sub, self::EMAIL, CheckoutOtp::LOGIN);
        $this->client->forceFill(['is_deleted' => true])->saveQuietly();
        $code = $this->mail()->mailable->code;
        $this->denied(fn () => $this->service->verify($this->sub, self::EMAIL, CheckoutOtp::LOGIN, $id, $code));
    }

    public function testGuestChallengeCannotBecomeAnExistingContactLogin(): void
    {
        $address = 'new@example.test';
        $id = $this->service->send($this->sub, $address, CheckoutOtp::V2);
        $this->addContact($this->company, $address);
        $code = $this->mail()->mailable->code;
        $this->denied(fn () => $this->service->verify($this->sub, $address, CheckoutOtp::V2, $id, $code));
    }

    public function testExistingContactsCanStillSwitchCompaniesAfterCheckoutLogin(): void
    {
        $other = $this->addContact(Company::factory()->create(['account_id' => $this->account->id]), self::EMAIL);
        $clients = Client::count();

        Livewire::test(RegisterOrLogin::class, ['subscription_id' => $this->sub->hashed_id, 'context' => []])
            ->set('email', self::EMAIL)->call('initial')->assertSet('state.login_form', true)
            ->set('password', 'password')->call('handlePassword')->assertDispatched('purchase.next');
        $this->assertAuthenticatedAs($this->primary_contact, 'contact');

        $this->get(route('client.switch_company', $other->hashed_id))->assertRedirect('/client/dashboard');
        $this->assertAuthenticatedAs($other, 'contact');
        $this->assertSame($clients, Client::count());
        Bus::assertNotDispatched(NinjaMailerJob::class);
    }

    public function testV2SiblingProvesOwnershipWithoutSigningInAsTheSource(): void
    {
        $other = Company::factory()->create(['account_id' => $this->account->id]);
        $source = $this->addContact($other, 'sibling@example.test');

        $id = $this->service->send($this->sub, 'SIBLING@example.test', CheckoutOtp::V2);
        $mail = $this->mail();
        $this->assertTrue($source->is($mail->to_user));
        $this->assertSame($source->email, $mail->to_user->email);
        $this->assertNull($this->service->verify(
            $this->sub, $source->email, CheckoutOtp::V2, $id, $mail->mailable->code
        ));
    }

    public function testV2RejectsSiblingThatChangedAfterIssuance(): void
    {
        $email = 'sibling@example.test';
        $source = $this->addContact(Company::factory()->create(['account_id' => $this->account->id]), $email);
        $id = $this->service->send($this->sub, $email, CheckoutOtp::V2);
        $code = $this->mail()->mailable->code;
        $source->forceFill(['email' => 'changed@example.test'])->saveQuietly();

        $this->denied(fn () => $this->service->verify($this->sub, $email, CheckoutOtp::V2, $id, $code));
    }

    public function testV2RequiresExactSiblingAndLoginRemainsCompanyOnly(): void
    {
        $email = 'other@example.test';
        $this->addContact(Company::factory()->create(['account_id' => $this->account->id]), $email);
        $this->denied(fn () => $this->service->send($this->sub, 'othér@example.test', CheckoutOtp::V2));
        $this->denied(fn () => $this->service->send($this->sub, $email, CheckoutOtp::LOGIN));
        Bus::assertNotDispatched(NinjaMailerJob::class);
    }

    #[TestWith([RegisterOrLogin::class])]
    #[TestWith([Register::class])]
    #[TestWith([Register::class, true])]
    public function testV3ReservesRestorableSiblingAddress(string $component, bool $collectName = false): void
    {
        $email = 'archived@example.test';
        $source = $this->addContact(Company::factory()->create(['account_id' => $this->account->id]), $email);
        $source->delete();
        $this->company->update(['client_registration_fields' => $collectName
            ? [['key' => 'first_name', 'visible' => true, 'required' => true]]
            : [],
        ]);
        $count = Client::count();

        Livewire::test($component, ['subscription_id' => $this->sub->hashed_id, 'context' => []])
            ->set('email', $email)->call('initial')
            ->assertHasErrors('email')->assertSet('state.initial_completed', false)
            ->assertSeeHtml('wire:model="email"');

        Bus::assertNotDispatched(NinjaMailerJob::class);
        $this->assertGuest('contact');
        $this->assertSame($count, Client::count());
    }

    public function testV3RegisterOnlyCanCreateANewGuestWithoutMail(): void
    {
        $this->company->update(['client_registration_fields' => []]);
        Livewire::test(Register::class, [
            'subscription_id' => $this->sub->hashed_id, 'context' => [],
        ])->set('email', 'guest@example.test')->call('initial')
            ->assertHasNoErrors()->assertDispatched('purchase.next');

        $this->assertSame($this->company->id, auth('contact')->user()->company_id);
        $this->assertSame('guest@example.test', auth('contact')->user()->email);
        Bus::assertNotDispatched(NinjaMailerJob::class);
    }
}
