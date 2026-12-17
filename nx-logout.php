<?php
/**
 * Nextify CMS - Secure Logout
 *
 * Compatible with Nextify authentication,
 * Remember Me and plugin lifecycle hooks.
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Prevent caching of the logout response.
header('Cache-Control: no-store, no-cache, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');
header('Referrer-Policy: no-referrer');

// Detect HTTPS.
$is_https = (
    (!empty($_SERVER['HTTPS']) &&
        strtolower((string) $_SERVER['HTTPS']) !== 'off') ||
    (isset($_SERVER['SERVER_PORT']) &&
        (int) $_SERVER['SERVER_PORT'] === 443)
);

// Clear persistent authentication cookie.
setcookie('remember_me', '', [
    'expires'  => time() - 3600,
    'path'     => '/',
    'secure'   => $is_https,
    'httponly' => true,
    'samesite' => 'Lax',
]);

unset($_COOKIE['remember_me']);

// Clear all session data.
$_SESSION = [];

// Remove the PHP session cookie.
if (ini_get('session.use_cookies')) {
    $params = session_get_cookie_params();

    setcookie(session_name(), '', [
        'expires'  => time() - 3600,
        'path'     => $params['path'],
        'domain'   => $params['domain'],
        'secure'   => $params['secure'],
        'httponly' => $params['httponly'],
        'samesite' => $params['samesite'] ?? 'Lax',
    ]);
}

// Destroy the server-side session.
if (session_status() === PHP_SESSION_ACTIVE) {
    session_destroy();
}

// Redirect to the login page.
header('Location: nx-login.php', true, 303);
exit;