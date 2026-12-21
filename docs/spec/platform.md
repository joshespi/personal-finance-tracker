# Shared app behavior

This is a reference for self-hosters. It describes the current [web routes](../../src/routes/web.php), forms and downloads. The feature assignments and visual styles below reflect the current implementation.

## Accounts and administration

Registration starts open. A new user supplies a name, unique lowercase email, confirmed password and at least one feature. Registration signs them in. Closing registration redirects visitors from the form to login and rejects submissions with HTTP 403.

Login accepts email, password and an optional remember-me choice. Five failed attempts trigger throttling. The [account routes](../../src/routes/auth.php) include password reset by email, password confirmation and a signed email verification link. The dashboard requires verified email. Other signed-in pages, including Profile, use their own route guards. Changing the profile email clears verification. Deleting an account through Profile requires the current password and ends the session.

The [admin area](../../src/tests/Feature/AdminTest.php) returns HTTP 403 to signed-in non-admins. Admins can review site totals, login history and activity, edit users and roles, manually verify email, delete other users, change registration availability, send themselves test mail and backfill snapshots. Admin user management prevents self-deletion, self-demotion and removing the final admin role.

An admin can impersonate a non-admin. The [session middleware](../../src/app/Http/Middleware/HandleImpersonation.php) uses the target identity on subsequent requests, including writes. Start and stop actions enter the activity log. Stop remains available outside the admin-only routes and returns to the user list.

## Features and display

Registration and Profile accept one or more [known features](../../src/app/Enums/Feature.php). Missing keys in older settings default to enabled. Switching off a module hides its navigation and widgets, and its guarded URLs return HTTP 404. Records and saved widget and email-section choices survive. Re-enabling the module restores access.

| Feature | Pages and actions | Planning tabs |
| --- | --- | --- |
| Investing | Portfolios, investment transactions, dividends, tax, investment CSVs | Allocator |
| Cash & Budgeting | Cash accounts, envelopes, income categories, schedules, liabilities, cash CSV import and Analysis | Debt Payoff, Emergency Fund |
| Retirement | Pensions and retirement projections | Retirement, including FIRE trajectory |

Investing from an envelope requires both Cash and Investing. Quick Add appears with either. [Planning](../../src/app/Enums/PlanningTab.php) lists Debt Payoff, Allocator, Emergency Fund and Retirement in that order. An omitted or unknown tab selects the first available one. A recognized but disabled tab returns HTTP 404. Analysis groups Cashflow, Spending Trends and Budget Rule. Old calculator URLs redirect to the corresponding tab.

Profile also controls dashboard widgets and investment targets. Each target accepts 0–100 percent. The sum rounded to two decimals must equal 100, or zero to disable targets.

The shared [card style](../../src/resources/css/app.css) uses square corners, a light shadow and a white or dark gray background. Dialogs can retain rounded corners.

[Demo mode](../../src/app/Services/DemoMode.php) toggles per session. Views using its helpers mask amounts with bullets, substitute names and tickers, and scale chart values by a session factor. The original records remain editable. Downloads contain actual data, so demo mode provides no guarantee of anonymization.

## CSV imports

Both upload forms accept CSV or text files. The [shared reader](../../src/app/Services/CsvImportService.php) strips a UTF-8 BOM, converts invalid UTF-8 cells from Windows-1252, trims cells and skips blank rows. The first populated row supplies headers. Short rows receive empty cells and extra cells beyond the header width are discarded. Reimporting a file can duplicate transactions.

### Cash accounts

1. Upload up to 10 MiB with headers and at least one data row. The app keeps one parsed preview file per user. A new upload replaces it. Cancel or a successful import clears it. A missing preview requires another upload.
2. Review the mapping. The only built-in [preset](../../src/app/Support/ImportPresets.php) is YNAB All Transactions. Exact headers `Account` and `Date` trigger the suggestion. It uses `m/d/Y`, `Payee`, `Category`, `Memo`, `Outflow` and `Inflow`. Other layouts use manual mapping.
3. Choose a date column and format. Map a signed amount or inflow and/or outflow. A signed amount takes precedence. A leading minus or enclosing parentheses mean withdrawal. Otherwise the app subtracts outflow from inflow. Positive values become deposits and negative values become withdrawals with an absolute amount.
4. Choose one destination or map each source account to an owned account, a new USD checking account or Skip. The importer skips unresolved destinations, zero movements and dates it cannot parse even with fallback parsing. It joins payee, category and memo with ` · ` into a description capped at 500 bytes. Category text alone creates no envelope assignment.
5. Confirm to save the accepted rows in one database transaction. The cash accounts page reports the imported count. See [cash import cases](../../src/tests/Feature/CsvImportTest.php).

