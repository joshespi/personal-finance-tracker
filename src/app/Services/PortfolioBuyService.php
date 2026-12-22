<?php

namespace App\Services;

use App\Enums\Feature;
use App\Enums\TransactionType;
use App\Models\ActivityLog;
use App\Models\CashTransaction;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Models\User;
use App\Support\EnvelopeFunding;
use Illuminate\Support\Facades\DB;

/**
 * Records portfolio transactions from validated form input — the one place that normalises
 * the symbol, resolves the shared Asset, creates the row and writes the activity log. Used by
 * the portfolio "add transaction" form and by "invest from an envelope". Also owns how a buy's
 * envelope funding (its tag and linked cash withdrawal) follows the buy when it is edited.
 */
class PortfolioBuyService
{
    /**
     * @param  array  $data  validated: symbol, asset_type, quantity, price_per_unit, transacted_at;
     *                       optional: type (default buy), fees, currency (default USD), notes
     */
    public function record(Portfolio $portfolio, array $data): Transaction
    {
        $symbol = AssetService::normalizeSymbol($data['symbol']);
        $asset  = AssetService::findOrCreateBySymbol($symbol, $data['asset_type']);
        $type   = $data['type'] ?? TransactionType::Buy->value;

        $transaction = $portfolio->transactions()->create([
            'asset_id'       => $asset->id,
            'type'           => $type,
            'quantity'       => $data['quantity'],
            'price_per_unit' => $data['price_per_unit'],
            'fees'           => $data['fees'] ?? 0,
            'currency'       => $data['currency'] ?? 'USD',
            'transacted_at'  => $data['transacted_at'],
            'notes'          => $data['notes'] ?? null,
        ]);
        $transaction->setRelation('asset', $asset);

        ActivityLog::record('transaction.created', null, [
            'symbol' => $symbol,
            'type'   => $type,
        ]);

        return $transaction;
    }

    /**
     * Record a transaction from the "add transaction" form, paid from the chosen envelope when
     * it is a Buy. The envelope fields are ignored for other types and while Cash is off.
     *
     * @param  array  $data  as for record(), plus optional envelope_id and cash_account_id
     */
    public function recordWithFunding(Portfolio $portfolio, array $data, User $user): Transaction
    {
        $funding = $user->hasFeature(Feature::Cash) ? $this->chosenFunding($user, $data) : null;

        // record() reads only the keys it knows, so the envelope fields can stay in $data.
        return $funding && $data['type'] === TransactionType::Buy->value
            ? $this->recordEnvelopeInvestment($portfolio, $funding, $data)
            : $this->record($portfolio, $data);
    }

    /**
     * Record a buy plus the envelope-tagged cash withdrawal that paid for it, linked so that
     * deleting either leg removes the other.
     */
    public function recordEnvelopeInvestment(Portfolio $portfolio, EnvelopeFunding $funding, array $data): Transaction
    {
        return DB::transaction(function () use ($portfolio, $funding, $data) {
            $buy = $this->record($portfolio, $data);
            $this->syncEnvelopeFunding($buy, $funding);

            return $buy;
        });
    }

    /**
     * Update a transaction and bring its envelope funding in line, as one unit.
     *
     * @param  array  $attributes  the transaction columns to store
     * @param  array  $fundingInput  form input; only envelope_id and cash_account_id are read
     */
    public function updateWithFunding(Transaction $transaction, array $attributes, array $fundingInput, User $user): void
    {
        // With Cash off the fields aren't on the form, so they say nothing about the funding.
        $cashOn  = $user->hasFeature(Feature::Cash);
        $funding = $cashOn ? $this->chosenFunding($user, $fundingInput) : null;

        // Decided before the update so envelope_id reflects the stored state. Envelope deleted
        // (tag nulled) but its withdrawal is still real spending: the form shows "None" for it,
        // so "None" there means "not chosen", not "remove the spend".
        $mayRemove = $cashOn && ($funding !== null || $transaction->envelope_id !== null);

        DB::transaction(function () use ($transaction, $attributes, $funding, $mayRemove) {
            $transaction->update($attributes);
            $isBuy = $transaction->type === TransactionType::Buy;

            if ($isBuy && $funding) {
                $this->syncEnvelopeFunding($transaction, $funding);
            } elseif ($mayRemove) {
                $transaction->detachFunding();
            } elseif ($withdrawal = $transaction->fundingWithdrawal()->first()) {
                $isBuy
                    ? $withdrawal->update($this->withdrawalFigures($transaction))
                    : $this->releaseWithdrawal($transaction, $withdrawal);
            }
        });
    }

    /**
     * The envelope and account picked on the form (ownership already checked by the rules), or
     * null when no envelope was chosen.
     */
    private function chosenFunding(User $user, array $fundingInput): ?EnvelopeFunding
    {
        if (empty($fundingInput['envelope_id'])) {
            return null;
        }

        return new EnvelopeFunding(
            $user->envelopes()->findOrFail($fundingInput['envelope_id']),
            $user->cashAccounts()->findOrFail($fundingInput['cash_account_id']),
        );
    }

    /**
     * Tag a buy with its envelope and create (or update) its linked withdrawal for totalCost()
     * on the buy's date. Callers wrap this in the transaction that writes the buy.
     */
    private function syncEnvelopeFunding(Transaction $buy, EnvelopeFunding $funding): void
    {
        $buy->update(['envelope_id' => $funding->envelope->id]);

        CashTransaction::updateOrCreate(
            ['investment_transaction_id' => $buy->id],
            [
                'cash_account_id' => $funding->account->id,
                'type'            => 'withdrawal',
                'envelope_id'     => $funding->envelope->id,
                ...$this->withdrawalFigures($buy),
            ],
        );
    }

    /** The withdrawal columns that follow the buy, whichever account and envelope it is charged to. */
    private function withdrawalFigures(Transaction $buy): array
    {
        // Fresh load: an edit may have just moved the buy to another portfolio.
        $buy->load('asset', 'portfolio');

        return [
            'amount'      => $buy->totalCost(),
            'occurred_at' => $buy->transacted_at->toDateString(),
            'description' => "Invested: {$buy->asset->symbol} ({$buy->portfolio->name})",
        ];
    }

    /**
     * Turn the withdrawal into ordinary, editable spending once its transaction is no longer a
     * Buy. The money was spent, so its amount, account and envelope stay as they are.
     */
    private function releaseWithdrawal(Transaction $transaction, CashTransaction $withdrawal): void
    {
        $withdrawal->update(['investment_transaction_id' => null]);
        $transaction->update(['envelope_id' => null]);
    }
}
