<?php

namespace Tests\Feature\ClientPortal;

use App\DataMapper\FeesAndLimits;
use App\Jobs\Mail\NinjaMailerJob;
use App\Livewire\BillingPortal\Authentication\Register;
use App\Livewire\BillingPortal\RFF;
use App\Livewire\BillingPortalPurchase;
use App\Livewire\BillingPortalPurchasev2;
use App\Livewire\Flow2\InvoicePay;
use App\Livewire\Flow2\RequiredFields;
use App\Livewire\Profile\Settings\General;
use App\Livewire\RequiredClientInfo;
use App\Models\Account;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\Company;
use App\Models\CompanyGateway;
use App\Models\GatewayType;
use App\Models\Product;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\MockAccountData;
use Tests\TestCase;

class CheckoutContactEmailTest extends TestCase
{
    use DatabaseTransactions;
    use MockAccountData;

    protected function setUp(): void
    {
        parent::setUp();

        $this->makeTestData();
        $this->withoutVite();
        $this->client->update(['city' => '', 'postal_code' => '98101']);
        $this->contact->update(['first_name' => 'Alice', 'last_name' => 'Able', 'email' => 'alice@merchant.invalid']);
        $this->contact->unsetRelation('client');
        $this->actingAs($this->contact, 'contact');
    }

    private function createOtherContact(string $email, ?Company $company = null): void
    {
        $attributes = ['company_id' => ($company ?? $this->company)->id, 'user_id' => $this->user->id];
        $client = Client::factory()->create($attributes);
        ClientContact::factory()->create($attributes + ['client_id' => $client->id, 'email' => $email]);
    }

    private function createPayPalGateway(bool $mandatory = false): CompanyGateway
    {
        $gateway = new CompanyGateway();
        $gateway->company_id = $this->company->id;
        $gateway->user_id = $this->user->id;
        $gateway->gateway_key = '80af24a6a691230bbec33e930ab40665';
        $gateway->config = encrypt(json_encode(['clientId' => 'test-client-id', 'secret' => 'test-secret', 'testMode' => true]));
        $gateway->fees_and_limits = (object) [GatewayType::PAYPAL => new FeesAndLimits()];
        $gateway->always_show_required_fields = $mandatory;
        $gateway->save();

        return $gateway;
    }

    private function creditForm(): Testable
    {
        $context = [
            'contact' => $this->contact->only(['first_name', 'last_name', 'email']),
            'form' => ['company_gateway_id' => CompanyGateway::GATEWAY_CREDIT, 'payment_method_id' => GatewayType::CREDIT],
        ];

        return Livewire::test(RFF::class, ['context' => $context])
            ->assertViewIs('billing-portal.v3.rff-basic');
    }

    public function testCreditCheckoutAcceptsOwnEmailWhenOnlyTheNameChanges(): void
    {
        $this->contact->update(['email' => 'alice@example.org']);

        $this->creditForm()
            ->set('contact_first_name', 'Betty')
            ->call('handleSubmit')
            ->assertHasNoErrors()
            ->assertDispatched('purchase.next');

        $this->assertSame('Betty', $this->contact->fresh()->first_name);
    }

    private function createContactsForEmailChanges(): void
    {
        $this->createOtherContact('taken@example.org');
        $this->createOtherContact('other@merchant.invalid', Company::factory()->create([
            'account_id' => $this->company->account_id,
        ]));
        $this->createOtherContact('external@merchant.invalid', Company::factory()->create([
            'account_id' => Account::factory(),
        ]));
    }

    public function testCreditCheckoutChecksChangedEmailAcrossTheAccount(): void
    {
        $this->createContactsForEmailChanges();
        $form = $this->creditForm();

        foreach (['taken@example.org', 'other@merchant.invalid'] as $email) {
            $form->set('contact_email', $email)
                ->call('handleSubmit')
                ->assertHasErrors(['contact_email' => 'unique'])
                ->assertNotDispatched('purchase.next');

            $this->assertSame('alice@merchant.invalid', $this->contact->fresh()->email);
        }

        $form->set('contact_email', 'external@merchant.invalid')
            ->call('handleSubmit')
            ->assertHasNoErrors()
            ->assertDispatched('purchase.next');

        $this->assertSame('external@merchant.invalid', $this->contact->fresh()->email);
    }

