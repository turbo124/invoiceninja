<?php

namespace App\Http\Requests\Quote;

use App\Http\Requests\Request;
use App\Models\Client;
use App\Models\Quote;
use App\Utils\Traits\CleanLineItems;
use App\Utils\Traits\MakesHash;
use Illuminate\Validation\Rule;

class PreviewQuoteProposalRequest extends Request
{
    use CleanLineItems;
    use MakesHash;

    private ?Quote $previewQuote = null;

    public function savedQuote(): ?Quote
    {
        return $this->previewQuote;
    }

    public function authorize(): bool
    {
        $user = auth()->user();
        if ($this->filled('id')) {
            if (! is_int($this->input('id')) || $this->input('id') <= 0) {
                return false;
            }
            $quote = $this->previewQuote = Quote::query()->where('company_id', $user->company()->id)->find($this->input('id'));

            return $quote && ($user->can('view', $quote) || $user->can('edit', $quote));
        }

        return $user->can('create', Quote::class);
    }

    public function rules(): array
    {
        return [
            'client_id' => ['required', Rule::exists(Client::class, 'id')->where('company_id', auth()->user()->company()->id)->where('is_deleted', false), ...($this->previewQuote ? [Rule::in([$this->previewQuote->client_id])] : [])],
            'line_items' => ['present', 'array', 'max:200'],
            'line_items.*.quote_item_id' => ['required', 'string', 'max:100', 'distinct:strict'],
            'proposal' => ['required', 'array'],
            'selected_options' => ['sometimes', 'array'],
            'selected_options.*' => ['integer', 'distinct'],
            'discount' => ['sometimes', 'numeric'],
            'partial' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'is_amount_discount' => ['sometimes', 'boolean'],
            'uses_inclusive_taxes' => ['sometimes', 'boolean'],
            'tax_rate1' => ['sometimes', 'numeric'],
            'tax_rate2' => ['sometimes', 'numeric'],
            'tax_rate3' => ['sometimes', 'numeric'],
            'custom_surcharge1' => ['sometimes', 'numeric'],
            'custom_surcharge2' => ['sometimes', 'numeric'],
            'custom_surcharge3' => ['sometimes', 'numeric'],
            'custom_surcharge4' => ['sometimes', 'numeric'],
        ];
    }

    public function prepareForValidation(): void
    {
        $input = $this->decodePrimaryKeys($this->all());
        if (! empty($input['id']) && is_string($input['id'])) {
            $input['id'] = $this->decodePrimaryKey($input['id'], true);
        }
        $input['line_items'] = $this->cleanItems($input['line_items'] ?? []);
        $this->replace($input);
    }
}
