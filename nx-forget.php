<?php
/**
 * Secure & Hardened Nextify Combined Password Forget/Reset Page (nx-forget.php)
 */
if (!defined('NX_ABSPATH')) {
    define('NX_ABSPATH', __DIR__ . '/');
}

require_once NX_ABSPATH . 'nx-config.php';
require_once NX_ABSPATH . 'nx-includes/db.php';
require_once NX_ABSPATH . 'nx-includes/nx-mail.php';

$is_https = (
    (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') ||
    (isset($_SERVER['SERVER_PORT']) && (int) $_SERVER['SERVER_PORT'] === 443)
);

if (session_status() === PHP_SESSION_NONE) {
    ini_set('session.use_strict_mode', '1');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => $is_https,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

header('Cache-Control: no-store, private');
header('Referrer-Policy: no-referrer');

foreach ([
    NX_ABSPATH . 'nx-includes.php',
    NX_ABSPATH . 'nx-includes/plugin.php',
    NX_ABSPATH . 'nx-includes/functions.php',
    NX_ABSPATH . 'nx-includes/options.php',
] as $inc_file) {
    if (file_exists($inc_file)) {
        require_once $inc_file;
    }
}

// Load the native Nextify icon registry.
if (!function_exists('nx_icon')) {
    $nx_icon_file = (defined('NX_INCLUDES_PATH') ? rtrim(NX_INCLUDES_PATH, '/\\') . '/' : NX_ABSPATH . 'nx-includes/') . 'core/nx-icons.php';
    if (is_file($nx_icon_file)) require_once $nx_icon_file;
}

// Load translations on standalone recovery screens.
foreach ([NX_ABSPATH . 'nx-includes/nx-language.php', NX_ABSPATH . 'nx-includes/core/nx-language.php'] as $language_file) {
    if (function_exists('nx_e') || function_exists('nx_language')) break;
    if (is_file($language_file)) require_once $language_file;
}
function nx_forget_label(string $text): void {
    if (function_exists('nx_e')) {
        nx_e($text);
        return;
    }
    if (function_exists('nx_language')) {
        $translated = nx_language($text);
        if (is_string($translated) && $translated !== '') $text = $translated;
    }
    echo htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

if (empty($_SESSION['nx_forget_csrf'])) {
    $_SESSION['nx_forget_csrf'] = bin2hex(random_bytes(32));
}
$csrf_token = (string) $_SESSION['nx_forget_csrf'];

function nx_forget_verify_csrf(?string $submitted): bool {
    if (empty($_SESSION['nx_forget_csrf']) || !is_string($submitted) || $submitted === '') {
        return false;
    }
    return hash_equals((string) $_SESSION['nx_forget_csrf'], $submitted);
}

function nx_forget_safe_prefix($nxdb, $table_prefix): string {
    $raw = (is_object($nxdb) && !empty($nxdb->table_prefix))
        ? (string) $nxdb->table_prefix
        : (string) ($table_prefix ?? 'nx_');
    $clean = preg_replace('/[^a-zA-Z0-9_]/', '', $raw);
    return $clean !== '' ? $clean : 'nx_';
}

function nx_forget_resolve_base_url(bool $is_https): string {
    $url = nx_mail_site_url();
    $parts = parse_url($url);
    if (!filter_var($url, FILTER_VALIDATE_URL) || !is_array($parts) || !in_array(strtolower($parts['scheme'] ?? ''), ['http','https'], true) || empty($parts['host']) || isset($parts['user'], $parts['pass']) || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
        return '';
    }
    return rtrim($url, '/');
}

function nx_forget_hash_token(string $raw_token): string {
    return hash('sha256', $raw_token);
}

function nx_forget_delete_reset_meta(mysqli $conn, string $prefix, int $user_id): void {
    $del_stmt = $conn->prepare(
        "DELETE FROM `{$prefix}usermeta` WHERE user_id = ? AND meta_key IN ('password_reset_token', 'password_reset_expires')"
    );
    if (!$del_stmt) throw new RuntimeException('Reset cleanup failed');
    if ($del_stmt) {
        $del_stmt->bind_param('i', $user_id);
        if (!$del_stmt->execute()) throw new RuntimeException('Reset cleanup failed');
        $del_stmt->close();
    }
}

function nx_forget_upsert_usermeta(mysqli $conn, string $prefix, int $user_id, string $meta_key, string $meta_value): bool {
    $chk = $conn->prepare("SELECT id FROM `{$prefix}usermeta` WHERE user_id = ? AND meta_key = ? LIMIT 1");
    if (!$chk) {
        return false;
    }
    $chk->bind_param('is', $user_id, $meta_key);
    $chk->execute();
    $chk->store_result();
    $exists = $chk->num_rows > 0;
    $chk->close();

    if ($exists) {
        $upd = $conn->prepare("UPDATE `{$prefix}usermeta` SET meta_value = ? WHERE user_id = ? AND meta_key = ?");
        if (!$upd) {
            return false;
        }
        $upd->bind_param('ssi', $meta_value, $user_id, $meta_key);
        $ok = (bool) $upd->execute();
        $upd->close();
        return $ok;
    }

    $ins = $conn->prepare("INSERT INTO `{$prefix}usermeta` (user_id, meta_key, meta_value) VALUES (?, ?, ?)");
    if (!$ins) {
        return false;
    }
    $ins->bind_param('iss', $user_id, $meta_key, $meta_value);
    $ok = (bool) $ins->execute();
    $ins->close();
    return $ok;
}

global $nxdb, $table_prefix;
$error = '';
$success_html = '';
$raw_token = (is_string($_GET['token'] ?? null) ? trim($_GET['token']) : '');
$show_reset_form = false;
$user_id = 0;

$conn = (is_object($nxdb) && method_exists($nxdb, 'get_conn')) ? $nxdb->get_conn() : null;
$prefix = nx_forget_safe_prefix($nxdb, $table_prefix);
$now = time();

$_SESSION['nx_forget_attempts'] = (int) ($_SESSION['nx_forget_attempts'] ?? 0);
$_SESSION['nx_forget_lock_until'] = (int) ($_SESSION['nx_forget_lock_until'] ?? 0);

if (!$conn instanceof mysqli) {
    $error = 'Database connection unavailable.';
} else {
    // ============ STAGE 1: VERIFY RESET TOKEN ============
    if ($raw_token !== '' && $_SESSION['nx_forget_lock_until'] > $now) {
        $error = 'Too many requests. Please try again later.';
    } elseif ($raw_token !== '') {
        if (!preg_match('/^[a-fA-F0-9]{40,128}$/', $raw_token)) {
            $error = 'Invalid or malformed reset token.';
        } else {
            $token_hash = nx_forget_hash_token($raw_token);
            $stmt = $conn->prepare(
                "SELECT user_id FROM `{$prefix}usermeta` WHERE meta_key = 'password_reset_token' AND meta_value = ? LIMIT 1"
            );
            if ($stmt) {
                $stmt->bind_param('s', $token_hash);
                $stmt->execute();
                $stmt->bind_result($found_uid);
                $has_row = $stmt->fetch();
                $stmt->close();

                if ($has_row && (int) $found_uid > 0) {
                    $user_id = (int) $found_uid;
                    $stmt_exp = $conn->prepare(
                        "SELECT meta_value FROM `{$prefix}usermeta` WHERE user_id = ? AND meta_key = 'password_reset_expires' LIMIT 1"
                    );
                    if ($stmt_exp) {
                        $stmt_exp->bind_param('i', $user_id);
                        $stmt_exp->execute();
                        $stmt_exp->bind_result($expiry_val);
                        $has_exp = $stmt_exp->fetch();
                        $stmt_exp->close();

                        $expiry_ts = ($has_exp && is_string($expiry_val) && $expiry_val !== '') ? strtotime($expiry_val) : false;
                        if ($expiry_ts !== false && $expiry_ts >= $now) {
                            $show_reset_form = true;
                        } else {
                            nx_forget_delete_reset_meta($conn, $prefix, $user_id);
                            $error = 'This reset link has expired. Please request a new one.';
                        }
                    } else {
                        $error = 'Unable to verify token expiration.';
                    }
                } else {
                    $_SESSION['nx_forget_attempts']++;
                    if ($_SESSION['nx_forget_attempts'] >= 8) {
                        $_SESSION['nx_forget_lock_until'] = $now + 120;
                    }
                    $error = 'Invalid or already used reset token.';
                }
            } else {
                $error = 'Database error while verifying reset token.';
            }
        }
    }

    // ============ STAGE 2: HANDLE PASSWORD RESET POST ============
    if ($show_reset_form && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['nx_reset_submit'])) {
        $posted_csrf = (is_string($_POST['nx_forget_csrf'] ?? null) ? $_POST['nx_forget_csrf'] : '');
        $password = (is_string($_POST['password'] ?? null) ? $_POST['password'] : '');
        $password_confirm = (is_string($_POST['password_confirm'] ?? null) ? $_POST['password_confirm'] : '');

        if (!nx_forget_verify_csrf($posted_csrf)) {
            $error = 'Security token mismatch. Please refresh and try again.';
        } elseif ($password === '' || $password_confirm === '') {
            $error = 'Please fill in both password fields.';
        } elseif (!hash_equals($password, $password_confirm)) {
            $error = 'Passwords do not match.';
        } elseif (strlen($password) > 72 || str_contains($password, chr(0))) {
            $error = 'Password must not exceed 72 bytes or contain null characters.';
        } elseif (strlen($password) < 8) {
            $error = 'Password must be at least 8 characters long.';
        } else {
            try {
                $hashed_password = password_hash($password, PASSWORD_DEFAULT);
                $conn->begin_transaction();
                $lock = $conn->prepare("SELECT id FROM `{$prefix}users` WHERE id = ? FOR UPDATE");
                $lock->bind_param('i', $user_id);
                if (!$lock->execute()) throw new RuntimeException('Lock failed');
                $lock->store_result();
                $exists = $lock->num_rows === 1;
                $lock->close();
                if (!$exists) throw new RuntimeException('User missing');
                $check = $conn->prepare("SELECT meta_value FROM `{$prefix}usermeta` WHERE user_id = ? AND meta_key = 'password_reset_token' FOR UPDATE");
                $check->bind_param('i', $user_id);
                if (!$check->execute()) throw new RuntimeException('Token lookup failed');
                $check->bind_result($current_hash);
                $valid = $check->fetch() && hash_equals((string)$current_hash, nx_forget_hash_token($raw_token));
                $check->close();
                $check = $conn->prepare("SELECT meta_value FROM `{$prefix}usermeta` WHERE user_id = ? AND meta_key = 'password_reset_expires' FOR UPDATE");
                $check->bind_param('i', $user_id);
                if (!$check->execute()) throw new RuntimeException('Expiry lookup failed');
                $check->bind_result($current_expiry);
                $valid = $valid && $check->fetch() && strtotime((string)$current_expiry) >= time();
                $check->close();
                if (!$valid) throw new RuntimeException('Invalid token');
                $stmt_upd = $conn->prepare("UPDATE `{$prefix}users` SET password = ? WHERE id = ? LIMIT 1");
                $stmt_upd->bind_param('si', $hashed_password, $user_id);
                if (!$stmt_upd->execute()) throw new RuntimeException('Update failed');
                $stmt_upd->close();
                nx_forget_delete_reset_meta($conn, $prefix, $user_id);
                if (!$conn->commit()) throw new RuntimeException('Commit failed');
                try {
                    $notice_stmt = $conn->prepare("SELECT email FROM `{$prefix}users` WHERE id=? LIMIT 1");
                    $notice_stmt->bind_param('i', $user_id); $notice_stmt->execute(); $notice_stmt->bind_result($notice_email);
                    $notice_found = $notice_stmt->fetch(); $notice_stmt->close();
                    if ($notice_found) nx_mail_notification((string)$notice_email, 'password_changed');
                } catch (Throwable $ignored) { error_log('[Nextify Mail] Reset notification unavailable.'); }
                $_SESSION = [];
                session_regenerate_id(true);
                setcookie('remember_me', '', ['expires'=>time()-3600,'path'=>'/','secure'=>$is_https,'httponly'=>true,'samesite'=>'Lax']);
                header('Location: nx-forget.php?reset=success', true, 303);
                exit;
            } catch (Throwable $e) {
                $conn->rollback();
                $error = 'Unable to reset password. Please request a new link.';
            }
        }
    }

    // ============ STAGE 3: HANDLE FORGOT PASSWORD EMAIL REQUEST ============
    if ($raw_token === '' && $_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['nx_forgot_submit'])) {
        $posted_csrf = (is_string($_POST['nx_forget_csrf'] ?? null) ? $_POST['nx_forget_csrf'] : '');
        $email = trim((is_string($_POST['email'] ?? null) ? $_POST['email'] : ''));

        if ($_SESSION['nx_forget_lock_until'] > $now) {
            $wait = (int) ($_SESSION['nx_forget_lock_until'] - $now);
            $error = "Too many requests. Please wait {$wait} seconds and try again.";
        } elseif (!nx_forget_verify_csrf($posted_csrf)) {
            $error = 'Security token mismatch. Please refresh and try again.';
        } elseif ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $error = 'Please enter a valid email address.';
        } else {
            $_SESSION['nx_forget_attempts']++;
            if ($_SESSION['nx_forget_attempts'] >= 6) {
                $backoff = min(300, (int) (pow(2, min(4, $_SESSION['nx_forget_attempts'] - 6)) * 20));
                $_SESSION['nx_forget_lock_until'] = $now + $backoff;
            }

            $stmt = $conn->prepare("SELECT id, email FROM `{$prefix}users` WHERE email = ? LIMIT 1");
            $found_user_id = 0;
            if ($stmt) {
                $stmt->bind_param('s', $email);
                $stmt->execute();
                $stmt->bind_result($uid_val, $u_email_val);
                if ($stmt->fetch() && (int) $uid_val > 0) {
                    $found_user_id = (int) $uid_val;
                }
                $stmt->close();
            }

            $success_html = 'If an account matches that email address, password reset instructions will be sent.';
            $base_url = nx_forget_resolve_base_url($is_https);
            if ($found_user_id > 0 && $base_url !== '') {
                try {
                    $generated_raw_token = bin2hex(random_bytes(32));
                    $generated_hash = nx_forget_hash_token($generated_raw_token);
                    $expiry_str = date('Y-m-d H:i:s', time() + 3600);
                    $conn->begin_transaction();
                    $lock = $conn->prepare("SELECT id FROM `{$prefix}users` WHERE id = ? FOR UPDATE");
                    $lock->bind_param('i', $found_user_id);
                    if (!$lock->execute()) throw new RuntimeException('Lock failed');
                    $lock->store_result();
                    $exists = $lock->num_rows === 1;
                    $lock->close();
                    if (!$exists) throw new RuntimeException('User missing');
                    nx_forget_delete_reset_meta($conn, $prefix, $found_user_id);
                    if (!nx_forget_upsert_usermeta($conn, $prefix, $found_user_id, 'password_reset_token', $generated_hash) || !nx_forget_upsert_usermeta($conn, $prefix, $found_user_id, 'password_reset_expires', $expiry_str)) throw new RuntimeException('Token storage failed');
                    if (!$conn->commit()) throw new RuntimeException('Commit failed');
                    $reset_url = $base_url . '/nx-forget.php?token=' . rawurlencode($generated_raw_token);
                    $message = "Use this link to reset your password (valid for 1 hour):\n\n" . $reset_url;
                    $sent = nx_mail($email, "Password Reset Request", $message);
                    if (!$sent) error_log('[Nextify] Password reset email delivery failed.');
                } catch (Throwable $e) {
                    $conn->rollback();
                    error_log('[Nextify] Password reset request failed.');
                }
            } elseif ($base_url === '') {
                error_log('[Nextify] Password reset requires a configured site URL.');
            }
        }
    }
}

