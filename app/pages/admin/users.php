<?php
declare(strict_types=1);
require_once __DIR__ . '/../../bootstrap.php';
require_once __DIR__ . '/../../mailer.php';

require_admin();
require_company_context();
$pageTitle = 'Users';
$pageSubtitle = 'Manage user accounts, roles, approvals, and staff KYC records.';
$currentAdmin = current_user();
$company = current_company();
$companyId = (int) ($company['id'] ?? 0);
$allowedRoles = ['all', 'customer', 'staff', 'admin'];
$allowedStatuses = ['all', 'active', 'inactive'];
$allowedSort = [
    'created_desc' => 'u.created_at DESC',
    'created_asc' => 'u.created_at ASC',
    'name_asc' => 'u.name ASC, u.created_at DESC',
    'name_desc' => 'u.name DESC, u.created_at DESC',
    'email_asc' => 'u.email ASC, u.created_at DESC',
    'email_desc' => 'u.email DESC, u.created_at DESC',
];
$perPageOptions = [10, 20, 50, 100];
$staffWorkflowActions = ['save_staff_profile', 'upload_kyc_document', 'review_kyc_document', 'save_permissions', 'save_client_accounting_access'];
$hasAccessLevels = column_exists('users', 'access_level');
$isPlatformAdmin = user_is_super_admin($currentAdmin);
$assignableRoles = $isPlatformAdmin ? ['customer', 'staff', 'admin'] : ['customer', 'staff'];
$assignableAccessLevels = static function (string $role) use ($isPlatformAdmin): array {
    if ($role === 'admin') {
        return $isPlatformAdmin
            ? ['super_admin', 'parent_admin', 'subsidiary_admin']
            : ['subsidiary_admin'];
    }
    if ($role === 'staff') {
        return ['accountant', 'approver', 'viewer', 'support'];
    }
    // Client member authority is deliberately set through the client-books
    // workflow (owner/approver/entry maker), never through staff tiers.
    return ['viewer'];
};

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && (string) ($_POST['action'] ?? '') === 'save_role_matrix'
) {
    verify_csrf();

    if (!$isPlatformAdmin) {
        deny_access('Only a Platform Super Admin can change default access permissions.');
    }

    try {
        $submittedMatrix = (array) ($_POST['cap'] ?? []);

        save_access_level_capabilities(
            $companyId,
            $submittedMatrix,
            (int) ($currentAdmin['id'] ?? 0)
        );

        security_event(
            'role_matrix_updated',
            'success',
            'Access-level capability matrix updated.',
            $companyId,
            (int) ($currentAdmin['id'] ?? 0)
        );

        log_activity(
            'company',
            $companyId,
            'role_matrix_updated',
            'Role and responsibility matrix updated.',
            (int) ($currentAdmin['id'] ?? 0)
        );

        flash('success', 'Role permissions updated successfully.');
    } catch (Throwable $exception) {
        flash('error', 'Could not update role permissions: ' . $exception->getMessage());
    }

    redirect('admin/users.php#role-matrix');
}