### Portfolio transactions

Choose a portfolio you can update and upload up to 2 MiB. The downloadable `transactions-template.csv` uses these headers.

```csv
date,symbol,asset_type,type,quantity,price_per_unit,fees,currency,notes
2024-03-20,AAPL,stock,buy,10,180.50,1.99,USD,
```

The [portfolio importer](../../src/app/Services/TransactionCsvImportService.php) matches headers by name. Only `notes` may be omitted. Duplicate headers fail validation. Use `YYYY-MM-DD`, a symbol of up to 20 characters, a positive quantity, nonnegative price and fees, and a three-character currency. Blank fees become zero. Currency is uppercased.

- Asset types are `stock`, `crypto`, `real_estate` and `bond`.
- Transaction types are `buy`, `sell`, `dividend`, `staking_reward`, `transfer_in` and `transfer_out`.

Any row validation error prevents the import and reports the row number. Valid imports reuse assets by normalized symbol, create missing assets and return the imported count. See [portfolio import cases](../../src/tests/Feature/TransactionImportTest.php).

## Downloads and recovery limits

The [export controller](../../src/app/Http/Controllers/ExportController.php) scopes downloads to the signed-in user. Investment CSVs span portfolios, use ISO dates and prefix formula-like text with an apostrophe while preserving numeric values.

| Dated file | Contents in column order |
| --- | --- |
| `transactions-YYYY-MM-DD.csv` | Date, Portfolio, Symbol, Type, Quantity, Price Per Unit, Fees, Currency, Total. Sorted by transaction date. Total rounds to two decimals. |
| `realized-gains-YYYY-MM-DD.csv` | Symbol, Portfolio, Quantity, Buy Date, Sell Date, Days Held, Term, Cost Basis, Proceeds, Gain / Loss. Sorted by sell date. |

Neither CSV matches the portfolio import template. For example, the transactions report omits asset type.

The [full backup](../../src/tests/Feature/ExportBackupTest.php) remains available even with modules disabled. `finance-backup-YYYY-MM-DD.json` includes an ISO export timestamp, version 1 and collections for portfolios, liabilities, cash accounts, pensions, income categories, envelopes and scheduled transactions. Nested data includes investment and cash transactions, manual valuations, journals, liability balances and envelope transactions.

This download omits login credentials, profile settings, server configuration and other users. The app provides no JSON restore route. Whole-instance recovery uses a separate database backup.

## Email preferences

The [scheduler](../../src/bootstrap/app.php) runs two independent commands in UTC. Saving preferences and loading pages send neither summary.

- At 00:10, [scheduled transaction processing](../../src/app/Console/Commands/MaterializeScheduledTransactions.php) emails users with Cash enabled and notifications turned on only when that run creates transactions. Transactions already posted during a web request do not trigger a later notification.
- At 06:00, [account summaries](../../src/app/Console/Commands/SendAccountSummaries.php) require a selected frequency and at least one recognized section. Daily, weekly on Monday, and monthly on the first each look back one corresponding period from the run time. Weekly replaces daily when both are due and selected. Monthly can still produce a separate email. A successful send suppresses repeats for that user, frequency and period.

Sections cover budgeting, investing, net worth, upcoming transactions, spending changes by envelope and warnings. The form hides sections for disabled modules and retains those choices. The sender reads stored section keys directly. To stop all periodic summaries, clear every frequency. See [summary tests](../../src/tests/Feature/SendAccountSummariesTest.php).

## Donations

The signed-in [donation page](../../src/resources/views/donate.blade.php) reads [these defaults](../../src/config/donate.php). `DONATE_BTC_ADDRESS` defaults to empty. A configured address gets a QR code and Copy button. `DONATE_VENMO_USERNAME` defaults to the author's `Josh-Espinoza-18`. The page shows the handle with an @ prefix and uses the URL-encoded profile link for both the QR code and dark payment button. An empty setting hides that method. The GitHub Sponsors link always points to `joshespi`. Payment processing occurs outside the app.
