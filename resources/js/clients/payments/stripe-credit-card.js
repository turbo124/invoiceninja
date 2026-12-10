/**
 * Invoice Ninja (https://invoiceninja.com)
 *
 * @link https://github.com/invoiceninja/invoiceninja source repository
 *
 * @copyright Copyright (c) 2021. Invoice Ninja LLC (https://invoiceninja.com)
 *
 * @license https://www.elastic.co/licensing/elastic-license
 */

import { wait, instant } from '../wait';

class StripeCreditCard {
    constructor(key, secret, onlyAuthorization, stripeConnect) {
        this.key = key;
        this.secret = secret;
        this.onlyAuthorization = onlyAuthorization;
        this.stripeConnect = stripeConnect;
    }

    surchargeEndpoint() {
        return document.querySelector('meta[name="stripe-card-surcharge-url"]')?.content;
    }

    invalidateQuote() {
        this.quote = null;
        this.quote_generation = (this.quote_generation ?? 0) + 1;
        const review = document.getElementById('stripe-surcharge-review');
        if (review) {
            review.hidden = true;
            review.querySelector('[data-surcharge-processing]').hidden = true;
            document.querySelector('#pay-now span').textContent = review.dataset.reviewLabel;
        }
    }

    async surchargeRequest(data) {
        const form = document.getElementById('server-response');
        const response = await fetch(this.surchargeEndpoint(), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Accept': 'application/json', 'Content-Type': 'application/json',
                'X-CSRF-TOKEN': form.querySelector('input[name="_token"]').value },
            body: JSON.stringify({
                company_gateway_id: form.querySelector('[name="company_gateway_id"]').value,
                payment_hash: form.querySelector('[name="payment_hash"]').value,
                ...data,
            }),
        });
        const result = await response.json();
        if (!response.ok) {
            const error = new Error(result.message || 'Unable to verify the payment fee. Please retry.');
            error.requote = response.status === 409 || result.requote === true;
            throw error;
        }
        return result;
    }

    async completeSurchargePayment() {
        if (this.busy) return;
        this.busy = true;
        this.payNowButton = document.getElementById('pay-now');
        this.payNowButton.disabled = true;
        this.payNowButton.querySelector('svg').classList.remove('hidden');
        this.payNowButton.querySelector('span').classList.add('hidden');
        document.getElementById('errors').hidden = true;
        document.querySelector('[data-surcharge-processing]').hidden = true;
        const generation = this.quote_generation ?? 0;
        try {
            if (!this.quote) {
                let method = document.querySelector('input[name="token"]').value;
                if (!method) {
                    const result = await this.stripe.createPaymentMethod({
                        type: 'card', card: this.cardElement,
                        billing_details: { name: document.getElementById('cardholder-name').value ?? '' },
                    });
                    if (result.error) throw new Error(result.error.message);
                    method = result.paymentMethod.id;
                }
                const quote = await this.surchargeRequest({ action: 'quote', stripe_payment_method: method });
                if (generation !== (this.quote_generation ?? 0)) return;
                this.quote = quote;
                const review = document.getElementById('stripe-surcharge-review');
                review.querySelector('[data-surcharge-fee]').textContent = quote.formatted_fee;
                review.querySelector('[data-surcharge-total]').textContent = quote.formatted_total;
                review.hidden = false;
                this.payNowButton.querySelector('span').textContent = review.dataset.confirmLabel;
                document.querySelector('[data-payment-fee]')?.replaceChildren(document.createTextNode(quote.formatted_fee));
                document.querySelector('[data-payment-total]')?.replaceChildren(document.createTextNode(quote.formatted_total));
                window.Livewire?.dispatch('stripe-card-surcharge-quoted');
                return;
            }
            const quote_id = this.quote.quote_id;
            let result = await this.surchargeRequest({ action: 'confirm', quote_id });
            if (result.status === 'requires_action') {
                const action = await this.stripe.handleCardAction(result.client_secret);
                if (action.error) throw new Error(action.error.message);
                result = await this.surchargeRequest({ action: 'confirm', quote_id, after_action: true });
            }
            if (result.status === 'processing') {
                document.querySelector('[data-surcharge-processing]').hidden = false;
                return;
            }
            if (result.status !== 'succeeded') throw new Error('Payment is not complete. Please retry.');
            return this.handleSuccess({ paymentIntent: result });
        } catch (error) {
            // Keep the quote so a lost confirmation response can be retried idempotently.
            if (error.requote) this.invalidateQuote();
            this.handleFailure(error.message);
        } finally {
            this.busy = false;
            this.payNowButton.disabled = false;
            this.payNowButton.querySelector('svg').classList.add('hidden');
            this.payNowButton.querySelector('span').classList.remove('hidden');
        }
    }

    setupStripe() {
        if (this.stripeConnect) {
            this.stripe = Stripe(this.key, {
                stripeAccount: this.stripeConnect,
            });
        } else {
            this.stripe = Stripe(this.key);
        }

        this.elements = this.stripe.elements();

        return this;
    }

    createElement() {
        this.cardElement = this.elements.create('card', {
            hidePostalCode:
                document.querySelector('meta[name=stripe-require-postal-code]')
                    ?.content === '0',
            value: {
                postalCode: document.querySelector(
                    'meta[name=client-postal-code]'
                ).content,
            },
            hideIcon: false,
        });

        return this;
    }

    mountCardElement() {
        this.cardElement.mount('#card-element');
        if (this.surchargeEndpoint()) {
            this.cardElement.on('change', () => this.invalidateQuote());
            document.getElementById('cardholder-name')?.addEventListener('input', () => this.invalidateQuote());
        }

        return this;
    }

    completePaymentUsingToken() {
        let token = document.querySelector('input[name=token]').value;

        let payNowButton = document.getElementById('pay-now');
        this.payNowButton = payNowButton;

        this.payNowButton.disabled = true;

        this.payNowButton.querySelector('svg').classList.remove('hidden');
        this.payNowButton.querySelector('span').classList.add('hidden');

        this.stripe
            .handleCardPayment(this.secret, {
                payment_method: token,
            })
            .then((result) => {
                if (result.error) {
                    return this.handleFailure(result.error.message);
                }

                return this.handleSuccess(result);
            });
    }

    completePaymentWithoutToken() {
        let payNowButton = document.getElementById('pay-now');
        this.payNowButton = payNowButton;

        this.payNowButton.disabled = true;

        this.payNowButton.querySelector('svg').classList.remove('hidden');
        this.payNowButton.querySelector('span').classList.add('hidden');

        let cardHolderName = document.getElementById('cardholder-name');

        this.stripe
            .handleCardPayment(this.secret, this.cardElement, {
                payment_method_data: {
                    billing_details: { name: cardHolderName.value ?? ''},
                },
            })
            .then((result) => {
                if (result.error) {
                    return this.handleFailure(result.error.message);
                }

                return this.handleSuccess(result);
            });
    }

    handleSuccess(result) {
        document.querySelector('input[name="gateway_response"]').value =
            JSON.stringify(result.paymentIntent);

        let tokenBillingCheckbox = document.querySelector(
            'input[name="token-billing-checkbox"]:checked'
        );

        if (tokenBillingCheckbox) {
            document.querySelector('input[name="store_card"]').value =
                tokenBillingCheckbox.value;
        }

        document.getElementById('server-response').submit();
    }

    handleFailure(message) {
        let errors = document.getElementById('errors');

        errors.textContent = '';
        errors.textContent = message;
        errors.hidden = false;

        this.payNowButton.disabled = false;
        this.payNowButton.querySelector('svg').classList.add('hidden');
        this.payNowButton.querySelector('span').classList.remove('hidden');
    }

    handleAuthorization() {
        let cardHolderName = document.getElementById('cardholder-name');

        let payNowButton = document.getElementById('authorize-card');

        this.payNowButton = payNowButton;
        this.payNowButton.disabled = true;

        this.payNowButton.querySelector('svg').classList.remove('hidden');
        this.payNowButton.querySelector('span').classList.add('hidden');

        this.stripe
            .handleCardSetup(this.secret, this.cardElement, {
                payment_method_data: {
                    billing_details: { name: cardHolderName.value },
                },
            })
            .then((result) => {
                if (result.error) {
                    return this.handleFailure(result.error.message);
                }

                return this.handleSuccessfulAuthorization(result);
            });
    }

    handleSuccessfulAuthorization(result) {
        document.getElementById('gateway_response').value = JSON.stringify(
            result.setupIntent
        );

        document.getElementById('server_response').submit();
    }

    handle() {
        this.setupStripe();

        if (this.onlyAuthorization) {
            this.createElement().mountCardElement();

            document
                .getElementById('authorize-card')
                .addEventListener('click', () => {
                    return this.handleAuthorization();
                });
        } else {
            Array.from(
                document.getElementsByClassName('toggle-payment-with-token')
            ).forEach((element) =>
                element.addEventListener('click', (element) => {
                    document
                        .getElementById('stripe--payment-container')
                        .classList.add('hidden');
                    document.getElementById(
                        'save-card--container'
                    ).style.display = 'none';
                    document.querySelector('input[name=token]').value =
                        element.target.dataset.token;
                    this.invalidateQuote();
                })
            );

            document
                .getElementById('toggle-payment-with-credit-card')
                .addEventListener('click', (element) => {
                    document
                        .getElementById('stripe--payment-container')
                        .classList.remove('hidden');
                    document.getElementById(
                        'save-card--container'
                    ).style.display = 'grid';
                    document.querySelector('input[name=token]').value = '';
                    this.invalidateQuote();
                });

            this.createElement().mountCardElement();

            document.getElementById('pay-now').addEventListener('click', () => {
                try {
                    if (this.surchargeEndpoint()) return this.completeSurchargePayment();
                    let tokenInput =
                        document.querySelector('input[name=token]');

                    if (tokenInput.value) {
                        return this.completePaymentUsingToken();
                    }

                    return this.completePaymentWithoutToken();
                } catch (error) {
                    console.log(error.message);
                }
            });
        }
    }
}

function boot() {
    const publishableKey =
        document.querySelector('meta[name="stripe-publishable-key"]')
            ?.content ?? '';

    const secret =
        document.querySelector('meta[name="stripe-secret"]')?.content ?? '';

    const onlyAuthorization =
        document.querySelector('meta[name="only-authorization"]')?.content ??
        '';

    const stripeConnect =
        document.querySelector('meta[name="stripe-account-id"]')?.content ?? '';

    let s = new StripeCreditCard(
        publishableKey,
        secret,
        onlyAuthorization,
        stripeConnect
    );

    s.handle();

    /** @type {NodeListOf<HTMLInputElement>} */
    const tokens = document.querySelectorAll('input.toggle-payment-with-token');

    if (tokens.length > 0) {
        tokens[0].click();
    }
}

instant() ? boot() : wait('#stripe-credit-card-payment').then(() => boot());