if (
    $_SERVER['REQUEST_METHOD'] === 'POST'
    && (string) ($_POST['action'] ?? '') === 'reset_role_matrix'
) {
    verify_csrf();

    if (!$isPlatformAdmin) {
        deny_access('Only a Platform Super Admin can reset default access permissions.');
    }

    try {
        reset_access_level_capabilities($companyId);

        security_event(
            'role_matrix_updated',
            'success',
            'Access-level capability matrix reset to defaults.',
            $companyId,
            (int) ($currentAdmin['id'] ?? 0)
        );

        log_activity(
            'company',
            $companyId,
            'role_matrix_updated',
            'Role and responsibility matrix reset to defaults.',
            (int) ($currentAdmin['id'] ?? 0)
        );

        flash('success', 'Role permissions restored to the standard defaults.');
    } catch (Throwable $exception) {
        flash('error', 'Could not reset role permissions: ' . $exception->getMessage());
    }

    redirect('admin/users.php#role-matrix');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !in_array((string) ($_POST['action'] ?? ''), $staffWorkflowActions, true)) {
    verify_csrf();
    $action = (string) ($_POST['action'] ?? '');

    if ($action === 'create' || $action === 'update') {
        $userId = (int) ($_POST['user_id'] ?? 0);
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $password = (string) ($_POST['password'] ?? '');
        $role = $action === 'create' ? 'staff' : (string) ($_POST['role'] ?? 'staff');
        $status = (string) ($_POST['status'] ?? 'active');
        $accessLevel = $hasAccessLevels ? (string) ($_POST['access_level'] ?? '') : '';
        $initialGrants = access_posted_grants();
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $selectedCompanyId = $action === 'create' ? $companyId : (int) ($_POST['company_id'] ?? $companyId);

        if ($name === '' || $email === '' || ($action === 'create' && $password === '')) {
            flash('error', 'Name, email, and password are required for new users.');
            redirect('admin/users.php');
        }

        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            flash('error', 'Please provide a valid email address.');
            redirect('admin/users.php');
        }

        if ($action === 'create' && strlen($password) < 8) {
            flash('error', 'Password must be at least 8 characters.');
            redirect('admin/users.php');
        }

        if ($password !== '' && strlen($password) < 8) {
            flash('error', 'If provided, password must be at least 8 characters.');
            redirect('admin/users.php');
        }

        // Confirmation catches a mistyped password before it locks the user out.
        if ($password !== '' && $password !== (string) ($_POST['password_confirm'] ?? '')) {
            flash('error', 'Password and confirmation do not match.');
            redirect('admin/users.php' . ($action === 'update' && $userId > 0 ? '?edit=' . $userId : ''));
        }

        if (!in_array($role, $assignableRoles, true)) {
            flash('error', 'You are not allowed to assign that account role.');
            redirect('admin/users.php');
        }

        if (!in_array($status, ['active', 'inactive'], true)) {
            $status = 'active';
        }
        if ($hasAccessLevels && !in_array($accessLevel, $assignableAccessLevels($role), true)) {
            $accessLevel = $assignableAccessLevels($role)[0];
        }

        if ($action === 'create') {
            try {
                $newUserId = create_user([
                    'name' => $name,
                    'email' => $email,
                    'password' => $password,
                    'role' => $role,
                    'status' => $status,
                    'company_id' => $selectedCompanyId,
                    'phone' => $phone,
                    'company' => null,
                    'access_level' => $accessLevel,
                ]);

                if ($role === 'staff' && $initialGrants !== []) {
                    access_save($newUserId, $initialGrants, $companyId, (int) ($currentAdmin['id'] ?? 0));
                }

                log_activity('user', $newUserId, 'created', 'User profile created from admin workflow.', (int) ($currentAdmin['id'] ?? 0));
                log_activity('user', $newUserId, 'status_changed', 'User status set to ' . $status . '.', (int) ($currentAdmin['id'] ?? 0));
                $credentialMail = send_account_credentials_email($email, $name, $password, ucfirst($role) . ' portal account');
                flash('success', 'User created successfully.' . (!empty($credentialMail['ok']) && ($credentialMail['transport'] ?? '') !== 'log'
                    ? ' Credentials emailed.'
                    : (($credentialMail['transport'] ?? '') === 'log' ? ' SMTP is not configured; credential email saved to storage/mail only.' : ' Credential email failed.')));
            } catch (Throwable $exception) {
                flash('error', 'Could not create user. The email may already exist.');
            }

            redirect('admin/users.php');
        }

        if ($userId <= 0) {
            flash('error', 'Invalid user selected for update.');
            redirect('admin/users.php');
        }

        $existingStmt = db()->prepare('SELECT id, name, email, role, status, phone, company' . ($hasAccessLevels ? ', access_level' : '') . ' FROM users WHERE id = :id AND company_id = :company_id LIMIT 1');
        $existingStmt->execute(['id' => $userId, 'company_id' => $companyId]);
        $existingUser = $existingStmt->fetch();
        if (!$existingUser) {
            flash('error', 'User not found.');
            redirect('admin/users.php');
        }

        if (!$isPlatformAdmin && (string) ($existingUser['role'] ?? '') === 'admin') {
            flash('error', 'Only a Platform Super Admin can change an administrator account.');
            redirect('admin/users.php');
        }

        if ((int) $existingUser['id'] === (int) ($currentAdmin['id'] ?? 0) && $status !== 'active') {
            flash('error', 'You cannot deactivate your own account.');
            redirect('admin/users.php');
        }

        $duplicateEmailStmt = db()->prepare(
            'SELECT id
             FROM users
             WHERE email = :email
               AND id <> :id
             LIMIT 1'
        );

        $duplicateEmailStmt->execute([
            'email' => $email,
            'id' => $userId,
        ]);

        if ($duplicateEmailStmt->fetch()) {
            flash(
                'error',
                'This email address is already assigned to another user.'
            );

            redirect('admin/users.php?edit=' . $userId);
        }
        try {
            $params = [
                'id' => $userId,
                'name' => $name,
                'email' => $email,
                'role' => $role,
                'status' => $status,
                'phone' => $phone !== '' ? $phone : null,
                'company' => null,
                'company_id' => $companyId,
            ];

            $sql = 'UPDATE users SET name = :name, email = :email, role = :role, status = :status, phone = :phone, company = :company';
            if ($hasAccessLevels) {
                $sql .= ', access_level = :access_level';
                $params['access_level'] = $accessLevel;
            }
            if ($password !== '') {
                $sql .= ', password_hash = :password_hash';
                $params['password_hash'] = password_hash($password, PASSWORD_DEFAULT);
                if (column_exists('users', 'must_change_password')) {
                    $sql .= ', must_change_password = 1';
                }
            }
            $sql .= ' WHERE id = :id AND company_id = :company_id';

            $stmt = db()->prepare($sql);
            $stmt->execute($params);

            $auditAfter = [
                'name' => $name,
                'email' => $email,
                'role' => $role,
                'status' => $status,
                'phone' => $phone !== '' ? $phone : null,
                'company' => null,
            ];
            if ($hasAccessLevels) {
                $auditAfter['access_level'] = $accessLevel;
            }
            log_activity('user', $userId, 'updated', 'User profile details updated.', (int) ($currentAdmin['id'] ?? 0));
            log_field_changes('user', $userId, $existingUser, $auditAfter, $companyId, (int) ($currentAdmin['id'] ?? 0));
            $statusChanged = ($existingUser['status'] ?? '') !== $status;
            $accessChanged = $hasAccessLevels && (string) ($existingUser['access_level'] ?? '') !== (string) ($auditAfter['access_level'] ?? '');
            if ($statusChanged) {
                log_activity('user', $userId, 'status_changed', 'User status changed to ' . $status . '.', (int) ($currentAdmin['id'] ?? 0));
            }
            // Revoke sessions on any security-sensitive change: a status move
            // away from active, or a permission/role change (so the old scope
            // cannot outlive the change on an open session).
            if (($statusChanged && $status !== 'active') || $accessChanged) {
                revoke_user_sessions($userId);
                security_event('user_permission_change', 'success', 'Status/permission change forced re-login for user #' . $userId . '.', $companyId, (int) ($currentAdmin['id'] ?? 0));
            }

            $passwordMailNote = '';
            if ($password !== '') {
                revoke_user_sessions($userId);
                $credentialMail = send_account_credentials_email($email, $name, $password, ucfirst($role) . ' portal account');
                $passwordMailNote = !empty($credentialMail['ok']) && ($credentialMail['transport'] ?? '') !== 'log'
                    ? ' New temporary credentials emailed.'
                    : (($credentialMail['transport'] ?? '') === 'log' ? ' SMTP is not configured; credential email saved to storage/mail only.' : ' Credential email failed.');
            }
            flash('success', 'User updated successfully.' . $passwordMailNote);
        } catch (Throwable $exception) {
            error_log(
                'User update failed for user #' .
                $userId .
                ': ' .
                $exception->getMessage()
            );

            flash(
                'error',
                'Could not update the user. Please check the entered details and try again.'
            );

            redirect('admin/users.php?edit=' . $userId);
        }

        redirect('admin/users.php?view=' . $userId);
    }

    if ($action === 'approve') {
        $userId = (int) ($_POST['user_id'] ?? 0);
        if ($userId <= 0) {
            flash('error', 'Invalid user selected for approval.');
            redirect('admin/users.php');
        }

        $stmt = db()->prepare('UPDATE users SET status = :status WHERE id = :id AND company_id = :company_id');
        $stmt->execute([
            'status' => 'active',
            'id' => $userId,
            'company_id' => $companyId,
        ]);

        log_activity('user', $userId, 'status_changed', 'User approved and marked active.', (int) ($currentAdmin['id'] ?? 0));
        flash('success', 'User approved and activated.');
        redirect('admin/users.php?view=' . $userId);
    }

    if ($action === 'suspend') {
        $userId = (int) ($_POST['user_id'] ?? 0);
        if ($userId <= 0) {
            flash('error', 'Invalid user selected for suspension.');
            redirect('admin/users.php');
        }

        if ($userId === (int) ($currentAdmin['id'] ?? 0)) {
            flash('error', 'You cannot suspend your own account.');
            redirect('admin/users.php');
        }

        $stmt = db()->prepare('UPDATE users SET status = :status WHERE id = :id AND company_id = :company_id');
        $stmt->execute([
            'status' => 'inactive',
            'id' => $userId,
            'company_id' => $companyId,
        ]);

        // Kill any live session immediately so a suspended user cannot keep
        // working from an already-open browser.
        revoke_user_sessions($userId);
        security_event('user_suspended', 'success', 'User #' . $userId . ' suspended.', $companyId, (int) ($currentAdmin['id'] ?? 0));
        log_activity('user', $userId, 'status_changed', 'User suspended and marked inactive.', (int) ($currentAdmin['id'] ?? 0));
        flash('success', 'User suspended.');
        redirect('admin/users.php?view=' . $userId);
    }

    if ($action === 'delete') {
        $deleteId = (int) ($_POST['delete_id'] ?? 0);
        if ($deleteId <= 0) {
            flash('error', 'Invalid user selected for deletion.');
            redirect('admin/users.php');
        }

        if ($deleteId === (int) ($currentAdmin['id'] ?? 0)) {
            flash('error', 'You cannot delete your own account.');
            redirect('admin/users.php');
        }

        $userStmt = db()->prepare('SELECT id, role FROM users WHERE id = :id AND company_id = :company_id LIMIT 1');
        $userStmt->execute(['id' => $deleteId, 'company_id' => $companyId]);
        $userToDelete = $userStmt->fetch();
        if (!$userToDelete) {
            flash('error', 'User not found.');
            redirect('admin/users.php');
        }

        if (($userToDelete['role'] ?? 'customer') === 'admin') {
            flash('error', 'Admin accounts cannot be deleted from this screen.');
            redirect('admin/users.php');
        }

        // Deleting a login also deletes its payroll, salary sheets and attendance.
        // Somebody who has any of these is suspended, so nothing is lost.
        if (user_linked_record_count($deleteId) > 0) {
            db()->prepare("UPDATE users SET status = 'inactive' WHERE id = ? AND company_id = ?")->execute([$deleteId, $companyId]);
            revoke_user_sessions($deleteId);
            log_activity('user', $deleteId, 'status_changed', 'Suspended instead of deleted: records are linked to this user.', (int) ($currentAdmin['id'] ?? 0));
            flash('success', 'This user has records (payroll, attendance, messages or client work), so the login was suspended instead of deleted. Nothing was lost.');
            redirect('admin/users.php?view=' . $deleteId);
        }

        $stmt = db()->prepare('DELETE FROM users WHERE id = :id AND company_id = :company_id');
        $stmt->execute([
            'id' => $deleteId,
            'company_id' => $companyId,
        ]);

        log_activity('user', $deleteId, 'deleted', 'User account deleted.', (int) ($currentAdmin['id'] ?? 0));
        flash('success', 'User deleted successfully.');
        redirect('admin/users.php');
    }

    flash('error', 'Unsupported users action.');
    redirect('admin/users.php');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && in_array((string) ($_POST['action'] ?? ''), $staffWorkflowActions, true)) {
    verify_csrf();
    $action = (string) $_POST['action'];
    $targetUserId = (int) ($_POST['user_id'] ?? 0);
    // Back to the tab of the popup it was saved from.
    $savedTab = ['save_permissions' => 'access', 'save_client_accounting_access' => 'clients', 'save_staff_profile' => 'profile'][$action] ?? 'kyc';

    $targetStmt = db()->prepare("SELECT id, role FROM users WHERE id = :id AND company_id = :company_id AND role IN ('staff', 'admin') LIMIT 1");
    $targetStmt->execute(['id' => $targetUserId, 'company_id' => $companyId]);
    $targetStaff = $targetStmt->fetch();

    if (!$targetStaff) {
        flash('error', 'Staff member not found in this company portal.');
        redirect('admin/users.php');
    }

    if ($action === 'save_permissions') {
        // Only an admin who can manage users may set granular staff permissions,
        // and only for a staff member in this company portal. Admins are never
        // constrained by staff_permissions, so we only persist for staff rows.
        if ((string) ($targetStaff['role'] ?? '') !== 'staff') {
            flash('error', 'Granular permissions apply to staff accounts only.');
            redirect('admin/users.php?view=' . $targetUserId . '&tab=' . $savedTab);
        }
        $grants = access_posted_grants();
        $levelNote = access_save($targetUserId, $grants, $companyId, (int) ($currentAdmin['id'] ?? 0));
        // New permissions take effect immediately: force a re-login so an open
        // session cannot keep the old scope.
        revoke_user_sessions($targetUserId);
        security_event('permission_change', 'success', 'Set ' . count($grants) . ' grants for staff #' . $targetUserId . '.', $companyId, (int) ($currentAdmin['id'] ?? 0));
        log_activity('user', $targetUserId, 'permission_change', 'Granular permissions updated (' . count($grants) . ' grants).', (int) ($currentAdmin['id'] ?? 0));
        flash('success', 'Access saved. This person has to sign in again.' . $levelNote);
        redirect('admin/users.php?view=' . $targetUserId . '&tab=' . $savedTab);
    }

    if ($action === 'save_client_accounting_access') {
        // Which clients this staff accountant may keep books for. Grants are
        // per-client; the staff member reaches ONLY those clients' books and
        // every voucher they enter there waits for client/admin approval.
        if ((string) ($targetStaff['role'] ?? '') !== 'staff') {
            flash('error', 'Client accounting access applies to staff accounts only.');
            redirect('admin/users.php?view=' . $targetUserId . '&tab=' . $savedTab);
        }
        $requestedClientIds = array_values(array_unique(array_filter(array_map('intval', (array) ($_POST['client_ids'] ?? [])), static fn (int $id): bool => $id > 0)));
        $validClientIds = [];
        if ($requestedClientIds !== []) {
            $placeholders = implode(',', array_fill(0, count($requestedClientIds), '?'));
            $scopeCompanyIds = user_is_super_admin($currentAdmin) ? [] : authorized_company_ids($currentAdmin);
            $scopeSql = '';
            $bindings = $requestedClientIds;
            if ($scopeCompanyIds !== []) {
                $scopeSql = ' AND company_id IN (' . implode(',', array_fill(0, count($scopeCompanyIds), '?')) . ')';
                $bindings = array_merge($requestedClientIds, $scopeCompanyIds);
            } elseif (!user_is_super_admin($currentAdmin)) {
                $scopeSql = ' AND 0 = 1';
            }
            $checkStmt = db()->prepare('SELECT id FROM client_profiles WHERE is_active = 1 AND id IN (' . $placeholders . ')' . $scopeSql);
            $checkStmt->execute($bindings);
            $validClientIds = array_map('intval', $checkStmt->fetchAll(PDO::FETCH_COLUMN));
        }
        set_staff_accounting_clients($targetUserId, $validClientIds, (int) ($currentAdmin['id'] ?? 0));
        // Scope changes take effect on next sign-in, like module permissions.
        revoke_user_sessions($targetUserId);
        security_event('permission_change', 'success', 'Client accounting access set to ' . count($validClientIds) . ' client(s) for staff #' . $targetUserId . '.', $companyId, (int) ($currentAdmin['id'] ?? 0));
        log_activity('user', $targetUserId, 'client_accounting_access', 'Client accounting access updated (' . count($validClientIds) . ' clients).', (int) ($currentAdmin['id'] ?? 0));
        flash('success', 'Client accounting access updated. The staff member will sign in again to pick up the new scope.');
        redirect('admin/users.php?view=' . $targetUserId . '&tab=' . $savedTab);
    }

    if ($action === 'save_staff_profile' && table_exists('staff_profiles')) {
        $profileFields = [
            'job_title' => trim((string) ($_POST['job_title'] ?? '')),
            'department' => trim((string) ($_POST['department'] ?? '')),
            'education' => trim((string) ($_POST['education'] ?? '')),
            'qualifications' => trim((string) ($_POST['qualifications'] ?? '')),
            'expertise' => trim((string) ($_POST['expertise'] ?? '')),
            'bio' => trim((string) ($_POST['bio'] ?? '')),
        ];
        $teamCategory = (string) ($_POST['team_category'] ?? 'professional');
        if (!in_array($teamCategory, ['leadership', 'management', 'professional'], true)) {
            $teamCategory = 'professional';
        }
        $employmentStatus = (string) ($_POST['employment_status'] ?? 'active');
        if (!in_array($employmentStatus, ['active', 'inactive'], true)) {
            $employmentStatus = 'active';
        }
        $showOnPublicTeam = isset($_POST['show_on_public_team']) ? 1 : 0;
        $displayOrder = (int) ($_POST['display_order'] ?? 0);

        $photoPath = null;
        if (isset($_FILES['photo']) && (int) $_FILES['photo']['error'] !== UPLOAD_ERR_NO_FILE) {
            $photoResult = handle_staff_photo_upload($_FILES['photo']);
            if (!$photoResult['ok']) {
                flash('error', $photoResult['error']);
                redirect('admin/users.php?view=' . $targetUserId . '&tab=' . $savedTab);
            }
            $photoPath = $photoResult['file_path'];
        }

        $existingProfile = staff_profile($targetUserId);
        if ($existingProfile) {
            $sql = 'UPDATE staff_profiles SET job_title = :job_title, department = :department, education = :education,
                    qualifications = :qualifications, expertise = :expertise, bio = :bio, team_category = :team_category,
                    show_on_public_team = :show_on_public_team, display_order = :display_order, employment_status = :employment_status';
            $params = $profileFields + [
                'team_category' => $teamCategory,
                'show_on_public_team' => $showOnPublicTeam,
                'display_order' => $displayOrder,
                'employment_status' => $employmentStatus,
                'user_id' => $targetUserId,
            ];
            if ($photoPath !== null) {
                $sql .= ', photo_path = :photo_path';
                $params['photo_path'] = $photoPath;
            }
            $sql .= ' WHERE user_id = :user_id';
            db()->prepare($sql)->execute($params);
        } else {
            db()->prepare('INSERT INTO staff_profiles (user_id, job_title, department, education, qualifications, expertise, bio, photo_path, team_category, show_on_public_team, display_order, employment_status)
                VALUES (:user_id, :job_title, :department, :education, :qualifications, :expertise, :bio, :photo_path, :team_category, :show_on_public_team, :display_order, :employment_status)')
                ->execute($profileFields + [
                    'user_id' => $targetUserId,
                    'photo_path' => $photoPath,
                    'team_category' => $teamCategory,
                    'show_on_public_team' => $showOnPublicTeam,
                    'display_order' => $displayOrder,
                    'employment_status' => $employmentStatus,
                ]);
        }

        log_activity('user', $targetUserId, 'profile_updated', 'Staff public profile updated.', (int) ($currentAdmin['id'] ?? 0));
        flash('success', 'Staff profile saved.');
        redirect('admin/users.php?view=' . $targetUserId . '&tab=' . $savedTab);
    }

    if ($action === 'upload_kyc_document' && table_exists('staff_kyc_documents')) {
        $documentType = (string) ($_POST['document_type'] ?? '');
        if (!in_array($documentType, ['citizenship', 'national_id', 'passport', 'pan'], true)) {
            flash('error', 'Choose a valid document type.');
            redirect('admin/users.php?view=' . $targetUserId . '&tab=' . $savedTab);
        }

        $uploadResult = handle_kyc_upload($_FILES['kyc_file'] ?? []);
        if (!$uploadResult['ok']) {
            flash('error', $uploadResult['error']);
            redirect('admin/users.php?view=' . $targetUserId . '&tab=' . $savedTab);
        }

        db()->prepare('INSERT INTO staff_kyc_documents (staff_user_id, document_type, stored_filename, original_filename, mime_type, file_size, uploaded_by)
            VALUES (:staff_user_id, :document_type, :stored_filename, :original_filename, :mime_type, :file_size, :uploaded_by)')
            ->execute([
                'staff_user_id' => $targetUserId,
                'document_type' => $documentType,
                'stored_filename' => $uploadResult['stored_filename'],
                'original_filename' => $uploadResult['original_filename'],
                'mime_type' => $uploadResult['mime_type'],
                'file_size' => $uploadResult['file_size'],
                'uploaded_by' => (int) ($currentAdmin['id'] ?? 0),
            ]);

        log_activity('user', $targetUserId, 'kyc_uploaded', 'KYC document uploaded (' . $documentType . ').', (int) ($currentAdmin['id'] ?? 0));
        flash('success', 'KYC document stored securely.');
        redirect('admin/users.php?view=' . $targetUserId . '&tab=' . $savedTab);
    }

    if ($action === 'review_kyc_document' && table_exists('staff_kyc_documents')) {
        $documentId = (int) ($_POST['document_id'] ?? 0);
        $decision = (string) ($_POST['decision'] ?? '');
        $remarks = trim((string) ($_POST['remarks'] ?? ''));

        if (!in_array($decision, ['verified', 'rejected', 'requires_update'], true)) {
            flash('error', 'Choose a valid verification decision.');
            redirect('admin/users.php?view=' . $targetUserId . '&tab=' . $savedTab);
        }
        if (in_array($decision, ['rejected', 'requires_update'], true) && $remarks === '') {
            flash('error', 'Remarks are required when rejecting or requesting an update.');
            redirect('admin/users.php?view=' . $targetUserId . '&tab=' . $savedTab);
        }

        $docCheck = db()->prepare('SELECT id FROM staff_kyc_documents WHERE id = :id AND staff_user_id = :staff_user_id LIMIT 1');
        $docCheck->execute(['id' => $documentId, 'staff_user_id' => $targetUserId]);
        if (!$docCheck->fetch()) {
            flash('error', 'KYC document not found for this staff member.');
            redirect('admin/users.php?view=' . $targetUserId . '&tab=' . $savedTab);
        }

        db()->prepare('UPDATE staff_kyc_documents SET verification_status = :status, verified_by = :verified_by, verified_at = NOW(), remarks = :remarks WHERE id = :id')
            ->execute([
                'status' => $decision,
                'verified_by' => (int) ($currentAdmin['id'] ?? 0),
                'remarks' => $remarks !== '' ? $remarks : null,
                'id' => $documentId,
            ]);

        log_activity('user', $targetUserId, 'kyc_reviewed', 'KYC document #' . $documentId . ' marked ' . $decision . '.', (int) ($currentAdmin['id'] ?? 0));
        flash('success', 'KYC verification recorded.');
        redirect('admin/users.php?view=' . $targetUserId . '&tab=' . $savedTab);
    }
}

$search = trim((string) ($_GET['q'] ?? ''));
$roleFilter = trim((string) ($_GET['role'] ?? 'all'));
$statusFilter = trim((string) ($_GET['status'] ?? 'all'));
$sort = trim((string) ($_GET['sort'] ?? 'created_desc'));
$page = max(1, (int) ($_GET['page'] ?? 1));
$perPageInput = (int) ($_GET['per_page'] ?? 20);
$perPage = in_array($perPageInput, $perPageOptions, true) ? $perPageInput : 20;
$offset = ($page - 1) * $perPage;

if (!in_array($roleFilter, $allowedRoles, true)) {
    $roleFilter = 'all';
}

if (!in_array($statusFilter, $allowedStatuses, true)) {
    $statusFilter = 'all';
}

if (!array_key_exists($sort, $allowedSort)) {
    $sort = 'created_desc';
}

$where = [];
$params = [];

if ($search !== '') {
    $where[] = '(u.name LIKE :search1 OR u.email LIKE :search2 OR u.phone LIKE :search3 OR u.company LIKE :search4)';
    $params['search1'] = $params['search2'] = $params['search3'] = $params['search4'] = '%' . $search . '%';
}

if ($roleFilter !== 'all') {
    $where[] = 'u.role = :role_filter';
    $params['role_filter'] = $roleFilter;
}

if ($statusFilter !== 'all') {
    $where[] = 'u.status = :status_filter';
    $params['status_filter'] = $statusFilter;
}

$whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);
$whereSql = $whereSql === '' ? ' WHERE u.company_id = :company_id' : $whereSql . ' AND u.company_id = :company_id';
$params['company_id'] = $companyId;

$baseQuery = [
    'q' => $search,
    'role' => $roleFilter,
    'status' => $statusFilter,
    'sort' => $sort,
    'per_page' => (string) $perPage,
];

$buildUsersUrl = static function (array $extra = []) use ($baseQuery): string {
    $query = array_merge($baseQuery, $extra);
    $query = array_filter($query, static fn($value) => $value !== '' && $value !== null);

    return url('admin/users.php' . ($query === [] ? '' : '?' . http_build_query($query)));
};

if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    $exportSql = 'SELECT u.id, u.name, u.email, u.role, u.status, u.phone, u.company' . ($hasAccessLevels ? ', u.access_level' : '') . ', u.created_at FROM users u' . $whereSql . ' ORDER BY ' . $allowedSort[$sort];
    $exportStmt = db()->prepare($exportSql);
    foreach ($params as $key => $value) {
        $exportStmt->bindValue(':' . $key, $value);
    }
    $exportStmt->execute();
    $rows = $exportStmt->fetchAll();

    security_event('report_exported', 'success', 'User list exported to CSV.', $companyId, (int) ($currentAdmin['id'] ?? 0));
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="users-export-' . date('Ymd-His') . '.csv"');

    $output = fopen('php://output', 'wb');
    if ($output === false) {
        http_response_code(500);
        exit('Unable to generate CSV export.');
    }

    $headers = ['ID', 'Name', 'Email', 'Role', 'Status', 'Phone', 'Company'];
    if ($hasAccessLevels) {
        $headers[] = 'Access Level';
    }
    $headers[] = 'Created At';
    fputcsv($output, $headers, ',', '"', '\\');

    foreach ($rows as $row) {
        $csvRow = [
            $row['id'],
            $row['name'],
            $row['email'],
            $row['role'],
            $row['status'],
            $row['phone'] ?? '',
            $row['company'] ?? '',
        ];
        if ($hasAccessLevels) {
            $csvRow[] = ACCESS_LEVELS[$row['access_level']] ?? $row['access_level'];
        }
        $csvRow[] = $row['created_at'];
        fputcsv($output, $csvRow, ',', '"', '\\');
    }

    fclose($output);
    exit;
}

