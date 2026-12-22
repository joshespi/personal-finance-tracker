# Budgeting and planning

This describes the current app for self-hosters. Cash enables the ledgers, envelopes, income categories, liabilities, schedules and Analysis. Planning has separate gates for each tab. Disabling a feature hides its pages and keeps the records.

## Cash and credit

Create an account with a name, three-character currency and type. Types include checking, savings, credit card, cash, money market, CD and other. Notes, interest rate and billing day (1–28) are optional. Deleting an account removes its ledger entries.

The account and combined ledgers support search, sorting, editing and clearing entries. Enter a date, positive amount and direction. Deposits can carry an income category. Withdrawals can carry an envelope. Changing direction drops the inapplicable classification. Income category names are unique per user. Removing a category leaves its deposits intact.

* **Working balance** equals all deposits minus all withdrawals. It includes pending entries. The ledger defaults new entries to pending.
* **Cleared balance** includes only cleared entries. Pending balance equals working minus cleared.
* **Reconcile** takes an actual balance and date. It records a deposit or withdrawal for the difference from cleared balance. A match creates no row. Enter card debt as a positive amount owed. The ledger represents it as a negative balance.
* **Transfer** records an equal withdrawal and deposit between distinct owned accounts. Editing amount or date updates both legs. The ledger blocks changing a leg's account or direction. Deleting either through the ledger removes both. A transfer to a credit card appears as a payment. A transfer from a card appears as a transfer.

For example, a card at −$300 receiving a $50 payment moves to −$250. The paying account loses $50. Total signed cash stays unchanged. Debt Payoff counts the remaining $250 as debt. With a billing day, the statement summary shows the last close, balance owed then, payments since and amount remaining.

See [account tests](../../src/tests/Feature/CashAccountTest.php), [transfer tests](../../src/tests/Feature/CashTransferTest.php) and [cash transaction rules](../../src/app/Models/CashTransaction.php).

## Envelopes and Ready to Assign

An envelope has a name and six-digit hex color. Optional fields include monthly target, savings goal and date, order and notes. A savings, money market or CD account can hold linked balances. Its detail page compares the ledger balance with linked envelopes and flags a surplus or shortfall. Only one envelope at a time can be the emergency fund. Marking it also marks it as savings.

The budget defaults to this month. Assigned and activity totals follow the selected month. Available balance carries across months and equals all funding minus tagged withdrawals. Ready to Assign equals working cash across all accounts minus the sum of envelope balances, rounded to cents. It can be negative.

| With $1,000 working cash and no assignments | Cash | Envelope | Ready to Assign |
| --- | ---: | ---: | ---: |
| Set groceries to $300 | $1,000 | $300 | $700 |
| Spend $40 tagged to groceries | $960 | $260 | $700 |
| Withdraw another $10 without a tag | $950 | $260 | $690 |

Setting a monthly assignment posts only the difference from the existing total, rounded to cents. Lowering it can release money, including prior carryover through a negative assignment. Current-month entries use today's date. Other months use the first day. Copy Previous Month sets each assignment to its prior total, including zero. Repeating the copy has no further effect. It cannot target a past month.

The separate funding form accepts a positive amount. Choosing a source account also posts a withdrawal. Record spending through a tagged cash withdrawal. With both Cash and Investing enabled, investing from an envelope pairs a portfolio buy with a tagged withdrawal for the buy cost including cash fees. The Add and Edit transaction forms under Invest offer the same pairing for any Buy (envelope plus paid-from account); editing the buy updates the withdrawal's amount and date, and clearing the envelope or changing the type removes the withdrawal but keeps the buy. If Cash is off or the envelope was deleted, changing the type keeps the withdrawal as ordinary, editable spending instead. The linked withdrawal cannot be edited from the cash ledgers; its row links to the buy instead, or says to turn on Investing when that feature is off. It can still be marked cleared or pending. Deleting either linked entry removes both, and the delete prompt says so. Deleting a whole account or portfolio does not: deleting the account removes the withdrawal but keeps the buy and clears its envelope label, and deleting the portfolio removes the buy but keeps the withdrawal as ordinary, editable spending, so cash and envelope balances do not change. Those delete prompts say so when a linked buy exists.

When deleting an envelope, choosing another owned envelope transfers history and related references. Without reassignment, funding disappears and spending stays in the ledger without its category.

See [budget actions](../../src/app/Http/Controllers/EnvelopeController.php), [Ready to Assign examples](../../src/tests/Feature/ReadyToAssignTest.php) and [investment tests](../../src/tests/Feature/EnvelopeInvestTest.php).

## Schedules and liabilities

Schedules require a description, amount of at least 0.01, next due date, frequency and action. Choose a cash deposit, cash withdrawal, envelope spend or envelope funding. Select the owned account and envelope required by that action. Frequencies are weekly, every two weeks, monthly, quarterly and yearly. Pausing keeps the definition. Skip advances one cycle without a posting. Enter Now advances once and marks the cash entry cleared.

Each authenticated request checks the user's active schedules due through today. Under a lock, the app creates occurrences on their due dates, marks automatic cash entries pending and advances each schedule by at most 24 cycles per pass. Remaining overdue cycles can run on the next pass. A missing account skips the cash entry. A deleted envelope skips a scheduled funding operation.

The daily `transactions:materialize` command catches up users who never visit. Only this command sends a scheduled-transaction summary for schedules it processed, subject to the user's notification setting and Cash being enabled. Web requests do not send that email. This is separate from periodic account summaries.

