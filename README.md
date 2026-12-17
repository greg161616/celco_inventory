# CELCO Material Inventory Management System

CELCO IMS records the receipt, issue, return, transfer, count and disposal of electrical materials for Camotes Electric Cooperative, Inc. The application runs directly in this workspace under Apache and native PHP. It uses the existing `celco_ims` schema and the PDO connection exported by `config/db.php`.

## Run on XAMPP

1. Use PHP 8.2 or a compatible newer PHP 8.x release, Composer 2, Apache and MariaDB or MySQL with working InnoDB and enforced checks. Verification used PHP 8.2.12 and MariaDB 10.4.32. Enable PDO MySQL, BCMath, mbstring, GD, fileinfo, ZIP and the XML extensions required by Composer.
2. Place the project in `C:\xampp\htdocs\inventory-management`. Keep the existing `config/db.php`. Its PDO instance must be named `$pdo` and use UTF-8, exception mode and native prepared statements. Keep a secure copy of the site-specific configuration for installations from source.
3. From the project root, run the following commands when installing dependencies. The checked-out workspace already has the runtime packages and locally served browser libraries.

   ```powershell
   composer install --no-dev --prefer-dist --optimize-autoloader
   composer check-platform-reqs --no-dev
   ```

4. Start Apache and MySQL from the XAMPP Control Panel. For an existing installation, apply only pending files in [database/migrations](database/migrations/) once, in numerical order. A full export already includes the schema changes present at export time. Make `storage/logs` and `storage/uploads` writable by Apache. Enable Apache overrides for this application so its access controls take effect.
5. Open [CELCO IMS on XAMPP](http://localhost/inventory-management/). Sign in with your assigned account. On an installation with no active administrator, the server operator can create the first account from an interactive terminal.

   ```powershell
   C:\xampp\php\php.exe cli\create-admin.php
   ```

   Enter a username and a password of at least 8 characters at the prompts. New passwords use PHP's Argon2id support. Once an active administrator exists, manage additional accounts through **Users**. The existing optional token-gated setup page requires an operator-provisioned secret and closes when an active administrator exists. The CLI works without configuring this feature.

6. Set company and report details in **Settings**. Add departments, employees, warehouses and materials before entering a receiving or opening document. The base path is detected from the Apache document root. Set `CELCO_BASE_PATH` to the URL path prefix, for example `/stores`, when using a virtual directory or reverse proxy with a different prefix.

## Move a database to InfinityFree

Availability, low stock, requisition fulfillment and reconciliation are calculated directly from the current records by [the shared PDO queries](includes/inventory_queries.php). Existing XAMPP installations can use the updated PHP immediately without changing their database objects.

1. Use `database/celco_ims_infinityfree.sql` for the supplied snapshot. To include later changes, run `php cli/export-infinityfree.php` locally from the project root with `config/db.php` pointing at the source. The command writes a new timestamped SQL file in `database/`. Keep exports private because they include employee records and account password hashes.
2. In phpMyAdmin, select an **empty** destination database and import one complete export. The file uses the selected database and includes the data, indexes, checks and foreign keys. If a prior import stopped partway, preserve that database and use a fresh destination to avoid collisions.
3. Deploy the updated application and its `vendor/` dependencies. Keep SQL exports, backups and local credentials outside the public web directory. Set `$host`, `$dbname`, `$username` and `$password` in the hosted copy of `config/db.php` using the assigned hosting database details. Keep the UTF-8 and native PDO settings.
4. Sign in and check **Stock balance**, **My work**, **Requisition Fulfillment** and **Inventory Reconciliation** against the source with the same warehouse and date filters.

## Everyday workflows

- **My profile** opens automatically after sign-in until the account holder supplies first, middle and last names, birthdate and sex. The account menu reopens the form for corrections. The document name preview shows how the name will appear. **Users** shows profile completion without displaying birthdates or sex.
- **Document activity** identifies the people who handled a transaction, request or count. New actions retain the name recorded at that time. Earlier entries use the account's current full name, linked employee name or username. Manually selected slip signatories remain separate from the recorded poster and approver.
- For an existing database with migrations 001–010, apply [011_user_profiles.sql](database/migrations/011_user_profiles.sql) once before deploying the profile changes. The supplied full SQL snapshot includes this update. Keep subsequent exports private because they contain personal profile data.

- **Employees → Import Excel** accepts one worksheet with First Name, Last Name, MI, Extension, Position and Department. Choose **Preview workbook** to check all rows. Match each unknown department to an active one or select **Create** when offered. Choose **Update preview** after changing a selection. **Import employees** creates the reviewed records and skips duplicate names in the same department. Previews expire after 20 minutes.
- **My work → Task → Shortages** shows requests and issuance drafts that need more good stock. **Prepare transfer** fills out the source, destination and proposed quantity. Check the remaining stock at the source. Saving a draft does not move or reserve stock. Recheck the issue after the transfer is posted.
- **Physical counts** groups conditions under each material. A blank is uncounted. Enter 0 to confirm none were found. Enter the observed serials for tracked materials and explain any discrepancy. Check the save status before leaving. A separate reviewer can approve the count or request a recount with a note. If warehouse stock changes during counting, cancel the old count and start a new one.
- **Scanning** works with a keyboard-style reader that sends the material code followed by Enter. Scan serials one per line. The camera button appears when the browser provides barcode detection and camera access, typically on localhost or HTTPS. It reads a single code at a time. The code must contain the material code or serial number itself.

## Project layout

| Directory | Responsibility |
| --- | --- |
| `config/` | Database connection and request bootstrap |
| `includes/` | Session and permission checks, validation, inventory posting, counts, requisitions, reporting and spreadsheet functions |
| `modules/` | Feature entry points and forms |
| `layouts/`, `assets/` | Shared interface, CELCO branding, local styles, scripts and browser libraries |
| `auth/`, `cli/` | Sign-in, account maintenance and operator setup |
| `api/` | Authenticated lookups, stock availability, requisition loading, dashboard and notifications, plus the company logo |
| `database/migrations/` | Schema updates for existing installations |
| `storage/` | Protected application logs, upload and export directories |
| `tests/` | Independent MariaDB fixture, PHP integration suites and browser acceptance suite |
| `vendor/` | Locked Composer runtime dependencies |

## Troubleshooting

| Symptom | Check |
| --- | --- |
| Database connection failed | Start MariaDB. Verify the local connection settings, database name and service account in `config/db.php`. |
| Blank page or operation failed | Check `storage/logs/application.log` and Apache's error log. Confirm PHP version, extensions, writable directories and Composer dependencies. |
| Access denied | An administrator can check the assigned role and its database permission grants. Department requesters also need a linked employee. |
| Form expired | Refresh the page, sign in again if necessary, and submit the current form. |
| Missing styles or incorrect links | Check `CELCO_BASE_PATH`, the Apache document root and the local `assets/lib` directory. |
| Posting rejected | Open the draft. Check warehouse, condition, remaining approved quantity, serials and available stock. Use the reconciliation report for a ledger mismatch. |
| Export too large | Narrow the report filters, use CSV for large datasets or download material workbooks in batches. |

## Operating documents

Read the [user manual](USER_MANUAL.md) for workflows, the [deployment guide](DEPLOYMENT.md) for hosting and backup, the [database reference](DATABASE_REFERENCE.md) for the inspected schema, and the [test guide](TESTING.md) for reproducible acceptance checks. The [progress record](DEVELOPMENT_PROGRESS.md) and [changelog](CHANGELOG.md) describe delivery status and remaining operator decisions.

