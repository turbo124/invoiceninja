@error('checkout')
    <p class="validation validation-fail" role="alert">{{ $message }}</p>
@enderror

@if($registrationChallenge)
    <p>{{ ctrans('texts.otp_code_message', ['email' => $email]) }}</p>
    <label class="input-label">
        {{ ctrans('texts.portal_otp_code_label') }}
        <input class="input w-full" wire:model="registrationCode"
               inputmode="numeric" autocomplete="one-time-code" maxlength="6">
    </label>
    <button type="button" wire:click="resendRegistrationCode" wire:loading.attr="disabled">
        {{ ctrans('texts.resend_code') }}
    </button>
@endif
