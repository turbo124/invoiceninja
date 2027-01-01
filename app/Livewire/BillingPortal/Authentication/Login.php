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

class Login extends Component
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

    public array $state = [
        'otp' => false, // Use as preference. E-mail/password or OTP.
        'login_form' => false,
        'otp_form' => false,
        'initial_completed' => false,
    ];

    #[Computed]
    public function subscription()
    {
        return Subscription::findOrFail($this->decodePrimaryKey($this->subscription_id));
    }

    public function initial()
    {
        $this->validateOnly('email', ['email' => 'required|bail|email:rfc|email']);

        $contact = ClientContact::where('email', $this->email)
            ->where('company_id', $this->subscription()->company_id)
            ->first();

        if ($contact === null) {
            $this->addError('email', ctrans('texts.checkout_only_for_existing_customers'));

            return;
        }

        $this->state['initial_completed'] = true;

        if ($this->state['otp']) {
            $this->withOtp();
            return;
        }

        return $this->withPassword();
    }

    public function withPassword()
    {
        $contact = ClientContact::where('email', $this->email)
            ->where('company_id', $this->subscription()->company_id)
            ->first();

        if ($contact) {
            return $this->state['login_form'] = true;
        }

        $this->state['login_form'] = false;

        $contact = $this->createClientContact();

        auth()->guard('contact')->loginUsingId($contact->id, true);
        $this->dispatch('update-csrf', token: csrf_token());

        // $this->dispatch('purchase.context', property: 'contact', value: $contact);
        $this->dispatch('purchase.next');
    }

    public function updatedEmail(): void
    {
        if ($this->otpChallenge !== null) {
            $this->otpChallenge = null;
            $this->otp = null;
            $this->state['otp_form'] = false;
            $this->state['initial_completed'] = false;
        }
    }

    public function withOtp(): void
    {
        $this->resetErrorBag(['checkout', 'email']);
        $this->state['login_form'] = false;
        // Keep the first step available when issuance is declined.
        $this->state['initial_completed'] = $this->otpChallenge !== null;
        $this->otpChallenge = app(CheckoutOtp::class)->send(
            $this->subscription(), $this->email ?? null, CheckoutOtp::LOGIN
        );
        $this->state['initial_completed'] = true;
        $this->otp = null;
        $this->state['otp_form'] = true;
    }

    public function handleOtp(): void
    {
        $this->resetErrorBag('checkout');
        $code = $this->otp;
        $this->otp = null;
        $contact = app(CheckoutOtp::class)->verify(
            $this->subscription(), $this->email ?? null, CheckoutOtp::LOGIN, $this->otpChallenge, $code
        );
        $this->otpChallenge = null;

        auth()->guard('contact')->login($contact, true);
        $this->dispatch('update-csrf', token: csrf_token());
        $this->dispatch('purchase.next');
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
            $this->dispatch('update-csrf', token: csrf_token());

            // $this->dispatch('purchase.context', property: 'contact', value: auth()->guard('contact')->user());
            $this->dispatch('purchase.next');

            return;
        }

        session()->flash('message', 'These credentials do not match our records.');
    }

    public function mount()
    {
        if (auth()->guard('contact')->check()) {
            // $this->dispatch('purchase.context', property: 'contact', value: auth()->guard('contact')->user());
            $this->dispatch('purchase.next');
        }

    }

    public function render(): \Illuminate\View\View
    {
        return view('billing-portal.v3.authentication.login');
    }
}
