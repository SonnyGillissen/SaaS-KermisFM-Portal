<?php
declare(strict_types=1);
defined('KFP_APP') || exit;
require_once __DIR__ . '/api.php';
require_once __DIR__ . '/branding.php';

$error = '';
$newLogo = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && input('action') !== 'logout') {
    try {
        $action = input('action');
        if ($page === 'settings' && $action === 'save_branding') {
            $source = input('logo_source');
            $logoUrl = input('logo_url');
            $brandTitle = input('brand_title');
            $titleLength = preg_match_all('/./us', $brandTitle);
            if ($brandTitle === '' || $titleLength === false || $titleLength > 100) throw new RuntimeException('Enter a header title of up to 100 characters.');
            if (!in_array($source, ['default', 'url', 'upload'], true)) throw new RuntimeException('Select a valid header logo source.');
            if ($logoUrl !== '' || $source === 'url') validate_logo_url($logoUrl);
            $previousLogo = setting($portal, 'logo_upload');
            $upload = $previousLogo;
            if (isset($_FILES['logo_file']) && ($_FILES['logo_file']['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
                $newLogo = store_logo_upload($_FILES['logo_file']);
                $upload = $newLogo;
            }
            if ($source === 'upload' && ($upload === '' || !is_file(__DIR__ . '/' . $upload))) throw new RuntimeException('Upload a logo image first.');
            $portal->beginTransaction();
            save_setting($portal, 'logo_source', $source);
            save_setting($portal, 'logo_url', $logoUrl);
            save_setting($portal, 'logo_upload', $upload);
            save_setting($portal, 'brand_title', $brandTitle);
            save_setting($portal, 'hide_brand_title', !empty($_POST['hide_brand_title']) ? '1' : '0');
            save_setting($portal, 'hide_portal_label', !empty($_POST['hide_portal_label']) ? '1' : '0');
            $portal->commit();
            if ($newLogo !== '') remove_logo_upload($previousLogo);
            $newLogo = '';
        } elseif ($page === 'settings' && $action === 'save_settings') {
            $old = json_decode(setting($portal, 'broadcast_db'), true) ?: [];
            $config = ['host' => input('host'), 'port' => input('port'), 'name' => input('name'), 'user' => input('db_user'), 'password' => (string)($_POST['db_password'] ?? '')];
            if ($config['password'] === '' && empty($_POST['clear_db_password'])) $config['password'] = $old['password'] ?? '';
            db($config);
            $url = input('api_url');
            $path = input('message_path');
            $titlePath = input('title_path');
            $idPath = input('id_path');
            $method = input('api_method');
            api_validate_push($method, $path, $titlePath, $idPath);
            if ($url !== '') {
                api_https_url($url);
            }
            $auth = api_auth_settings($portal);
            foreach (['api_auth_type', 'api_key_header', 'oauth_token_url', 'oauth_client_id', 'oauth_scope', 'oauth_method'] as $name) {
                $auth[$name] = input($name);
            }
            foreach (['api_token', 'api_key', 'oauth_client_secret'] as $name) {
                $value = is_string($_POST[$name] ?? null) ? $_POST[$name] : '';
                if (!empty($_POST['clear_' . $name])) $auth[$name] = '';
                elseif ($value !== '') $auth[$name] = $value;
            }
            api_validate_auth($auth);
            $portal->beginTransaction();
            save_setting($portal, 'broadcast_db', json_encode($config, JSON_THROW_ON_ERROR));
            save_setting($portal, 'api_url', $url);
            save_setting($portal, 'message_path', $path);
            save_setting($portal, 'title_path', $titlePath);
            save_setting($portal, 'id_path', $idPath);
            save_setting($portal, 'api_method', $method);
            foreach ($auth as $name => $value) save_setting($portal, $name, $value);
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
        if ($newLogo !== '') remove_logo_upload($newLogo);
        error_log(get_class($e) . ': ' . $e->getMessage());
        $error = $e instanceof RuntimeException && !($e instanceof PDOException) ? $e->getMessage() : 'Unable to save. Check the values and ensure the record is not in use.';
    }
}
if ($error) echo '<p class="error">' . h($error) . '</p>';
if ($page === 'settings') {
    $logoSource = setting($portal, 'logo_source') ?: 'default';
    echo '<h1>Settings</h1><h2>Header logo</h2><form method="post" enctype="multipart/form-data">' . csrf_field() . '<input type="hidden" name="action" value="save_branding"><label>Logo source <select name="logo_source">';
    foreach (['default' => 'Default portal icon', 'url' => 'Image URL', 'upload' => 'Uploaded image'] as $value => $label) {
        echo '<option value="' . h($value) . '"' . ($logoSource === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select></label><label>Image URL (HTTPS) <input type="url" name="logo_url" maxlength="2000" value="' . h(setting($portal, 'logo_url')) . '"></label><label>Upload image <input type="file" name="logo_file" accept="image/png,image/jpeg,image/gif,image/webp"></label><p>Choose an image URL or upload a PNG, JPEG, GIF or WebP up to 2 MB and 4096 by 4096 pixels. Leave the file empty to keep your saved upload. Select the default portal icon to reset the header. Remote images are loaded by visitors directly from the image host.</p>';
    $savedLogo = setting($portal, 'logo_upload');
    if ($savedLogo !== '') echo '<p>Saved upload: <img class="header-logo" src="' . h($savedLogo) . '" alt="Saved header logo"></p>';
    $brandTitle = setting($portal, 'brand_title');
    echo '<label>Header title <input name="brand_title" maxlength="100" required value="' . h($brandTitle !== '' ? $brandTitle : 'Kermis FM') . '"></label><label class="inline"><input type="checkbox" name="hide_brand_title" value="1"' . (setting($portal, 'hide_brand_title') === '1' ? ' checked' : '') . '> Hide title beside the logo</label><label class="inline"><input type="checkbox" name="hide_portal_label" value="1"' . (setting($portal, 'hide_portal_label') === '1' ? ' checked' : '') . '> Hide PORTAL label</label><p>The title also appears in the browser tab, even when hidden beside the logo.</p>';
    echo '<button>Save header logo</button></form>';
    $config = json_decode(setting($portal, 'broadcast_db'), true) ?: [];
    echo '<h2>Integration settings</h2><p>Credentials are stored in the portal database. Leave passwords blank to keep existing values.</p><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="save_settings"><h2>Broadcast database</h2>';
    foreach (['host' => 'Host', 'port' => 'Port', 'name' => 'Database', 'db_user' => 'Username'] as $name => $label) {
        $value = $name === 'db_user' ? ($config['user'] ?? '') : ($config[$name] ?? ($name === 'port' ? '3306' : ''));
        echo '<label>' . h($label) . ' <input name="' . h($name) . '" value="' . h($value) . '" required></label>';
    }
    echo '<label>Password <input type="password" name="db_password" autocomplete="new-password"></label>';
    echo '<label class="inline"><input type="checkbox" name="clear_db_password" value="1"> Use an empty database password</label>';
    echo '<h2>Push API</h2><label>HTTPS endpoint <input type="url" name="api_url" value="' . h(setting($portal, 'api_url')) . '"></label>';
    echo '<label>HTTP method <select name="api_method">';
    $method = setting($portal, 'api_method') ?: 'POST';
    foreach (API_PUSH_METHODS as $value) {
        echo '<option value="' . h($value) . '"' . ($method === $value ? ' selected' : '') . '>' . h($value) . '</option>';
    }
    echo '</select></label><label>Title JSON field path <input name="title_path" maxlength="200" required value="' . h(setting($portal, 'title_path') ?: 'title') . '"></label>';
    echo '<label>Message JSON field path <input name="message_path" maxlength="200" required value="' . h(setting($portal, 'message_path') ?: 'message') . '"></label>';
    echo '<label>ID JSON field path <input name="id_path" maxlength="200" required value="' . h(setting($portal, 'id_path') ?: 'id') . '"></label><p>Title, message and optional deeplink ID are sent in the JSON body using these paths. The selected topic is sent as the topic query parameter: Algemeen as general, or Wekdienst as wekdienst.</p>';
    $auth = api_auth_settings($portal);
    echo '<label>Authentication <select name="api_auth_type" id="api-auth-type">';
    foreach (['none' => 'None', 'api_key' => 'API key', 'oauth' => 'OAuth 2.0 (client credentials)', 'bearer' => 'Static authorization (Bearer)'] as $value => $label) {
        echo '<option value="' . h($value) . '"' . ($auth['api_auth_type'] === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select></label><p>Leave secret fields blank to keep saved values. Clear a secret only when it is no longer needed.</p>';
    echo '<fieldset data-auth-mode="api_key"><legend>API key</legend><label>Header name <input name="api_key_header" value="' . h($auth['api_key_header']) . '" maxlength="100"></label><label>API key value <input type="password" name="api_key" autocomplete="new-password"></label><label class="inline"><input type="checkbox" name="clear_api_key" value="1"> Clear saved API key</label><p>The key value is sent exactly as entered, without a prefix.</p></fieldset>';
    echo '<fieldset data-auth-mode="oauth"><legend>OAuth client credentials</legend><label>Token endpoint (HTTPS) <input type="url" name="oauth_token_url" value="' . h($auth['oauth_token_url']) . '"></label><label>Client ID <input name="oauth_client_id" value="' . h($auth['oauth_client_id']) . '"></label><label>Client secret <input type="password" name="oauth_client_secret" autocomplete="new-password"></label><label class="inline"><input type="checkbox" name="clear_oauth_client_secret" value="1"> Clear saved client secret</label><label>Scope <input name="oauth_scope" value="' . h($auth['oauth_scope']) . '"></label><label>Credential placement <select name="oauth_method">';
    foreach (['body' => 'Form body: client_id, client_secret and scope (default)', 'basic' => 'Basic header: client ID and secret; scope in form body'] as $value => $label) {
        echo '<option value="' . h($value) . '"' . ($auth['oauth_method'] === $value ? ' selected' : '') . '>' . h($label) . '</option>';
    }
    echo '</select></label></fieldset><fieldset data-auth-mode="bearer"><legend>Static bearer</legend><label>Authorization credential (optional) <input type="password" name="api_token" autocomplete="new-password"></label><label class="inline"><input type="checkbox" name="clear_api_token" value="1"> Clear authorization credential</label></fieldset><button>Save settings</button></form>';
} elseif ($page === 'roles') {
    $roles = $portal->query('SELECT * FROM kfp_roles ORDER BY name')->fetchAll();
    $edit = null;
    foreach ($roles as $role) if ((int)$role['id'] === (int)($_GET['edit'] ?? 0) && !(int)$role['is_admin']) $edit = $role;
    echo '<h1>Roles</h1><table data-list><thead><tr><th>Name</th><th>Actions</th></tr></thead><tbody>';
    foreach ($roles as $role) {
        echo '<tr><td>' . h($role['name']) . '</td><td>';
        if (!(int)$role['is_admin']) echo '<div class="row-actions"><a class="icon-button" href="?page=roles&amp;edit=' . (int)$role['id'] . '" aria-label="Edit role ' . h($role['name']) . '" title="Edit role">' . icon('edit') . '</a><form class="inline" method="post">' . csrf_field() . '<input type="hidden" name="action" value="delete_role"><input type="hidden" name="id" value="' . (int)$role['id'] . '"><button class="danger icon-button" aria-label="Delete role ' . h($role['name']) . '" title="Delete role">' . icon('delete') . '</button></form></div>';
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
        echo '<tr><td>' . h($account['username']) . '</td><td>' . h($account['role_name']) . '</td><td><div class="row-actions"><a class="icon-button" href="?page=users&amp;edit=' . (int)$account['id'] . '" aria-label="Edit user ' . h($account['username']) . '" title="Edit user">' . icon('edit') . '</a>';
        if ((int)$account['id'] !== (int)$user['id']) echo '<form class="inline" method="post">' . csrf_field() . '<input type="hidden" name="action" value="delete_user"><input type="hidden" name="id" value="' . (int)$account['id'] . '"><button class="danger icon-button" aria-label="Delete user ' . h($account['username']) . '" title="Delete user">' . icon('delete') . '</button></form>';
        echo '</div></td></tr>';
    }
    echo '</tbody></table><h2>' . ($edit ? 'Edit' : 'Add') . ' user</h2><form method="post" data-record-form>' . csrf_field() . '<input type="hidden" name="action" value="save_user"><input type="hidden" name="id" value="' . (int)($edit['id'] ?? 0) . '"><label>Username <input name="username" maxlength="100" required value="' . h($edit['username'] ?? '') . '"></label><label>Password ' . ($edit ? '(leave blank to keep)' : '') . ' <input type="password" name="password" minlength="12" autocomplete="new-password"' . ($edit ? '' : ' required') . '></label><label>Role <select name="role_id">';
    foreach ($roles as $role) echo '<option value="' . (int)$role['id'] . '"' . ((int)$role['id'] === (int)($edit['role_id'] ?? 0) ? ' selected' : '') . '>' . h($role['name']) . '</option>';
    echo '</select></label><button>Save user</button></form>';
}