Enter a liability name, type and currency, then dated balances. The latest balance wins, with record ID breaking date ties. Optional fields include APR, minimum payment, mortgage escrow and a linked manual asset. A payment day (1–28) creates or updates a managed monthly schedule. Clearing the day removes that schedule.

Each scheduled payment debits the selected account if present and updates the linked liability. Interest is balance × APR / 1,200, rounded to cents for an APR entered as a percentage. Principal is the scheduled payment after escrow (floored at zero) minus interest. The new balance cannot go below zero. A payment below interest increases debt. Catch-up cycles use the updated balance each time.

See [schedule processing](../../src/app/Services/ScheduledTransactionService.php), [notification conditions](../../src/app/Console/Commands/MaterializeScheduledTransactions.php) and [liability tests](../../src/tests/Feature/LiabilityTest.php).

## Analysis

Income queries include all deposit rows, including transfer deposits. Spending queries use envelope-tagged withdrawals. Untagged withdrawals therefore affect cash without increasing envelope spending. These reports can differ from the change in working cash.

| Tab | Window and output |
| --- | --- |
| Cashflow | Selected month, defaulting to this month for a missing or malformed month. Shows deposits, envelope spending against targets, net income after that spending and six months of history ending with the selection. |
| Spending Trends | Last 3–12 months including this month, default six. Shows monthly totals and per-envelope series, filling gaps with zero. |
| Budget Rule | Six months including this month. Compares needs, discretionary and savings against 50%, 30% and 20% of average deposits. |

Budget Rule takes needs from the Emergency Fund baseline below. Savings equals funding minus spending across savings and emergency envelopes, divided by six. Discretionary is monthly income less needs and savings. Monthly amounts round to cents. With positive income, percentages round to one decimal and the app flags needs above 50% or savings below 20%. Without positive income, ratios are unavailable. The fund moves from building to funded when its balance reaches a positive baseline × profile target months (default six).

See [deposit and spending queries](../../src/app/Models/User.php), [cashflow](../../src/app/Services/CashflowService.php), [trends](../../src/app/Services/SpendingTrendsService.php) and [budget rule](../../src/app/Services/BudgetRuleService.php).

## Planning

The first available tab opens by default and for unknown tab names. A known tab with its feature disabled returns 404. The calculations below produce estimates. They do not place orders, make payments or change assignments.

### Debt Payoff · Cash

The simulation includes positive non-mortgage liabilities and amounts owed on credit card accounts. Mortgages appear separately and contribute to total monthly interest. Compare snowball (smallest balance first) with avalanche (highest APR first). An extra monthly payment reruns both timelines.

Each month accrues interest at APR / 1,200. The payment budget is the sum of minimums plus the extra payment. Missing minimums use the greater of $25 or 2% of starting balance, rounded to cents. After other minimums, the priority debt receives the remaining budget up to its balance. Paid-off minimums stay in the budget. The app flags minimums below monthly interest. Any debt still outstanding at 600 months gives the simulation a 600-month result.

### Allocator · Investing

Enter a positive amount up to $10,000,000. The suggested plan fills the emergency target gap, then non-mortgage and card debt in descending APR order, then savings goals in date order, undated last. It shows remaining funds. This tab uses the user's cash records even though Investing controls access.

### Emergency Fund · Cash

For each mandatory or explicitly included envelope, compare six months of actual spending including the current month, divided by six, with active recurring spend and liability payments normalized to a month. Weekly amounts use 52/12, biweekly 26/12, quarterly 1/3 and yearly 1/12. Use the larger figure per envelope, round to cents and sum. This avoids counting a scheduled bill twice. The tab shows three- and six-month targets against the emergency envelope balance. Including an envelope changes this shared baseline without changing its mandatory flag.

### Retirement and pensions · Retirement

Both projection modes use an annual return of 7% by default, adjustable from 0% to 30%. The monthly growth factor is the twelfth root of the annual growth factor. Contributions occur at month end. At zero return, the projection simply adds each contribution. Monetary projections round to cents.

* **Target** uses birth year, retirement age (default 65), current value (default latest portfolio snapshots), monthly contribution and optional annual expenses. No projection appears without a birth year or when retirement age has already been reached. The target is 25 times annual expenses, falling back to annualized deposits from six complete months if expenses are omitted. The result shows projected value, gap and required contribution when a target exists.
* **Trajectory** starts from latest portfolio snapshots plus signed cash less liabilities, counting enabled modules. It defaults monthly savings to deposits minus envelope spending over the last three **complete** months divided by three, floored at zero. It shows nominal and inflation-adjusted wealth over 10, 20, 30, 40 or 50 years. Defaults are 30 years and 2.5% inflation. Milestones use nominal values and include year zero. An optional FIRE target rounds to whole dollars for milestone matching.
* **Pensions** estimate annual benefits from service credit × multiplier percentage × final average salary, allowing a service cap and salary growth. A supplied monthly benefit estimate overrides the projected benefit. Retirement age, life expectancy and discount rate affect present value. Including a pension in net worth adds its accrued present value. Excluding it leaves projected income visible. The income floor combines projected pension and portfolio withdrawals against optional expenses.

See [tab gates](../../src/app/Enums/PlanningTab.php), [input defaults](../../src/app/Http/Controllers/PlanningController.php), [debt model](../../src/app/Services/DebtPayoffService.php), [allocator](../../src/app/Services/AllocatorService.php), [emergency baseline](../../src/app/Services/EmergencyFundService.php), [target](../../src/app/Services/RetirementProjectionService.php), [trajectory](../../src/app/Services/ForecastService.php) and [pensions](../../src/app/Services/PensionService.php).