    public function testCreditCheckoutAcceptsRetypedSharedEmailWithoutContactContext(): void
    {
        $this->createOtherContact($this->contact->email);
        $context = ['form' => ['company_gateway_id' => CompanyGateway::GATEWAY_CREDIT, 'payment_method_id' => GatewayType::CREDIT]];

        Livewire::test(RFF::class, ['context' => $context])
            ->set('contact_first_name', 'Alice')
            ->set('contact_last_name', 'Able')
            ->set('contact_email', 'alice@MERCHANT.INVALID')
            ->call('handleSubmit')
            ->assertHasNoErrors()
            ->assertDispatched('purchase.next');
    }

    public function testCreditCheckoutReservesAnEmailWhenTheOtherContactCanBeRestored(): void
    {
        $this->createOtherContact('reserved@merchant.invalid');
        ClientContact::where('company_id', $this->company->id)->where('email', 'reserved@merchant.invalid')->firstOrFail()->delete();

        $this->creditForm()
            ->set('contact_email', 'reserved@merchant.invalid')
            ->call('handleSubmit')
            ->assertHasErrors(['contact_email' => 'unique'])
            ->assertNotDispatched('purchase.next');
    }

    public function testSubscriptionWithPayPalAcceptsSharedEmailThroughRequiredClientInfo(): void
    {
        $this->createOtherContact($this->contact->email);
        $gateway = $this->createPayPalGateway(true);
        $context = [
            'contact' => $this->contact->only(['first_name', 'last_name', 'email']),
            'form' => ['company_gateway_id' => $gateway->id, 'payment_method_id' => GatewayType::PAYPAL],
        ];

        $form = Livewire::test(RFF::class, ['context' => $context])
            ->assertViewIs('billing-portal.v3.rff')
            ->assertSeeLivewire(RequiredClientInfo::class);

        Livewire::test(RequiredClientInfo::class, [
            'db' => $this->company->db,
            'company_gateway_id' => $gateway->id,
            'company_id' => $this->company->id,
            'contact_id' => $this->contact->id,
            'fields' => $gateway->driver($this->client)->setPaymentMethod(GatewayType::PAYPAL)->getClientRequiredFields(),
            'is_subscription' => true,
            'form_only' => true,
        ])->assertDispatched('passed-required-fields-check');

        $form->dispatch('passed-required-fields-check')->assertDispatched('purchase.next');
    }

    public static function subscriptionForms(): array
    {
        return [
            'v1' => [BillingPortalPurchase::class, 'subscription'],
            'v2' => [BillingPortalPurchasev2::class, 'subscription_id'],
        ];
    }

    private function purchaseForm(string $component, string $parameter, array $requestData = []): Testable
    {
        $this->createPayPalGateway();
        $attributes = ['company_id' => $this->company->id, 'user_id' => $this->user->id, 'price' => 35];
        $product = Product::factory()->create($attributes);
        $subscription = Subscription::factory()->create($attributes + [
            'recurring_product_ids' => $product->hashed_id,
            'trial_enabled' => false,
            'promo_discount' => 0,
            'webhook_configuration' => [],
        ]);

        return Livewire::test($component, [
            $parameter => $subscription->id,
            'db' => $this->company->db,
            'hash' => 'test',
            'request_data' => $requestData,
        ]);
    }

    private function guestForm(string $component, string $parameter, string $email, array $prefill = []): Testable
    {
        auth('contact')->logout();
        Bus::fake([NinjaMailerJob::class]);

        $form = $this->purchaseForm($component, $parameter, [
            'email' => $email,
            'first_name' => 'Mae',
            'city' => 'Seattle',
        ] + $prefill)->assertSet('email', $email)
            ->assertSeeHtml('wire:model="email"');

        Bus::assertNotDispatched(NinjaMailerJob::class);

        return $form;
    }

    private function submitGuestEmail(Testable $form, string $component): Testable
    {
        if ($component === BillingPortalPurchase::class) {
            return $form->call('authenticate');
        }

        $form->call('handleEmail')->assertHasNoErrors()->assertDontSeeHtml('wire:model="email"');
        $mail = Bus::dispatched(NinjaMailerJob::class)->sole()->nmo;
        $this->assertSame($form->get('email'), $mail->to_user->email);
        $this->assertGuest('contact');

        return $form->call('handleLogin', $mail->mailable->code);
    }

