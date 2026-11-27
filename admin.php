<?php
session_start();

if (!isset($_SESSION['user_id'])) {
    header('Location: index.php');
    exit;
}

mysqli_report(MYSQLI_REPORT_OFF);
$connection = @new mysqli('localhost', 'root', '', 'pilldispenser');
if ($connection->connect_errno) {
    http_response_code(500);
    exit('Could not connect to the database.');
}
$connection->set_charset('utf8mb4');
$currentUserId = (int) $_SESSION['user_id'];
$roleStatement = $connection->prepare('SELECT user, role FROM tbluser WHERE id = ?');
if (!$roleStatement) {
    http_response_code(500);
    exit('Could not verify the account role. Ensure the role column has been added.');
}
$roleStatement->bind_param('i', $currentUserId);
if (!$roleStatement->execute()) {
    http_response_code(500);
    exit('Could not verify the account role.');
}
$currentAccount = $roleStatement->get_result()->fetch_assoc();
if (!$currentAccount || $currentAccount['role'] !== 'admin') {
    $_SESSION['role'] = 'user';
    header('Location: pilldispenser.php');
    exit;
}
$_SESSION['role'] = 'admin';
$_SESSION['user'] = $currentAccount['user'];

if (!isset($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken = $_SESSION['csrf_token'];
$notice = '';
$error = '';

function finishAdminRequest(string $message, bool $isError = false): void
{
    $_SESSION['admin_notice'] = $message;
    $_SESSION['admin_notice_error'] = $isError;
    header('Location: admin.php');
    exit;
}

if (isset($_SESSION['admin_notice'])) {
    $notice = (string) $_SESSION['admin_notice'];
    $isNoticeError = !empty($_SESSION['admin_notice_error']);
    unset($_SESSION['admin_notice'], $_SESSION['admin_notice_error']);
    if ($isNoticeError) {
        $error = $notice;
        $notice = '';
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $requestToken = $_POST['csrf_token'] ?? '';
    if (!is_string($requestToken) || !hash_equals($csrfToken, $requestToken)) {
        finishAdminRequest('Request verification failed. Refresh the page and try again.', true);
    }

    $action = $_POST['action'] ?? '';
    $accountId = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
    $username = trim((string) ($_POST['username'] ?? ''));
    $role = $_POST['role'] ?? '';
    $password = (string) ($_POST['password'] ?? '');
    $allowedRoles = ['user', 'admin'];

    if (in_array($action, ['create', 'update'], true)) {
        if ($username === '' || strlen($username) > 100 || !in_array($role, $allowedRoles, true)) {
            finishAdminRequest('Enter a username (up to 100 characters) and choose a valid role.', true);
        }
        if (($action === 'create' && strlen($password) < 8) ||
            ($action === 'update' && $password !== '' && strlen($password) < 8)) {
            finishAdminRequest('Passwords must contain at least 8 characters.', true);
        }

        $duplicateStatement = $connection->prepare(
            'SELECT id FROM tbluser WHERE user = ? AND id <> ? LIMIT 1'
        );
        if (!$duplicateStatement) {
            finishAdminRequest('Could not check for duplicate usernames.', true);
        }
        $duplicateId = $action === 'create' ? 0 : (int) $accountId;
        $duplicateStatement->bind_param('si', $username, $duplicateId);
        if (!$duplicateStatement->execute()) {
            finishAdminRequest('Could not check for duplicate usernames.', true);
        }
        if ($duplicateStatement->get_result()->num_rows > 0) {
            finishAdminRequest('That username is already in use.', true);
        }

        if ($action === 'create') {
            $passwordHash = password_hash($password, PASSWORD_DEFAULT);
            $statement = $connection->prepare(
                'INSERT INTO tbluser (user, password, role) VALUES (?, ?, ?)'
            );
            if (!$statement) {
                finishAdminRequest('Could not prepare the new account.', true);
            }
            $statement->bind_param('sss', $username, $passwordHash, $role);
        } else {
            if (!$accountId || $accountId < 1) {
                finishAdminRequest('Choose a valid account to update.', true);
            }
            if ($accountId === $currentUserId && $role !== 'admin') {
                finishAdminRequest('You cannot remove your own admin role.', true);
            }

            $existingStatement = $connection->prepare('SELECT role FROM tbluser WHERE id = ?');
            if (!$existingStatement) {
                finishAdminRequest('Could not check the account being updated.', true);
            }
            $existingStatement->bind_param('i', $accountId);
            if (!$existingStatement->execute()) {
                finishAdminRequest('Could not check the account being updated.', true);
            }
            $existingAccount = $existingStatement->get_result()->fetch_assoc();
            if (!$existingAccount) {
                finishAdminRequest('The selected account no longer exists.', true);
            }
            if ($existingAccount['role'] === 'admin' && $role !== 'admin') {
                $adminCount = $connection->query("SELECT COUNT(*) AS total FROM tbluser WHERE role = 'admin'");
                if (!$adminCount || (int) $adminCount->fetch_assoc()['total'] <= 1) {
                    finishAdminRequest('The last administrator cannot be demoted.', true);
                }
            }

            if ($password !== '') {
                $passwordHash = password_hash($password, PASSWORD_DEFAULT);
                $statement = $connection->prepare(
                    'UPDATE tbluser SET user = ?, password = ?, role = ? WHERE id = ?'
                );
                if (!$statement) {
                    finishAdminRequest('Could not prepare the account update.', true);
                }
                $statement->bind_param('sssi', $username, $passwordHash, $role, $accountId);
            } else {
                $statement = $connection->prepare(
                    'UPDATE tbluser SET user = ?, role = ? WHERE id = ?'
                );
                if (!$statement) {
                    finishAdminRequest('Could not prepare the account update.', true);
                }
                $statement->bind_param('ssi', $username, $role, $accountId);
            }
        }

        if (!$statement->execute()) {
            finishAdminRequest($action === 'create' ? 'Could not create the account.' : 'Could not update the account.', true);
        }
        if ($action === 'update' && $accountId === $currentUserId) {
            $_SESSION['user'] = $username;
        }
        finishAdminRequest($action === 'create' ? 'Account created.' : 'Account updated.');
    }

    if ($action === 'delete') {
        if (!$accountId || $accountId < 1 || $accountId === $currentUserId) {
            finishAdminRequest('You cannot delete your own account.', true);
        }
        $targetStatement = $connection->prepare('SELECT role FROM tbluser WHERE id = ?');
        if (!$targetStatement) {
            finishAdminRequest('Could not check the account being deleted.', true);
        }
        $targetStatement->bind_param('i', $accountId);
        if (!$targetStatement->execute()) {
            finishAdminRequest('Could not check the account being deleted.', true);
        }
        $target = $targetStatement->get_result()->fetch_assoc();
        if (!$target) {
            finishAdminRequest('The selected account no longer exists.', true);
        }
        if ($target['role'] === 'admin') {
            $adminCount = $connection->query("SELECT COUNT(*) AS total FROM tbluser WHERE role = 'admin'");
            if (!$adminCount || (int) $adminCount->fetch_assoc()['total'] <= 1) {
                finishAdminRequest('The last administrator cannot be deleted.', true);
            }
        }
        if (!$connection->begin_transaction()) {
            finishAdminRequest('Could not begin deleting the account.', true);
        }

        foreach (['presets', 'dispense_history'] as $table) {
            $statement = $connection->prepare("DELETE FROM {$table} WHERE user_id = ?");
            if (!$statement) {
                $connection->rollback();
                finishAdminRequest('Could not prepare account data cleanup.', true);
            }
            $statement->bind_param('i', $accountId);
            if (!$statement->execute()) {
                $connection->rollback();
                finishAdminRequest('Could not remove the account data.', true);
            }
        }

        $chamberTable = $connection->query("SHOW TABLES LIKE 'chamber_contents'");
        if (!$chamberTable) {
            $connection->rollback();
            finishAdminRequest('Could not check chamber data storage.', true);
        }
        if ($chamberTable->num_rows > 0) {
            $statement = $connection->prepare('DELETE FROM chamber_contents WHERE user_id = ?');
            if (!$statement) {
                $connection->rollback();
                finishAdminRequest('Could not prepare chamber data cleanup.', true);
            }
            $statement->bind_param('i', $accountId);
            if (!$statement->execute()) {
                $connection->rollback();
                finishAdminRequest('Could not remove chamber data.', true);
            }
        }

        $statement = $connection->prepare('DELETE FROM tbluser WHERE id = ?');
        if (!$statement) {
            $connection->rollback();
            finishAdminRequest('Could not prepare account deletion.', true);
        }
        $statement->bind_param('i', $accountId);
        if (!$statement->execute() || $statement->affected_rows !== 1 || !$connection->commit()) {
            $connection->rollback();
            finishAdminRequest('Could not delete the account.', true);
        }
        finishAdminRequest('Account and its dispenser data deleted.');
    }

    finishAdminRequest('Unknown account action.', true);
}

$statsResult = $connection->query(
    "SELECT COUNT(*) AS total_users,
            COALESCE(SUM(role = 'admin'), 0) AS total_admins,
            COALESCE(SUM(role = 'user'), 0) AS total_regular_users
     FROM tbluser"
);
$presetResult = $connection->query('SELECT COUNT(*) AS total FROM presets');
$historyResult = $connection->query('SELECT COUNT(*) AS total FROM dispense_history');
$usersResult = $connection->query('SELECT id, user, role FROM tbluser ORDER BY id ASC');
if (!$statsResult || !$presetResult || !$historyResult || !$usersResult) {
    http_response_code(500);
    exit('Could not load admin statistics or accounts. Check that the presets and dispense_history tables exist.');
}
$stats = $statsResult->fetch_assoc();
$totalPresets = (int) $presetResult->fetch_assoc()['total'];
$totalHistory = (int) $historyResult->fetch_assoc()['total'];
$accounts = $usersResult->fetch_all(MYSQLI_ASSOC);

function escapeHtml(string $value): string
{
    return htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pill Dispenser - Admin Panel</title>
    <style>
        * { box-sizing: border-box; }
        body { margin: 0; padding: 24px; background: #f3f6fa; color: #243447; font-family: Arial, sans-serif; }
        main { max-width: 1100px; margin: auto; }
        header { display: flex; justify-content: space-between; align-items: center; gap: 16px; margin-bottom: 24px; }
        h1, h2 { margin-top: 0; }
        .button { display: inline-block; border: 0; border-radius: 6px; padding: 10px 14px; background: #2878c7; color: #fff; font-weight: 700; text-decoration: none; cursor: pointer; }
        .button:hover { background: #1d609f; }
        .button.danger { background: #d94b4b; }
        .button.secondary { background: #64748b; }
        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 14px; margin-bottom: 22px; }
        .card, section { background: #fff; border: 1px solid #e1e7ef; border-radius: 10px; padding: 18px; box-shadow: 0 2px 8px #162b450c; }
        .stat-label { color: #64748b; font-size: .9rem; }
        .stat-value { display: block; margin-top: 8px; font-size: 1.8rem; font-weight: 700; }
        section { margin-bottom: 20px; overflow-x: auto; }
        .notice { margin-bottom: 16px; padding: 12px; border-radius: 6px; background: #e8f7ed; color: #176b35; }
        .error { background: #fdecec; color: #a52c2c; }
        form.create-form, .edit-form { display: flex; flex-wrap: wrap; align-items: end; gap: 10px; }
        label { display: grid; gap: 5px; color: #526174; font-size: .85rem; }
        input, select { min-height: 38px; padding: 8px 10px; border: 1px solid #cbd5e1; border-radius: 5px; font: inherit; }
        table { width: 100%; border-collapse: collapse; min-width: 740px; }
        th, td { padding: 12px 10px; border-bottom: 1px solid #e5eaf0; text-align: left; vertical-align: middle; }
        th { color: #536274; font-size: .85rem; }
        .delete-form { margin-top: 8px; }
        .role-badge { display: inline-block; padding: 4px 8px; border-radius: 20px; background: #e8eef5; font-size: .8rem; }
        @media (max-width: 600px) {
            body { padding: 14px; }
            header { align-items: flex-start; }
            header h1 { font-size: 1.35rem; }
            .edit-form label { width: 100%; }
            .edit-form input, .edit-form select { width: 100%; }
        }
    </style>
</head>
<body>
<main>
    <header>
        <div>
            <h1>Admin Panel</h1>
            <div>Signed in as <?php echo escapeHtml($currentAccount['user']); ?></div>
        </div>
        <a class="button secondary" href="index.php?logout=1">Sign Out</a>
    </header>

    <?php if ($notice !== ''): ?><div class="notice"><?php echo escapeHtml($notice); ?></div><?php endif; ?>
    <?php if ($error !== ''): ?><div class="notice error"><?php echo escapeHtml($error); ?></div><?php endif; ?>

    <div class="stats">
        <div class="card"><span class="stat-label">Total Accounts</span><strong class="stat-value"><?php echo (int) $stats['total_users']; ?></strong></div>
        <div class="card"><span class="stat-label">Administrators</span><strong class="stat-value"><?php echo (int) $stats['total_admins']; ?></strong></div>
        <div class="card"><span class="stat-label">Regular Users</span><strong class="stat-value"><?php echo (int) $stats['total_regular_users']; ?></strong></div>
        <div class="card"><span class="stat-label">Saved Presets</span><strong class="stat-value"><?php echo $totalPresets; ?></strong></div>
        <div class="card"><span class="stat-label">History Records</span><strong class="stat-value"><?php echo $totalHistory; ?></strong></div>
    </div>

    <section>
        <h2>Create Account</h2>
        <form class="create-form" method="post">
            <input type="hidden" name="csrf_token" value="<?php echo escapeHtml($csrfToken); ?>">
            <input type="hidden" name="action" value="create">
            <label>Username<input name="username" maxlength="100" required></label>
            <label>Temporary password<input name="password" type="password" minlength="8" required autocomplete="new-password"></label>
            <label>Role<select name="role"><option value="user">User</option><option value="admin">Admin</option></select></label>
            <button class="button" type="submit">Create Account</button>
        </form>
    </section>

    <section>
        <h2>Manage Accounts</h2>
        <table>
            <thead><tr><th>ID</th><th>Username</th><th>Role</th><th>Update account</th><th>Delete</th></tr></thead>
            <tbody>
            <?php foreach ($accounts as $account): ?>
                <tr>
                    <td><?php echo (int) $account['id']; ?></td>
                    <td><?php echo escapeHtml($account['user']); ?></td>
                    <td><span class="role-badge"><?php echo escapeHtml(ucfirst($account['role'])); ?></span></td>
                    <td>
                        <form class="edit-form" method="post">
                            <input type="hidden" name="csrf_token" value="<?php echo escapeHtml($csrfToken); ?>">
                            <input type="hidden" name="action" value="update">
                            <input type="hidden" name="id" value="<?php echo (int) $account['id']; ?>">
                            <label>Username<input name="username" maxlength="100" required value="<?php echo escapeHtml($account['user']); ?>"></label>
                            <label>New password<input name="password" type="password" minlength="8" autocomplete="new-password" placeholder="Leave blank to keep"></label>
                            <label>Role<select name="role">
                                <option value="user" <?php echo $account['role'] === 'user' ? 'selected' : ''; ?>>User</option>
                                <option value="admin" <?php echo $account['role'] === 'admin' ? 'selected' : ''; ?>>Admin</option>
                            </select></label>
                            <button class="button" type="submit">Save</button>
                        </form>
                    </td>
                    <td>
                        <?php if ((int) $account['id'] !== $currentUserId): ?>
                            <form class="delete-form" method="post" onsubmit="return confirm('Delete this account and its presets and history?');">
                                <input type="hidden" name="csrf_token" value="<?php echo escapeHtml($csrfToken); ?>">
                                <input type="hidden" name="action" value="delete">
                                <input type="hidden" name="id" value="<?php echo (int) $account['id']; ?>">
                                <button class="button danger" type="submit">Delete</button>
                            </form>
                        <?php else: ?>
                            <span>Current account</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </section>
</main>
</body>
</html>
