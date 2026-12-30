<?php
declare(strict_types=1);

require_once __DIR__ . '/config.php';
require_once __DIR__ . '/database.php';
require_once __DIR__ . '/helpers.php';
require_once __DIR__ . '/themes.php';
require_once __DIR__ . '/i18n.php';
// Resolve the language NOW — a ?lang= switch must set its session/cookie
// before the first byte of output, or setcookie() warns mid-page.
app_lang();
require_once __DIR__ . '/access_control.php';
require_once __DIR__ . '/work_connection.php';
require_once __DIR__ . '/company_modules.php';
require_once __DIR__ . '/company_business.php';
require_once __DIR__ . '/login_company.php';
require_once __DIR__ . '/books_handoff.php';
require_once __DIR__ . '/site_pass.php';
require_once __DIR__ . '/company_license.php';
require_once __DIR__ . '/client_mirror_approval.php';
require_once __DIR__ . '/voucher_billing.php';
require_once __DIR__ . '/voucher_bills.php';
require_once __DIR__ . '/business_notes.php';
require_once __DIR__ . '/inventory_valuation.php';
// Loaded here rather than from the voucher pages: deleting a voucher has to
// release the stock it moved, and that happens deep inside helpers.php.
require_once __DIR__ . '/voucher_stock.php';
require_once __DIR__ . '/fixed_asset_journal.php';
require_once __DIR__ . '/fixed_asset_books.php';
require_once __DIR__ . '/action_emails.php';
require_once __DIR__ . '/attendance_app.php';
require_once __DIR__ . '/office_calendar.php';
require_once __DIR__ . '/attendance_summary.php';
require_once __DIR__ . '/work_tasks.php';
require_once __DIR__ . '/work_desk.php';
require_once __DIR__ . '/work_proforma.php';
require_once __DIR__ . '/work_review.php';
require_once __DIR__ . '/invoice_design.php';
require_once __DIR__ . '/work_notices.php';
require_once __DIR__ . '/chat_app.php';
require_once __DIR__ . '/chat_messages.php';
require_once __DIR__ . '/chat_approvals.php';
require_once __DIR__ . '/access_form.php';
require_once __DIR__ . '/company_delete.php';
require_once __DIR__ . '/client_records.php';

send_content_security_policy();
// A page opened on the wrong site moves to the site that serves it.
forward_to_owning_site();