$countSql = 'SELECT COUNT(*) FROM users u' . $whereSql;
$countStmt = db()->prepare($countSql);
foreach ($params as $key => $value) {
    $countStmt->bindValue(':' . $key, $value);
}
$countStmt->execute();
$totalUsers = (int) $countStmt->fetchColumn();
$totalPages = max(1, (int) ceil($totalUsers / $perPage));

if ($page > $totalPages) {
    $page = $totalPages;
    $offset = ($page - 1) * $perPage;
}

$sql = 'SELECT u.id, u.name, u.email, u.role, u.status, u.phone, u.company' . ($hasAccessLevels ? ', u.access_level' : '') . ', u.created_at FROM users u' . $whereSql . " ORDER BY (u.role = 'customer'), " . $allowedSort[$sort] . ' LIMIT :limit OFFSET :offset';
$stmt = db()->prepare($sql);
foreach ($params as $key => $value) {
    $stmt->bindValue(':' . $key, $value);
}
$stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
$stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
$stmt->execute();
$users = $stmt->fetchAll();

// The client each client login belongs to: its own, or the one whose owner added it.
$userClients = [];
$clientUserIds = array_map(static fn(array $u): int => (int) $u['id'], array_filter($users, static fn(array $u): bool => $u['role'] === 'customer'));
if ($clientUserIds !== []) {
    $idList = implode(',', $clientUserIds);
    if (table_exists('client_portal_users')) {
        foreach (db()->query("SELECT m.user_id, m.member_role, cp.organization_name FROM client_portal_users m INNER JOIN client_profiles cp ON cp.id = m.client_id WHERE m.user_id IN ($idList)")->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $userClients[(int) $row['user_id']] = $row;
        }
    }
    foreach (db()->query("SELECT user_id, 'owner' AS member_role, organization_name FROM client_profiles WHERE user_id IN ($idList)")->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $userClients[(int) $row['user_id']] = $row;
    }
}

