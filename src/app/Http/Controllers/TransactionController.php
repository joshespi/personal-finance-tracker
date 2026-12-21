<?php

namespace App\Http\Controllers;

use App\Concerns\FiltersTransactionQuery;
use App\Enums\AssetType;
use App\Enums\Feature;
use App\Enums\TransactionType;
use App\Models\ActivityLog;
use App\Models\CashAccount;
use App\Models\Envelope;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PortfolioBuyService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class TransactionController extends Controller
{
    use FiltersTransactionQuery;

    public function index(Request $request, Portfolio $portfolio): View
    {
        $this->authorize('view', $portfolio);

        $query = $portfolio->transactions()->with([
            'asset',
            'envelope:id,name',
            'linkedFrom.portfolio',
            'linkedTo.portfolio',
        ]);

        $this->applyTransactionFilters($query, $request);

        [$sortCol, $sortDir] = $this->applyTransactionSort($query, $request, ['transacted_at', 'symbol', 'type', 'quantity']);

        $transactions = $query->paginate(50)->withQueryString();

        return view('transactions.index', compact('portfolio', 'transactions', 'sortCol', 'sortDir'));
    }

    public function create(Request $request, Portfolio $portfolio): View|RedirectResponse
    {
        $this->authorize('update', $portfolio);

        if ($closed = $this->redirectIfClosed($portfolio, 'transactions')) {
            return $closed;
        }

        return view('transactions.create', [
            'portfolio' => $portfolio,
            'types'     => TransactionType::options(),
            ...$this->envelopeFundingOptions($request->user()),
        ]);
    }

    public function store(Request $request, Portfolio $portfolio, PortfolioBuyService $buys): RedirectResponse
    {
        $this->authorize('update', $portfolio);

        if ($closed = $this->redirectIfClosed($portfolio, 'transactions')) {
            return $closed;
        }

        $user = $request->user();

        $validated = $request->validate(Transaction::fieldRules() + Transaction::envelopeFundingRules($user->id) + [
            'transacted_at' => ['required', 'date'],
            'notes'         => ['nullable', 'string', 'max:1000'],
        ]);

        [$envelope, $account] = $this->resolveEnvelopeFunding($user, $validated);

        // record() reads only the keys it knows, so the envelope fields can stay in $validated.
        $buy = $envelope && $validated['type'] === TransactionType::Buy->value
            ? $buys->recordEnvelopeInvestment($portfolio, $account, $envelope, $validated)
            : $buys->record($portfolio, $validated);

        $symbol = $buy->asset->symbol;

        return redirect()
            ->route('portfolios.transactions.index', $portfolio)
            ->with('success', "Transaction for {$symbol} added.");
    }

    public function edit(Request $request, Transaction $transaction): View
    {
        $this->authorize('update', $transaction);

        $transaction->load('asset', 'portfolio', 'fundingWithdrawal');
        $request->user()->applyAssetClassifications(collect([$transaction->asset]));

        return view('transactions.edit', [
            'transaction' => $transaction,
            'portfolio'   => $transaction->portfolio,
            'portfolios'  => $request->user()->portfolios()->orderBy('name')->get(),
            'types'       => TransactionType::options(),
            'assetTypes'  => AssetType::cases(),
            ...$this->envelopeFundingOptions($request->user()),
        ]);
    }

    public function update(Request $request, Transaction $transaction, PortfolioBuyService $buys): RedirectResponse
    {
        $this->authorize('update', $transaction);

        // Fetched once with closed_at: the Rule::in below and the closed-portfolio check
        // further down both need this set, and it's the same rows either way.
        $portfolios = $request->user()->portfolios()->get(['id', 'closed_at']);

        $validated = $request->validate(
            Arr::only(Transaction::fieldRules(), ['type', 'quantity', 'price_per_unit', 'fees', 'currency'])
            + [
                'portfolio_id'  => ['required', 'integer', Rule::in($portfolios->pluck('id'))],
                'fee_in_asset'  => ['nullable', 'boolean'],
                'transacted_at' => ['required', 'date'],
                'notes'         => ['nullable', 'string', 'max:1000'],
            ]
            + Transaction::envelopeFundingRules($request->user()->id)
        );

        $type       = TransactionType::from($validated['type']);
        $feeInAsset = $type->isTransfer() && ($validated['fee_in_asset'] ?? false);
        $fees       = (float) ($validated['fees'] ?? 0);

        // linked transfer pairs live across two portfolios by design (see PortfolioTransferController);
        // moving one leg independently would desync the pair, so the account can't be changed for them
        if ($type->isTransfer() && (int) $validated['portfolio_id'] !== $transaction->portfolio_id) {
            return back()->withInput()->with('error', 'Transfer transactions can\'t be moved to a different account.');
        }

        // store() refuses to add activity to a closed portfolio; moving an existing transaction
        // into one is the same thing by another route. Editing in place stays allowed — that's
        // correcting history, not adding to it.
        if ((int) $validated['portfolio_id'] !== $transaction->portfolio_id
            && $portfolios->firstWhere('id', (int) $validated['portfolio_id'])?->isClosed()) {
            return back()->withInput()->with('error', 'That portfolio is closed. Reopen it to move transactions into it.');
        }

        // quantity field on transfer_out edit shows gross (sent + fee); strip fee back out for storage
        // since holdings logic adds fees back when deducting from position
        $quantity = Transaction::netOfFee(
            (float) $validated['quantity'],
            $fees,
            $feeInAsset && $type === TransactionType::TransferOut
        );

        // Funding to sync after the update, or null to leave any existing link untouched.
        // Read before the update so envelope_id and the withdrawal reflect the stored state.
        $transaction->loadMissing('envelope', 'fundingWithdrawal.cashAccount');
        $withdrawal = $transaction->fundingWithdrawal;

        if ($request->user()->hasFeature(Feature::Cash)) {
            $funding = $this->resolveEnvelopeFunding($request->user(), $validated);

            // Envelope deleted (tag nulled) but its withdrawal is still real spending: the form
            // shows "None" for it, so "None" here means "not chosen", not "remove the spend".
            if ($funding[0] === null && $transaction->envelope_id === null && $withdrawal) {
                $funding = null;
            }
        } else {
            // With Cash off the fields aren't on the form: keep the link as it is, but while it's
            // still a Buy resync its withdrawal so the amount and date follow the edit.
            $funding = $type === TransactionType::Buy && $transaction->envelope && $withdrawal?->cashAccount
                ? [$transaction->envelope, $withdrawal->cashAccount]
                : null;
        }

        DB::transaction(function () use ($transaction, $validated, $quantity, $fees, $feeInAsset, $buys, $funding) {
            $transaction->update([
                'portfolio_id'   => $validated['portfolio_id'],
                'type'           => $validated['type'],
                'quantity'       => $quantity,
                'price_per_unit' => $validated['price_per_unit'],
                'fees'           => $fees,
                'fee_in_asset'   => $feeInAsset,
                'currency'       => $validated['currency'],
                'transacted_at'  => $validated['transacted_at'],
                'notes'          => $validated['notes'] ?? null,
            ]);

            if ($funding !== null) {
                $buys->syncEnvelopeFunding($transaction, ...$funding);
            }
        });

        return redirect()
            ->route('portfolios.transactions.index', $validated['portfolio_id'])
            ->with('success', 'Transaction updated.');
    }

    public function destroy(Request $request, Transaction $transaction): RedirectResponse
    {
        $this->authorize('delete', $transaction);

        $portfolioId = $transaction->portfolio_id;
        $symbol      = $transaction->asset->symbol ?? 'unknown';

        ActivityLog::record('transaction.deleted', null, ['symbol' => $symbol]);

        $transaction->delete();

        return redirect()
            ->route('portfolios.transactions.index', $portfolioId)
            ->with('success', 'Transaction deleted.');
    }

    /**
     * Envelope + cash-account choices for the "paid from an envelope" fields; empty when
     * the Cash module is off so the form hides them.
     *
     * @return array{envelopes: Collection, cashAccounts: Collection}
     */
    private function envelopeFundingOptions(User $user): array
    {
        if (! $user->hasFeature(Feature::Cash)) {
            return ['envelopes' => collect(), 'cashAccounts' => collect()];
        }

        return [
            'envelopes'    => $user->envelopes()->ordered()->get(['id', 'name', 'cash_account_id']),
            'cashAccounts' => $user->cashAccounts()->orderBy('name')->get(['id', 'name']),
        ];
    }

    /**
     * The validated envelope and account (ownership already checked by the rules), or
     * [null, null] when no envelope was chosen or the Cash module is off.
     *
     * @return array{0: ?Envelope, 1: ?CashAccount}
     */
    private function resolveEnvelopeFunding(User $user, array $validated): array
    {
        if (empty($validated['envelope_id']) || ! $user->hasFeature(Feature::Cash)) {
            return [null, null];
        }

        return [
            $user->envelopes()->findOrFail($validated['envelope_id']),
            $user->cashAccounts()->findOrFail($validated['cash_account_id']),
        ];
    }
}
