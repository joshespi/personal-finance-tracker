> Delete this file once every section below is done (or moved elsewhere). Remove a section as soon as it's completed.

# Refactor: envelope-funded buy links

Background: a Buy (`App\Models\Transaction`) can be paid from an envelope. That creates a linked
`CashTransaction` withdrawal (`investment_transaction_id` points at the buy). The link is created and
kept in sync by `PortfolioBuyService::syncEnvelopeFunding()` (called from `recordEnvelopeInvestment()`,
`TransactionController::store()` and `TransactionController::update()`).

## Funding withdrawals can be edited from the cash side

- **Why**: nothing stops a user editing the withdrawal leg (amount, date, account, envelope) from the
  cash ledgers. The withdrawal then disagrees with the buy until the buy is next edited, which overwrites
  the cash-side change without warning.
- **Where**: `src/app/Livewire/TransactionList.php`, `src/app/Livewire/AllTransactions.php`,
  `src/app/Livewire/Concerns/ManagesCashTransactionForm.php`, any cash-transaction update routes
  (grep `CashTransaction` in `src/app/Http/Controllers`).
- **Proposed approach**: treat a `CashTransaction` with `investment_transaction_id` set as read-only on
  cash edit paths. Show "Edit the investment instead" with a link to `transactions.edit`. Put the guard
  in one place (policy `update` on `CashTransactionPolicy` or a model `isInvestmentFunding()` check used by
  the shared Livewire concern), not per controller. Deleting from the cash side can stay (it cascades to
  the buy by design).
- **Door**: two-way. UI/permission change inside the app only; revert restores editing.
- **Risks / open questions**: does the user want cash-side edits blocked, or kept and pushed back onto the
  buy (two-way sync)? Blocking is simpler. Check scheduled/import flows never touch these rows.
- **Suggested scope**: in: edit guard + UI hint + feature tests. Out: changing delete behavior.

## Mutual deleting hooks between Transaction and CashTransaction

- **Why**: `Transaction::deleting` deletes its funding withdrawal and `CashTransaction::deleting` deletes
  its buy. To unlink without deleting the buy, `syncEnvelopeFunding()` uses a raw query delete, which skips
  every `CashTransaction` model event. Any future hook (audit, balance recompute) would be silently skipped
  on that path.
- **Where**: `src/app/Models/Transaction.php` (booted deleting hook, ~line 91),
  `src/app/Models/CashTransaction.php` (booted deleting hook, ~line 113),
  `src/app/Services/PortfolioBuyService.php::syncEnvelopeFunding()`.
- **Proposed approach**: add one method that owns "remove funding without cascading back", e.g.
  `Transaction::detachFunding()`, which sets a flag or uses `withoutEvents`/`deleteQuietly` deliberately
  and documents the one-way semantics. Call it from `syncEnvelopeFunding()`.
- **Door**: two-way.
- **Risks / open questions**: `deleteQuietly()` also skips the cascade, which is the goal, but skips any
  other listener too. Decide whether listeners other than the cascade must still fire.
- **Suggested scope**: in: the helper + use site + a test that unlinking keeps the buy. Out: changing
  delete UX.

## Move envelope-funding resolution out of TransactionController

- **Why**: `TransactionController::update()` decides which funding to sync (Cash on vs off, orphaned
  withdrawal after an envelope delete, type still Buy). That is business logic in a controller, against
  the "thin controllers, Services hold the rules" convention in CLAUDE.md. The Cash check appears in
  three places (`envelopeFundingOptions`, `resolveEnvelopeFunding`, `update`), the envelope + account
  travel as a positional `[$envelope, $account]` tuple spread into `syncEnvelopeFunding()`, and
  `syncEnvelopeFunding(null, null)` means "remove the funding".
- **Where**: `src/app/Http/Controllers/TransactionController.php` (`store`, `update`,
  `envelopeFundingOptions`, `resolveEnvelopeFunding`), `src/app/Services/PortfolioBuyService.php`
  (`recordEnvelopeInvestment`, `syncEnvelopeFunding`).
- **Proposed approach**: add a service method such as
  `PortfolioBuyService::updateWithFunding(Transaction $t, array $data, User $user)` that owns the Cash
  gate, the orphan rule and the DB transaction, and a separate `clearEnvelopeFunding()` for the removal
  case. Consider a tiny `EnvelopeFunding` value object (envelope + account) in place of the tuple.
  Behavior must stay exactly as pinned by `src/tests/Feature/TransactionEnvelopeFundingTest.php`.
- **Door**: two-way. Internal refactor, no data or route changes.
- **Risks / open questions**: keep `EnvelopeInvestmentController` working through
  `recordEnvelopeInvestment()`. Avoid nesting `DB::transaction` twice once the controller no longer opens one.
- **Suggested scope**: in: service extraction + existing tests green. Out: the cash-side edit guard
  (section above).