if (($_GET['reset'] ?? '') === 'success' && $raw_token === '') {
    $success_html = 'If you completed a password reset, you can <a href="nx-login.php">log in now</a>.';
}

$favicon_href = 'nx-admin/assets/logo/logo-circle.png';
if (function_exists('nx_design_detail')) {
    $d_fav = trim((string) nx_design_detail('branding.favicon_url', ''));
    if ($d_fav !== '') {
        $favicon_href = $d_fav;
    }
} elseif (function_exists('get_option')) {
    $opt_icon = trim((string) get_option('site_icon', ''));
    if ($opt_icon !== '') {
        $clean_icon = ltrim(str_replace('\\', '/', $opt_icon), '/');
        $favicon_href = preg_match('#^https?://#i', $clean_icon)
            ? $clean_icon
            : (strpos($clean_icon, 'nx-content/') === 0 ? $clean_icon : 'nx-content/' . $clean_icon);
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8" />
    <title><?= $show_reset_form ? 'Reset Password' : 'Forgot Password' ?> &lsaquo; Nextify CMS</title>
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <link rel="icon" href="<?= htmlspecialchars($favicon_href, ENT_QUOTES, 'UTF-8') ?>" />
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&display=swap" />
    <style>
        :root {
            --primary-color: #2271b1;
            --primary-hover: #135e96;
            --border-color: #c3c4c7;
            --error-color: #d63638;
            --success-color: #008a20;
            --bg-color: #f0f0f1;
            --text-color: #1d2327;
            --muted-color: #50575e;
        }
        * {
            box-sizing: border-box;
        }
        body {
            margin: 0;
            padding: 16px;
            background-color: var(--bg-color);
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            color: var(--text-color);
            display: flex;
            align-items: center;
            justify-content: center;
            min-height: 100dvh;
        }
        .reset-panel {
            background: #fff;
            border: 1px solid var(--border-color);
            border-radius: 8px;
            padding: 32px 26px;
            width: 100%;
            max-width: 400px;
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.06);
            text-align: center;
        }
        .reset-panel h1 {
            font-size: 20px;
            font-weight: 600;
            margin: 0 0 20px;
        }
        .logo .nx-login-logo-link {
            display: inline-grid; place-items: center;
            width: 72px; height: 72px; color: #26323b; position: relative; vertical-align: middle;
            background: #fff; border: 2px solid #aab6bf; border-radius: 50%; text-decoration: none; overflow: hidden; box-sizing: border-box;
        }
        .logo .nx-login-logo-link svg {
            position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%);
            display: block; width: 42px !important; height: 42px !important;
            min-width: 42px !important; min-height: 42px !important;
            max-width: 42px !important; max-height: 42px !important;
            flex: 0 0 42px; padding: 0 !important; margin: 0 !important;
            background: transparent; border: 0; box-shadow: none;
        }
        .logo .nx-login-logo-link:focus-visible { outline: 2px solid var(--primary-color); outline-offset: 4px; }

        .logo { text-align: center; margin-bottom: 20px; }
        .reset-wrap { width: 100%; max-width: 400px; }
        .reset-panel img {
            display: block;
            margin: 0 auto 14px;
            width: 60px;
            height: 60px;
            object-fit: contain;
        }
        label {
            font-size: 13px;
            font-weight: 600;
            margin-bottom: 6px;
            display: block;
            text-align: left;
        }
        input[type="password"],
        input[type="email"] {
            width: 100%;
            min-height: 42px;
            padding: 10px 12px;
            font-size: 14px;
            border: 1px solid #8c8f94;
            border-radius: 6px;
            margin-bottom: 16px;
            background: #fff;
            color: var(--text-color);
        }
        input:focus {
            outline: none;
            border-color: var(--primary-color);
            box-shadow: 0 0 0 2px rgba(34, 113, 177, 0.2);
        }
        button {
            background-color: var(--primary-color);
            border: none;
            color: #fff;
            font-size: 14px;
            font-weight: 600;
            min-height: 44px;
            padding: 10px 14px;
            width: 100%;
            border-radius: 6px;
            cursor: pointer;
        }
        button:hover {
            background-color: var(--primary-hover);
        }
        .message {
            padding: 11px 13px;
            border-radius: 6px;
            margin-bottom: 16px;
            font-size: 13px;
            line-height: 1.45;
            text-align: left;
            word-break: break-word;
        }
        .error {
            background: #fcf0f1;
            color: var(--error-color);
            border: 1px solid var(--error-color);
        }
        .success {
            background: #edfaef;
            color: var(--success-color);
            border: 1px solid var(--success-color);
        }
        .success a {
            color: inherit;
            font-weight: 600;
            text-decoration: underline;
        }
        .hint {
            font-size: 12px;
            color: var(--muted-color);
            margin: -10px 0 16px;
            text-align: left;
        }
        .reset-footer {
            margin-top: 20px;
            font-size: 13px;
            text-align: center;
        }
        .reset-footer p {
            margin: 6px 0;
        }
        .reset-footer a {
            color: var(--primary-color);
            text-decoration: none;
        }
        .reset-footer a:hover {
            text-decoration: underline;
        }
    </style>
    <?php
    if (function_exists('nx_render_plugin_design_assets')) {
        nx_render_plugin_design_assets('login');
    }
    ?>
