<?php
declare(strict_types=1);
require __DIR__ . '/bootstrap.php';

if (is_file(__DIR__ . '/config.php')) {
    redirect();
}
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    check_csrf();
    $lock = fopen(__DIR__ . '/.install.lock', 'c');
    if (!$lock || !flock($lock, LOCK_EX)) {
        http_response_code(500);
        exit('Cannot lock installer.');
    }
    try {
        if (is_file(__DIR__ . '/config.php')) {
            redirect();
        }
        $config = ['host' => input('host'), 'port' => input('port'), 'name' => input('name'), 'user' => input('user'), 'password' => (string)($_POST['db_password'] ?? '')];
        $username = input('username');
        $password = (string)($_POST['password'] ?? '');
        if ($username === '' || strlen($username) > 100 || strlen($password) < 12 || $password !== ($_POST['password_confirm'] ?? null)) {
            throw new RuntimeException('Enter a username and matching password of at least 12 characters.');
        }
        $pdo = db($config);
        $pdo->exec('CREATE TABLE IF NOT EXISTS kfp_roles (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, name VARCHAR(100) NOT NULL UNIQUE, is_admin TINYINT NOT NULL DEFAULT 0, permissions TEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('CREATE TABLE IF NOT EXISTS kfp_users (id INT NOT NULL AUTO_INCREMENT PRIMARY KEY, username VARCHAR(100) NOT NULL UNIQUE, password_hash VARCHAR(255) NOT NULL, role_id INT NOT NULL, FOREIGN KEY (role_id) REFERENCES kfp_roles(id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('CREATE TABLE IF NOT EXISTS kfp_settings (name VARCHAR(100) NOT NULL PRIMARY KEY, value TEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        $pdo->exec('CREATE TABLE IF NOT EXISTS kfp_login_attempts (address_hash CHAR(64) NOT NULL, attempted_at DATETIME NOT NULL, INDEX (address_hash, attempted_at)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
        if ((int)$pdo->query('SELECT COUNT(*) FROM kfp_users')->fetchColumn() !== 0 || (int)$pdo->query('SELECT COUNT(*) FROM kfp_roles')->fetchColumn() !== 0) {
            throw new RuntimeException('The portal tables are not empty. Use a fresh portal database or restore its config.php.');
        }
        $pdo->beginTransaction();
        $stmt = $pdo->prepare('INSERT INTO kfp_roles (name, is_admin, permissions) VALUES (?, 1, ?)');
        $stmt->execute(['Administrator', '[]']);
        $stmt = $pdo->prepare('INSERT INTO kfp_users (username, password_hash, role_id) VALUES (?, ?, ?)');
        $stmt->execute([$username, password_hash($password, PASSWORD_DEFAULT), $pdo->lastInsertId()]);
        $file = fopen(__DIR__ . '/config.php', 'x');
        if (!$file) {
            throw new RuntimeException('Cannot write config.php. Make the application directory writable during installation.');
        }
        if (!chmod(__DIR__ . '/config.php', 0600)) {
            fclose($file);
            throw new RuntimeException('Cannot restrict access to config.php. Check filesystem permissions.');
        }
        $contents = "<?php\nreturn " . var_export($config, true) . ";\n";
        if (fwrite($file, $contents) !== strlen($contents) || !fclose($file)) {
            throw new RuntimeException('Cannot write portal configuration.');
        }
        $pdo->commit();
        flash('Installation complete. Please sign in.');
        redirect();
    } catch (Throwable $e) {
        if (isset($pdo) && $pdo->inTransaction()) {
            $pdo->rollBack();
            if (isset($file)) {
                @unlink(__DIR__ . '/config.php');
            }
        }
        $error = $e instanceof RuntimeException && !($e instanceof PDOException) ? $e->getMessage() : 'Installation failed. Check database details, permissions, and server logs.';
        error_log((string)$e);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}
layout_start('Install');
echo '</header><main><h1>Install portal</h1><p>Use a separate, empty MySQL database for portal configuration.</p>';
if ($error) echo '<p class="error">' . h($error) . '</p>';
echo '<form method="post">' . csrf_field() . '
<label>Database host <input name="host" value="localhost" required></label>
<label>Port <input name="port" type="number" min="1" max="65535" value="3306" required></label>
<label>Database name <input name="name" required></label>
<label>Database user <input name="user" required></label>
<label>Database password <input name="db_password" type="password"></label>
<label>Administrator username <input name="username" maxlength="100" required></label>
<label>Administrator password <input name="password" type="password" minlength="12" required></label>
<label>Confirm password <input name="password_confirm" type="password" minlength="12" required></label>
<button>Install</button></form>';
layout_end();
