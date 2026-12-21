<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\ActivityLog;
use App\Models\CashAccount;
use App\Models\CashTransaction;
use App\Models\Envelope;
use App\Models\Portfolio;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;

/**
 * Records portfolio transactions from validated form input — the one place that normalises
 * the symbol, resolves the shared Asset, creates the row and writes the activity log. Used by
 * the portfolio "add transaction" form and by "invest from an envelope".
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
     * Record a buy plus the envelope-tagged cash withdrawal that paid for it, linked so that
     * deleting either leg removes the other.
     */
    public function recordEnvelopeInvestment(Portfolio $portfolio, CashAccount $cashAccount, Envelope $envelope, array $data): Transaction
    {
        return DB::transaction(function () use ($portfolio, $cashAccount, $envelope, $data) {
            $buy = $this->record($portfolio, $data);
            $this->syncEnvelopeFunding($buy, $envelope, $cashAccount);

            return $buy;
        });
    }

    /**
     * Bring a transaction's envelope funding in line with its current state: a Buy with an
     * envelope and account gets (or updates) its linked withdrawal for totalCost() on the
     * buy's date; anything else loses the tag and the withdrawal.
     */
    public function syncEnvelopeFunding(Transaction $buy, ?Envelope $envelope, ?CashAccount $account): void
    {
        DB::transaction(function () use ($buy, $envelope, $account) {
            if ($envelope && $account && $buy->type === TransactionType::Buy) {
                $buy->update(['envelope_id' => $envelope->id]);
                // Fresh load: an edit may have just moved the buy to another portfolio.
                $buy->load('asset', 'portfolio');

                CashTransaction::updateOrCreate(
                    ['investment_transaction_id' => $buy->id],
                    [
                        'cash_account_id' => $account->id,
                        'type'            => 'withdrawal',
                        'amount'          => $buy->totalCost(),
                        'envelope_id'     => $envelope->id,
                        'occurred_at'     => $buy->transacted_at->toDateString(),
                        'description'     => "Invested: {$buy->asset->symbol} ({$buy->portfolio->name})",
                    ],
                );

                return;
            }

            $buy->update(['envelope_id' => null]);
            // Query delete on purpose: the model's deleting hook would take the buy with it.
            CashTransaction::where('investment_transaction_id', $buy->id)->delete();
        });
    }
}
