# Deployment and operations

## Server preparation

Use a supported PHP 8.x and MariaDB or MySQL release compatible with the inspected schema, plus Apache configured for PHP and directory access overrides. The project's Composer constraint is PHP 8.2 or newer within 8.x. Run the acceptance suites against an isolated copy on the target versions before go-live. Include the local browser libraries in the release. Run `composer install --no-dev --prefer-dist --optimize-autoloader` against the checked-in lock file and `composer check-platform-reqs --no-dev`.

Keep the site-specific PDO settings in `config/db.php`. Provision a dedicated database user with the DML and view access required by the application. Restrict schema administration and backups to operator accounts. Keep credentials out of version control and release archives. Preserve the four reporting views and their valid definers when moving databases. The application uses no runtime migrations.

Enable HTTPS, configure PHP's HTTPS state correctly when using a trusted reverse proxy, and restrict access to the intended cooperative network or authenticated users. Enable directory access controls in Apache. Test that HTTP requests for `.env`, `config/db.php`, `storage/`, `vendor/`, `database/`, `includes/` and `tests/` receive 403. Disable directory listing and production error display. Restrict filesystem access to the service account and operators. Grant write access to the protected log/upload directories and PHP's private session and temporary directories.

Set `CELCO_BASE_PATH` when the externally visible URL prefix differs from Apache's document root. Verify secure session cookies on HTTPS. Set the organization details, time zone, default warehouse and document prefixes in Settings. The initial defaults are Asia/Manila and PHP. Keep the same unit and currency interpretation for posted history.

## Account commissioning

An installation with an active administrator can be commissioned through that account. Otherwise run `php cli/create-admin.php` in a server terminal and supply the credentials interactively. Keep `CELCO_ADMIN_SETUP_TOKEN` unset on hosts using CLI setup. Remove a previously provisioned setup token after operator setup. Create distinct accounts and assign the staff responsible for requesting, posting and reviewing inventory. Count reviews and disposal approvals require a second authorized person.

## Backup, release and recovery

To publish a monthly workbook edition, run `php cli/load-monthly-workbooks.php "warehouse.xlsx" "office.xlsx"` from the application root with paths to the two CELCO schedules for the same reporting month. The loader reads the values last saved by Excel. Back up the resulting editions in `storage/workbooks/` along with the source workbooks. The application lists them under **Reports → Monthly workbooks**.

Use a host-managed backup job with a dedicated backup account and an encrypted destination outside the web root. Take a consistent InnoDB backup, including the view definitions, and retain the approved application release, lock file, private configuration and company logo files. An operator can use the MariaDB dump utility with `--single-transaction`, `--quick` and `--result-file` pointing to a protected backup file. Supply credentials using the operator's protected option file or interactive prompt. Use the host's backup and retention policy.

Restore into an isolated environment first. Validate foreign keys, role permissions, view definers, the inventory reconciliation report, a representative serial history and requisition fulfillment. Perform a documented restore drill and establish the recovery point before go-live. Production restores and external deployment require separate authorization.

Deploy application files as one release. Preserve private configuration and uploaded company assets. Check login, a read-only report, base paths, role-specific menus, logo rendering and a PDF download. Run write acceptance in staging. If an application release needs rollback, restore the previous application build and compatible dependencies. Record inventory corrections through authorized ledger documents.

## CELCO sign-off

Confirm the operating roles and authorized direct-issue staff, the people permitted to approve disposals/counts, document prefixes, print signatories, and the accounting valuation policy. Confirm operational backup retention, recovery targets, expected report sizes and concurrency under CELCO's own workload. No monetary valuation method has been selected by the application.