    #[DataProvider('subscriptionForms')]
    public function testGuestCannotClearThePrefilledEmailAndCreateAContact(string $component, string $parameter): void
    {
        $form = $this->guestForm($component, $parameter, 'guest@example.test');
        $clients = Client::count();
        $contacts = ClientContact::count();

        $form->set('email', '')->call($component === BillingPortalPurchase::class ? 'authenticate' : 'handleEmail')
            ->assertHasErrors(['email' => 'required']);

        Bus::assertNotDispatched(NinjaMailerJob::class);
        $this->assertGuest('contact');
        $this->assertSame($clients, Client::count());
        $this->assertSame($contacts, ClientContact::count());
    }

    #[DataProvider('subscriptionForms')]
    public function testGuestCanEditPrefilledEmailBeforeCreation(string $component, string $parameter): void
    {
        $form = $this->guestForm($component, $parameter, $this->contact->email, [
            'locale' => 'fr', 'currency_id' => '3',
        ]);
        $form->set('email', 'buyer@merchant.invalid')->assertSet('email', 'buyer@merchant.invalid');

        $this->submitGuestEmail($form, $component)->assertHasNoErrors();

        $this->assertAuthenticated('contact');
        $contact = auth('contact')->user();
        $this->assertSame('buyer@merchant.invalid', $contact->email);
        $this->assertSame('Mae', $contact->first_name);
        $this->assertSame('Seattle', $contact->client->city);
        $this->assertSame('4', (string) $contact->client->settings->language_id);
        $this->assertSame('3', (string) $contact->client->settings->currency_id);
    }

    #[DataProvider('subscriptionForms')]
    public function testSignedInContactIgnoresEmailPrefill(string $component, string $parameter): void
    {
        $form = $this->purchaseForm($component, $parameter, ['email' => 'other@merchant.invalid']);

        $this->assertAuthenticatedAs($this->contact, 'contact');
        $this->assertNotSame('other@merchant.invalid', $form->get('email'));
        $this->assertSame($this->contact->email, $this->contact->fresh()->email);
    }

    public function testV1ChangingTheEmailRestartsVerification(): void
    {
        $company = Company::factory()->create(['account_id' => $this->company->account_id]);
        $this->createOtherContact('first@merchant.invalid', $company);
        $this->createOtherContact('second@merchant.invalid', $company);
        $form = $this->guestForm(BillingPortalPurchase::class, 'subscription', 'first@merchant.invalid');
        $form->call('authenticate')->assertHasNoErrors();
        $first = Bus::dispatched(NinjaMailerJob::class)->sole()->nmo;

        $form->set('registrationCode', $first->mailable->code)
            ->set('email', 'second@merchant.invalid')
            ->assertSet('registrationChallenge', null)
            ->assertSet('registrationCode', null)
            ->call('authenticate')->assertHasNoErrors();

        $this->assertGuest('contact');
        Bus::assertDispatchedTimes(NinjaMailerJob::class, 2);
        $second = Bus::dispatched(NinjaMailerJob::class)->last()->nmo;
        $this->assertSame('second@merchant.invalid', $second->to_user->email);
        $form->set('registrationCode', $second->mailable->code)->call('authenticate')->assertHasNoErrors();
        $this->assertSame('second@merchant.invalid', auth('contact')->user()->email);
    }

    #[DataProvider('subscriptionForms')]
    public function testGuestCreationVerifiesAccountEmail(string $component, string $parameter): void
    {
        $email = 'other@merchant.invalid';
        $this->createOtherContact($email, Company::factory()->create(['account_id' => $this->company->account_id]));
        $form = $this->guestForm($component, $parameter, $email);
        $before = $this->company->clients()->count();
        $v1 = $component === BillingPortalPurchase::class;

        $form->call($v1 ? 'authenticate' : 'handleEmail')->assertHasNoErrors();
        $this->assertGuest('contact');
        $this->assertSame($before, $this->company->clients()->count());
        $this->assertDatabaseMissing('client_contacts', ['company_id' => $this->company->id, 'email' => $email]);
        $mail = Bus::dispatched(NinjaMailerJob::class)->sole()->nmo;
        $this->assertSame($email, $mail->to_user->email);

        $verify = fn ($code) => $v1
            ? $form->set('registrationCode', $code)->call('authenticate')
            : $form->call('handleLogin', $code);

        $verify('000000')->assertHasErrors('checkout');
        $this->assertGuest('contact');
        $verify($mail->mailable->code)->assertHasNoErrors();
        $this->assertSame($before + 1, $this->company->clients()->count());
        $this->assertAuthenticated('contact');
        $this->assertSame($email, auth('contact')->user()->email);
        $this->assertSame($this->company->id, auth('contact')->user()->company_id);
    }