$summary = [
    'all' => 0,
    'active' => 0,
    'inactive' => 0,
    'admins' => 0,
    'staff' => 0,
    'customers' => 0,
];

foreach (['all' => 'SELECT COUNT(*) FROM users WHERE company_id = :company_id', 'active' => "SELECT COUNT(*) FROM users WHERE company_id = :company_id AND status = 'active'", 'inactive' => "SELECT COUNT(*) FROM users WHERE company_id = :company_id AND status = 'inactive'", 'admins' => "SELECT COUNT(*) FROM users WHERE company_id = :company_id AND role = 'admin'", 'staff' => "SELECT COUNT(*) FROM users WHERE company_id = :company_id AND role = 'staff'", 'customers' => "SELECT COUNT(*) FROM users WHERE company_id = :company_id AND role = 'customer'"] as $key => $sqlSummary) {
    $stmtSummary = db()->prepare($sqlSummary);
    $stmtSummary->execute(['company_id' => $companyId]);
    $summary[$key] = (int) $stmtSummary->fetchColumn();
}

$viewUserId = (int) ($_GET['view'] ?? 0);
$viewUser = null;
$viewUserActivity = [];
$viewUserOrders = [];
if ($viewUserId > 0) {
    $viewStmt = db()->prepare('SELECT id, name, email, role, status, phone, company' . ($hasAccessLevels ? ', access_level' : '') . ', created_at FROM users WHERE id = :id AND company_id = :company_id LIMIT 1');
    $viewStmt->execute(['id' => $viewUserId, 'company_id' => $companyId]);
    $viewUser = $viewStmt->fetch() ?: null;

    if ($viewUser) {
        $viewUserActivity = activity_logs_for('user', (int) $viewUser['id'], 30);

        $orderStmt = db()->prepare('SELECT o.id, o.domain_name, o.amount, o.payment_status, o.status, o.created_at, p.name AS plan_name FROM orders o INNER JOIN plans p ON p.id = o.plan_id WHERE o.user_id = :user_id AND o.company_id = :company_id ORDER BY o.created_at DESC LIMIT 15');
        $orderStmt->execute([
            'user_id' => (int) $viewUser['id'],
            'company_id' => $companyId,
        ]);
        $viewUserOrders = $orderStmt->fetchAll();
    }
}

$viewStaffProfile = null;
$viewKycDocuments = [];
$viewKycStatus = null;
$kycTypeLabels = [
    'citizenship' => 'Citizenship certificate',
    'national_id' => 'National ID',
    'passport' => 'Passport',
    'pan' => 'PAN document',
];
if ($viewUser && in_array(($viewUser['role'] ?? ''), ['staff', 'admin'], true)) {
    $viewStaffProfile = staff_profile((int) $viewUser['id']);
    $viewKycStatus = staff_kyc_status((int) $viewUser['id']);
    if (table_exists('staff_kyc_documents')) {
        $kycStmt = db()->prepare('SELECT d.*, vu.name AS verified_by_name FROM staff_kyc_documents d LEFT JOIN users vu ON vu.id = d.verified_by WHERE d.staff_user_id = :staff_user_id ORDER BY d.uploaded_at DESC');
        $kycStmt->execute(['staff_user_id' => (int) $viewUser['id']]);
        $viewKycDocuments = $kycStmt->fetchAll();
    }
}

// Other staff whose access can be copied.
$accessStaff = static function (int $exceptId) use ($companyId, $hasAccessLevels): array {
    $stmt = db()->prepare('SELECT id, name' . ($hasAccessLevels ? ', access_level' : '') . " FROM users WHERE company_id = ? AND role = 'staff' AND status = 'active' AND id <> ? ORDER BY name");
    $stmt->execute([$companyId, $exceptId]);

    return $stmt->fetchAll(PDO::FETCH_ASSOC);
};

$editUserId = (int) ($_GET['edit'] ?? 0);
$editUser = null;
if ($editUserId > 0) {
    $editStmt = db()->prepare('SELECT id, name, email, role, status, phone, company' . ($hasAccessLevels ? ', access_level' : '') . ' FROM users WHERE id = :id AND company_id = :company_id LIMIT 1');
    $editStmt->execute(['id' => $editUserId, 'company_id' => $companyId]);
    $editUser = $editStmt->fetch() ?: null;
}

include __DIR__ . '/../../views/partials/admin_header.php';
?>
<!-- USERS WORKFLOW REDESIGN START -->
<div class="users-workflow-page">
<section class="uw-page-actions" aria-label="Users Workflow actions">
    <div class="uw-action-buttons">
        <button
            type="button"
            class="button uw-primary-button"
            data-modal-open="user-create-modal"
        >
            <span aria-hidden="true">+</span>
            New User
        </button>

        <a
            class="button secondary uw-secondary-button"
            href="<?= e($buildUsersUrl([
                'export' => 'csv',
                'page' => null,
            ])) ?>"
            aria-label="Export CSV"
            title="Export CSV"
        ><?= icon('download') ?></a>

        <button
            type="button"
            class="button secondary uw-secondary-button"
            onclick="window.print()"
        >
            Print
        </button>
    </div>
</section>

<details class="role-matrix-panel uw-role-matrix" id="role-matrix" hidden>
    <summary>
    <span class="uw-section-title">
        <span class="uw-section-icon"><?= icon('users') ?></span>
        <span>Access-level baseline</span>
    </span>
    <small>High-level safety controls</small>
