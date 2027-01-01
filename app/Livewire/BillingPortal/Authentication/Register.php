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
use Livewire\Attributes\Locked;
use App\Models\Subscription;
use App\Models\ClientContact;
use App\Services\ClientPortal\CheckoutOtp;
use App\Utils\Traits\MakesHash;
use Livewire\Attributes\Computed;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * @property-read Subscription $subscription
 */
class Register extends Component
{
    use MakesHash;
    use VerifiesNewClientEmail;

    #[Locked]
    public string $subscription_id;

    public array $context;

    public ?string $email = null;

    public ?string $password;

    public array $formData = [];

    public array $state = [
        'initial_completed' => false,
        'register_form' => false,
    ];

    public array $register_fields = [];

    public array $additional_fields = [];


    #[Computed()]
    public function subscription()
    {
        return Subscription::find($this->decodePrimaryKey($this->subscription_id))->withoutRelations()->makeHidden(['webhook_configuration','steps']);
    }

    public function initial(): void
    {
        $this->validateOnly('email', ['email' => ClientContact::PORTAL_EMAIL_RULES]);

        $subscription = $this->subscription();
        $contact = app(CheckoutOtp::class)->registrationContact($subscription, $this->email);

        if ($contact && (int) $contact->company_id === (int) $subscription->company_id) {
            $this->addError('email', ctrans('texts.checkout_only_for_new_customers'));

            return;
        }

        $this->registerForm();
    }

    public function register(array $data)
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

        $this->createCustomer($service, $data);
    }

    public function exception($e, $stopPropagation): void
    {
        if (!$e instanceof ValidationException || !$this->state['register_form']) {
            return;
        }

        // A name-only form cannot show an email error or correct a failed code request.
        $errors = $e->errors();
        $needsEmail = isset($errors['email']) || (isset($errors['checkout']) && !$this->registrationChallenge);
        if ($needsEmail && !collect($this->register_fields)->where('visible', true)->contains('key', 'email')) {
            $this->reset('state', 'registrationChallenge', 'registrationCode');
        }
    }

    private function createCustomer(ClientRegisterService $service, array $data): void
    {
        $email = $this->newClientEmail($this->subscription(), $data['email'] ?? $this->email);

        if ($email === null) {
            return;
        }

        $data['email'] = $email;
        $contact = $service->register($data);

        auth()->guard('contact')->loginUsingId($contact->id, true);
        $this->dispatch('update-csrf', token: csrf_token());

        $this->dispatch('purchase.next');
    }

    private function registerForm()
    {
        $count = collect($this->subscription()->company->client_registration_fields ?? [])
            ->filter(fn($field) => $field['required'] === true || $field['visible'] === true)
            ->count();

        if ($count === 0) {
            $service = new ClientRegisterService(
                company: $this->subscription()->company,
            );

            $this->createCustomer($service, []);
            return;
        }

        $this->state['initial_completed'] = true;
        $this->register_fields = [...collect($this->subscription()->company->client_registration_fields ?? [])->toArray()];

        $first_gateway = collect($this->subscription()->company->company_gateways()->withoutTrashed()->get())
            ->sortBy('sort_order')
            ->first();

        $mappings = ClientRegisterService::mappings();

        collect($first_gateway?->driver()->getClientRequiredFields() ?? [])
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

    public function mount()
    {
        if (auth()->guard('contact')->check()) {
            // $this->dispatch('purchase.context', property: 'contact', value: auth()->guard('contact')->user());
            $this->dispatch('purchase.next');
        }

    }

    public function render()
    {
        return view('billing-portal.v3.authentication.register');
    }
}
