<?php

namespace Tests\Feature;

use App\Enums\Feature;
use App\Livewire\AllTransactions;
use App\Livewire\TransactionList;
use App\Models\CashAccount;
use App\Models\CashTransaction;
use App\Models\Envelope;
use App\Models\Portfolio;
use App\Models\Transaction;
use App\Models\User;
use App\Services\PortfolioBuyService;
use App\Support\EnvelopeFunding;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class InvestmentFundingEditGuardTest extends TestCase
{
    private User $user;

    private CashAccount $account;

    private Transaction $buy;

    private CashTransaction $funding;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user    = User::factory()->create();
        $this->account = CashAccount::factory()->for($this->user)->create();

        $this->buy = app(PortfolioBuyService::class)->recordEnvelopeInvestment(
            Portfolio::factory()->for($this->user)->create(),
            new EnvelopeFunding(Envelope::factory()->for($this->user)->create(), $this->account),
            [
                'symbol'         => 'VOO',
                'asset_type'     => 'stock',
                'type'           => 'buy',
                'quantity'       => 2,
                'price_per_unit' => 100,
                'fees'           => 1,
                'currency'       => 'USD',
                'transacted_at'  => '2026-11-01',
            ]
        );

        $this->funding = CashTransaction::where('investment_transaction_id', $this->buy->id)->sole();
    }

    public static function ledgers(): array
    {
        return [
            'single account' => [TransactionList::class],
            'all accounts'   => [AllTransactions::class],
        ];
    }

    private function ledger(string $component): Testable
    {
        $params = $component === TransactionList::class ? ['account' => $this->account] : [];

        return Livewire::actingAs($this->user->fresh())->test($component, $params);
    }

    #[DataProvider('ledgers')]
    public function test_start_edit_does_not_open_the_form_for_a_funding_row(string $component): void
    {
        $this->ledger($component)
            ->call('startEdit', $this->funding->id)
            ->assertSet('editingId', null)
            ->assertDontSeeHtml('wire:click="startEdit('.$this->funding->id.')"');
    }

    public function test_start_edit_on_a_funding_row_leaves_another_open_edit_alone(): void
    {
        $other = CashTransaction::factory()->for($this->account)->deposit()->create();

        $this->ledger(TransactionList::class)
            ->call('startEdit', $other->id)
            ->call('startEdit', $this->funding->id)
            ->assertSet('editingId', $other->id);
    }

    #[DataProvider('ledgers')]
    public function test_save_edit_on_a_forced_funding_row_writes_nothing(string $component): void
    {
        $before = $this->funding->fresh()->getAttributes();

        $ledger = $this->ledger($component)
            ->set('editingId', $this->funding->id)
            ->set('editType', 'withdrawal')
            ->set('editAmount', '5')
            ->set('editDescription', 'changed')
            ->set('editOccurredAt', '2026-12-01');

        if ($component === AllTransactions::class) {
            $ledger->set('editAccountId', $this->account->id);
        }

        $ledger->call('saveEdit')
            ->assertHasErrors('editAmount');

        $this->assertSame($before, $this->funding->fresh()->getAttributes());
    }

    public function test_a_funding_row_without_an_envelope_is_still_blocked(): void
    {
        $this->funding->update(['envelope_id' => null]);

        $this->ledger(TransactionList::class)
            ->call('startEdit', $this->funding->id)
            ->assertSet('editingId', null)
            ->set('editingId', $this->funding->id)
            ->set('editType', 'withdrawal')
            ->set('editAmount', '5')
            ->set('editOccurredAt', '2026-12-01')
            ->call('saveEdit')
            ->assertHasErrors('editAmount');

        $this->assertEqualsWithDelta(201.0, (float) $this->funding->fresh()->amount, 0.001);
    }

    public function test_a_funding_row_can_still_be_toggled_cleared(): void
    {
        $cleared = $this->funding->fresh()->cleared;

        $this->ledger(TransactionList::class)->call('toggleCleared', $this->funding->id);

        $this->assertSame(! $cleared, $this->funding->fresh()->cleared);
    }

    public function test_deleting_a_funding_row_still_removes_the_withdrawal_and_the_buy(): void
    {
        $this->ledger(TransactionList::class)->call('deleteTransaction', $this->funding->id);

        $this->assertModelMissing($this->funding);
        $this->assertModelMissing($this->buy);
    }

    #[DataProvider('ledgers')]
    public function test_the_delete_prompt_warns_about_the_investment_only_on_funding_rows(string $component): void
    {
        $warning = 'Delete this withdrawal? The investment it paid for will be deleted too.';

        $this->ledger($component)->assertSee($warning)->assertDontSee('Delete this transaction?');

        $this->funding->delete();
        CashTransaction::factory()->for($this->account)->deposit()->create();

        $this->ledger($component)->assertDontSee($warning)->assertSee('Delete this transaction?');
    }

    public function test_the_envelope_page_delete_prompt_warns_about_the_investment(): void
    {
        $this->actingAs($this->user)
            ->get(route('envelopes.show', $this->funding->envelope_id))
            ->assertOk()
            ->assertSee('Delete this withdrawal? The investment it paid for will be deleted too.');
    }

    public function test_an_ordinary_row_still_edits(): void
    {
        $row = CashTransaction::factory()->for($this->account)->deposit()->create(['amount' => 10]);

        $this->ledger(TransactionList::class)
            ->assertSeeHtml('wire:click="startEdit('.$row->id.')"')
            ->call('startEdit', $row->id)
            ->assertSet('editingId', $row->id)
            ->set('editAmount', '25')
            ->call('saveEdit')
            ->assertHasNoErrors()
            ->assertSet('editingId', null);

        $this->assertEqualsWithDelta(25.0, (float) $row->fresh()->amount, 0.001);
    }

    #[DataProvider('ledgers')]
    public function test_a_funding_row_links_to_the_investment(string $component): void
    {
        $this->ledger($component)
            ->assertSeeHtml('href="'.route('transactions.edit', $this->buy->id).'"')
            ->assertSee('Edit the investment instead')
            ->assertDontSee('Turn on Investing to edit this');
    }

    public function test_with_investing_off_a_funding_row_shows_a_hint_and_no_link(): void
    {
        $this->user->forceFill(['features' => [Feature::Investing->value => false]])->save();

        $this->ledger(TransactionList::class)
            ->assertSee('Turn on Investing to edit this')
            ->assertDontSeeHtml('href="'.route('transactions.edit', $this->buy->id).'"')
            ->call('startEdit', $this->funding->id)
            ->assertSet('editingId', null);
    }
}