</summary>

    <?php $roleCapabilityMatrix = access_level_capabilities($companyId); ?>

    <div class="notice info" style="margin:14px 0;">
        <strong>Default permission policy:</strong> a new staff account inherits the checked capabilities for its access level.
        A custom permission set can override this default per user.
        Client-book members use their own Owner, Approver or Entry Maker assignment.
    </div>

    <?php if ($isPlatformAdmin): ?><form method="post">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="save_role_matrix">

        <div class="rc-table-scroll">
            <table class="rc-table role-matrix-table">
                <thead>
                    <tr>
                        <th>Role</th>
                        <?php foreach ([
                            'view' => 'View',
                            'create' => 'Create',
                            'edit' => 'Edit',
                            'approve' => 'Approve',
                            'post' => 'Post',
                            'delete' => 'Delete',
                            'report' => 'Report',
                            'admin' => 'Admin',
                        ] as $capLabel): ?>
                            <th class="align-center"><?= e($capLabel) ?></th>
                        <?php endforeach; ?>
                    </tr>
                </thead>

                <tbody>
                    <?php foreach ($roleCapabilityMatrix as $levelKey => $caps): ?>
                        <tr>
                            <td>
                                <strong><?= e(ACCESS_LEVELS[$levelKey] ?? $levelKey) ?></strong>
                                <?php if ($levelKey === 'super_admin'): ?>
                                    <span class="uw-protected-badge">Protected</span>
                                <?php endif; ?>
                            </td>

                            <?php foreach ([
                                'view', 'create', 'edit', 'approve',
                                'post', 'delete', 'report', 'admin',
                            ] as $cap): ?>
                                <td class="align-center">
                                    <input
                                        type="checkbox"
                                        name="cap[<?= e($levelKey) ?>][<?= e($cap) ?>]"
                                        value="1"
                                        aria-label="<?= e(
                                            (ACCESS_LEVELS[$levelKey] ?? $levelKey)
                                            . ' '
                                            . $cap
                                        ) ?>"
                                        <?= !empty($caps[$cap]) ? 'checked' : '' ?>
                                        <?= ($levelKey === 'super_admin' || !$isPlatformAdmin) ? 'disabled' : '' ?>
                                    >
                                </td>
                            <?php endforeach; ?>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>

        <div class="actions uw-role-save-bar">
            <button type="submit" class="button">
                <?= icon('settings') ?>Save Role Permissions
            </button>

            <span class="muted">
                Super Admin is protected. These defaults apply to newly created staff at the matching access level.
            </span>
        </div>
    </form>

    <form method="post" onsubmit="return confirm('Restore the standard permission matrix? Custom changes for this company will be discarded.');">
        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
        <input type="hidden" name="action" value="reset_role_matrix">
        <div class="actions" style="margin-top:8px;">
            <button type="submit" class="button secondary">Reset to defaults</button>
            <span class="muted">Use this if roles ever end up with no permissions (all boxes unchecked).</span>
        </div>
    </form><?php else: ?>
        <p class="notice info" style="margin:14px 0;">Only a Platform Super Admin may change these defaults. Custom per-user permissions are still available.</p>
    <?php endif; ?>
</details>
<?php
$isFiltered = $search !== '' || $roleFilter !== 'all' || $statusFilter !== 'all' || $sort !== 'created_desc' || $perPage !== 20;
$usersCompanyName = (string) (company_by_id($companyId)['name'] ?? '');
// The cards are also the quick filters: [label, count, icon, colour, role, status].
$userCards = [
    ['All users', $summary['all'], 'users', 'tone-blue', 'all', 'all'],
    ['Staff', $summary['staff'], 'profile', 'tone-purple', 'staff', 'all'],
    ['Clients', $summary['customers'], 'clients', 'tone-teal', 'customer', 'all'],
    ['Admins', $summary['admins'], 'admin', 'tone-green', 'admin', 'all'],
    ['Inactive', $summary['inactive'], 'settings', 'tone-amber', 'all', 'inactive'],
];
?>
<section class="mbw-kpi-grid uw-summary-grid" aria-label="Users by type">
    <?php foreach ($userCards as [$cardLabel, $cardCount, $cardIcon, $cardTone, $cardRole, $cardStatus]): ?>
        <?php $cardCurrent = $roleFilter === $cardRole && $statusFilter === $cardStatus; ?>
        <a class="mbw-kpi<?= $cardCurrent ? ' is-current' : '' ?>"<?= $cardCurrent ? ' aria-current="true"' : '' ?> href="<?= e($buildUsersUrl(['role' => $cardRole === 'all' ? null : $cardRole, 'status' => $cardStatus === 'all' ? null : $cardStatus])) ?>">
            <div>
                <span class="mbw-kpi-label"><?= e($cardLabel) ?></span>
                <div class="mbw-kpi-value"><?= e((string) $cardCount) ?></div>
            </div>
            <span class="mbw-chip <?= $cardTone ?>"><?= icon($cardIcon) ?></span>
        </a>
    <?php endforeach; ?>
</section>

<section class="mbw-card uw-directory-card">
    <form method="get" class="mbw-filter-bar" id="users-filter-form">
        <label class="search-filter">Name, email, phone or company
            <input type="search" name="q" value="<?= e($search) ?>" placeholder="Name, email or phone">
        </label>
        <label>Type
            <select name="role">
                <?php foreach (['all' => 'All types', 'staff' => 'Staff', 'customer' => 'Client', 'admin' => 'Admin'] as $value => $label): ?>
                    <option value="<?= e($value) ?>" <?= $roleFilter === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Status
            <select name="status">
                <?php foreach (['all' => 'Any status', 'active' => 'Active', 'inactive' => 'Inactive'] as $value => $label): ?>
                    <option value="<?= e($value) ?>" <?= $statusFilter === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <label>Sort
            <select name="sort">
                <?php foreach (['created_desc' => 'Newest first', 'created_asc' => 'Oldest first', 'name_asc' => 'Name A-Z', 'name_desc' => 'Name Z-A', 'email_asc' => 'Email A-Z', 'email_desc' => 'Email Z-A'] as $value => $label): ?>
                    <option value="<?= e($value) ?>" <?= $sort === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </label>
        <?php if ($perPage !== 20): ?><input type="hidden" name="per_page" value="<?= e((string) $perPage) ?>"><?php endif; ?>
        <button type="submit" class="button" id="users-apply-button">Search</button>
        <?php if ($isFiltered): ?><a class="button secondary" href="<?= e(url('admin/users.php')) ?>">Clear</a><?php endif; ?>
    </form>

    <div class="mbw-tablewrap">
        <table class="uw-users-table">
            <thead>
                <tr>
                    <th>Name</th>
                    <th>Type</th>
                    <th>Company</th>
                    <th>Phone</th>
                    <th>Created</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>
            <tbody>
                <?php if ($users === []): ?>
                    <tr><td colspan="7">No users match this search.</td></tr>
                <?php endif; ?>
                <?php $shownGroup = null; ?>
                <?php foreach ($users as $user): ?>
                    <?php
                    $rowId = (int) $user['id'];
                    $rowRole = (string) $user['role'];
                    $rowIsClient = $rowRole === 'customer';
                    $rowIsSelf = $rowId === (int) ($currentAdmin['id'] ?? 0);
                    $rowClient = $userClients[$rowId] ?? null;
                    $rowStatus = (string) $user['status'];
                    $rowLevel = $hasAccessLevels ? (ACCESS_LEVELS[$user['access_level']] ?? (string) $user['access_level']) : '';
                    if ($rowIsClient) {
                        $rowLevel = ['owner' => 'Owner', 'approver' => 'Approver', 'entry_maker' => 'Entry maker'][$rowClient['member_role'] ?? ''] ?? '';
                    }
                    $rowCompany = trim((string) ($rowIsClient ? ($rowClient['organization_name'] ?? $user['company']) : ($user['company'] ?? '')));
                    if ($rowCompany === '' && !$rowIsClient) {
                        $rowCompany = $usersCompanyName;
                    }
                    $rowInitials = '';
                    foreach (array_slice(preg_split('/\s+/', trim((string) $user['name'])) ?: [], 0, 2) as $namePart) {
                        // mb_* keeps multibyte names (e.g. Devanagari) from producing broken bytes.
                        $rowInitials .= mb_strtoupper(mb_substr($namePart, 0, 1, 'UTF-8'), 'UTF-8');
                    }
                    ?>
                    <?php if ($shownGroup !== $rowIsClient): ?>
                        <?php $shownGroup = $rowIsClient; ?>
                        <tr class="uw-group"><th colspan="7" scope="colgroup"><?= $rowIsClient ? 'Clients' : 'Your team' ?></th></tr>
                    <?php endif; ?>
                    <tr<?= $rowStatus !== 'active' ? ' class="is-off"' : '' ?>>
                        <td>
                            <div class="uw-user-identity">
                                <?php $rowFace = user_face($rowId, $rowInitials !== '' ? $rowInitials : 'U'); ?>
                                <?php if (!$rowIsClient && !str_contains($rowFace, '<img')): ?><a class="uw-avatar uw-add-photo" href="<?= e($buildUsersUrl(['view' => $rowId, 'tab' => 'profile'])) ?>" title="Add a photo" aria-label="Add a photo of <?= e($user['name']) ?>"><?= $rowFace ?><i aria-hidden="true"><?= icon('plus') ?></i></a>
                                <?php else: ?><span class="uw-avatar <?= $rowIsClient ? 'is-client' : '' ?>" aria-hidden="true"><?= $rowFace ?></span><?php endif; ?>
                                <span class="uw-user-details">
                                    <a href="<?= e($buildUsersUrl(['view' => $rowId])) ?>"><?= e($user['name']) ?></a>
                                    <small><?= e($user['email']) ?></small>
                                </span>
                            </div>
                        </td>
                        <td>
                            <span class="mbw-pill <?= $rowIsClient ? 'tone-teal' : ($rowRole === 'admin' ? 'tone-purple' : 'tone-blue') ?>"><?= $rowIsClient ? 'Client' : e(ucfirst($rowRole)) ?></span>
                            <?php if ($rowLevel !== ''): ?><small class="uw-sub"><?= e($rowLevel) ?></small><?php endif; ?>
                        </td>
                        <td class="uw-company"><?= $rowCompany !== '' ? e($rowCompany) : '–' ?></td>
                        <td><?= trim((string) $user['phone']) !== '' ? e((string) $user['phone']) : '–' ?></td>
                        <td><?= e(app_date((string) $user['created_at'])) ?></td>
                        <td>
                            <span class="mbw-pill <?= $rowStatus === 'active' ? 'tone-green' : 'tone-red' ?>"><?= e(ucfirst($rowStatus)) ?></span>
                            <?php if (!$rowIsClient): ?><small class="uw-sub">KYC <?= e(staff_kyc_status($rowId)) ?></small><?php endif; ?>
                        </td>
                        <td>
                            <details class="row-menu">
                                <summary class="row-menu-toggle" aria-label="Actions for <?= e($user['name']) ?>">Actions <?= icon('chevron') ?></summary>
                                <div class="row-menu-list" role="menu">
                                    <a class="row-menu-item tone-blue" role="menuitem" href="<?= e($buildUsersUrl(['view' => $rowId])) ?>"><?= icon('profile') ?><?= $rowRole === 'staff' ? 'Profile and access' : 'View profile' ?></a>
                                    <a class="row-menu-item tone-purple" role="menuitem" href="<?= e($buildUsersUrl(['edit' => $rowId])) ?>"><?= icon('edit') ?>Edit</a>
                                    <?php if ($rowStatus === 'inactive' || !$rowIsSelf): ?>
                                        <form method="post"<?= $rowStatus === 'inactive' ? '' : ' onsubmit="return confirm(\'Suspend this account? They will not be able to sign in.\');"' ?>>
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="action" value="<?= $rowStatus === 'inactive' ? 'approve' : 'suspend' ?>">
                                            <input type="hidden" name="user_id" value="<?= $rowId ?>">
                                            <?php if ($rowStatus === 'inactive'): ?>
                                                <button type="submit" class="row-menu-item tone-green" role="menuitem"><?= icon('check') ?>Approve</button>
                                            <?php else: ?>
                                                <button type="submit" class="row-menu-item tone-amber" role="menuitem"><?= icon('lock') ?>Suspend</button>
                                            <?php endif; ?>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($rowRole !== 'admin' && !$rowIsSelf): ?>
                                        <div class="row-menu-sep"></div>
                                        <form method="post" onsubmit="return confirm('Delete this user account?');">
                                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="delete_id" value="<?= $rowId ?>">
                                            <button type="submit" class="row-menu-item tone-red" role="menuitem"><?= icon('trash') ?>Delete</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </details>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>

    <div class="admin-orders-pagination uw-pages">
        <?php if ($page > 1): ?>
            <a class="button secondary" href="<?= e($buildUsersUrl(['page' => $page - 1])) ?>">Previous</a>
        <?php endif; ?>
        <span><?= e((string) $totalUsers) ?> <?= $totalUsers === 1 ? 'user' : 'users' ?><?= $totalPages > 1 ? ', page ' . e((string) $page) . ' of ' . e((string) $totalPages) : '' ?></span>
        <?php if ($page < $totalPages): ?>
            <a class="button secondary" href="<?= e($buildUsersUrl(['page' => $page + 1])) ?>">Next</a>
        <?php endif; ?>
    </div>
