<?php

namespace App\Services\ClientPortal;

use App\Jobs\Mail\NinjaMailerJob;
use App\Jobs\Mail\NinjaMailerObject;
use App\Mail\Subscription\OtpCode;
use App\Models\ClientContact;
use App\Models\Subscription;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class CheckoutOtp
{
    public const V2 = 'v2';
    public const LOGIN = 'login';
    public const REGISTER = 'register';

    private const COOLDOWN = 600;

    public function send(Subscription $sub, mixed $email, string $flow): ?string
    {
        [$box, $key] = $this->reserveAttempt($sub, $email, 'send');
        $challenge = Str::random(32);
        $mail = $this->locked($box, function () use ($sub, $email, $flow, $box, $key, $challenge) {
            $contact = $this->contact($sub, $email, $flow);
            if (!$contact && $flow === self::REGISTER) {
                return null; // Continue the existing new-registration flow.
            }

            $delay = max(RateLimiter::availableIn("$key:blocked"), RateLimiter::availableIn("$box:minute"));
            if (RateLimiter::tooManyAttempts("$box:hour", 5)) {
                $delay = max($delay, RateLimiter::availableIn("$box:hour"));
            }
            if ($delay > 0) {
                $this->reject($delay);
            }

            $previous = Cache::get($key);
            do {
                $code = (string) random_int(100000, 999999);
            } while ($previous && Hash::check($code, $previous['hash']));

            abort_unless(RateLimiter::hit("$box:minute", 60) > 0, 503);
            abort_unless(RateLimiter::hit("$box:hour", 3600) > 0, 503);
            $ttl = $flow === self::V2 ? 120 : 600;
            abort_unless(Cache::put($key, [
                'expires' => now()->timestamp + $ttl,
                'binding' => $this->binding($sub, $contact, $flow, $challenge),
                'hash' => Hash::make($code),
            ], $ttl), 503);

            $mail = new NinjaMailerObject();
            $mail->company = $sub->company;
            $mail->settings = $sub->company->settings;
            $mail->to_user = $contact ?? new ClientContact(['email' => trim($email)]);
            $mail->mailable = new OtpCode($sub->company, $mail->to_user, $code);
            return $mail;
        });

        if (!$mail) {
            return null;
        }
        NinjaMailerJob::dispatch($mail);
        return $challenge;
    }

    public function verify(Subscription $sub, mixed $email, string $flow, ?string $challenge, mixed $code): ?ClientContact
    {
        [$box, $key] = $this->reserveAttempt($sub, $email, 'verify');
        return $this->locked($box, function () use ($sub, $email, $flow, $challenge, $code, $key) {
            if ($delay = RateLimiter::availableIn("$key:blocked")) {
                $this->reject($delay);
            }
            $otp = Cache::get($key);
            if (!$otp || !$challenge || $otp['expires'] <= now()->timestamp) {
                $this->reject();
            }

            $contact = $this->contact($sub, $email, $flow);
            if (!hash_equals($otp['binding'], $this->binding($sub, $contact, $flow, $challenge))) {
                $this->reject();
            }

            if (!is_string($code) || !preg_match('/^[0-9]{6}$/D', $code) || !Hash::check($code, $otp['hash'])) {
                // Refresh the failure window on every miss, including after a resend.
                $failures = Cache::get("$key:failures", 0) + 1;
                abort_unless(Cache::put("$key:failures", $failures, self::COOLDOWN), 503);
                if ($failures >= 5) {
                    Cache::forget($key);
                    abort_unless(RateLimiter::hit("$key:blocked", self::COOLDOWN) > 0, 503);
                    $this->reject(self::COOLDOWN);
                }
                $this->reject();
            }

            if ($otp['expires'] <= now()->timestamp || !Cache::forget($key)) {
                $this->reject();
            }
            Cache::forget("$key:failures");
            // A sibling contact proves ownership but cannot sign in to this company.
            if ($flow === self::V2 && $contact && (int) $contact->company_id !== (int) $sub->company_id) {
                return null;
            }

            return $contact;
        });
    }

    public function registrationContact(Subscription $sub, string $email): ?ClientContact
    {
        $query = ClientContact::withTrashed()
            ->where('email', trim($email))
            ->orderBy('deleted_at')
            ->orderBy('id');

        $contact = (clone $query)->where('company_id', $sub->company_id)->first()
            ?? $query->whereHas('company', fn ($q) =>
                $q->where('account_id', $sub->company->account_id)
            )->first();

        if ($contact?->trashed()) {
            throw ValidationException::withMessages([
                'email' => ctrans('texts.checkout_only_for_new_customers'),
            ]);
        }

        return $contact;
    }

    private function contact(Subscription $sub, string $email, string $flow): ?ClientContact
    {
        $contact = $flow === self::LOGIN
            ? ClientContact::where('email', trim($email))->where('company_id', $sub->company_id)->first()
            : $this->registrationContact($sub, $email);

        if ((!$contact && $flow === self::LOGIN)
            || ($flow === self::V2 && $sub->registration_required)
            || ($contact && ($contact->client->is_deleted ?? true))
            || ($contact && ($contact->company->is_disabled ?? true))
            || ($contact && Str::lower(trim($contact->email)) !== Str::lower(trim($email)))) {
            $this->reject();
        }
        return $contact;
    }

    private function binding(Subscription $sub, ?ClientContact $contact, string $flow, string $challenge): string
    {
        return hash('sha256', json_encode([
            session()->getId(), $sub->company->company_key, $sub->id, $flow, $challenge,
            $contact?->company_id, $contact?->id, $contact?->email,
        ], JSON_THROW_ON_ERROR));
    }

    private function reserveAttempt(Subscription $sub, mixed $email, string $action): array
    {
        $ip = "checkout-otp:$action:".request()->ip();
        $this->locked($ip, function () use ($ip) {
            if (RateLimiter::tooManyAttempts($ip, 10)) {
                $this->reject(max(1, RateLimiter::availableIn($ip)));
            }
            abort_unless(RateLimiter::hit($ip, 60) > 0, 503);
        });

        validator(['email' => $email], ['email' => ClientContact::PORTAL_EMAIL_RULES])->validate();
        if ($sub->company->is_disabled ?? true) {
            $this->reject();
        }
        $box = 'checkout-otp:'.hash_hmac('sha256', Str::lower(trim($email)), config('app.key'));
        return [$box, $box.':'.$sub->company->company_key];
    }

    private function locked(string $key, Closure $action): mixed
    {
        $result = Cache::lock("$key:lock", 15)->get($action);
        if ($result === false) {
            $this->reject(1);
        }
        return $result;
    }

    private function reject(int $delay = 0): never
    {
        throw ValidationException::withMessages(['checkout' => $delay
            ? ctrans('texts.portal_otp_retry_in', ['time' => $delay.'s'])
            : ctrans('texts.invalid_code')]);
    }
}
