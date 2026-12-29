<?php

declare(strict_types=1);

use PdfValidator\AccessGuard;

$root = dirname(__DIR__);
$autoload = $root . '/vendor/autoload.php';

if (is_file($autoload)) {
    require $autoload;
} else {
    spl_autoload_register(static function (string $class): void {
        $prefix = 'PdfValidator\\';
        if (!str_starts_with($class, $prefix)) {
            return;
        }

        $path = dirname(__DIR__) . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
        if (is_file($path)) {
            require $path;
        }
    });
}

$guard = new AccessGuard();
$error = null;
$next = $guard->safeNextUrl();

if (($_GET['action'] ?? '') === 'logout') {
    $guard->logout();
    header('Location: ' . $guard->baseUrl('login.php'));
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $passkey = (string) ($_POST['passkey'] ?? '');
    if ($guard->attemptLogin($root, $passkey)) {
        header('Location: ' . $guard->safeNextUrl());
        exit;
    }

    $error = 'Invalid passkey.';
}

function loginE(mixed $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

?><!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Login - TR Validator</title>
    <link rel="icon" href="<?= loginE($guard->baseUrl('assets/favicon.png')) ?>">
    <link rel="stylesheet" href="<?= loginE($guard->baseUrl('assets/styles.css')) ?>?v=<?= loginE((string) filemtime($root . '/public/assets/styles.css')) ?>">
</head>
<body>
    <main class="login-shell">
        <section class="panel login-panel">
            <header class="login-header">
                <img src="<?= loginE($guard->baseUrl('assets/logo-engineering.png')) ?>" alt="College logo">
                <div>
                    <strong>TR Validator</strong>
                    <span>Secure access for COE Office</span>
                </div>
            </header>

            <h1>Enter Passkey</h1>

            <?php if ($error !== null): ?>
                <section class="notice error"><?= loginE($error) ?></section>
            <?php endif; ?>

            <form method="post" class="login-form">
                <input type="hidden" name="next" value="<?= loginE($next) ?>">
                <label>
                    PASSKEY
                    <input type="password" name="passkey" autocomplete="current-password" placeholder="Enter passkey" autofocus required>
                </label>
                <button type="submit">Continue</button>
            </form>
        </section>
    </main>
</body>
</html>