    #[DataProvider('subscriptionForms')]
    public function testGuestCanKeepPrefillUsedOnlyByUnrelatedAccount(string $component, string $parameter): void
    {
        $email = 'external@merchant.invalid';
        $this->createOtherContact($email, Company::factory()->create(['account_id' => Account::factory()]));
        $form = $this->guestForm($component, $parameter, $email);

        $this->submitGuestEmail($form, $component)->assertHasNoErrors();
        $this->assertAuthenticated('contact');
        $this->assertSame($email, auth('contact')->user()->email);
        $this->assertSame($this->company->id, auth('contact')->user()->company_id);
    }

    #[DataProvider('subscriptionForms')]
    public function testPrefilledCompanyContactUsesExistingLogin(string $component, string $parameter): void
    {
        $form = $this->guestForm($component, $parameter, $this->contact->email);
        $before = $this->company->clients()->count();

        $this->submitGuestEmail($form, $component)->assertHasNoErrors();
        if ($component === BillingPortalPurchase::class) {
            $form->assertSet('steps.existing_user', true);
            $this->assertGuest('contact');
            $form->set('password', 'password')->call('authenticate')->assertHasNoErrors();
        }

        $this->assertAuthenticatedAs($this->contact, 'contact');
        $this->assertSame($before, $this->company->clients()->count());
    }

