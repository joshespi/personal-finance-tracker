<?php

namespace App\Models;

use App\Enums\DashboardWidget;
use App\Enums\EmailSummaryFrequency;
use App\Enums\EmailSummarySection;
use App\Enums\Feature;
use Carbon\CarbonInterface;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Collection;

use function Illuminate\Support\enum_value;

// is_admin and email_summary_last_sent_at deliberately excluded: neither is ever user-submitted,
// even though every current write path already passes a validated array rather than
// $request->all() — this is defense-in-depth against a future call site introducing that
// mistake. Their legitimate writers (Admin\UserController::update, recordEmailSummarySent)
// set them explicitly instead.
#[Fillable(['name', 'email', 'password', 'emergency_fund_target_months', 'target_stock_pct', 'target_crypto_pct', 'target_real_estate_pct', 'target_bond_pct', 'notify_scheduled_transactions', 'dashboard_preferences', 'features', 'email_summary_frequencies', 'email_summary_sections'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable implements MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected function casts(): array
    {
        return [
            'email_verified_at'             => 'datetime',
            'password'                      => 'hashed',
            'is_admin'                      => 'boolean',
            'emergency_fund_target_months'  => 'integer',
            'target_stock_pct'              => 'decimal:2',
            'target_crypto_pct'             => 'decimal:2',
            'target_real_estate_pct'        => 'decimal:2',
            'target_bond_pct'               => 'decimal:2',
            'notify_scheduled_transactions' => 'boolean',
            'dashboard_preferences'         => 'array',
            'features'                      => 'array',
            'email_summary_frequencies'     => 'array',
            'email_summary_sections'        => 'array',
            'email_summary_last_sent_at'    => 'array',
        ];
    }

    /**
     * Drops email verification when the address was just changed: the new mailbox hasn't been
     * proven to belong to the user, so carrying the old verification over would mark an
     * unverified address as verified. Call after fill(), before save().
     */
    public function unverifyIfEmailChanged(): void
    {
        if ($this->isDirty('email')) {
            $this->email_verified_at = null;
        }
    }

    /**
     * Whether a given dashboard block should render for this user. Widgets are
     * visible by default — only an explicit false in dashboard_preferences hides
     * one, so newly-added widgets show up for existing users automatically.
     */
    public function showsWidget(DashboardWidget|string $widget): bool
    {
        $case = is_string($widget) ? DashboardWidget::tryFrom($widget) : $widget;

        if ($case !== null && ! $case->isVisibleFor($this)) {
            return false;
        }

        return (bool) ($this->dashboard_preferences[enum_value($widget)] ?? true);
    }

    /** Whether a top-level module is on for this user. Enabled unless explicitly set false. */
    public function hasFeature(Feature|string $feature): bool
    {
        return (bool) ($this->features[enum_value($feature)] ?? true);
    }

    /** Quick-add covers cash entries and portfolio buys, so it needs at least one of those modules. */
    public function canQuickAdd(): bool
    {
        return $this->hasFeature(Feature::Cash) || $this->hasFeature(Feature::Investing);
    }

    /*
     * "Counted module" gating: a switched-off module's data is kept but contributes nothing to
     * cross-module figures (net worth, forecast, pension floor). Use these instead of re-deriving
     * `hasFeature(...) ? x : 0` at each call site, so a missed one can't leak hidden-module data.
     */

    /** Active portfolios of the Investing module, or none when it's off. */
    public function countedPortfolios(array $with = []): EloquentCollection
    {
        return $this->hasFeature(Feature::Investing)
            ? $this->portfolios()->active()->with($with)->get()
            : new EloquentCollection();
    }

    public function countedPortfolioValue(): float
    {
        return $this->hasFeature(Feature::Investing) ? $this->latestPortfolioValue() : 0.0;
    }

    public function countedCash(): float
    {
        return $this->hasFeature(Feature::Cash) ? $this->totalCash() : 0.0;
    }

    public function countedDebt(): float
    {
        return $this->hasFeature(Feature::Cash) ? $this->totalDebt() : 0.0;
    }

    /** @return list<Feature> */
    public function enabledFeatures(): array
    {
        return array_values(array_filter(Feature::cases(), fn (Feature $f) => $this->hasFeature($f)));
    }

    /** Whether this user opted into a given email-summary cadence. Off by default (opt-in). */
    public function wantsEmailFrequency(EmailSummaryFrequency|string $frequency): bool
    {
        return in_array(enum_value($frequency), $this->email_summary_frequencies ?? [], true);
    }

    /** Whether this user has already been sent $frequency's summary for the period $at falls in. */
    public function alreadySentEmailSummary(EmailSummaryFrequency $frequency, CarbonInterface $at): bool
    {
        return ($this->email_summary_last_sent_at[$frequency->value] ?? null) === $frequency->periodKey($at);
    }

    /**
     * Records a summary send so a repeat run in the same period is recognised as a duplicate.
     * forceFill because the column is deliberately not mass-assignable (see above) — this is
     * its only writer, and nothing user-submitted may clear a user's own dedupe record.
     */
    public function recordEmailSummarySent(EmailSummaryFrequency $frequency, CarbonInterface $at): void
    {
        $this->forceFill([
            'email_summary_last_sent_at' => [
                ...($this->email_summary_last_sent_at ?? []),
                $frequency->value => $frequency->periodKey($at),
            ],
        ])->save();
    }

    /** Whether this user opted into a given email-summary content section. Off by default (opt-in). */
    public function wantsEmailSummarySection(EmailSummarySection|string $section): bool
    {
        $case = is_string($section) ? EmailSummarySection::tryFrom($section) : $section;

        if ($case !== null && ! $case->isVisibleFor($this)) {
            return false;
        }

        return in_array(enum_value($section), $this->email_summary_sections ?? [], true);
    }

    public function portfolios(): HasMany
    {
        return $this->hasMany(Portfolio::class);
    }

    public function assetClassifications(): HasMany
    {
        return $this->hasMany(UserAssetClassification::class);
    }

    // Applies this user's per-asset type overrides onto the given Asset models in place
    // (allocation + display only — the global Asset.asset_type that drives the price feed is untouched).
    public function applyAssetClassifications(Collection $assets): void
    {
        $ids = $assets->pluck('id')->filter()->all();
        if (empty($ids)) {
            return;
        }

        $overrides = $this->assetClassifications()->whereIn('asset_id', $ids)->pluck('asset_type', 'asset_id');

        foreach ($assets as $asset) {
            if ($asset && $overrides->has($asset->id)) {
                $asset->asset_type = $overrides->get($asset->id);
            }
        }
    }

    public function loginHistory(): HasMany
    {
        return $this->hasMany(LoginHistory::class);
    }

    public function liabilities(): HasMany
    {
        return $this->hasMany(Liability::class);
    }

    public function pensions(): HasMany
    {
        return $this->hasMany(Pension::class);
    }

    public function cashAccounts(): HasMany
    {
        return $this->hasMany(CashAccount::class);
    }

    public function envelopes(): HasMany
    {
        return $this->hasMany(Envelope::class);
    }

    public function scheduledTransactions(): HasMany
    {
        return $this->hasMany(ScheduledTransaction::class);
    }

    public function incomeCategories(): HasMany
    {
        return $this->hasMany(IncomeCategory::class);
    }

    public function cashDeposits(): Builder
    {
        return CashTransaction::query()
            ->join('cash_accounts', 'cash_accounts.id', '=', 'cash_transactions.cash_account_id')
            ->where('cash_accounts.user_id', $this->id)
            ->where('cash_transactions.type', 'deposit');
    }

    /**
     * Total deposits over the last $months *complete* calendar months (the
     * in-progress month is excluded so a mid-month call doesn't dilute the
     * average). The one definition of "trailing income" shared by the forecast
     * and retirement projections.
     */
    public function incomeForTrailingMonths(int $months): float
    {
        return (float) $this->cashDeposits()
            ->whereBetween('cash_transactions.occurred_at', self::trailingMonthsWindow($months))
            ->sum('cash_transactions.amount');
    }

    /** Envelope-tagged withdrawals across all of this user's envelopes — the spend twin of cashDeposits(). */
    public function envelopeSpends(): Builder
    {
        return CashTransaction::query()
            ->join('envelopes', 'envelopes.id', '=', 'cash_transactions.envelope_id')
            ->where('envelopes.user_id', $this->id)
            ->where('cash_transactions.type', 'withdrawal');
    }

    /**
     * The spend-side mirror of incomeForTrailingMonths() — total envelope-tagged
     * withdrawals over the last $months *complete* calendar months, same
     * complete-months convention, so "monthly income" and "monthly spend" stay
     * comparable wherever both are used together (e.g. a savings-rate calculation).
     */
    public function spendForTrailingMonths(int $months): float
    {
        return (float) $this->envelopeSpends()
            ->whereBetween('cash_transactions.occurred_at', self::trailingMonthsWindow($months))
            ->sum('cash_transactions.amount');
    }

    /** [start, end] of the last $months complete calendar months (the current month excluded). */
    private static function trailingMonthsWindow(int $months): array
    {
        return [now()->subMonths($months)->startOfMonth(), now()->subMonth()->endOfMonth()];
    }

    public function readyToAssign(): float
    {
        $funded = (float) EnvelopeTransaction::query()
            ->join('envelopes', 'envelopes.id', '=', 'envelope_transactions.envelope_id')
            ->where('envelopes.user_id', $this->id)
            ->where('envelope_transactions.type', 'fund')
            ->sum('envelope_transactions.amount');

        $spent = (float) $this->envelopeSpends()->sum('cash_transactions.amount');

        return round($this->totalCash() - ($funded - $spent), 2);
    }

    private ?float $totalCashCache = null;

    public function totalCash(): float
    {
        if ($this->totalCashCache === null) {
            $query = CashTransaction::query()
                ->join('cash_accounts', 'cash_accounts.id', '=', 'cash_transactions.cash_account_id')
                ->where('cash_accounts.user_id', $this->id);

            $this->totalCashCache = CashTransaction::balanceTotals($query)['working'];
        }

        return $this->totalCashCache;
    }

    private ?float $totalDebtCache = null;

    public function totalDebt(): float
    {
        if ($this->totalDebtCache === null) {
            $this->totalDebtCache = (float) $this->liabilities()
                ->with('latestBalance')
                ->get()
                ->sum(fn ($l) => $l->currentBalance());
        }

        return $this->totalDebtCache;
    }

    /**
     * Credit-card CashAccounts with money owed (a negative working balance) — real
     * revolving debt even though it isn't a Liability row. Consumed by DebtPayoffService
     * and AllocatorService, which need to fold it in alongside Liability debt.
     *
     * Deliberately NOT folded into totalDebt()/net worth: a credit card's negative
     * balance already reduces totalCash() (it's summed like any other CashAccount), so
     * subtracting it again via totalDebt() would double-count it in net_worth.
     *
     * Uses scopeWithCurrentBalance()'s batched sums rather than each account's balance()
     * so N credit cards cost one query instead of N.
     *
     * @return Collection<int, array{account: CashAccount, balance: float, apr: float, monthly_interest: float}>
     */
    public function creditCardDebts(): Collection
    {
        return $this->cashAccounts()
            ->creditCards()
            ->withCurrentBalance()
            ->get()
            ->map(function (CashAccount $a) {
                $balance = round($a->amountOwed($a->currentBalanceFromSums()), 2);

                return [
                    'account'          => $a,
                    'balance'          => $balance,
                    'apr'              => (float) ($a->interest_rate ?? 0),
                    'monthly_interest' => round($a->monthlyInterest($balance), 2),
                ];
            })
            ->filter(fn (array $row) => $row['balance'] > 0.01)
            ->values();
    }

    /** Sum of (market_value + manual_value) across each portfolio's most recent snapshot. */
    private ?float $latestPortfolioValueCache = null;

    /** Memoized like totalCash() — the Retirement tab reads it from both the controller and ForecastService. */
    public function latestPortfolioValue(): float
    {
        return $this->latestPortfolioValueCache ??= $this->queryLatestPortfolioValue();
    }

    private function queryLatestPortfolioValue(): float
    {
        return PortfolioSnapshot::latestTotalFor($this->portfolios()->pluck('id')) ?? 0.0;
    }
}
