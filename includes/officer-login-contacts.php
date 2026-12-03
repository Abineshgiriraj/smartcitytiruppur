<?php
declare(strict_types=1);

/**
 * Contact-only edit. No role, scope, password or officer-link changes.
 * Caller must already have an authenticated session, users.manage and CSRF.
 */
function edit_officer_login_contacts(PDO $pdo, array $actor, array $post): void
{
    if (!in_array($actor['role'] ?? '', ['Admin', 'Super Admin'], true)) {
        throw new RuntimeException('Only an authorized administrator may edit officer contacts.');
    }
    $id = (int)($post['user_id'] ?? 0);
    $name = trim((string)($post['full_name'] ?? ''));
    $mobile = trim((string)($post['mobile_no'] ?? ''));
    $email = strtolower(trim((string)($post['email'] ?? '')));
    if ($id <= 0 || $name === '' || mb_strlen($name) > 150 ||
        !preg_match('/^[6-9][0-9]{9}$/D', $mobile) ||
        ($email !== '' && (strlen($email) > 250 || !filter_var($email, FILTER_VALIDATE_EMAIL)))) {
        throw new RuntimeException('Enter a valid name, ten-digit mobile number and optional email.');
    }
    $actorStmt = $pdo->prepare('SELECT password_hash, role, is_active FROM users WHERE id = ?');
    $actorStmt->execute([(int)$actor['id']]);
    $admin = $actorStmt->fetch(PDO::FETCH_ASSOC);
    if (!$admin || !(int)$admin['is_active'] || $admin['role'] !== $actor['role'] ||
        !password_verify((string)($post['admin_password'] ?? ''), (string)$admin['password_hash'])) {
        throw new RuntimeException('Administrator password verification failed.');
    }
    $pdo->beginTransaction();
    try {
        $q = $pdo->prepare('SELECT id, full_name, mobile_no, email, role FROM users WHERE id = ? FOR UPDATE');
        $q->execute([$id]);
        $user = $q->fetch(PDO::FETCH_ASSOC);
        if (!$user || !in_array($user['role'], ['Field Officer', 'Officer'], true)) {
            throw new RuntimeException('This contact editor is restricted to officer login accounts.');
        }
        $q = $pdo->prepare('SELECT id, officer_name, mobile_no, email FROM officers WHERE user_id = ? FOR UPDATE');
        $q->execute([$id]);
        $profiles = $q->fetchAll(PDO::FETCH_ASSOC);
        if (count($profiles) > 1) {
            throw new RuntimeException('Multiple linked officer profiles require administrator review.');
        }
        $officer = $profiles[0] ?? null;
        $newEmail = $email === '' ? null : $email;
        $changes = [];
        if ($name !== $user['full_name']) $changes['full_name'] = $name;
        if ($mobile !== (string)$user['mobile_no']) $changes['mobile_no'] = $mobile;
        if ($email !== (string)$user['email']) $changes['email'] = $newEmail;
        if (!$changes) {
            $pdo->commit();
            return;
        }
        if (array_key_exists('email', $changes) && $newEmail === null && !user_email_nullable($pdo)) {
            throw new RuntimeException('This database requires an email address.');
        }
        $loginChanged = array_key_exists('mobile_no', $changes) || array_key_exists('email', $changes);
        if ($loginChanged && ($post['verified_contact'] ?? '') !== '1') {
            throw new RuntimeException('Confirm that the changed login contact belongs to the officer.');
        }
        if (array_key_exists('mobile_no', $changes)) {
            $q = $pdo->prepare('SELECT id FROM users WHERE mobile_no = ? AND id <> ? LIMIT 1 FOR UPDATE');
            $q->execute([$mobile, $id]);
            if ($q->fetchColumn()) throw new RuntimeException('This mobile number is already used by another login account.');
            $q = $pdo->prepare('SELECT id FROM officers WHERE mobile_no = ? AND id <> ? AND is_active = 1 LIMIT 1 FOR UPDATE');
            $q->execute([$mobile, (int)($officer['id'] ?? 0)]);
            if ($q->fetchColumn()) throw new RuntimeException('This mobile number belongs to another active officer.');
        }
        if (array_key_exists('email', $changes) && $newEmail !== null) {
            $q = $pdo->prepare('SELECT id FROM users WHERE email = ? AND id <> ? LIMIT 1 FOR UPDATE');
            $q->execute([$newEmail, $id]);
            if ($q->fetchColumn()) throw new RuntimeException('This email is already used by another login account.');
        }
        $sets = []; $params = []; $officerSets = [];
        $columns = ['full_name' => 'officer_name', 'mobile_no' => 'mobile_no', 'email' => 'email'];
        foreach ($changes as $field => $value) {
            $sets[] = $field . ' = ?';
            $officerSets[] = $columns[$field] . ' = ?';
            $params[] = $value;
        }
        $pdo->prepare('UPDATE users SET ' . implode(', ', $sets) . ', updated_at = NOW() WHERE id = ?')
            ->execute(array_merge($params, [$id]));
        if ($officer) {
            $pdo->prepare('UPDATE officers SET ' . implode(', ', $officerSets) . ', updated_at = NOW() WHERE id = ? AND user_id = ?')
                ->execute(array_merge($params, [(int)$officer['id'], $id]));
        }
        if ($loginChanged) {
            $pdo->prepare("UPDATE otp_requests SET expires_at = NOW(), verified_at = NOW() WHERE purpose = 'login' AND mobile_no IN (?, ?) AND verified_at IS NULL")
                ->execute([(string)$user['mobile_no'], $mobile]);
        }
        // Audit is part of the transaction; do not silently ignore insert failure.
        $pdo->prepare('INSERT INTO audit_logs (user_id, action, entity_type, entity_id, details_json, ip_address, user_agent) VALUES (?, ?, ?, ?, ?, ?, ?)')
            ->execute([(int)$actor['id'], $loginChanged ? 'officer_login_contact_changed' : 'officer_login_name_changed', 'user', $id,
                json_encode(['fields' => array_keys($changes), 'officer_id' => $officer ? (int)$officer['id'] : null, 'contact_manually_verified' => $loginChanged], JSON_THROW_ON_ERROR),
                $_SERVER['REMOTE_ADDR'] ?? null, substr($_SERVER['HTTP_USER_AGENT'] ?? '', 0, 500)]);
        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) $pdo->rollBack();
        throw $e;
    }
}
