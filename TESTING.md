# Verification and acceptance

## Isolated test database

The suites require a private MariaDB instance. Run from the workspace root with PHP on PATH. The launcher creates a random temporary directory, a random database credential and a dedicated loopback port. It copies table/view definitions and reference data through a read-only source transaction. User accounts, inventory and business documents are generated exclusively in the test database. The PHP guard verifies the server's real data directory before selecting `celco_ims_test`.

```powershell
$env:CELCO_TEST_FIXTURE = powershell -NoProfile -ExecutionPolicy RemoteSigned -File tests/fixture.ps1
try {
    foreach ($suite in 'foundation','inventory','workflows','concurrency','reports_import','advanced','paper_forms') {
        php "tests/$suite.php"
        if ($LASTEXITCODE -ne 0) { throw "Failed suite $suite" }
    }
    node tests/browser.mjs
    if ($LASTEXITCODE -ne 0) { throw 'Browser acceptance failed' }
} finally {
    powershell -NoProfile -ExecutionPolicy RemoteSigned -File tests/fixture.ps1 -Stop $env:CELCO_TEST_FIXTURE
}
```

The fixture builder expects the XAMPP source database to be available. Use its `-Xampp` parameter for another XAMPP installation. Keep the temporary manifest private. The browser suite uses Node 22+ as a test driver, Microsoft Edge or Chromium, a separate browser profile and a temporary loopback-only PHP site. Set `CELCO_QA_BROWSER` or `CELCO_QA_PHP` to override their executable paths. The production application has no Node runtime dependency.

## Results on the local XAMPP build

On 2 December 2026 the six original PHP suites passed 133 assertions and the paper forms suite passed 27 more in a fresh disposable instance. The Edge run passed its authentication checks, both viewport sweeps and the receipt and print workflows.

| Suite | Verified behavior |
| --- | --- |
| Foundation | Valid and invalid sign-in, seeded permissions, material and directory creation, duplicate code rejection, output escaping, prepared lookup and dashboard queries |
| Inventory | Exact decimal posting, idempotent draft creation and posting, opening balances, wire acceptance, serialized lifecycle, damaged returns, excess returns, transfers, disposal review, dependent and duplicate reversals, multiline rollback |
| Concurrency | Two independent PHP processes try to issue 7 from a stock balance of 10. One posts, the other is rejected, and the remaining balance and ledger equal 3. |
| Workflows | Self-approval rejection, partial approval, partial and excess issue, reversal of fulfillment, request rejection history, count adjustment approval, stale snapshot detection after offsetting movements, notifications and last-administrator protection |
| Advanced | Equal counted quantities with a missing and an unexpected serial, count-adjustment history, duplicate alert suppression after renaming, an incompatible legacy draft, repeated failed sign-ins, initial administrator setup and subsequent lockout of initial setup |
| Reports and workbook import | All 21 report queries and filters, net consumption after returns/reversals, quantity totals, safe CSV and XLSX cells, PDF output, catalog round-trip, stale-row rollback and spreadsheet validation |
| Edge browser | Anonymous and role-denied requests, session rotation, ownership checks, CSRF rejection, live charts and filters, mobile navigation, receipt draft entry, edit, confirmed posting, displayed balance and notification polling |
| CELCO paper forms | Eight single-sheet blank PDFs, both salvage origins, receipt prices and rounding, print-only fields, unpriced returns, original issuance references, per-warehouse and per-condition balances, reversed status and multi-page receiving PDFs |

The browser also selected blank stationery, checked access to requisition PDFs, opened the posted bin card and downloaded a receiving PDF after entering an invoice number and delivered quantity.

The monthly workbook checks open the empty library from Reports, load two sample XLSX files through the CLI and verify the recap, serial search, material search, full-precision row details, PDF download and catalog form defaults.

On 3 December 2026 the browser checked 51 list, form and detail routes at each of 390 px and 1366 px. It created, edited, archived and deleted fixture records through the dialogs, checked that Escape cancels deletion, and posted a receipt through its modal. The receipt preview and supplemental invoice field were verified through PDF download. Both viewport sweeps passed the page-width checks. The real-browser receipt changed a fixture balance from 100.000 to 107.500. PDF, Excel, CSV, print and workbook preview/commit were also exercised over loopback HTTP. Page numbers were verified on a four-page PDF.

### Requested wire scenario

| Step | Warehouse A, meters | Warehouse B, meters |
| --- | ---: | ---: |
| Receive 100 at A | 100 | 0 |
| Issue 30 from A | 70 | 0 |
| Return 5 in GOOD condition | 75 | 0 |
| Transfer 20 from A to B | 55 | 20 |
| Try to issue 60 from A | 55 | 20 |

The final issue was rejected, retained its draft status and created no movements. Every stock row in the scenario reconciled with the ledger.

### Syntax checks

```powershell
$files = Get-ChildItem -Recurse -File -Filter *.php | Where-Object { $_.FullName -notmatch '\\vendor\\' }
foreach ($file in $files) {
    php -l $file.FullName
    if ($LASTEXITCODE -ne 0) { throw "PHP syntax failure in $file" }
}
node --check assets/js/app.js
node --check assets/js/forms.js
node --check assets/js/dialogs.js
node --check assets/js/paper.js
node --check tests/browser.mjs
```

The application and test PHP sources passed lint. All 922 installed vendor PHP files passed the PHP parser in the initial acceptance build. The application JavaScript and the browser test driver passed syntax checks.

## Operator acceptance

Use staging accounts for the administrator, warehouse operator, requester and approver. Repeat the wire scenario, print and sign a receiving document, confirm the warehouse and employee on a partial issue, check a damaged serial's history, approve a counted discrepancy and export a filtered reconciliation report. CELCO should sign off on its own print formats, access assignments, production load, backup restoration and accounting policy.
