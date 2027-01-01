<?php

/**
 * Invoice Ninja (https://invoiceninja.com).
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2022. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

namespace App\Livewire\BillingPortal\Authentication;

use Livewire\Component;
use App\Models\Subscription;
use App\Models\ClientContact;
use App\Utils\Traits\MakesHash;
use App\Services\ClientPortal\CheckoutOtp;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Locked;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

class RegisterOrLogin extends Component
{
    use MakesHash;

    #[Locked]
    public ?string $otpChallenge = null;

    #[Locked]
    public string $subscription_id;

    public array $context;

    public ?string $email;

    public ?string $password;

    public mixed $otp = null;

    public array $formData = [];

    public array $state = [
        'otp' => false, // Use as preference. E-mail/password or OTP.
        'login_form' => false,
        'otp_form' => false,
        'register_form' => false,
        'initial_completed' => false,
    ];

    public array $register_fields = [];

    public array $additional_fields = [];

    #[Computed]
    public function subscription()
    {
        return Subscription::findOrFail($this->decodePrimaryKey($this->subscription_id));
    }

    public function initial()
    {
        $this->validateOnly('email', ['email' => 'required|bail|email:rfc']);

        $this->state['initial_completed'] = true;

        if ($this->accountContact()) {
            $this->companyContact() && !$this->state['otp']
                ? $this->withPassword()
                : $this->withOtp();
            return;
        }

        if (!$this->subscription()->registration_required) {
            $this->loginNewGuest();

            return;
        }

        if ($this->state['otp']) {
            $this->withOtp();
            return;
        }

        return $this->withPassword();
    }

    public function updatedEmail(): void
    {
        $this->forgetVerifiedEmail();

        $this->otpChallenge = null;
        $this->otp = null;
        $this->state['login_form'] = false;
        $this->state['otp_form'] = false;
        $this->state['register_form'] = false;
        $this->state['initial_completed'] = false;
    }

    public function withPassword()
    {
        $contact = $this->companyContact();

        if ($contact) {
            $this->state['register_form'] = false;
            $this->state['otp_form'] = false;
            return $this->state['login_form'] = true;
        }

        $this->state['login_form'] = false;
        $this->registerForm();
    }

    public function handlePassword()
    {
        $this->validate([
            'email' => 'required|bail|email:rfc',
            'password' => 'required',
        ]);

        $attempt = auth()->guard('contact')->attempt([
            'email' => $this->email,
            'password' => $this->password,
            'company_id' => $this->subscription()->company_id,
        ]);

        if ($attempt) {
            $this->completeLogin(auth()->guard('contact')->user());

            return;
        }

        session()->flash('message', 'These credentials do not match our records.');
    }

    public function withOtp(): void
    {
        $this->resetErrorBag(['checkout', 'email']);
        $this->state['login_form'] = false;
        $this->state['register_form'] = false;
        // Keep the first step available when issuance is declined.
        $this->state['initial_completed'] = $this->otpChallenge !== null;
        $this->otpChallenge = app(CheckoutOtp::class)->send(
            $this->subscription(), $this->email ?? null, CheckoutOtp::REGISTER
        );
        $this->otp = null;
        $this->state['initial_completed'] = true;
        $this->state['otp_form'] = $this->otpChallenge !== null;
        if ($this->otpChallenge === null) {
            $this->registerForm();
        }
    }

    public function handleOtp(): void
    {
        $this->resetErrorBag('checkout');
        $code = $this->otp;
        $this->otp = null;
        $contact = app(CheckoutOtp::class)->verify(
            $this->subscription(), $this->email ?? null, CheckoutOtp::REGISTER, $this->otpChallenge, $code
        );
        $this->otpChallenge = null;

        $this->state['otp_form'] = false;
        if ((int) $contact->company_id === (int) $this->subscription()->company_id) {
            $this->completeLogin($contact);
            return;
        }

        $this->rememberVerifiedEmail($contact);
        if (!$this->subscription()->registration_required) {
            $this->loginNewGuest();
            return;
        }
        $this->registerForm();
    }

    public function register(array $data): void
    {

        $data = array_merge($data, [
            'country_id' => $this->formData['country_id'] ?? null,
            'shipping_country_id' => $this->formData['shipping_country_id'] ?? null,
        ]);

        $service = new ClientRegisterService(
            company: $this->subscription()->company,
            additional: $this->additional_fields,
        );

        $rules = $service->rules();
        $data = Validator::make($data, $rules)->validate();

        if (!$this->createAllowed($data['email'] ?? $this->email)) {
            return;
        }

        $client = $service->createClient($data);
        $contact = $service->createClientContact($data, $client);

        $this->completeLogin($contact);
    }

    public function registerForm()
    {
        if (!$this->createAllowed()) {
            return;
        }

        $count = collect($this->subscription()->company->client_registration_fields ?? [])
            ->filter(fn($field) => $field['required'] === true || $field['visible'] === true)
            ->count();

        if ($count === 0) {
            $this->loginNewGuest();

            return;
        }

        $this->register_fields = [...collect($this->subscription()->company->client_registration_fields ?? [])->toArray()];

        $first_gateway = collect($this->subscription()->company->company_gateways()->withoutTrashed()->get())
            ->sortBy('sort_order')
            ->first();

        $mappings = ClientRegisterService::mappings();

        collect($first_gateway->driver()->getClientRequiredFields() ?? [])
            ->each(function ($field) use ($mappings) {
                $mapping = $mappings[$field['name']] ?? null;

                if ($mapping === null) {
                    return;
                }

                $i = collect($this->register_fields)->search(fn($field) => $field['key'] == $mapping);

                if ($i !== false) {
                    $this->register_fields[$i]['visible'] = true;
                    $this->register_fields[$i]['required'] = true;


                    $this->additional_fields[] = $this->register_fields[$i];
                } else {
                    $field = [
                        'key' => $mapping,
                        'required' => true,
                        'visible' => true,
                    ];

                    $this->register_fields[] = $field;
                    $this->additional_fields[] = $field;
                }
            })
            ->toArray();

        return $this->state['register_form'] = true;
    }

    private function loginNewGuest(): void
    {
        if (!$this->createAllowed()) {
            return;
        }

        $service = new ClientRegisterService(
            company: $this->subscription()->company,
            additional: $this->additional_fields,
        );

        $client = $service->createClient([]);
        $contact = $service->createClientContact(['email' => $this->email], $client);

        $this->completeLogin($contact);
    }

    private function createAllowed(?string $email = null): bool
    {
        if ($email !== null && strcasecmp((string) $email, (string) $this->email) !== 0) {
            $this->email = $email;
            $this->forgetVerifiedEmail();
        }

        if ($this->companyContact()) {
            $this->forgetVerifiedEmail();
            $this->state['otp'] ? $this->withOtp() : $this->withPassword();
            return false;
        }

        $source = $this->accountContact();
        if ($source && !$this->emailIsVerified($source)) {
            $this->withOtp();
            return false;
        }

        return true;
    }

    private function companyContact(): ?ClientContact
    {
        if ($this->email === null || $this->email === '') {
            return null;
        }

        return ClientContact::query()
            ->where('email', $this->email)
            ->where('company_id', $this->subscription()->company_id)
            ->first();
    }

    private function accountContact(): ?ClientContact
    {
        if ($this->email === null || $this->email === '') {
            return null;
        }

        return ClientContact::query()
            ->where('email', $this->email)
            ->whereHas('company', function ($query) {
                $query->where('companies.account_id', $this->subscription()->company->account_id);
            })
            ->first();
    }

    private function proofBinding(ClientContact $source): array
    {
        $sub = $this->subscription();
        return [session()->getId(), $sub->company->company_key, $sub->id, $source->company_id, $source->id,
            Str::lower(trim($this->email)), $source->email];
    }

    private function emailIsVerified(ClientContact $source): bool
    {
        $proof = session($this->verifiedEmailKey());
        return is_array($proof) && $proof['until'] > now()->timestamp
            && $proof['binding'] === $this->proofBinding($source);
    }

    private function rememberVerifiedEmail(ClientContact $source): void
    {
        session([$this->verifiedEmailKey() => [
            'binding' => $this->proofBinding($source),
            'until' => now()->timestamp + 600,
        ]]);
    }

    private function forgetVerifiedEmail(): void
    {
        session()->forget($this->verifiedEmailKey());
    }

    private function verifiedEmailKey(): string
    {
        return 'billing_portal.checkout_registration';
    }

    private function completeLogin(ClientContact $contact): void
    {
        $this->forgetVerifiedEmail();

        auth()->guard('contact')->loginUsingId($contact->id, true);
        $this->dispatch('update-csrf', token: csrf_token());
        $this->dispatch('purchase.next');
    }

    public function mount()
    {

        if (auth()->guard('contact')->check()) {
            $this->dispatch('purchase.next');
            return;
        }

    }

    public function render()
    {

        /** @var \Illuminate\Support\Collection<\App\Models\Country> */
        $countries = app('countries');

        return view('billing-portal.v3.authentication.register-or-login', [
            'countries' => $countries,
        ]);
    }
}
