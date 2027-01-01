<?php

namespace App\Livewire\BillingPortal\Authentication;

use App\Models\ClientContact;
use App\Models\Subscription;
use App\Services\ClientPortal\CheckoutOtp;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

trait VerifiesNewClientEmail
{
    #[Locked]
    public ?string $registrationChallenge = null;

    public mixed $registrationCode = null;

    public function updatedEmail(): void
    {
        $this->registrationChallenge = $this->registrationCode = null;
        $this->resetErrorBag('checkout');
    }

    public function resendRegistrationCode(): void
    {
        if ($this->registrationChallenge === null) {
            return;
        }

        $this->newClientEmail($this->subscription, $this->email, resend: true);
    }

    private function newClientEmail(Subscription $sub, mixed $email, bool $resend = false): ?string
    {
        $email = is_string($email) ? trim($email) : $email;
        validator(compact('email'), ['email' => ClientContact::PORTAL_EMAIL_RULES])->validate();

        if ($this->email !== $email) {
            $this->updatedEmail();
            $this->email = $email;
        }

        $this->resetErrorBag('checkout');
        $otp = app(CheckoutOtp::class);
        $code = $this->registrationCode;
        $this->registrationCode = null;

        if ($this->registrationChallenge && !$resend) {
            if (blank($code)) {
                throw ValidationException::withMessages(['checkout' => ctrans('texts.invalid_code')]);
            }

            $verified = $otp->verify(
                $sub, $email, CheckoutOtp::REGISTER, $this->registrationChallenge, $code
            );
            $this->registrationChallenge = null;
            abort_unless($verified && (int) $verified->company_id !== (int) $sub->company_id, 403);

            return trim($verified->email);
        }

        $source = $otp->registrationContact($sub, $email);
        if (!$source) {
            return $email;
        }

        if ((int) $source->company_id === (int) $sub->company_id) {
            throw ValidationException::withMessages(['email' => ctrans('texts.checkout_only_for_new_customers')]);
        }

        $this->registrationChallenge = $otp->send($sub, $email, CheckoutOtp::REGISTER);

        return null;
    }
}
