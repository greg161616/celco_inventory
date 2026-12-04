# Changelog

## 3 December 2026 — Record dialogs

- Added dialogs for catalog records, stock transactions, requisitions, counts, accounts, roles and supporting forms. Validation errors keep the entered values available for correction.
- Added confirmation dialogs for saves and stock actions, with named confirmations for catalog deletion and archiving. Closing a changed record refreshes the originating list with its current filters.
- Added paper previews and supplemental paper fields inside the record dialog.

## 3 December 2026 — Record dialogs

- Added dialogs for catalog records, stock transactions, requisitions, counts, accounts, roles and supporting forms. Validation errors keep the entered values available for correction.
- Added confirmation dialogs for saves and stock actions, with named confirmations for catalog deletion and archiving. Closing a changed record refreshes the originating list with its current filters.
- Added paper previews and supplemental paper fields inside the record dialog.

## 2 December 2026 — CELCO paper forms

- Added print previews, PDFs and blank A4 copies for the eight supplied forms. The receiving report distinguishes delivered and accepted quantities.
- Updated material entry to use the stock number, item name, description and unit from the bin card. Each saved material has a bin card showing warehouse receipts, issues and running balances by condition.
- Applied the cooperative letterhead and ruled layout to report printouts. Operators can enter additional document references and other paper-only details for a temporary print copy.

## 2 December 2026 — local acceptance build

- Integrated the existing 27 InnoDB tables and four reporting views with native PHP and a shared PDO connection.
- Added authenticated role-based modules, catalog management, searchable lists and responsive CELCO layouts using the supplied logo.
- Added draft, posting, serial, stock movement and reversal workflows, plus requisition approvals, partial issues, returns, transfers, physical counts, adjustments and reviewed disposals.
- Added 21 reports, printable documents, paginated PDF output, Excel and CSV export, and validated material workbook preview and import.
- Added notification history and polling, settings, account and permission administration, audit viewing, and an operator CLI for initial administrator setup.
- Added isolated MariaDB and browser acceptance tests for business rules, competing stock issues, access controls, exports and responsive behavior.
- Corrected the reversal dependency query for MariaDB and verified that a fully reversed later movement releases its earlier dependency.
- Preserved the operational schema and its records. No migration was applied.

