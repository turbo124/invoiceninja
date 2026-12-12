<?php

namespace App\Http\Controllers;

use App\Http\Requests\Quote\PreviewQuoteProposalRequest;
use App\Models\Client;
use App\Models\Quote;
use App\Services\Quote\QuoteOptions;
use App\Services\Quote\QuoteProposal;
use Illuminate\Http\JsonResponse;

class QuoteProposalController extends Controller
{
    public function preview(PreviewQuoteProposalRequest $request, QuoteProposal $proposals, QuoteOptions $options): JsonResponse
    {
        $quote = $this->draft($request);
        $quote->proposal = $proposals->validate($request->input('proposal'), (array) $quote->line_items);
        $selected = $request->has('selected_options') ? $request->input('selected_options') : $proposals->defaults($quote);
        $selected = $options->validateSelection($quote, $selected);
        $proposals->assertSelection($quote, $selected, complete: false);
        $proposal = $proposals->presentation($quote, $selected);

        return response()->json([
            'data' => [
                'amount' => $proposal['amount'],
                'partial' => $proposal['partial'],
                'total' => $proposal['total'],
                'deposit' => $proposal['deposit'],
                'selected_options' => $selected,
                'html' => view('portal.ninja2020.quotes.includes.proposal', ['proposal' => $proposal, 'client' => $quote->client, 'interactive' => false])->render(),
            ],
        ])->header('Cache-Control', 'no-store');
    }

    public function pricing(PreviewQuoteProposalRequest $request, QuoteProposal $proposals): JsonResponse
    {
        return response()->json(['data' => $proposals->pricing($this->draft($request))])->header('Cache-Control', 'no-store');
    }

    private function draft(PreviewQuoteProposalRequest $request): Quote
    {
        $company = auth()->user()->company();
        $client = Client::query()->where('company_id', $company->id)->findOrFail($request->input('client_id'));
        $quote = new Quote();
        $quote->fill($request->except(['id', 'proposal', 'selected_options']));
        $quote->company_id = $company->id;
        $quote->setRelation('company', $company);
        $quote->setRelation('client', $client);
        $saved = $request->savedQuote();
        foreach ([1, 2, 3, 4] as $index) {
            $quote->{"custom_surcharge_tax$index"} = $saved ? $saved->{"custom_surcharge_tax$index"} : $company->{"custom_surcharge_taxes$index"};
        }
        return $quote;
    }
}
