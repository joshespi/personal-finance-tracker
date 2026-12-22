# Investing

This describes the current app for self-hosters. The Investing switch controls portfolios, market transactions, dividends, tax reports and the Allocator tab. Disabling it hides these routes and preserves history. The scheduler can still collect prices and snapshots.

## Portfolios and activity

Create a portfolio with a name and three-character currency. Description and tax-advantaged status are optional. The detail page combines holdings, allocation, cost, value history, returns and realized gains. A portfolio journal accepts a date, body and optional title. Deleting the portfolio also deletes its journal and transactions; cash withdrawals that paid for its buys stay as spending.

Closing a portfolio moves it out of active dashboard totals. The regular entry forms block new transactions and manual assets until reopening. Existing entries remain visible in All Transactions and can be corrected in place. A non-transfer transaction can move to another open portfolio owned by the same user.

The transaction form takes a symbol, asset type, action, positive quantity, nonnegative unit price, currency and date. Fees are optional and nonnegative. Notes are optional. A Buy can also name a budget envelope and a "Paid from account" cash account (Cash on only): the buy then records a withdrawal charged to that envelope, so envelope and cash drop together. Editing the buy keeps the withdrawal's amount and date in sync. Clearing the envelope or changing the action away from Buy removes the withdrawal and keeps the buy. With Cash off the fields are hidden; editing a linked Buy still resyncs the withdrawal's amount and date, and changing the action away from Buy instead keeps the withdrawal as ordinary, editable spending and unlinks it. If the envelope was deleted, its withdrawal stays linked but untagged: editing the buy still resyncs it, choosing an envelope tags it again, and changing the action without choosing one unlinks it the same way. Lists show "from {Envelope}" beside the Buy badge. Quantity, price and fees use eight decimal places. Both transaction lists support symbol prefix, type and inclusive date filters. All Transactions also filters by portfolio and shows 50 rows per page.

| Action | Position and income |
| --- | --- |
| Buy | Opens a lot at unit price plus the cash fee divided by quantity. |
| Sell | Consumes the oldest available units and records gains or losses. |
| Staking reward | Adds units at the recorded cost without a return-calculation cash flow. |
| Dividend | Leaves units unchanged. The Dividends page groups income by year using quantity × unit price before fees. |
| Transfer in or out | Adds or consumes units. The paired transfer form links the two records. |

See [transaction rules](../../src/app/Models/Transaction.php), [portfolio lifecycle tests](../../src/tests/Feature/PortfolioCloseTest.php) and [transaction filters](../../src/app/Concerns/FiltersTransactionQuery.php).

## Quotes and manual values

The app trims and uppercases symbols. Users share one instrument per symbol, with timestamped quotes. Types are stock, crypto, real estate and bond. A holder can change their allocation classification independently. Only an admin can override the shared feed. Automatic pricing uses CoinGecko for crypto and Finnhub for the other types. Without a Finnhub key, the fetch command skips Finnhub quotes. A previously resolved CoinGecko ID takes precedence over a symbol match.

Ticker search tries local matches first. With fewer than five it can send the query to the provider. The combined list has at most eight results. A failed provider request can still leave local results.

For a manual asset, enter a name, class, currency and optional description and nonnegative cost basis. A linked liability lets the detail page show equity.

* **Static valuation.** Add dated, nonnegative values. The latest supplies current value, or zero without a valuation. Profit or loss needs both a valuation and cost basis.
* **Proxy ticker.** Specify a symbol, positive anchor value and date. The app divides the anchor value by an available positive quote at or before that date to derive synthetic shares. Current value is shares × proxy price rounded to cents. Missing shares or price leave the anchor value in place. Historical snapshots omit the asset before its anchor date.
* **Visibility.** Include in chart controls whether a manual value contributes to the chart and portfolio total. A charted asset excluded from invested value still contributes to net worth. Manual real estate joins the real estate allocation. Other manual values fall under Other.

See [manual asset inputs](../../src/app/Http/Controllers/ManualAssetController.php), [quote tests](../../src/tests/Feature/FetchAssetPricesTest.php), [ticker search](../../src/app/Http/Controllers/TickerSearchController.php) and [net worth](../../src/app/Services/NetWorthService.php).

## FIFO and tax reports

The app walks each portfolio's transactions by date, keeping a separate first-in, first-out queue for each asset. An outflow can consume part of a lot or span several. Only matched units of a sale generate realized gain rows. The lot walker uses a 0.000001-unit tolerance.

For each match, cash sale fees reduce proceeds proportionally. The app rounds cost, net proceeds and gain independently to cents, then sums rounded gains. For example, buying two units at $10 with a $1 fee gives a $10.50 unit basis. Selling one for $14 with a $0.25 fee reports $13.75 proceeds and $3.25 gain. The other unit retains a $10.50 basis.

The transfer form requires two different owned portfolios. It uses source lots available through the transfer date to price one new destination lot. The destination uses the transfer date and divides the matched cost of the quantity sent by units received. Insufficient source units or zero received units cause a fallback to the entered price. With an asset-denominated fee, the outgoing lot walk consumes recorded quantity plus fee, and the paired incoming row records quantity sent minus fee, floored at zero. There is no cash fee deduction for that fee. A transfer leg cannot move independently to another portfolio.

The portfolio view groups realized gains by asset and sale year. Tax Summary and realized-gains CSV omit tax-advantaged portfolios. The app classifies a match as long-term only above 365 holding days. Exactly 365 is short-term. These are reporting conventions. The app does not file returns, determine taxes owed or execute trades.

See [lot matching](../../src/app/Support/FifoLots.php), [realized gains](../../src/app/Services/RealizedGainService.php), [transfer tests](../../src/tests/Feature/PortfolioTransferTest.php) and [tax report tests](../../src/tests/Feature/TaxSummaryTest.php).

## History, performance and allocation

Daily snapshots store market value, manual value and cost basis. Rebuilding history uses the most recent available price or valuation on or before each date, including across weekends. An unpriced holding falls back to cost basis. A rebuild can replace an existing date's snapshot. Rate limits can defer work to the backfill queue. Charts can compare against SPY and BTC when their closing-price series exist.

Time-weighted return requires two snapshots. Each value is market plus manual value. For each interval, count flows after the previous date through the current date, including days without snapshots. Buys and transfers in add capital. Sells and transfers out remove it. Cash fees increase purchase cost or reduce sale proceeds. Dividends and staking rewards contribute no flow.

The interval factor is ending value divided by starting value plus signed flows, i.e. `end / (start + flows)`. Skip factors with a nonpositive denominator. Multiply the factors, subtract one and express as a percentage. Annualization raises the product to `365 / elapsed days` before subtracting one. Both percentages round to two decimals. For example, $100 opening value, $20 added and $126 closing value give a 5% interval return.

Portfolio slices set targets by known symbol. Saving the same symbol updates its target. Drift uses holdings plus charted manual value as the denominator. Dashboard targets instead use asset classes. Nonzero targets must total 100%, and all zeros disable the comparison. The dashboard combines active portfolio value and signed cash, subtracts separately tracked liabilities and adds any included accrued pension value. These calculations aggregate stored amounts without converting between currencies.

See [snapshot tests](../../src/tests/Feature/BackfillPortfolioSnapshotsTest.php), [benchmark series](../../src/app/Services/BenchmarkService.php), [return calculation](../../src/app/Services/PortfolioPerformanceService.php), [slice allocation](../../src/app/Services/PortfolioAllocationService.php) and [target tests](../../src/tests/Feature/InvestmentTargetsTest.php). [Budgeting and planning](budgeting.md) describes envelope-funded buys and Allocator.
