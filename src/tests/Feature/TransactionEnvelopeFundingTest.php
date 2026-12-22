<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\CashAccount;
use App\Models\CashTransaction;
use App\Models\Envelope;
use App\Models\EnvelopeTransaction;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PortfolioBuyService;
use App\Support\EnvelopeFunding;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class TransactionEnvelopeFundingTest extends TestCase
{
    private User $user;

    private CashAccount $account;

    private Envelope $envelope;

    private Portfolio $portfolio;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user      = User::factory()->create();
        $this->account   = CashAccount::factory()->for($this->user)->create();
        $this->envelope  = Envelope::factory()->for($this->user)->create();
        $this->portfolio = Portfolio::factory()->for($this->user)->create();

        CashTransaction::factory()->for($this->account)->deposit()->create(['amount' => 1000]);
        EnvelopeTransaction::factory()->for($this->envelope)->fund()->create(['amount' => 500]);
    }

    private function storePayload(array $over = []): array
    {
        return array_merge([
            'symbol'          => 'VOO',
            'asset_type'      => 'stock',
            'type'            => 'buy',
            'quantity'        => 2,
            'price_per_unit'  => 100,
            'fees'            => 1,
            'currency'        => 'USD',
            'transacted_at'   => '2026-11-01',
            'envelope_id'     => $this->envelope->id,
            'cash_account_id' => $this->account->id,
        ], $over);
    }

    private function updatePayload(Transaction $buy, array $over = []): array
    {
        return array_merge([
            'portfolio_id'   => $buy->portfolio_id,
            'type'           => 'buy',
            'quantity'       => (float) $buy->quantity,
            'price_per_unit' => (float) $buy->price_per_unit,
            'fees'           => (float) $buy->fees,
            'currency'       => 'USD',
            'transacted_at'  => $buy->transacted_at->format('Y-m-d'),
        ], $over);
    }

    /** A buy already funded from the envelope, as the Invest action would leave it. */
    private function taggedBuy(): Transaction
    {
        return app(PortfolioBuyService::class)->recordEnvelopeInvestment(
            $this->portfolio, new EnvelopeFunding($this->envelope, $this->account), $this->storePayload()
        );
    }

    private function untaggedBuy(): Transaction
    {
        $asset = Asset::factory()->stock()->create();

        return Transaction::factory()->for($this->portfolio)->for($asset)->buy()->create([
            'quantity' => 3, 'price_per_unit' => 50, 'fees' => 0, 'transacted_at' => '2026-10-15',
        ]);
    }

    public function test_storing_a_buy_with_an_envelope_creates_a_linked_withdrawal(): void
    {
        $this->actingAs($this->user)
            ->post(route('portfolios.transactions.store', $this->portfolio), $this->storePayload())
            ->assertRedirect(route('portfolios.transactions.index', $this->portfolio));

        $buy = Transaction::firstOrFail();
        $this->assertSame($this->envelope->id, $buy->envelope_id);

        $withdrawals = CashTransaction::where('investment_transaction_id', $buy->id)->get();
        $this->assertCount(1, $withdrawals);
        $this->assertEqualsWithDelta($buy->totalCost(), (float) $withdrawals[0]->amount, 0.001);
        $this->assertSame($this->account->id, $withdrawals[0]->cash_account_id);
        $this->assertSame($this->envelope->id, $withdrawals[0]->envelope_id);
        $this->assertSame('withdrawal', $withdrawals[0]->type);
        $this->assertEqualsWithDelta(299.0, $this->envelope->fresh()->balance(), 0.001);
    }

    public function test_editing_a_tagged_buy_updates_the_withdrawal_amount_and_date(): void
    {
        $buy = $this->taggedBuy();

        $this->actingAs($this->user)
            ->put(route('transactions.update', $buy), $this->updatePayload($buy, [
                'quantity'        => 3,
                'fees'            => 2,
                'transacted_at'   => '2026-11-05',
                'envelope_id'     => $this->envelope->id,
                'cash_account_id' => $this->account->id,
            ]))
            ->assertRedirect();

        $withdrawal = CashTransaction::where('investment_transaction_id', $buy->id)->sole();
        $this->assertEqualsWithDelta(302.0, (float) $withdrawal->amount, 0.001);
        $this->assertSame('2026-11-05', $withdrawal->occurred_at->toDateString());
        $this->assertEqualsWithDelta(198.0, $this->envelope->fresh()->balance(), 0.001);
    }

    public function test_tagging_an_existing_untagged_buy_creates_the_withdrawal(): void
    {
        $buy = $this->untaggedBuy();

        $this->actingAs($this->user)
            ->put(route('transactions.update', $buy), $this->updatePayload($buy, [
                'envelope_id'     => $this->envelope->id,
                'cash_account_id' => $this->account->id,
            ]))
            ->assertRedirect();

        $this->assertSame($this->envelope->id, $buy->fresh()->envelope_id);
        $withdrawal = CashTransaction::where('investment_transaction_id', $buy->id)->sole();
        $this->assertEqualsWithDelta(150.0, (float) $withdrawal->amount, 0.001);
        $this->assertSame('2026-10-15', $withdrawal->occurred_at->toDateString());
    }

    public function test_clearing_the_envelope_removes_the_withdrawal_but_keeps_the_buy(): void
    {
        $buy = $this->taggedBuy();

        $this->actingAs($this->user)
            ->put(route('transactions.update', $buy), $this->updatePayload($buy))
            ->assertRedirect();

        $this->assertModelExists($buy);
        $this->assertNull($buy->fresh()->envelope_id);
        $this->assertSame(0, CashTransaction::where('type', 'withdrawal')->count());
        $this->assertEqualsWithDelta(500.0, $this->envelope->fresh()->balance(), 0.001);
    }

    public function test_detaching_funding_keeps_the_buy_and_still_fires_withdrawal_delete_events(): void
    {
        $buy     = $this->taggedBuy();
        $deleted = 0;
        CashTransaction::deleted(function () use (&$deleted) {
            $deleted++;
        });

        $buy->detachFunding();

        $this->assertModelExists($buy);
        $this->assertNull($buy->fresh()->envelope_id);
        $this->assertSame(0, CashTransaction::where('type', 'withdrawal')->count());
        $this->assertSame(1, $deleted);
    }

    public function test_changing_a_tagged_buy_to_a_sell_removes_the_withdrawal(): void
    {
        $buy = $this->taggedBuy();

        $this->actingAs($this->user)
            ->put(route('transactions.update', $buy), $this->updatePayload($buy, [
                'type'            => 'sell',
                'envelope_id'     => $this->envelope->id,
                'cash_account_id' => $this->account->id,
            ]))
            ->assertRedirect();

        $this->assertModelExists($buy);
        $this->assertNull($buy->fresh()->envelope_id);
        $this->assertSame(0, CashTransaction::where('investment_transaction_id', $buy->id)->count());
    }

    public function test_storing_a_sell_with_an_envelope_ignores_it(): void
    {
        $this->actingAs($this->user)
            ->post(route('portfolios.transactions.store', $this->portfolio), $this->storePayload(['type' => 'sell']))
            ->assertRedirect();

        $this->assertNull(Transaction::firstOrFail()->envelope_id);
        $this->assertSame(0, CashTransaction::where('type', 'withdrawal')->count());
    }

    public function test_another_users_envelope_or_account_fails_validation(): void
    {
        $other         = User::factory()->create();
        $theirEnvelope = Envelope::factory()->for($other)->create();
        $theirAccount  = CashAccount::factory()->for($other)->create();

        $this->actingAs($this->user)
            ->post(route('portfolios.transactions.store', $this->portfolio), $this->storePayload(['envelope_id' => $theirEnvelope->id]))
            ->assertSessionHasErrors('envelope_id');

        $this->actingAs($this->user)
            ->post(route('portfolios.transactions.store', $this->portfolio), $this->storePayload(['cash_account_id' => $theirAccount->id]))
            ->assertSessionHasErrors('cash_account_id');

        $buy = $this->untaggedBuy();
        $this->actingAs($this->user)
            ->put(route('transactions.update', $buy), $this->updatePayload($buy, [
                'envelope_id'     => $theirEnvelope->id,
                'cash_account_id' => $this->account->id,
            ]))
            ->assertSessionHasErrors('envelope_id');

        $this->assertSame(1, Transaction::count());
        $this->assertSame(0, CashTransaction::where('type', 'withdrawal')->count());
    }

    public function test_envelope_without_cash_account_fails_validation(): void
    {
        $this->actingAs($this->user)
            ->post(route('portfolios.transactions.store', $this->portfolio), $this->storePayload(['cash_account_id' => null]))
            ->assertSessionHasErrors('cash_account_id');

        $this->assertSame(0, Transaction::count());
    }

    public function test_store_ignores_envelope_when_cash_feature_is_off(): void
    {
        $this->user->update(['features' => ['cash' => false]]);

        $this->actingAs($this->user)
            ->post(route('portfolios.transactions.store', $this->portfolio), $this->storePayload())
            ->assertRedirect();

        $this->assertNull(Transaction::firstOrFail()->envelope_id);
        $this->assertSame(0, CashTransaction::where('type', 'withdrawal')->count());
    }

    public function test_update_keeps_existing_link_when_cash_feature_is_off(): void
    {
        $buy = $this->taggedBuy();
        $this->user->update(['features' => ['cash' => false]]);

        $this->actingAs($this->user)
            ->put(route('transactions.update', $buy), $this->updatePayload($buy, ['quantity' => 5]))
            ->assertRedirect();

        $this->assertSame($this->envelope->id, $buy->fresh()->envelope_id);
        $withdrawal = CashTransaction::where('investment_transaction_id', $buy->id)->sole();
        // 5 x 100 + 1 fee: the hidden link still follows the edited buy.
        $this->assertEqualsWithDelta(501.0, (float) $withdrawal->amount, 0.001);
    }

    public function test_update_with_cash_off_releases_the_withdrawal_when_type_changes_from_buy(): void
    {
        $buy = $this->taggedBuy();
        $this->user->update(['features' => ['cash' => false]]);

        $this->actingAs($this->user)
            ->put(route('transactions.update', $buy), $this->updatePayload($buy, ['type' => 'sell', 'quantity' => 5]))
            ->assertRedirect();

        $this->assertNull($buy->fresh()->envelope_id);
        $withdrawal = CashTransaction::where('type', 'withdrawal')->sole();
        $this->assertFalse($withdrawal->isInvestmentFunding());
        $this->assertSame($this->envelope->id, $withdrawal->envelope_id);
        $this->assertEqualsWithDelta(201.0, (float) $withdrawal->amount, 0.001);
    }

    /** Simulates deleting the envelope: the FK nulls the tag on both legs, the withdrawal stays. */
    private function orphanedBuy(): Transaction
    {
        $buy = $this->taggedBuy();
        $buy->forceFill(['envelope_id' => null])->save();
        CashTransaction::where('investment_transaction_id', $buy->id)->update(['envelope_id' => null]);

        return $buy->fresh();
    }

    public function test_editing_a_buy_whose_envelope_was_deleted_keeps_the_withdrawal(): void
    {
        $buy = $this->orphanedBuy();

        $this->actingAs($this->user)
            ->put(route('transactions.update', $buy), $this->updatePayload($buy, ['notes' => 'fixed a typo']))
            ->assertRedirect();

        $this->assertSame('fixed a typo', $buy->fresh()->notes);
        $this->assertSame(1, CashTransaction::where('investment_transaction_id', $buy->id)->count());
    }

    public function test_changing_an_orphaned_buy_to_a_sell_without_an_envelope_releases_the_withdrawal(): void
    {
        $buy = $this->orphanedBuy();

        $this->actingAs($this->user)
            ->put(route('transactions.update', $buy), $this->updatePayload($buy, ['type' => 'sell']))
            ->assertRedirect();

        $this->assertSame('sell', $buy->fresh()->type->value);
        $withdrawal = CashTransaction::where('type', 'withdrawal')->sole();
        $this->assertFalse($withdrawal->isInvestmentFunding());
        $this->assertEqualsWithDelta(201.0, (float) $withdrawal->amount, 0.001);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_editing_an_orphaned_buy_resyncs_its_withdrawal(bool $cashOn): void
    {
        $buy = $this->orphanedBuy();
        $this->user->update(['features' => ['cash' => $cashOn]]);

        $this->actingAs($this->user)
            ->put(route('transactions.update', $buy), $this->updatePayload($buy, [
                'quantity'      => 5,
                'transacted_at' => '2026-11-15',
            ]))
            ->assertRedirect();

        $withdrawal = CashTransaction::where('investment_transaction_id', $buy->id)->sole();
        $this->assertEqualsWithDelta(501.0, (float) $withdrawal->amount, 0.001);
        $this->assertSame('2026-11-15', $withdrawal->occurred_at->toDateString());
        $this->assertSame($this->account->id, $withdrawal->cash_account_id);
        $this->assertNull($withdrawal->envelope_id);
        $this->assertNull($buy->fresh()->envelope_id);
    }

    public function test_changing_an_orphaned_buy_to_a_sell_with_an_envelope_removes_the_withdrawal(): void
    {
        $buy = $this->orphanedBuy();

        $this->actingAs($this->user)
            ->put(route('transactions.update', $buy), $this->updatePayload($buy, [
                'type'            => 'sell',
                'envelope_id'     => $this->envelope->id,
                'cash_account_id' => $this->account->id,
            ]))
            ->assertRedirect();

        $this->assertNull($buy->fresh()->envelope_id);
        $this->assertSame(0, CashTransaction::where('type', 'withdrawal')->count());
    }

    public function test_deleting_an_envelope_into_another_moves_the_buys_tag_with_its_withdrawal(): void
    {
        $buy    = $this->taggedBuy();
        $target = Envelope::factory()->for($this->user)->create();

        $this->actingAs($this->user)
            ->delete(route('envelopes.destroy', $this->envelope), ['reassign_to' => $target->id])
            ->assertRedirect();

        $this->assertSame($target->id, $buy->fresh()->envelope_id);
        $this->assertSame($target->id, CashTransaction::where('investment_transaction_id', $buy->id)->sole()->envelope_id);
    }

    public function test_choosing_an_envelope_for_an_orphaned_buy_relinks_the_withdrawal(): void
    {
        $buy = $this->orphanedBuy();

        $this->actingAs($this->user)
            ->put(route('transactions.update', $buy), $this->updatePayload($buy, [
                'envelope_id'     => $this->envelope->id,
                'cash_account_id' => $this->account->id,
            ]))
            ->assertRedirect();

        $this->assertSame($this->envelope->id, $buy->fresh()->envelope_id);
        $withdrawal = CashTransaction::where('investment_transaction_id', $buy->id)->sole();
        $this->assertSame($this->envelope->id, $withdrawal->envelope_id);
    }

    public function test_deleting_the_cash_account_keeps_the_buy_and_clears_its_envelope(): void
    {
        $buy = $this->taggedBuy();

        // Paid from a different account, so its tag and withdrawal must survive.
        $otherAccount = CashAccount::factory()->for($this->user)->create();
        $otherBuy     = app(PortfolioBuyService::class)->recordEnvelopeInvestment(
            $this->portfolio, new EnvelopeFunding($this->envelope, $otherAccount), $this->storePayload()
        );

        $this->actingAs($this->user)
            ->delete(route('cash-accounts.destroy', $this->account))
            ->assertRedirect(route('cash-accounts.index'));

        $this->assertModelMissing($this->account);
        $this->assertModelExists($buy);
        $this->assertNull($buy->fresh()->envelope_id);
        $this->assertSame($this->envelope->id, $otherBuy->fresh()->envelope_id);
        $this->assertSame($otherBuy->id, CashTransaction::sole()->investment_transaction_id);
        $this->assertEqualsWithDelta(299.0, $this->envelope->fresh()->balance(), 0.001);
        $this->assertEqualsWithDelta(-201.0, $otherAccount->fresh()->balance(), 0.001);
    }

    public function test_deleting_the_portfolio_keeps_the_withdrawal_as_ordinary_spending(): void
    {
        $buy        = $this->taggedBuy();
        $withdrawal = CashTransaction::where('investment_transaction_id', $buy->id)->sole();

        $this->actingAs($this->user)
            ->delete(route('portfolios.destroy', $this->portfolio))
            ->assertRedirect(route('portfolios.index'));

        $this->assertModelMissing($buy);
        $this->assertFalse($withdrawal->fresh()->isInvestmentFunding());
        $this->assertSame($this->envelope->id, $withdrawal->fresh()->envelope_id);
        $this->assertEqualsWithDelta(799.0, $this->account->fresh()->balance(), 0.001);
        $this->assertEqualsWithDelta(299.0, $this->envelope->fresh()->balance(), 0.001);
    }

    public function test_account_and_portfolio_delete_prompts_state_what_happens_to_funded_buys(): void
    {
        $prompts = [
            route('cash-accounts.index')                => 'Investments it paid for stay in your portfolios but no longer show an envelope.',
            route('cash-accounts.show', $this->account) => 'Investments it paid for stay in your portfolios but no longer show an envelope.',
            route('portfolios.index')                   => 'Cash withdrawals that paid for its investments stay in your ledger as spending.',
        ];

        $this->untaggedBuy();
        foreach ($prompts as $url => $prompt) {
            $this->actingAs($this->user)->get($url)->assertOk()->assertDontSee($prompt);
        }

        $this->taggedBuy();
        foreach ($prompts as $url => $prompt) {
            $this->actingAs($this->user)->get($url)->assertOk()->assertSee($prompt);
        }
    }

    public function test_create_and_edit_receive_envelope_options(): void
    {
        $buy = $this->taggedBuy();

        $this->actingAs($this->user)
            ->get(route('portfolios.transactions.create', $this->portfolio))
            ->assertOk()
            ->assertViewHas('envelopes', fn ($e) => $e->pluck('id')->all() === [$this->envelope->id])
            ->assertViewHas('cashAccounts', fn ($a) => $a->pluck('id')->all() === [$this->account->id]);

        $this->actingAs($this->user)
            ->get(route('transactions.edit', $buy))
            ->assertOk()
            ->assertViewHas('transaction', fn ($t) => $t->relationLoaded('fundingWithdrawal')
                && $t->fundingWithdrawal->cash_account_id === $this->account->id)
            ->assertViewHas('envelopes', fn ($e) => $e->count() === 1);
    }

    public function test_create_gets_empty_options_when_cash_feature_is_off(): void
    {
        $this->user->update(['features' => ['cash' => false]]);

        $this->actingAs($this->user)
            ->get(route('portfolios.transactions.create', $this->portfolio))
            ->assertOk()
            ->assertViewHas('envelopes', fn ($e) => $e->isEmpty())
            ->assertViewHas('cashAccounts', fn ($a) => $a->isEmpty());
    }

    public function test_create_page_hides_envelope_field_when_cash_feature_is_off(): void
    {
        $this->user->update(['features' => ['cash' => false]]);

        $this->actingAs($this->user)
            ->get(route('portfolios.transactions.create', $this->portfolio))
            ->assertOk()
            ->assertDontSee('name="envelope_id"', false)
            ->assertDontSee('Paid from envelope');
    }

    public function test_create_page_renders_envelope_field_when_cash_feature_is_on(): void
    {
        $this->actingAs($this->user)
            ->get(route('portfolios.transactions.create', $this->portfolio))
            ->assertOk()
            ->assertSee('name="envelope_id"', false)
            ->assertSee('name="cash_account_id"', false)
            ->assertSee('Paid from envelope')
            ->assertSee($this->envelope->name);
    }

    public function test_create_page_hides_envelope_field_when_user_has_no_cash_accounts(): void
    {
        CashAccount::query()->delete();

        $this->actingAs($this->user)
            ->get(route('portfolios.transactions.create', $this->portfolio))
            ->assertOk()
            ->assertDontSee('name="envelope_id"', false);
    }

    public function test_old_envelope_input_is_escaped_for_javascript(): void
    {
        $this->actingAs($this->user)
            ->withSession(['_old_input' => ['envelope_id' => "1'+alert(1)+'"]])
            ->get(route('portfolios.transactions.create', $this->portfolio))
            ->assertOk()
            ->assertSee('envelopeId: \'1\u0027+alert(1)+\u0027\'', false)
            ->assertDontSee("envelopeId: '1'+alert(1)", false);
    }

    public function test_edit_page_preselects_current_envelope_and_account(): void
    {
        $buy = $this->taggedBuy();

        $this->actingAs($this->user)
            ->get(route('transactions.edit', $buy))
            ->assertOk()
            ->assertSee('<option value="'.$this->envelope->id.'" selected>', false)
            ->assertSee('<option value="'.$this->account->id.'" selected>', false);
    }

    public function test_transaction_lists_warn_that_deleting_a_funded_buy_removes_the_withdrawal(): void
    {
        $warning = 'Delete this investment? The cash withdrawal that paid for it will be deleted too.';
        $urls    = [route('portfolios.transactions.index', $this->portfolio), route('transactions.all')];

        $this->untaggedBuy();
        foreach ($urls as $url) {
            $this->actingAs($this->user)->get($url)->assertOk()->assertDontSee($warning);
        }

        $this->taggedBuy();
        foreach ($urls as $url) {
            $this->actingAs($this->user)->get($url)->assertOk()->assertSee($warning);
        }
    }

    public function test_index_shows_envelope_label_for_tagged_buy(): void
    {
        $this->taggedBuy();

        $this->actingAs($this->user)
            ->get(route('portfolios.transactions.index', $this->portfolio))
            ->assertOk()
            ->assertSee('from '.$this->envelope->name);
    }
}
