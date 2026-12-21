<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';
define('KFP_APP', true);
if (!is_file(__DIR__ . '/config.php')) {
    header('Location: install.php');
    exit;
}
try {
    $portal = db(require __DIR__ . '/config.php');
} catch (Throwable $e) {
    error_log((string)$e);
    http_response_code(500);
    exit('Portal database unavailable.');
}
$page = is_string($_GET['page'] ?? null) ? $_GET['page'] : 'home';
$user = null;
if (!empty($_SESSION['user_id'])) {
    $stmt = $portal->prepare('SELECT u.id, u.username, u.password_hash, u.role_id, r.is_admin, r.permissions FROM kfp_users u JOIN kfp_roles r ON r.id = u.role_id WHERE u.id = ?');
    $stmt->execute([$_SESSION['user_id']]);
    $user = $stmt->fetch() ?: null;
    if (!$user || !hash_equals(hash('sha256', $user['password_hash']), (string)($_SESSION['auth_hash'] ?? ''))) {
        $_SESSION = [];
        session_regenerate_id(true);
        $user = null;
    } else {
        unset($user['password_hash']);
    }
}
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $action = input('action');
    if ($action === 'login' && !$user) {
        $address = hash('sha256', (string)($_SERVER['REMOTE_ADDR'] ?? 'unknown'));
        $portal->exec('DELETE FROM kfp_login_attempts WHERE attempted_at < DATE_SUB(NOW(), INTERVAL 1 DAY)');
        $stmt = $portal->prepare('SELECT COUNT(*) FROM kfp_login_attempts WHERE address_hash = ? AND attempted_at >= DATE_SUB(NOW(), INTERVAL 15 MINUTE)');
        $stmt->execute([$address]);
        if ((int)$stmt->fetchColumn() >= 10) {
            flash('Too many sign-in attempts. Try again later.');
            redirect();
        }
        $stmt = $portal->prepare('INSERT INTO kfp_login_attempts (address_hash, attempted_at) VALUES (?, NOW())');
        $stmt->execute([$address]);
        $stmt = $portal->prepare('SELECT id, password_hash FROM kfp_users WHERE username = ?');
        $stmt->execute([input('username')]);
        $account = $stmt->fetch();
        if ($account && password_verify((string)($_POST['password'] ?? ''), $account['password_hash'])) {
            $stmt = $portal->prepare('DELETE FROM kfp_login_attempts WHERE address_hash = ?');
            $stmt->execute([$address]);
            session_regenerate_id(true);
            $_SESSION['user_id'] = $account['id'];
            $_SESSION['auth_hash'] = hash('sha256', $account['password_hash']);
            $_SESSION['csrf'] = bin2hex(random_bytes(32));
            redirect();
        }
        flash('Invalid username or password.');
        redirect();
    }
    if ($action === 'logout' && $user) {
        $_SESSION = [];
        session_destroy();
        redirect();
    }
}
if ($page === 'messages' && (($_SERVER['REQUEST_METHOD'] === 'GET' && ($_GET['form_only'] ?? '') === '1') || ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_SERVER['HTTP_ACCEPT'] ?? '') === 'application/json'))) {
    if (!$user) {
        http_response_code(401);
        exit('<p class="error">Your session has expired. Sign in again.</p>');
    }
    require __DIR__ . '/modules.php';
    exit;
}
layout_start('Portal');
if ($user) {
    echo '<button type="button" class="menu-toggle" aria-expanded="false" aria-controls="main-navigation" hidden>' . icon('menu') . ' Menu</button><nav id="main-navigation" aria-label="Main navigation"><a href="index.php">' . icon('home') . ' Home</a>';
    foreach (['streams' => 'Streams', 'channels' => 'Channels', 'days' => 'Days', 'messages' => 'Messages', 'parking' => 'Parking'] as $name => $label) {
        if (allowed($user, $name . '.view')) echo '<a href="?page=' . h($name) . '">' . icon($name) . ' ' . h($label) . '</a>';
    }
    if (allowed($user, 'push.send')) echo '<a href="?page=push">' . icon('push') . ' Push</a>';
    if ((int)$user['is_admin'] === 1) echo '<a href="?page=settings">' . icon('settings') . ' Settings</a><a href="?page=users">' . icon('users') . ' Users</a><a href="?page=roles">' . icon('roles') . ' Roles</a>';
    echo '</nav><form class="logout" method="post">' . csrf_field() . '<input type="hidden" name="action" value="logout"><button>Sign out (' . h($user['username']) . ')</button></form>';
}
echo '</header><main>';
if (!empty($_SESSION['flash'])) {
    echo '<p class="notice">' . h($_SESSION['flash']) . '</p>';
    unset($_SESSION['flash']);
}
if (!$user) {
    echo '<h1>Sign in</h1><form method="post">' . csrf_field() . '<input type="hidden" name="action" value="login"><label>Username <input name="username" autocomplete="username" required></label><label>Password <input type="password" name="password" autocomplete="current-password" required></label><button>Sign in</button></form>';
} elseif (in_array($page, ['settings', 'users', 'roles'], true)) {
    if ((int)$user['is_admin'] !== 1) {
        http_response_code(403);
        echo '<h1>Permission denied</h1>';
    } else {
        require __DIR__ . '/admin.php';
    }
} elseif (in_array($page, ['streams', 'channels', 'days', 'messages', 'parking', 'push'], true)) {
    require __DIR__ . '/modules.php';
} else {
    echo '<div class="welcome"><span class="welcome-icon">' . icon('microphone') . '</span><p class="eyebrow">YOUR BROADCAST, IN HARMONY</p><h1>Welcome to your portal</h1><p>Everything you need to keep Kermis FM on air, all in one place. Choose an action from the navigation to get started.</p></div>';
}
layout_end();
