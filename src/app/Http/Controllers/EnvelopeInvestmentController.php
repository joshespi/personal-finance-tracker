<?php

namespace App\Http\Controllers;

use App\Models\CashAccount;
use App\Models\Envelope;
use App\Models\Transaction;
use App\Services\PortfolioBuyService;
use App\Support\EnvelopeFunding;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * "Invest from an envelope": records a portfolio buy AND the envelope-tagged cash withdrawal
 * that paid for it, as one unit — so the envelope balance, total cash and portfolio value
 * all move together (ready-to-assign and net worth stay put) instead of the money being
 * counted both as cash and as stock.
 */
class EnvelopeInvestmentController extends Controller
{
    public function store(Request $request, Envelope $envelope, PortfolioBuyService $buys): RedirectResponse
    {
        $this->authorize('update', $envelope);

        $userId = $request->user()->id;

        $validated = $request->validate(
            Arr::only(Transaction::fieldRules(), ['symbol', 'asset_type', 'quantity', 'price_per_unit', 'fees'])
            + [
                'portfolio_id'    => ['required', 'integer', 'exists:portfolios,id,user_id,'.$userId],
                'cash_account_id' => ['required', 'integer', CashAccount::ownershipRule($userId)],
                'transacted_at'   => ['required', 'date'],
            ]
        );

        $portfolio = $request->user()->portfolios()->findOrFail($validated['portfolio_id']);

        if ($closed = $this->redirectIfClosed($portfolio, 'transactions')) {
            return $closed;
        }

        $cashAccount = $request->user()->cashAccounts()->findOrFail($validated['cash_account_id']);
        $buy         = $buys->recordEnvelopeInvestment($portfolio, new EnvelopeFunding($envelope, $cashAccount), $validated);
        $symbol      = $buy->asset->symbol;

        return redirect()->route('envelopes.show', $envelope)
            ->with('success', 'Invested $'.number_format($buy->totalCost(), 2)." in {$symbol} from this envelope.");
    }
}