</section>

<?php if ($viewUser): ?>
    <div class="modal-overlay is-open" data-modal="user-view-modal" role="dialog" aria-modal="true" aria-labelledby="user-view-title">
        <div class="modal-card uw-person">
            <?php
            $viewIsStaff = ($viewUser['role'] ?? '') === 'staff';
            $viewTabs = ['overview' => 'Overview'];
            if ($viewIsStaff) {
                $viewTabs['access'] = 'Access';
                if (table_exists('staff_client_accounting_access')) {
                    $viewTabs['clients'] = 'Client books';
                }
            }
            if (in_array(($viewUser['role'] ?? ''), ['staff', 'admin'], true)) {
                $viewTabs += ['profile' => 'Profile', 'kyc' => 'KYC'];
            }
            $viewTabs['activity'] = 'Activity';
            $viewTab = isset($viewTabs[$_GET['tab'] ?? '']) ? (string) $_GET['tab'] : 'overview';
            $viewPanel = static fn (string $name): string => 'data-person-panel="' . $name . '"' . ($viewTab === $name ? '' : ' hidden');
            ?>
            <div class="uw-person-top">
                <div class="modal-head">
                    <div class="uw-person-name">
                        <span class="admin-profile-avatar" aria-hidden="true"><?= user_face((int) $viewUser['id'], team_member_initials((string) $viewUser['name'])) ?></span>
                        <div>
                            <h3 id="user-view-title"><?= e($viewUser['name']) ?></h3>
                            <p>
                                <span class="mbw-pill <?= ($viewUser['status'] ?? '') === 'active' ? 'tone-green' : 'tone-red' ?>"><?= e(ucfirst((string) $viewUser['status'])) ?></span>
                                <?= $viewUser['role'] === 'customer' ? 'Client' : e(ucfirst((string) $viewUser['role'])) ?><?php if ($hasAccessLevels && $viewUser['role'] !== 'customer'): ?> · <?= e((string) (ACCESS_LEVELS[$viewUser['access_level']] ?? $viewUser['access_level'])) ?><?php endif; ?>
                            </p>
                        </div>
                    </div>
                    <a class="button secondary" href="<?= e($buildUsersUrl(['view' => null])) ?>">Close</a>
                </div>
                <nav class="mbw-tabbar" aria-label="<?= e($viewUser['name']) ?>">
                    <?php foreach ($viewTabs as $tabKey => $tabName): ?>
                        <a class="mbw-tab<?= $viewTab === $tabKey ? ' is-active' : '' ?>" href="<?= e($buildUsersUrl(['view' => (int) $viewUser['id'], 'tab' => $tabKey])) ?>" data-person-tab="<?= $tabKey ?>"><?= e($tabName) ?></a>
                    <?php endforeach; ?>
                </nav>
            </div>

            <?php
            $viewActive = ($viewUser['status'] ?? '') === 'active';
            $viewIsSelf = (int) $viewUser['id'] === (int) ($currentAdmin['id'] ?? 0);
            $viewLevelName = $hasAccessLevels && $viewUser['role'] !== 'customer' ? (string) (ACCESS_LEVELS[$viewUser['access_level']] ?? $viewUser['access_level']) : '';
            $viewTabUrl = static fn (string $tab): string => $buildUsersUrl(['view' => (int) $viewUser['id'], 'tab' => $tab]);
            $viewLastLogin = '';
            if (table_exists('security_events')) {
                $lastLoginStmt = db()->prepare("SELECT MAX(created_at) FROM security_events WHERE user_id = ? AND event_type = 'login' AND outcome = 'success'");
                $lastLoginStmt->execute([(int) $viewUser['id']]);
                $viewLastLogin = (string) $lastLoginStmt->fetchColumn();
            }
            $viewDetails = [
                'Email' => (string) $viewUser['email'],
                'Phone' => (string) ($viewUser['phone'] ?? ''),
                'Job title' => (string) ($viewStaffProfile['job_title'] ?? ''),
                'Department' => (string) ($viewStaffProfile['department'] ?? ''),
                'Company' => (string) ($viewUser['company'] ?? ''),
                'Added on' => app_date((string) $viewUser['created_at']),
            ];

            $viewCards = [];
            if ($viewIsStaff) {
                $viewUserPermKeys = staff_permission_keys((int) $viewUser['id']);
                $viewUserConfigured = $viewUserPermKeys !== [];
                $viewRights = $viewUserConfigured ? array_keys($viewUserPermKeys) : access_usual_keys((string) ($viewUser['access_level'] ?? 'accountant'), $companyId);
                $viewCards[] = ['access', 'lock', 'Access', $viewUserConfigured ? access_job_name($viewRights) : 'Usual', $viewUserConfigured ? 'Set for this person' : 'Follows the access level'];
            }
            if (isset($viewTabs['clients'])) {
                $accessScopeCompanyIds = user_is_super_admin($currentAdmin) ? [] : authorized_company_ids($currentAdmin);
                $accessClientsSql = 'SELECT cp.id, cp.organization_name, cp.client_code, cp.books_company_id, c.name AS serving_company
                    FROM client_profiles cp LEFT JOIN companies c ON c.id = cp.company_id WHERE cp.is_active = 1';
                $accessClientBindings = [];
                if ($accessScopeCompanyIds !== []) {
                    $accessClientsSql .= ' AND cp.company_id IN (' . implode(',', array_fill(0, count($accessScopeCompanyIds), '?')) . ')';
                    $accessClientBindings = $accessScopeCompanyIds;
                } elseif (!user_is_super_admin($currentAdmin)) {
                    $accessClientsSql .= ' AND 0 = 1';
                }
                $accessClientsSql .= ' ORDER BY cp.organization_name ASC, cp.id ASC';
                $accessClientsStmt = db()->prepare($accessClientsSql);
                $accessClientsStmt->execute($accessClientBindings);
                $accessClients = $accessClientsStmt->fetchAll();
                $grantedClientIds = staff_accounting_client_ids((int) $viewUser['id']);
                $accessChosen = count(array_intersect(array_map(static fn (array $row): int => (int) $row['id'], $accessClients), $grantedClientIds));
                $viewCards[] = ['clients', 'accounting', 'Client books', $accessChosen . ' of ' . count($accessClients), $accessChosen > 0 ? 'Clients they can open' : 'No client given yet'];
            }
            if (isset($viewTabs['kyc'])) {
                $viewCards[] = ['kyc', 'badge-check', 'KYC', ucfirst((string) ($viewKycStatus ?: 'pending')), count($viewKycDocuments) === 1 ? '1 document' : count($viewKycDocuments) . ' documents'];
            }
            $viewCards[] = ['activity', 'login', 'Last sign-in', $viewLastLogin !== '' ? app_date($viewLastLogin) : 'Not yet', $viewLastLogin !== '' ? date('g:i A', strtotime($viewLastLogin)) : 'No sign-in recorded'];
            ?>
            <div class="uw-pane" <?= $viewPanel('overview') ?>>
                <div class="uw-cards">
                    <?php foreach ($viewCards as [$cardTab, $cardIcon, $cardName, $cardValue, $cardNote]): ?>
                        <a class="uw-card" href="<?= e($viewTabUrl($cardTab)) ?>" data-person-tab="<?= e($cardTab) ?>">
                            <span class="uw-card-icon"><?= icon($cardIcon) ?></span>
                            <span><small><?= e($cardName) ?></small><strong><?= e($cardValue) ?></strong><em><?= e($cardNote) ?></em></span>
                        </a>
                    <?php endforeach; ?>
                </div>

                <section class="uw-block">
                    <header><h4>Details</h4></header>
                    <dl class="uw-profile-list">
                        <?php foreach ($viewDetails as $detailLabel => $detailValue): ?>
                            <?php if (trim($detailValue) !== ''): ?><div><dt><?= e($detailLabel) ?></dt><dd><?= e($detailValue) ?></dd></div><?php endif; ?>
                        <?php endforeach; ?>
                    </dl>
                </section>

                <?php if ($viewIsStaff): ?>
                    <section class="uw-block">
                        <header><h4>What they can do</h4><a href="<?= e($viewTabUrl('access')) ?>" data-person-tab="access">Change</a></header>
                        <ul class="uw-can">
                            <?php foreach (access_levels_now($viewRights) as [$canName, $canLevel]): ?>
                                <li><span><?= e($canName) ?></span><b class="is-<?= e($canLevel) ?>"><?= e(ACCESS_LEVEL_WORDS[$canLevel] ?? 'Mixed') ?></b></li>
                            <?php endforeach; ?>
                        </ul>
                    </section>
                <?php endif; ?>

                <div class="uw-save">
                    <a class="button" href="<?= e($buildUsersUrl(['edit' => (int) $viewUser['id'], 'view' => null])) ?>"><?= icon('edit') ?>Edit details</a>
                    <?php if (($viewUser['status'] ?? 'active') === 'inactive'): ?>
                        <form method="post">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="approve">
                            <input type="hidden" name="user_id" value="<?= e((int) $viewUser['id']) ?>">
                            <button type="submit" class="button secondary">Approve</button>
                        </form>
                    <?php elseif (!$viewIsSelf): ?>
                        <form method="post" onsubmit="return confirm('Suspend this account? They will not be able to sign in.');">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="suspend">
                            <input type="hidden" name="user_id" value="<?= e((int) $viewUser['id']) ?>">
                            <button type="submit" class="button secondary">Suspend</button>
                        </form>
                    <?php endif; ?>
                    <?php if (($viewUser['role'] ?? 'customer') !== 'admin' && !$viewIsSelf): ?>
                        <form method="post" class="uw-end" onsubmit="return confirm('Delete this user account?');">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="delete">
                            <input type="hidden" name="delete_id" value="<?= e((int) $viewUser['id']) ?>">
                            <button type="submit" class="button danger">Delete</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <?php if ($viewIsStaff): ?>
                <div class="uw-pane" <?= $viewPanel('access') ?>>
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="save_permissions">
                        <input type="hidden" name="user_id" value="<?= e((int) $viewUser['id']) ?>">
                        <?= access_fields($viewUserPermKeys, $viewUserConfigured, (string) ($viewUser['access_level'] ?? 'accountant'), $companyId, $accessStaff((int) $viewUser['id']), []) ?>
                        <div class="uw-save">
                            <button type="submit" class="button">Save access</button>
                            <span class="muted">They have to sign in again after this.</span>
                        </div>
                    </form>
                </div>
            <?php endif; ?>

            <?php if (isset($viewTabs['clients'])): ?>
                <?php $accessServers = count(array_unique(array_column($accessClients, 'serving_company'))); ?>
                <div class="uw-pane" <?= $viewPanel('clients') ?>>
                    <form method="post" data-clients>
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="save_client_accounting_access">
                        <input type="hidden" name="user_id" value="<?= e((int) $viewUser['id']) ?>">
                        <p class="uw-note">Tick the clients whose books this person may open. In those books they enter vouchers and <b>approve them themselves</b>.</p>
                        <?php if ($accessClients === []): ?>
                            <p class="uw-empty">There are no active clients yet.</p>
                        <?php else: ?>
                            <div class="uw-tools">
                                <input type="search" placeholder="Search clients" aria-label="Search clients" data-client-search>
                                <span class="uw-count"><b data-client-count><?= $accessChosen ?></b> of <?= count($accessClients) ?> chosen</span>
                                <button type="button" class="uw-link" data-client-grants="all">Select all</button>
                                <button type="button" class="uw-link" data-client-grants="none">Clear all</button>
                            </div>
                            <div class="uw-clients">
                                <?php foreach ($accessClients as $accessClient): ?>
                                    <?php $accessNote = trim((string) ($accessClient['client_code'] ?? '')) ?: 'No code'; ?>
                                    <label class="uw-client" data-find="<?= e(mb_strtolower($accessClient['organization_name'] . ' ' . $accessNote)) ?>">
                                        <input type="checkbox" name="client_ids[]" value="<?= e((int) $accessClient['id']) ?>" <?= in_array((int) $accessClient['id'], $grantedClientIds, true) ? 'checked' : '' ?>>
                                        <span>
                                            <strong><?= e($accessClient['organization_name']) ?></strong>
                                            <small><?= e($accessNote) ?><?= $accessServers > 1 ? ' · ' . e($accessClient['serving_company'] ?? 'No serving company') : '' ?></small>
                                        </span>
                                        <?php if ((int) ($accessClient['books_company_id'] ?? 0) <= 0): ?><em>No books yet</em><?php endif; ?>
                                    </label>
                                <?php endforeach; ?>
                                <p class="uw-empty" data-client-none hidden>No client found.</p>
                            </div>
                        <?php endif; ?>
                        <div class="uw-save">
                            <button type="submit" class="button">Save client books</button>
                        </div>
                    </form>
                </div>
            <?php endif; ?>

            <?php if (in_array(($viewUser['role'] ?? ''), ['staff', 'admin'], true)): ?>
                <div class="uw-pane" <?= $viewPanel('profile') ?>>
                    <form method="post" enctype="multipart/form-data">
                        <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                        <input type="hidden" name="action" value="save_staff_profile">
                        <input type="hidden" name="user_id" value="<?= e((int) $viewUser['id']) ?>">
                        <section class="uw-block uw-photo">
                            <span class="admin-self-photo"><?= user_face((int) $viewUser['id'], team_member_initials((string) $viewUser['name'])) ?></span>
                            <label>Photo <small>JPG, PNG or WEBP, up to 3 MB</small><input type="file" name="photo" accept=".jpg,.jpeg,.png,.webp"></label>
                        </section>
                        <section class="uw-block">
                            <header><h4>Work</h4></header>
                            <div class="uw-fields">
                                <label>Job title<input type="text" name="job_title" maxlength="150" value="<?= e($viewStaffProfile['job_title'] ?? '') ?>"></label>
                                <label>Department<input type="text" name="department" maxlength="150" value="<?= e($viewStaffProfile['department'] ?? '') ?>"></label>
                                <label>Employment status
                                    <select name="employment_status">
                                        <option value="active" <?= ($viewStaffProfile['employment_status'] ?? 'active') === 'active' ? 'selected' : '' ?>>Active</option>
                                        <option value="inactive" <?= ($viewStaffProfile['employment_status'] ?? '') === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                                    </select>
                                </label>
                                <label>Education<input type="text" name="education" maxlength="255" value="<?= e($viewStaffProfile['education'] ?? '') ?>"></label>
                                <label>Qualifications<input type="text" name="qualifications" maxlength="255" value="<?= e($viewStaffProfile['qualifications'] ?? '') ?>"></label>
                                <label>Areas of expertise<input type="text" name="expertise" maxlength="255" value="<?= e($viewStaffProfile['expertise'] ?? '') ?>"></label>
                            </div>
                        </section>
                        <section class="uw-block">
                            <header><h4>Team page on the website</h4></header>
                            <label class="uw-tick"><input type="checkbox" name="show_on_public_team" value="1" <?= (int) ($viewStaffProfile['show_on_public_team'] ?? 0) === 1 ? 'checked' : '' ?>><span>Show this person on the website's team page</span></label>
                            <div class="uw-fields is-two">
                                <label>Group
                                    <select name="team_category">
                                        <option value="leadership" <?= ($viewStaffProfile['team_category'] ?? '') === 'leadership' ? 'selected' : '' ?>>Leadership</option>
                                        <option value="management" <?= ($viewStaffProfile['team_category'] ?? '') === 'management' ? 'selected' : '' ?>>Management</option>
                                        <option value="professional" <?= ($viewStaffProfile['team_category'] ?? 'professional') === 'professional' ? 'selected' : '' ?>>Professional</option>
                                    </select>
                                </label>
                                <label>Place in the list<input type="number" name="display_order" value="<?= e((int) ($viewStaffProfile['display_order'] ?? 0)) ?>"></label>
                                <label class="is-wide">Short biography<textarea name="bio" rows="3"><?= e($viewStaffProfile['bio'] ?? '') ?></textarea></label>
                            </div>
                        </section>
                        <div class="uw-save">
                            <button type="submit" class="button">Save profile</button>
                        </div>
                    </form>
                </div>

                <div class="uw-pane" <?= $viewPanel('kyc') ?>>
                    <section class="uw-block">
                        <header>
                            <h4>Add a document</h4>
                            <span class="mbw-pill <?= ['verified' => 'tone-green', 'submitted' => 'tone-blue'][$viewKycStatus] ?? 'tone-amber' ?>">KYC <?= e($viewKycStatus ?: 'pending') ?></span>
                        </header>
                        <form method="post" enctype="multipart/form-data" class="uw-upload">
                            <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                            <input type="hidden" name="action" value="upload_kyc_document">
                            <input type="hidden" name="user_id" value="<?= e((int) $viewUser['id']) ?>">
                            <label>Type
                                <select name="document_type" required>
                                    <option value="">Choose</option>
                                    <?php foreach ($kycTypeLabels as $typeKey => $typeLabel): ?>
                                        <option value="<?= e($typeKey) ?>"><?= e($typeLabel) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <label>File, PDF or picture<input type="file" name="kyc_file" accept=".pdf,.jpg,.jpeg,.png" required></label>
                            <button type="submit" class="button"><?= icon('upload') ?>Upload</button>
                        </form>
                    </section>
                    <section class="uw-block">
                        <header><h4>Documents</h4></header>
                        <?php if ($viewKycDocuments === []): ?>
                            <p class="uw-empty">No document uploaded yet.</p>
                        <?php endif; ?>
                        <?php foreach ($viewKycDocuments as $kycDoc): ?>
                            <?php $kycTone = $kycDoc['verification_status'] === 'verified' ? 'tone-green' : ($kycDoc['verification_status'] === 'rejected' ? 'tone-red' : 'tone-amber'); ?>
                            <article class="uw-doc">
                                <span class="uw-card-icon"><?= icon('documents') ?></span>
                                <div>
                                    <strong><?= e($kycTypeLabels[$kycDoc['document_type']] ?? $kycDoc['document_type']) ?></strong>
                                    <span class="mbw-pill <?= $kycTone ?>"><?= e(ucfirst(str_replace('_', ' ', $kycDoc['verification_status']))) ?></span>
                                    <a href="<?= e(url('admin/kyc-document.php?id=' . (int) $kycDoc['id'])) ?>" target="_blank" rel="noopener"><?= e($kycDoc['original_filename'] ?? 'Document') ?></a>
                                    <small><?= e(number_format(((int) $kycDoc['file_size']) / 1024, 0)) ?> KB, uploaded <?= e(app_date_time((string) $kycDoc['uploaded_at'])) ?></small>
                                    <?php if (!empty($kycDoc['verified_by_name'])): ?><small>Checked by <?= e($kycDoc['verified_by_name']) ?><?= !empty($kycDoc['verified_at']) ? ', ' . e(app_date_time((string) $kycDoc['verified_at'])) : '' ?></small><?php endif; ?>
                                    <?php if (!empty($kycDoc['remarks'])): ?><small>Remarks: <?= e($kycDoc['remarks']) ?></small><?php endif; ?>
                                </div>
                                <form method="post">
                                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                                    <input type="hidden" name="action" value="review_kyc_document">
                                    <input type="hidden" name="user_id" value="<?= e((int) $viewUser['id']) ?>">
                                    <input type="hidden" name="document_id" value="<?= e((int) $kycDoc['id']) ?>">
                                    <label>Decision<select name="decision" required>
                                        <option value="verified">Verify</option>
                                        <option value="rejected">Reject</option>
                                        <option value="requires_update">Ask for a new one</option>
                                    </select></label>
                                    <label>Remarks, needed to reject<input type="text" name="remarks"></label>
                                    <button type="submit" class="button secondary">Save decision</button>
                                </form>
                            </article>
                        <?php endforeach; ?>
                    </section>
                </div>
            <?php endif; ?>

            <div class="uw-pane" <?= $viewPanel('activity') ?>>
                <?php if ($viewUserActivity === []): ?>
                    <p class="uw-empty">Nothing recorded for this person yet.</p>
                <?php else: ?>
                    <ol class="uw-log">
                        <?php foreach ($viewUserActivity as $log): ?>
                            <li>
                                <strong><?= e(ucfirst(str_replace(['_', 'kyc'], [' ', 'KYC'], (string) $log['action']))) ?></strong>
                                <?php if (trim((string) ($log['details'] ?? '')) !== ''): ?><span><?= e($log['details']) ?></span><?php endif; ?>
                                <small><?= e(app_date_time((string) $log['created_at'])) ?> by <?= e($log['actor_name'] ?? 'System') ?></small>
                            </li>
                        <?php endforeach; ?>
                    </ol>
                <?php endif; ?>
            </div>
        </div>
    </div>
