# Development progress

## Record dialogs

The workspace now opens record links in native browser dialogs. They submit to the existing PHP workflows, including their permission, CSRF and stock-posting checks. Hard deletion uses the existing unused-unit and unused-project rules. The browser suite exercises archive, edit, delete, duplicate-record validation, stock posting and paper previews through the dialog controls.

## Inspection and plan

Work began on 27 November 2026 by inspecting the PHP scaffold, the existing PDO configuration, the CELCO logos and the imported MariaDB schema. The initial database held seeded roles, permission grants, categories and units, with no application users or stock documents at inspection time. SHOW CREATE TABLE and the view definitions established the actual columns, data types, enums, keys and constraints. The database has 27 InnoDB tables, four views and no inventory-posting triggers. The development plan below was implemented in order.

| Phase | Implementation | Verification |
| --- | --- | --- |
| 1 — foundation | Native PHP configuration, session and permission checks, initial admin CLI, dashboard, CELCO layout, materials and all seven master directories | Foundation suite, populated dashboard queries and responsive browser route checks |
| 2 — core stock | Central document service, opening, receiving, issue, balance and movement ledger, stock locking and serialized inventory | Exact wire scenario, simultaneous issue, rollback and reconciliation tests |
| 3 — workflows | Requisitions and decisions, partial fulfillment, returns, transfers and condition changes, serial history, count snapshots, adjustment approval, disposal, reversal and role-based notifications | Isolated state-transition, authorization, dependency, serial and stale-snapshot tests |
| 4 — finalization | All 21 report definitions, PDF/Excel/CSV, workbook preview/import, accounts, roles, settings, audit, deployment and operator documentation | Real report queries, export/import, full PHP syntax checks and headless Edge acceptance |

## Current status on 2 December 2026

The requested module entry points and workflows are implemented locally. The two-warehouse acceptance scenario reconciles at 55 m and 20 m after the rejected issue. Browser testing covered 46 routes at two viewport widths and an actual save/edit/post receipt. Detailed procedures and observations are in [the test guide](TESTING.md).

The existing configuration and operational database were preserved. Development used read-only schema inspection and private MariaDB instances for write tests. No operational migration was necessary or executed. The existing administrator's credentials remain operator-managed.

## Schema-dependent behavior and remaining work

- Inventory valuation remains unavailable until CELCO approves an accounting method. The material table has no standard cost, image or attachment field. A transaction line can record a unit cost.
- Stock documents retain one external reference. Paper copies can also show separate purchase order, invoice and delivery references. Operators can fill those references and delivered quantities for the current print copy and download the PDF. Accepted quantities come from the inventory document. Logo uploads and material workbook imports are supported.
- Approval records authorization. Availability and the remaining approved quantity are rechecked during posting. The database has no reservation table.
- The stock service uses the existing document statuses DRAFT, POSTED and CANCELLED. Reversal creates another posted document. Original movements and audit history are retained.
- A second authorized officer approves a physical count or disposal. CELCO must confirm these assignments, role grants, numbering prefixes, signatories, UAT results and backup/restore procedures before production rollout.
- Deployment to external hosting, workload testing at CELCO's production scale and organizational sign-off remain pending. No test data was entered into the operational inventory.

## First administrator setup

Use `php cli/create-admin.php` when there is no active administrator. The existing optional web setup at `auth/setup-admin.php` is gated by `CELCO_ADMIN_SETUP_TOKEN`, a server-side 64-character lowercase hexadecimal secret. An operator who chooses this path provisions the secret in the web server environment and enters it in the form. The route closes after an active administrator exists. Remove the secret after commissioning and keep it out of URLs and version control.

