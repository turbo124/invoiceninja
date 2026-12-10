<?php

use App\Models\Gateway;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration {
    public function up(): void
    {
        foreach (Gateway::whereIn('provider', ['Stripe', 'StripeConnect'])->get() as $gateway) {
            $fields = json_decode($gateway->fields, true) ?: [];
            $fields['use_stripe_card_surcharge'] = false;
            $gateway->fields = json_encode($fields);
            $gateway->save();
        }
    }

    public function down(): void
    {
        foreach (Gateway::whereIn('provider', ['Stripe', 'StripeConnect'])->get() as $gateway) {
            $fields = json_decode($gateway->fields, true) ?: [];
            unset($fields['use_stripe_card_surcharge']);
            $gateway->fields = json_encode($fields);
            $gateway->save();
        }
    }
};
