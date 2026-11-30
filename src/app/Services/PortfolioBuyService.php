<?php

namespace App\Services;

use App\Enums\TransactionType;
use App\Models\ActivityLog;
use App\Models\CashAccount;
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
    public function record(Portfolio $portfolio, array $data, array $extra = []): Transaction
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
            ...$extra,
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
            $buy = $this->record($portfolio, $data, ['envelope_id' => $envelope->id]);

            $cashAccount->transactions()->create([
                'type'                      => 'withdrawal',
                'amount'                    => $buy->totalCost(),
                'envelope_id'               => $envelope->id,
                'investment_transaction_id' => $buy->id,
                'occurred_at'               => $data['transacted_at'],
                'description'               => "Invested: {$buy->asset->symbol} ({$portfolio->name})",
            ]);

            return $buy;
        });
    }
}
