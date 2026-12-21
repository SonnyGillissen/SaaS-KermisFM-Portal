<?php
declare(strict_types=1);
defined('KFP_APP') || exit;

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && input('action') !== 'logout') {
    try {
        $action = input('action');
        if ($page === 'settings' && $action === 'save_settings') {
            $old = json_decode(setting($portal, 'broadcast_db'), true) ?: [];
            $config = ['host' => input('host'), 'port' => input('port'), 'name' => input('name'), 'user' => input('db_user'), 'password' => (string)($_POST['db_password'] ?? '')];
            if ($config['password'] === '' && empty($_POST['clear_db_password'])) $config['password'] = $old['password'] ?? '';
            db($config);
            $url = input('api_url');
            $path = input('message_path');
            if ($url !== '') {
                $parts = parse_url($url);
                if (!$parts || strtolower($parts['scheme'] ?? '') !== 'https' || empty($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
                    throw new RuntimeException('The push endpoint must be an HTTPS URL without embedded credentials or a fragment.');
                }
                if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)*$/D', $path) || strlen($path) > 200) {
                    throw new RuntimeException('Enter a JSON message field path such as notification.message.');
                }
            }
            $token = (string)($_POST['api_token'] ?? '');
            if ($token === '' && empty($_POST['clear_api_token'])) $token = setting($portal, 'api_token');
            if (strpbrk($token, "\r\n") !== false) throw new RuntimeException('Invalid API token.');
            $portal->beginTransaction();
            save_setting($portal, 'broadcast_db', json_encode($config, JSON_THROW_ON_ERROR));
            save_setting($portal, 'api_url', $url);
            save_setting($portal, 'message_path', $path);
            save_setting($portal, 'api_token', $token);
            $portal->commit();
        } elseif ($page === 'roles' && $action === 'save_role') {
            $id = (int)input('id');
            $name = input('name');
            if ($name === '' || strlen($name) > 100) throw new RuntimeException('Enter a role name of up to 100 characters.');
            $permissions = $_POST['permissions'] ?? [];
            if (!is_array($permissions) || array_diff($permissions, array_keys(PERMISSIONS))) throw new RuntimeException('Invalid permissions.');
            if ($id) {
                $stmt = $portal->prepare('UPDATE kfp_roles SET name = ?, permissions = ? WHERE id = ? AND is_admin = 0');
                $stmt->execute([$name, json_encode(array_values(array_unique($permissions))), $id]);
            } else {
                $stmt = $portal->prepare('INSERT INTO kfp_roles (name, permissions) VALUES (?, ?)');
                $stmt->execute([$name, json_encode(array_values(array_unique($permissions)))]);
            }
        } elseif ($page === 'roles' && $action === 'delete_role') {
            $stmt = $portal->prepare('DELETE FROM kfp_roles WHERE id = ? AND is_admin = 0');
            $stmt->execute([(int)input('id')]);
        } elseif ($page === 'users' && in_array($action, ['save_user', 'delete_user'], true)) {
            $id = (int)input('id');
            $portal->beginTransaction();
            $accounts = $portal->query('SELECT u.id, r.is_admin FROM kfp_users u JOIN kfp_roles r ON r.id = u.role_id FOR UPDATE')->fetchAll();
            $admins = count(array_filter($accounts, fn($account) => (int)$account['is_admin'] === 1));
            $target = null;
            foreach ($accounts as $account) if ((int)$account['id'] === $id) $target = $account;
            if ($id && !$target) throw new RuntimeException('User not found.');
            if ($action === 'delete_user') {
                if (!$id || $id === (int)$user['id']) throw new RuntimeException('You cannot delete your own account.');
                if ((int)$target['is_admin'] === 1 && $admins <= 1) throw new RuntimeException('At least one administrator is required.');
                $stmt = $portal->prepare('DELETE FROM kfp_users WHERE id = ?');
                $stmt->execute([$id]);
            } else {
                $name = input('username');
                $password = (string)($_POST['password'] ?? '');
                $role = (int)input('role_id');
                $stmt = $portal->prepare('SELECT is_admin FROM kfp_roles WHERE id = ?');
                $stmt->execute([$role]);
                $newAdmin = $stmt->fetchColumn();
                if ($name === '' || strlen($name) > 100 || $newAdmin === false || (!$id && strlen($password) < 12) || ($password !== '' && strlen($password) < 12)) {
                    throw new RuntimeException('Enter a username, valid role, and password of at least 12 characters for new users.');
                }
                if ($target && (int)$target['is_admin'] === 1 && !(int)$newAdmin && $admins <= 1) throw new RuntimeException('At least one administrator is required.');
                if ($id) {
                    $stmt = $portal->prepare('UPDATE kfp_users SET username = ?, role_id = ? WHERE id = ?');
                    $stmt->execute([$name, $role, $id]);
                    if ($password !== '') {
                        $stmt = $portal->prepare('UPDATE kfp_users SET password_hash = ? WHERE id = ?');
                        $stmt->execute([password_hash($password, PASSWORD_DEFAULT), $id]);
                    }
                } else {
                    $stmt = $portal->prepare('INSERT INTO kfp_users (username, password_hash, role_id) VALUES (?, ?, ?)');
                    $stmt->execute([$name, password_hash($password, PASSWORD_DEFAULT), $role]);
                }
            }
            $portal->commit();
        } else {
            throw new RuntimeException('Invalid action.');
        }
        flash('Changes saved.');
        redirect($page);
    } catch (Throwable $e) {
        if ($portal->inTransaction()) $portal->rollBack();
        error_log((string)$e);
        $error = $e instanceof RuntimeException && !($e instanceof PDOException) ? $e->getMessage() : 'Unable to save. Check the values and ensure the record is not in use.';
    }
}
if ($error) echo '<p class="error">' . h($error) . '</p>';
if ($page === 'settings') {
    $config = json_decode(setting($portal, 'broadcast_db'), true) ?: [];
    echo '<h1>Integration settings</h1><p>Credentials are stored in the portal database. Leave passwords blank to keep existing values.</p><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="save_settings"><h2>Broadcast database</h2>';
    foreach (['host' => 'Host', 'port' => 'Port', 'name' => 'Database', 'db_user' => 'Username'] as $name => $label) {
        $value = $name === 'db_user' ? ($config['user'] ?? '') : ($config[$name] ?? ($name === 'port' ? '3306' : ''));
        echo '<label>' . h($label) . ' <input name="' . h($name) . '" value="' . h($value) . '" required></label>';
    }
    echo '<label>Password <input type="password" name="db_password" autocomplete="new-password"></label>';
    echo '<label class="inline"><input type="checkbox" name="clear_db_password" value="1"> Use an empty database password</label>';
    echo '<h2>Push API</h2><label>HTTPS endpoint <input type="url" name="api_url" value="' . h(setting($portal, 'api_url')) . '"></label>';
    echo '<label>Message JSON field path <input name="message_path" value="' . h(setting($portal, 'message_path') ?: 'message') . '"></label>';
    echo '<label>Authorization credential (optional) <input type="password" name="api_token" autocomplete="new-password"></label>';
    echo '<label class="inline"><input type="checkbox" name="clear_api_token" value="1"> Clear authorization credential</label><button>Save settings</button></form>';
} elseif ($page === 'roles') {
    $roles = $portal->query('SELECT * FROM kfp_roles ORDER BY name')->fetchAll();
    $edit = null;
    foreach ($roles as $role) if ((int)$role['id'] === (int)($_GET['edit'] ?? 0) && !(int)$role['is_admin']) $edit = $role;
    echo '<h1>Roles</h1><table data-list><thead><tr><th>Name</th><th>Actions</th></tr></thead><tbody>';
    foreach ($roles as $role) {
        echo '<tr><td>' . h($role['name']) . '</td><td>';
        if (!(int)$role['is_admin']) echo '<a href="?page=roles&amp;edit=' . (int)$role['id'] . '">Edit</a> <form class="inline" method="post">' . csrf_field() . '<input type="hidden" name="action" value="delete_role"><input type="hidden" name="id" value="' . (int)$role['id'] . '"><button>Delete</button></form>';
        else echo 'All permissions';
        echo '</td></tr>';
    }
    $selected = $edit ? (json_decode($edit['permissions'], true) ?: []) : [];
    echo '</tbody></table><h2>' . ($edit ? 'Edit' : 'Add') . ' role</h2><form method="post" data-record-form>' . csrf_field() . '<input type="hidden" name="action" value="save_role"><input type="hidden" name="id" value="' . (int)($edit['id'] ?? 0) . '"><label>Name <input name="name" maxlength="100" required value="' . h($edit['name'] ?? '') . '"></label><fieldset><legend>Permissions</legend>';
    foreach (PERMISSIONS as $key => $label) echo '<label class="inline"><input type="checkbox" name="permissions[]" value="' . h($key) . '"' . (in_array($key, $selected, true) ? ' checked' : '') . '> ' . h($label) . '</label>';
    echo '</fieldset><button>Save role</button></form>';
} else {
    $roles = $portal->query('SELECT id, name FROM kfp_roles ORDER BY name')->fetchAll();
    $users = $portal->query('SELECT u.id, u.username, u.role_id, r.name AS role_name FROM kfp_users u JOIN kfp_roles r ON r.id = u.role_id ORDER BY u.username')->fetchAll();
    $edit = null;
    foreach ($users as $account) if ((int)$account['id'] === (int)($_GET['edit'] ?? 0)) $edit = $account;
    echo '<h1>Users</h1><table data-list><thead><tr><th>Username</th><th>Role</th><th>Actions</th></tr></thead><tbody>';
    foreach ($users as $account) {
        echo '<tr><td>' . h($account['username']) . '</td><td>' . h($account['role_name']) . '</td><td><a href="?page=users&amp;edit=' . (int)$account['id'] . '">Edit</a> ';
        if ((int)$account['id'] !== (int)$user['id']) echo '<form class="inline" method="post">' . csrf_field() . '<input type="hidden" name="action" value="delete_user"><input type="hidden" name="id" value="' . (int)$account['id'] . '"><button>Delete</button></form>';
        echo '</td></tr>';
    }
    echo '</tbody></table><h2>' . ($edit ? 'Edit' : 'Add') . ' user</h2><form method="post" data-record-form>' . csrf_field() . '<input type="hidden" name="action" value="save_user"><input type="hidden" name="id" value="' . (int)($edit['id'] ?? 0) . '"><label>Username <input name="username" maxlength="100" required value="' . h($edit['username'] ?? '') . '"></label><label>Password ' . ($edit ? '(leave blank to keep)' : '') . ' <input type="password" name="password" minlength="12" autocomplete="new-password"' . ($edit ? '' : ' required') . '></label><label>Role <select name="role_id">';
    foreach ($roles as $role) echo '<option value="' . (int)$role['id'] . '"' . ((int)$role['id'] === (int)($edit['role_id'] ?? 0) ? ' selected' : '') . '>' . h($role['name']) . '</option>';
    echo '</select></label><button>Save user</button></form>';
}