</head>
<body>
    <main class="reset-wrap">
        <div class="logo">
            <a class="nx-login-logo-link" href="https://nextifycms.in/" aria-label="Nextify CMS" title="Nextify CMS">
                <?php if (function_exists('nx_icon')): ?>
                    <?= nx_icon('nextify', 42) ?>
                <?php else: ?>
                    <span>Nextify CMS</span>
                <?php endif; ?>
            </a>
        </div>

    <div class="reset-panel">
        <h1><?= $show_reset_form ? 'Reset Password' : 'Forgot Password' ?></h1>

        <?php if ($error !== ''): ?>
            <div class="message error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
        <?php endif; ?>

        <?php if ($success_html !== ''): ?>
            <div class="message success" role="status"><?= $success_html ?></div>
        <?php elseif ($show_reset_form): ?>
            <form method="post" autocomplete="off">
                <input type="hidden" name="nx_forget_csrf" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>" />
                <input type="hidden" name="nx_reset_submit" value="1" />

                <label for="password"><?php nx_forget_label('New Password'); ?></label>
                <input type="password" name="password" id="password" minlength="8" required />
                <div class="hint"><?php nx_forget_label('Use at least 8 characters.'); ?></div>

                <label for="password_confirm"><?php nx_forget_label('Confirm Password'); ?></label>
                <input type="password" name="password_confirm" id="password_confirm" minlength="8" required />

                <button type="submit"><?php nx_forget_label('Reset Password'); ?></button>
            </form>
        <?php else: ?>
            <form method="post" autocomplete="on">
                <input type="hidden" name="nx_forget_csrf" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>" />
                <input type="hidden" name="nx_forgot_submit" value="1" />

                <label for="email"><?php nx_forget_label('Enter Your Email Address'); ?></label>
                <input type="email" name="email" id="email" autocomplete="email" required />

                <button type="submit"><?php nx_forget_label('Send Reset Link'); ?></button>
            </form>
        <?php endif; ?>

        <div class="reset-footer">
            <p><a href="nx-login.php">&larr; Back to Login</a></p>
            <p><a href="index.php">&larr; Back to Site</a></p>
        </div>
    </div>
    </main>
</body>
</html>