<?php

declare(strict_types=1);

namespace PdfValidator;

final class AccessGuard
{
    private const SESSION_KEY = 'tr_access_granted';

    public function requireAuthenticated(string $root): void
    {
        $this->ensureSession();

        if (($_SESSION[self::SESSION_KEY] ?? false) === true) {
            return;
        }

        $target = (string) ($_SERVER['REQUEST_URI'] ?? $this->baseUrl('index.php'));
        header('Location: ' . $this->baseUrl('login.php') . '?next=' . rawurlencode($target));
        exit;
    }

    public function attemptLogin(string $root, string $passkey): bool
    {
        $this->ensureSession();
        $expected = $this->readPasskey($root);

        if ($expected === '' || !hash_equals($expected, $passkey)) {
            return false;
        }

        session_regenerate_id(true);
        $_SESSION[self::SESSION_KEY] = true;

        return true;
    }

    public function logout(): void
    {
        $this->ensureSession();
        $_SESSION = [];

        if (ini_get('session.use_cookies')) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                time() - 42000,
                $params['path'],
                $params['domain'],
                (bool) $params['secure'],
                (bool) $params['httponly']
            );
        }

        session_destroy();
    }

    public function safeNextUrl(string $fallback = 'index.php'): string
    {
        $next = (string) ($_GET['next'] ?? $_POST['next'] ?? '');

        if ($next === '' || preg_match('~^(?:[a-z][a-z0-9+.-]*:)?//~i', $next) === 1 || str_starts_with($next, '\\')) {
            return $this->baseUrl($fallback);
        }

        return $next;
    }

    public function baseUrl(string $page): string
    {
        $scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
        $base = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');

        return ($base === '' ? '' : $base) . '/' . ltrim($page, '/');
    }

    private function ensureSession(): void
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            session_start();
        }
    }

    private function readPasskey(string $root): string
    {
        $path = $root . '/storage/passkey.md';
        if (!is_file($path)) {
            return '';
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES) ?: [];
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (preg_match('/^PASSKEY\s*[:=]\s*(.+)$/i', $line, $match) === 1) {
                return trim($match[1]);
            }

            return $line;
        }

        return '';
    }
}