<?php endif; ?>

<?php if ($viewUser): ?>
<script>
(function () {
  const card = document.querySelector('.uw-person');
  card.addEventListener('click', (event) => {
    const tab = event.target.closest('[data-person-tab]');
    if (!tab) return;
    // Changing tab keeps what was typed on the other ones.
    event.preventDefault();
    card.querySelectorAll('.mbw-tab').forEach((one) => one.classList.toggle('is-active', one.dataset.personTab === tab.dataset.personTab));
    card.querySelectorAll('[data-person-panel]').forEach((panel) => { panel.hidden = panel.dataset.personPanel !== tab.dataset.personTab; });
    card.scrollTop = 0;
    history.replaceState(null, '', tab.href);
  });
  const clients = card.querySelector('[data-clients]');
  if (!clients) return;
  const rows = Array.from(clients.querySelectorAll('.uw-client'));
  const count = () => {
    const shown = clients.querySelector('[data-client-count]');
    if (shown) shown.textContent = rows.filter((row) => row.querySelector('input').checked).length;
  };
  clients.addEventListener('change', count);
  clients.addEventListener('input', (event) => {
    if (!event.target.matches('[data-client-search]')) return;
    const words = event.target.value.trim().toLowerCase();
    rows.forEach((row) => { row.hidden = !row.dataset.find.includes(words); });
    clients.querySelector('[data-client-none]').hidden = rows.some((row) => !row.hidden);
  });
  // Enter in the search box must not save the list.
  clients.addEventListener('keydown', (event) => {
    if (event.key === 'Enter' && event.target.matches('[data-client-search]')) event.preventDefault();
  });
  clients.addEventListener('click', (event) => {
    const all = event.target.closest('[data-client-grants]');
    if (!all) return;
    // Only the clients on screen, so a search can be used to pick a few.
    rows.filter((row) => !row.hidden).forEach((row) => { row.querySelector('input').checked = all.dataset.clientGrants === 'all'; });
    count();
  });
})();
</script>
<?php endif; ?>

