<?php
declare(strict_types=1);

/**
 * The accounting site asks everyone for a company code, firm staff and the
 * Super Admin included. The admin site (Super Admin only) and the work portal
 * keep exempting firm users.
 */
function login_company_code_required(): bool
{
    return function_exists('current_site') && !in_array(current_site(), ['admin', 'work'], true);
}

/** Why the last sign-in failed, for the sign-in page's message ('' = email or password). */
function login_failure_reason(?string $set = null): string
{
    static $reason = '';
    if ($set !== null) $reason = $set;
    return $reason;
}

/**
 * After a right password with a refused code: 'no_code', 'not_assigned' (a
 * staff member giving a real company they are not assigned to) or 'bad_code'.
 */
function login_company_code_reason(array $user, string $code): string
{
    if (trim($code) === '') return 'no_code';
    if (($user['role'] ?? '') === 'staff') {
        $company = company_by_code($code);
        if ($company && (int)($company['is_active'] ?? 0) === 1) return 'not_assigned';
    }
    return 'bad_code';
}

/** On the work portal: an active client of the firm that has no accounting books. */
function login_work_client_without_books(array $user): bool
{
    if (!function_exists('current_site') || current_site() !== 'work' || ($user['role'] ?? '') !== 'customer') return false;
    $profile = client_profile_for_user((int)$user['id']);
    return $profile && !empty($profile['is_active']) && (int)($profile['company_id'] ?? 0) > 0 && (int)($profile['books_company_id'] ?? 0) <= 0;
}

/** Zero exempts platform staff; false rejects the submitted tenant identity. */
function login_company_target(array $user, string $code): int|false
{
    $firmUser = user_is_super_admin($user) || ($user['role'] ?? '') === 'staff';
    if ($firmUser && !login_company_code_required()) return 0;
    $code = trim($code);
    if (login_work_client_without_books($user)) {
        // No books, so no company of their own to name: blank, or the firm's code.
        $served = company_by_id((int)client_profile_for_user((int)$user['id'])['company_id']);
        return $code === '' || ($served && strcasecmp((string)$served['code'], $code) === 0) ? 0 : false;
    }
    if ($code === '' || strlen($code) > 30) return false;
    $company = company_by_code($code);
    if (!$company || (int)($company['is_active'] ?? 0) !== 1) return false;
    $companyId = (int)$company['id'];
    if (($user['role'] ?? '') === 'customer') {
        $profile = client_profile_for_user((int)$user['id']);
        if (!$profile || empty($profile['is_active']) || (int)($profile['books_company_id'] ?? 0) !== $companyId) return false;
    }
    // Super Admin: any active company. Staff: their firm, or the books of a
    // client assigned or granted to them.
    return user_can_access_company($companyId, $user) ? $companyId : false;
}

/** Called only after password and any second factor have succeeded. */
function finish_login_company_context(array $user): void
{
    $companyId = (int)($_SESSION['login_company_id'] ?? 0);
    unset($_SESSION['login_company_id']);
    if ($companyId <= 0) return;
    $company = company_by_id($companyId);
    if (!$company || login_company_target($user, (string)$company['code']) !== $companyId) {
        unset($_SESSION['user_id']);
        clear_selected_company();
        clear_company_pin_verification();
        unset($_SESSION['company_id'], $_SESSION['fiscal_year_id']);
        flash('error', 'Company access is no longer available. Please sign in again.');
        redirect('login.php');
    }
    if (($user['role'] ?? '') === 'customer') {
        activate_company_context($companyId);
        return;
    }
    if (($user['role'] ?? '') === 'staff') {
        // The firm's own code: their list of client books. A client's code:
        // straight into that client's books.
        $restricted = function_exists('staff_restricted_company_ids') ? staff_restricted_company_ids((int)$user['id']) : [];
        $firmIds = $restricted !== [] ? $restricted : [(int)($user['company_id'] ?? 0)];
        if (in_array($companyId, $firmIds, true)) return;
        handle_company_switch($companyId, role_home_path($user), login_next_path(''));
    }
    // Company admins still pass the existing company-opening authorization checks.
    handle_company_switch($companyId, 'portal.php', login_next_path(''));
}