    public function testV2ResetDoesNotRestorePrefill(): void
    {
        $form = $this->guestForm(BillingPortalPurchasev2::class, 'subscription_id', 'buyer@merchant.invalid');
        $form->call('handleEmail')
            ->call('resetEmail')
            ->assertSet('email', null)
            ->assertSeeHtml('wire:model="email"')
            ->assertSet('otpChallenge', null);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function testRegistrationOnlyRequiresCodeForSibling(bool $showForm): void
    {
        auth('contact')->logout();
        Bus::fake([NinjaMailerJob::class]);

        $email = 'sibling@merchant.invalid';
        $this->createOtherContact($email, Company::factory()->create(['account_id' => $this->company->account_id]));
        $this->company->update(['client_registration_fields' => $showForm
            ? [['key' => 'email', 'visible' => true, 'required' => true]]
            : [],
        ]);
        $this->createPayPalGateway()->update(['require_billing_address' => false, 'require_shipping_address' => false]);
        $sub = Subscription::factory()->create(['company_id' => $this->company->id, 'user_id' => $this->user->id]);
        $form = Livewire::test(Register::class, [
            'subscription_id' => $sub->hashed_id,
            'context' => [],
        ])->set('email', $showForm ? 'new@merchant.invalid' : $email);

        if ($showForm) {
            $form->call('initial')->assertSet('state.register_form', true);
        }

        $submit = fn () => $showForm
            ? $form->call('register', ['email' => $email, 'first_name' => 'Mae', 'last_name' => 'Test'])
            : $form->call('initial');

        $count = $this->company->clients()->count();
        $submit()->assertHasNoErrors()->assertSeeHtml('wire:model="registrationCode"');
        $this->assertGuest('contact');
        $this->assertSame($count, $this->company->clients()->count());
        $mail = Bus::dispatched(NinjaMailerJob::class)->sole()->nmo;
        $this->assertSame($email, $mail->to_user->email);

        $form->set('registrationCode', '000000');
        $submit()->assertHasErrors('checkout');
        $this->assertGuest('contact');
        $this->assertSame($count, $this->company->clients()->count());

        $form->set('registrationCode', $mail->mailable->code);
        $submit()->assertHasNoErrors()->assertDispatched('purchase.next');
        $this->assertSame($this->company->id, auth('contact')->user()->company_id);
        $this->assertSame($email, auth('contact')->user()->email);
    }

    #[DataProvider('subscriptionForms')]
    public function testGuestCreationReservesRestorableEmails(string $component, string $parameter): void
    {
        $email = $this->contact->email;
        $form = $this->guestForm($component, $parameter, $email);
        $this->contact->delete();
        $form->call($component === BillingPortalPurchase::class ? 'authenticate' : 'handleEmail')
            ->assertHasErrors('email');
        Bus::assertNotDispatched(NinjaMailerJob::class);
        $this->assertGuest('contact');
    }

    public function testV2EmailMustMatchRecipient(): void
    {
        $form = $this->guestForm(BillingPortalPurchasev2::class, 'subscription_id', 'first@merchant.invalid');
        $form->call('handleEmail');
        $code = Bus::dispatched(NinjaMailerJob::class)->sole()->nmo->mailable->code;
        $form->set('email', 'second@merchant.invalid')->call('handleLogin', $code)->assertHasErrors('checkout');
        $this->assertGuest('contact');
        $this->assertDatabaseMissing('client_contacts', ['email' => 'second@merchant.invalid']);
    }

    private function subscriptionForm(string $component, string $parameter): Testable
    {
        $form = $this->purchaseForm($component, $parameter);

        if ($component === BillingPortalPurchasev2::class) {
            $form->set('data.0.recurring_qty', 1);
        }

        return $form->assertSeeHtml('wire:submit="handleRff"')
            ->assertSeeHtml('wire:model="client_city"');
    }

    #[DataProvider('subscriptionForms')]
    public function testSubscriptionCollectsMissingEmail(string $component, string $parameter): void
    {
        $this->contact->update(['email' => '']);
        $this->subscriptionForm($component, $parameter)
            ->assertSeeHtml('wire:model="contact_email"')
            ->set('client_city', 'Seattle')
            ->call('handleRff')
            ->assertHasErrors(['contact_email' => 'required'])
            ->set('contact_email', 'new@merchant.invalid')
            ->call('handleRff')
            ->assertHasNoErrors()
            ->assertSeeHtml('handleMethodSelectingEvent');

        $this->assertSame('new@merchant.invalid', $this->contact->fresh()->email);
    }

    #[DataProvider('subscriptionForms')]
    public function testSubscriptionAcceptsHiddenSharedEmailWithoutDns(string $component, string $parameter): void
    {
        $this->createOtherContact($this->contact->email);
        $this->subscriptionForm($component, $parameter)
            ->assertDontSeeHtml('wire:model="contact_email"')
            ->set('client_city', 'Seattle')
            ->call('handleRff')
            ->assertHasNoErrors()
            ->assertSeeHtml('handleMethodSelectingEvent');

        $this->assertSame('Seattle', $this->client->fresh()->city);
        $this->assertSame('alice@merchant.invalid', $this->contact->fresh()->email);
    }

    #[DataProvider('subscriptionForms')]
    public function testSubscriptionAllowsCorrectionOfInvalidStoredEmail(string $component, string $parameter): void
    {
        $this->contact->update(['email' => 'bad@']);
        $this->createOtherContact('taken@example.org');
        $this->subscriptionForm($component, $parameter)
            ->assertDontSeeHtml('wire:model="contact_email"')
            ->set('client_city', 'Seattle')
            ->call('handleRff')
            ->assertHasErrors(['contact_email' => 'email'])
            ->assertSeeHtml('wire:model="contact_email"')
            ->assertSet('client_city', 'Seattle')
            ->set('contact_email', 'taken@example.org')
            ->call('handleRff')
            ->assertHasErrors(['contact_email' => 'unique'])
            ->set('contact_email', 'new@merchant.invalid')
            ->call('handleRff')
            ->assertHasNoErrors()
            ->assertSeeHtml('handleMethodSelectingEvent');

        $this->assertSame('Seattle', $this->client->fresh()->city);
        $this->assertSame('new@merchant.invalid', $this->contact->fresh()->email);
    }

    public function testSmoothShippingReviewPreservesTheOriginalInvoiceSignature(): void
    {
        $invitation = $this->invoice->invitations()->firstOrFail();
        $checkout = new InvoicePay();
        $checkout->invitation_id = $invitation->id;
        $checkout->terms_accepted = true;
        $checkout->signatureCaptured('original-signature');
        $checkout->payment_method_accepted = true;
        $checkout->reviewShipping();

        $context = $checkout->getContext($invitation->key);
        $this->assertSame(RequiredFields::class, $checkout->component());
        $this->assertTrue($context['review_shipping']);
        $this->assertFalse($context['signature']);
        $this->assertSame('original-signature', $invitation->fresh()->signature_base64);
    }

    public static function gatewayForms(): array
    {
        return [
            'default' => [RequiredClientInfo::class, 'passed-required-fields-check'],
            'smooth' => [RequiredFields::class, 'required-fields'],
        ];
    }

    private function gatewayForm(string $component, bool $mandatory, ?array $fields = null): Testable
    {
        $gateway = $this->createPayPalGateway($mandatory);
        $context = [
            'db' => $this->company->db,
            'countries' => app('countries'),
            'company_gateway_id' => $gateway->id,
            'fields' => $fields ?? $gateway->driver($this->client)->setPaymentMethod(GatewayType::PAYPAL)->getClientRequiredFields(),
        ];

        if ($component === RequiredFields::class) {
            Cache::put('test-checkout', $context + ['contact' => $this->contact], now()->addMinutes(5));

            return Livewire::test($component, ['_key' => 'test-checkout']);
        }

        return Livewire::test($component, $context + ['contact_id' => $this->contact->id, 'company_id' => $this->company->id]);
    }

    #[DataProvider('gatewayForms')]
    public function testMissingCountriesUseTheCompanyCountryOnlyAfterConfirmation(string $component, string $event): void
    {
        $this->client->forceFill(['country_id' => null, 'shipping_country_id' => 0])->saveQuietly();
        $fields = [
            ['name' => 'client_country_id', 'label' => 'Country'],
            ['name' => 'client_shipping_country_id', 'label' => 'Shipping Country'],
        ];
        $form = $this->gatewayForm($component, false, $fields)
            ->assertNotDispatched($event)
            ->assertSet('client_country_id', 840)
            ->assertSet('client_shipping_country_id', 840)
            ->assertDontSeeHtml('value="none"')
            ->assertSeeHtml('id="copy-billing-button"');

        $this->assertNull($this->client->fresh()->country_id);
        foreach (['none', 0, 99999] as $invalid) {
            $form->call('handleSubmit', ['client_country_id' => $invalid, 'client_shipping_country_id' => $invalid])
                ->assertNotDispatched($event)
                ->assertSeeHtml('aria-describedby="rff-client_country_id-error"')
                ->assertSeeHtml('aria-describedby="rff-client_shipping_country_id-error"');
        }

        $form->call('handleSubmit', ['client_country_id' => 840, 'client_shipping_country_id' => 124])
            ->assertDispatched($event);

        $client = $this->client->fresh();
        $this->assertEquals(840, $client->country_id);
        $this->assertEquals(124, $client->shipping_country_id);
        $this->contact->unsetRelation('client');
        $this->gatewayForm($component, false, $fields)->assertDispatched($event);
    }

    #[DataProvider('gatewayForms')]
    public function testMissingCompanyCountryRequiresAnExplicitChoice(string $component, string $event): void
    {
        $settings = $this->company->settings;
        $settings->country_id = '';
        $this->company->settings = $settings;
        $this->company->saveQuietly();
        $this->client->forceFill(['country_id' => null])->saveQuietly();

        $this->gatewayForm($component, false, [['name' => 'client_country_id', 'label' => 'Country']])
            ->assertNotDispatched($event)
            ->assertSet('client_country_id', null)
            ->call('handleSubmit', [])
            ->assertNotDispatched($event)
            ->assertSeeHtml('role="alert"')
            ->call('handleSubmit', ['client_country_id' => 124])
            ->assertDispatched($event);

        $this->assertEquals(124, $this->client->fresh()->country_id);
    }

    #[DataProvider('gatewayForms')]
    public function testShippingOnlyDefaultsToBillingCountryBeforeCompanyCountry(string $component, string $event): void
    {
        $this->client->forceFill(['country_id' => 124, 'shipping_country_id' => null])->saveQuietly();
        $form = $this->gatewayForm($component, false, [['name' => 'client_shipping_country_id', 'label' => 'Shipping Country']])
            ->assertNotDispatched($event)
            ->assertSet('client_shipping_country_id', 124);

        $this->assertNull($this->client->fresh()->shipping_country_id);
        $form->call('handleSubmit', ['client_shipping_country_id' => $form->get('client_shipping_country_id')])
            ->assertDispatched($event);
        $this->assertEquals(124, $this->client->fresh()->shipping_country_id);
    }

    #[DataProvider('gatewayForms')]
    public function testShippingOnlyKeepsItsCountryAndHasNoCopyButton(string $component, string $event): void
    {
        $this->client->forceFill(['shipping_country_id' => 124])->saveQuietly();
        $this->gatewayForm($component, true, [['name' => 'client_shipping_country_id', 'label' => 'Shipping Country']])
            ->assertNotDispatched($event)
            ->assertSet('client_shipping_country_id', 124)
            ->assertDontSeeHtml('id="copy-billing-button"')
            ->assertSeeHtml('for="rff-client_shipping_country_id"');
    }

    #[DataProvider('gatewayForms')]
    public function testGatewayWithoutRequiredFieldsAdvancesOnce(string $component, string $event): void
    {
        $form = $this->gatewayForm($component, false, []);
        $this->assertSame([$event], array_column($form->effects['dispatches'], 'name'));
    }

    #[DataProvider('gatewayForms')]
    public function testGatewaySkipsOptionalReviewForExistingSharedEmail(string $component, string $event): void
    {
        $this->createOtherContact($this->contact->email);
        $this->gatewayForm($component, false)->assertDispatched($event);
    }

    #[DataProvider('gatewayForms')]
    public function testGatewayAcceptsExistingSharedEmailAtMandatoryReview(string $component, string $event): void
    {
        $this->createOtherContact($this->contact->email);
        $this->gatewayForm($component, true)
            ->assertNotDispatched($event)
            ->call('handleSubmit', ['contact_first_name' => 'Betty', 'contact_last_name' => 'Able', 'contact_email' => $this->contact->email])
            ->assertDispatched($event);

        $this->assertSame('Betty', $this->contact->fresh()->first_name);
        $this->assertSame('alice@merchant.invalid', $this->contact->fresh()->email);
    }

    #[DataProvider('gatewayForms')]
    public function testGatewayRejectsChangedDuplicateAndAllowsRetry(string $component, string $event): void
    {
        $this->createOtherContact('taken@example.org');
        $data = ['contact_first_name' => 'Betty', 'contact_last_name' => 'Able', 'client_postal_code' => 'stale'];
        $form = $this->gatewayForm($component, true)
            ->call('handleSubmit', $data + ['contact_email' => 'taken@example.org'])
            ->assertNotDispatched($event)
            ->assertSee(__('validation.unique', ['attribute' => 'contact email']));

        $this->assertSame('Alice', $this->contact->fresh()->first_name);
        $this->assertSame('alice@merchant.invalid', $this->contact->fresh()->email);

        $form->call('handleSubmit', $data + ['contact_email' => 'new@merchant.invalid'])
            ->assertDispatched($event);

        $this->assertSame('new@merchant.invalid', $this->contact->fresh()->email);
        $this->assertSame('98101', $this->client->fresh()->postal_code);
    }

    public function testContactUpdateRequestValidatesOnlyChangedEmailForUniqueness(): void
    {
        $this->createOtherContact($this->contact->email);
        $this->createContactsForEmailChanges();
        $url = route('client.profile.update', $this->contact->hashed_id);
        $data = ['first_name' => 'Betty', 'last_name' => 'Able'];

        $this->put($url, $data + ['email' => $this->contact->email])->assertSessionHasNoErrors();
        $this->assertSame('Betty', $this->contact->fresh()->first_name);

        $this->put($url, $data + ['email' => 'bad@'])->assertSessionHasErrors('email');
        $this->put($url, $data + ['email' => 'taken@example.org'])->assertSessionHasErrors('email');
        $this->put($url, $data + ['email' => 'other@merchant.invalid'])->assertSessionHasErrors('email');
        $this->assertSame('alice@merchant.invalid', $this->contact->fresh()->email);

        $this->put($url, $data + ['email' => 'external@merchant.invalid'])->assertSessionHasNoErrors();
        $this->assertSame('external@merchant.invalid', $this->contact->fresh()->email);
    }

    public function testProfileAllowsSharedEmailCaseChangesAndChecksNewAddressesAcrossTheAccount(): void
    {
        $this->createOtherContact($this->contact->email);
        $this->createContactsForEmailChanges();
        $form = Livewire::test(General::class);

        foreach (['taken@example.org', 'other@merchant.invalid'] as $email) {
            $form->set('email', $email)
                ->call('submit')
                ->assertHasErrors(['email' => 'unique']);
            $this->assertSame('alice@merchant.invalid', $this->contact->fresh()->email);
        }

        $form->set('email', 'Alice@merchant.invalid')
            ->call('submit')
            ->assertHasNoErrors();
        $this->assertSame('Alice@merchant.invalid', $this->contact->fresh()->email);

        $form->set('email', 'external@merchant.invalid')
            ->call('submit')
            ->assertHasNoErrors();
        $this->assertSame('external@merchant.invalid', $this->contact->fresh()->email);
    }
}