<?php if ($editUser): ?>
    <div class="modal-overlay is-open" data-modal="user-edit-modal" role="dialog" aria-modal="true" aria-labelledby="user-edit-title">
        <div class="modal-card">
            <div class="modal-head">
                <h3 id="user-edit-title">Edit <?= e($editUser['name']) ?></h3>
                <a class="button secondary" href="<?= e($buildUsersUrl(['edit' => null])) ?>">Close</a>
            </div>

            <div class="form-card">
                <form method="post" id="user-edit-form">
                    <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                    <input type="hidden" name="action" value="update">
                    <input type="hidden" name="user_id" value="<?= e((int) $editUser['id']) ?>">

                    <div class="users-edit-grid">
                        <label>Name<input type="text" name="name" value="<?= e($editUser['name']) ?>" required></label>
                        <label>Email<input type="email" name="email" value="<?= e($editUser['email']) ?>" required></label>
                        <label>Password (optional)
                            <input type="password" name="password" minlength="8" placeholder="Leave blank to keep current password" data-confirm-source>
                        </label>
                        <label>Confirm password
                            <input type="password" name="password_confirm" minlength="8" placeholder="Repeat the new password" data-confirm-target>
                        </label>
                        <label>Role
                            <select name="role" required>
                                <?php foreach ($assignableRoles as $assignableRole): ?>
                                    <option value="<?= e($assignableRole) ?>" <?= ($editUser['role'] ?? 'customer') === $assignableRole ? 'selected' : '' ?>><?= e(ucfirst($assignableRole)) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                        <label>Status
                            <select name="status" required>
                                <option value="active" <?= ($editUser['status'] ?? 'active') === 'active' ? 'selected' : '' ?>>Active</option>
                                <option value="inactive" <?= ($editUser['status'] ?? '') === 'inactive' ? 'selected' : '' ?>>Inactive</option>
                            </select>
                        </label>
                        <?php if ($hasAccessLevels): ?>
                            <label>Access level
                                <select name="access_level" required>
                                    <?php foreach ($assignableAccessLevels((string) ($editUser['role'] ?? 'staff')) as $levelKey): ?>
                                        <?php $levelLabel = ACCESS_LEVELS[$levelKey] ?? $levelKey; ?>
                                        <option value="<?= e($levelKey) ?>" <?= ($editUser['access_level'] ?? '') === $levelKey ? 'selected' : '' ?>><?= e($levelLabel) ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                        <?php endif; ?>
                        <label>Phone<input type="text" name="phone" value="<?= e($editUser['phone'] ?? '') ?>"></label>
                        <label class="users-full">Company<input type="text" name="company" value="<?= e($editUser['company'] ?? '') ?>"></label>
                    </div>

                    <div class="actions">
                        <button type="submit" id="user-edit-submit">Save changes</button>
                        <a class="button secondary" href="<?= e($buildUsersUrl(['edit' => null])) ?>">Cancel</a>
                    </div>
                </form>
            </div>
        </div>
    </div>
<?php endif; ?>

<div class="modal-overlay" data-modal="user-create-modal" role="dialog" aria-modal="true" aria-labelledby="user-create-title">
    <div class="modal-card">
        <div class="modal-head">
            <h3 id="user-create-title">Create user account</h3>
            <button type="button" class="button secondary" data-modal-close="user-create-modal">Close</button>
        </div>

        <div class="form-card">
            <form method="post" id="user-create-form">
                <input type="hidden" name="csrf_token" value="<?= e(csrf_token()) ?>">
                <input type="hidden" name="action" value="create">

                <div class="users-edit-grid">
                    <label>Name<input type="text" name="name" required></label>
                    <label>Email<input type="email" name="email" required></label>
                    <label>Password<input type="password" name="password" minlength="8" required data-strength data-confirm-source></label>
                    <label>Confirm password<input type="password" name="password_confirm" minlength="8" required data-confirm-target></label>
                    <input type="hidden" name="role" value="staff">
                    <label>Role<input type="text" value="Staff" readonly></label>
                    <label>Status
                        <select name="status" required>
                            <option value="active" selected>Active</option>
                            <option value="inactive">Inactive</option>
                        </select>
                    </label>
                    <?php if ($hasAccessLevels): ?>
                        <label>Access level
                            <select name="access_level" required>
                                <?php foreach ($assignableAccessLevels('staff') as $levelKey): ?>
                                    <?php $levelLabel = ACCESS_LEVELS[$levelKey] ?? $levelKey; ?>
                                    <option value="<?= e($levelKey) ?>" <?= $levelKey === 'accountant' ? 'selected' : '' ?>><?= e($levelLabel) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </label>
                    <?php endif; ?>
                    <label>Phone<input type="text" name="phone"></label>
                    <input type="hidden" name="company_id" value="<?= e($companyId) ?>">
                    <label class="users-full">Company portal<input type="text" value="<?= e($company['name'] ?? 'Current company') ?><?= !empty($company['code']) ? ' (' . e($company['code']) . ')' : '' ?>" readonly></label>
                </div>

                <details class="acc-new" open>
                    <summary>What this person may do</summary>
                    <?= access_fields([], false, 'accountant', $companyId, $accessStaff(0), $assignableAccessLevels('staff')) ?>
                </details>

                <div class="actions">
                    <button type="submit" id="user-create-submit">Create user</button>
                    <button type="button" class="button secondary" data-modal-close="user-create-modal">Cancel</button>
                </div>
            </form>
        </div>
    </div>
</div>

</div>
<!-- USERS WORKFLOW REDESIGN END -->

<?php include __DIR__ . '/../../views/partials/admin_footer.php'; ?>
