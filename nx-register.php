<?php
/**
 * Nextify Register Page
 * Registers new users, respects General Settings (users_can_register & default_role),
 * matches the exact style and dynamic top icon/favicon of nx-login.php,
 * and stores display name, optional meta fields, and custom fields in usermeta.
 */

if (!defined('NX_ABSPATH')) {
    define('NX_ABSPATH', __DIR__ . '/');
}

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('log_errors', '1');
error_reporting(E_ALL);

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

// Registration notices are separate from login notices, so redirects retain them.
if (!function_exists('nx_register_add_notice')) {
    function nx_register_add_notice(string $message, string $type = 'success'): void {
        if (session_status() !== PHP_SESSION_ACTIVE) return;
        $message = trim($message);
        if ($message === '' || strlen($message) > 2048) return;
        if (!in_array($type, ['success', 'error', 'info'], true)) $type = 'info';
        $queue = $_SESSION['nx_register_notices'] ?? [];
        if (!is_array($queue)) $queue = [];
        $queue[] = ['message' => $message, 'type' => $type, 'time' => time()];
        $_SESSION['nx_register_notices'] = array_slice($queue, -10);
    }
}

if (!function_exists('nx_login_add_notice')) {
    function nx_login_add_notice(string $message, string $type = 'success'): void {
        if (session_status() !== PHP_SESSION_ACTIVE) return;
        $message = trim($message);
        if ($message === '' || strlen($message) > 2048) return;
        if (!in_array($type, ['success', 'error', 'info'], true)) $type = 'info';
        $queue = $_SESSION['nx_login_notices'] ?? [];
        if (!is_array($queue)) $queue = [];
        $queue[] = ['message' => $message, 'type' => $type, 'time' => time()];
        $_SESSION['nx_login_notices'] = array_slice($queue, -10);
    }
}

header('Cache-Control: no-store, private');
header('X-Content-Type-Options: nosniff');
header('X-Frame-Options: SAMEORIGIN');
header('Referrer-Policy: same-origin');

foreach ([
    NX_ABSPATH . 'nx-includes.php',
    NX_ABSPATH . 'nx-includes/plugin.php',
    NX_ABSPATH . 'nx-includes/functions.php',
    NX_ABSPATH . 'nx-includes/options.php',
    NX_ABSPATH . 'nx-admin/nx-options-loader.php',
    NX_ABSPATH . 'nx-admin/nx-plugins-loader.php',
] as $inc_file) {
    if (file_exists($inc_file)) {
        require_once $inc_file;
    }
}

// Load native branding and translations on the standalone registration screen.
$nx_reg_includes = defined('NX_INCLUDES_PATH') ? rtrim(NX_INCLUDES_PATH, '/\\') . '/' : NX_ABSPATH . 'nx-includes/';
if (!function_exists('nx_icon') && is_file($nx_reg_includes . 'core/nx-icons.php')) {
    require_once $nx_reg_includes . 'core/nx-icons.php';
}
if (!function_exists('nx_e') && !function_exists('nx_language') && is_file($nx_reg_includes . 'nx-language.php')) {
    require_once $nx_reg_includes . 'nx-language.php';
}
function nx_reg_label(string $text): void {
    if (function_exists('nx_e')) { nx_e($text); return; }
    if (function_exists('nx_language')) {
        $translated = nx_language($text, $text);
        if (is_string($translated) && $translated !== '') $text = $translated;
    }
    echo htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

if (empty($_SESSION['nx_register_csrf'])) {
    $_SESSION['nx_register_csrf'] = bin2hex(random_bytes(32));
}
$csrf_token = (string) $_SESSION['nx_register_csrf'];

function nx_reg_verify_csrf($token): bool {
    if (empty($_SESSION['nx_register_csrf']) || !is_string($token) || $token === '') {
        return false;
    }
    return hash_equals((string) $_SESSION['nx_register_csrf'], $token);
}

function nx_reg_do_action(string $hook, mixed ...$args): void {
    if (function_exists('do_action')) {
        do_action($hook, ...$args);
    }
    elseif (function_exists('nx_do_action')) {
        nx_do_action($hook, ...$args);
    }
}

function nx_reg_apply_filters(string $hook, mixed $value, mixed ...$args): mixed {
    if (function_exists('apply_filters')) {
        $value = apply_filters($hook, $value, ...$args);
    }
    elseif (function_exists('nx_apply_filters')) {
        $value = nx_apply_filters($hook, $value, ...$args);
    }
    return $value;
}

if (!function_exists('nx_reg_resolve_default_favicon')) {
    function nx_reg_resolve_default_favicon(): string {
        $primary_default = 'nx-admin/assets/logo/logo-circle.png';
        $secondary_default = '/assets/logo/logo-gray.png';

        if (is_file(NX_ABSPATH . 'nx-admin/assets/logo/logo-circle.png')) {
            return $primary_default;
        }
        if (is_file(NX_ABSPATH . 'assets/logo/logo-gray.png')) {
            return $secondary_default;
        }
        return $primary_default;
    }
}

if (!function_exists('nx_reg_normalize_asset_url')) {
    function nx_reg_normalize_asset_url(string $raw_url, string $fallback): string {
        $val = trim($raw_url);
        if ($val === '') {
            return $fallback;
        }
        if (preg_match('#^https?://#i', $val)) {
            return filter_var($val, FILTER_VALIDATE_URL) ? $val : $fallback;
        }
        $clean = ltrim(str_replace('\\', '/', $val), '/');
        if (strpos($clean, 'nx-content/') === 0) {
            return $clean;
        }
        if (strpos($clean, 'nx-admin/') === 0 || strpos($clean, 'assets/') === 0) {
            return $clean;
        }
        return 'nx-content/' . $clean;
    }
}

function nx_reg_post_text(string $key, string $default = ''): string {
    return is_string($_POST[$key] ?? null) ? $_POST[$key] : $default;
}

function nx_reg_resolve_role(): string {
    $raw_role = function_exists('get_option') ? (string) get_option('default_role', 'subscriber') : 'subscriber';
    $normalized = strtolower(trim($raw_role));
    if ($normalized === 'administrator') {
        $normalized = 'admin';
    }
    $allowed = ['subscriber']; // Public signup must never grant privileged roles.
    $resolved = in_array($normalized, $allowed, true) ? $normalized : 'subscriber';
    $filtered = strtolower(trim((string) nx_reg_apply_filters('nx_register_default_role', $resolved, $raw_role)));
    if ($filtered === 'administrator') {
        $filtered = 'admin';
    }
    return in_array($filtered, $allowed, true) ? $filtered : 'subscriber';
}

function nx_reg_is_open(): bool {
    $opt_val = function_exists('get_option') ? (string) get_option('users_can_register', '0') : '0';
    $enabled = in_array(strtolower(trim($opt_val)), ['1', 'true', 'yes', 'on'], true);
    $is_admin = false; // Privileged account creation belongs in the admin user manager.
    $allowed = $enabled || $is_admin;
    return (bool) nx_reg_apply_filters('nx_registration_enabled', $allowed, $enabled, $is_admin);
}

function nx_reg_get_custom_fields(): array {
    $fields = [];
    if (!empty($GLOBALS['nx_register_custom_fields']) && is_array($GLOBALS['nx_register_custom_fields'])) {
        $fields = array_merge($fields, $GLOBALS['nx_register_custom_fields']);
    }
    if (!empty($GLOBALS['nx_login_custom_fields']) && is_array($GLOBALS['nx_login_custom_fields'])) {
        foreach ($GLOBALS['nx_login_custom_fields'] as $k => $f) {
            if (!empty($f['show_on_register']) && !isset($fields[$k])) {
                $fields[$k] = $f;
            }
        }
    }
    $fields = nx_reg_apply_filters('nx_register_custom_fields', $fields);
    if (!is_array($fields)) {
        return [];
    }
    uasort($fields, fn($a, $b) => ((int)($a['priority'] ?? 10)) <=> ((int)($b['priority'] ?? 10)));
    return $fields;
}

function nx_reg_render_custom_fields(array $post_data): void {
    $fields = nx_reg_get_custom_fields();
    foreach ($fields as $field) {
        if (is_callable($field['render'] ?? null)) {
            echo (string) call_user_func($field['render'], $field, $post_data);
            continue;
        }
        $id          = htmlspecialchars((string)($field['id'] ?? ''), ENT_QUOTES, 'UTF-8');
        $name        = (string)($field['name'] ?? $field['id']);
        $name_esc    = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        $label       = htmlspecialchars((string)($field['label'] ?? ''), ENT_QUOTES, 'UTF-8');
        $type        = (string)($field['type'] ?? 'text');
        $type_esc    = htmlspecialchars($type, ENT_QUOTES, 'UTF-8');
        $placeholder = htmlspecialchars((string)($field['placeholder'] ?? ''), ENT_QUOTES, 'UTF-8');
        $desc        = htmlspecialchars((string)($field['description'] ?? ''), ENT_QUOTES, 'UTF-8');
        $auto        = htmlspecialchars((string)($field['autocomplete'] ?? 'off'), ENT_QUOTES, 'UTF-8');
        $req_attr    = !empty($field['required']) ? ' required' : '';
        $raw_val     = $post_data[$name] ?? ($field['value'] ?? '');
        if (!is_scalar($raw_val) || $type === 'password') { $raw_val = ''; }

        if ($type === 'hidden') {
            echo '<input type="hidden" id="' . $id . '" name="' . $name_esc . '" value="' . htmlspecialchars((string)$raw_val, ENT_QUOTES, 'UTF-8') . '">';
            continue;
        }

        echo '<div class="field nx-custom-reg-field" data-field="' . $id . '">';
        if ($type === 'checkbox') {
            $checked = !empty($post_data[$name]) || (empty($post_data) && !empty($field['value'])) ? ' checked' : '';
            echo '<label class="remember-label" for="' . $id . '">';
            echo '<input type="checkbox" id="' . $id . '" name="' . $name_esc . '" value="1"' . $checked . $req_attr . '>';
            echo '<span>' . $label . '</span>';
            echo '</label>';
        } elseif ($type === 'select') {
            echo '<label for="' . $id . '">' . $label . '</label>';
            echo '<select id="' . $id . '" name="' . $name_esc . '"' . $req_attr . '>';
            foreach ((array)($field['options'] ?? []) as $opt_val => $opt_label) {
                $sel = ((string)$raw_val === (string)$opt_val) ? ' selected' : '';
                echo '<option value="' . htmlspecialchars((string)$opt_val, ENT_QUOTES, 'UTF-8') . '"' . $sel . '>' . htmlspecialchars((string)$opt_label, ENT_QUOTES, 'UTF-8') . '</option>';
            }
            echo '</select>';
        } elseif ($type === 'textarea') {
            echo '<label for="' . $id . '">' . $label . '</label>';
            echo '<textarea name="' . $name_esc . '" id="' . $id . '" placeholder="' . $placeholder . '"' . $req_attr . '>' . htmlspecialchars((string)$raw_val, ENT_QUOTES, 'UTF-8') . '</textarea>';
        } else {
            echo '<label for="' . $id . '">' . $label . '</label>';
            echo '<input type="' . $type_esc . '" name="' . $name_esc . '" id="' . $id . '" value="' . htmlspecialchars((string)$raw_val, ENT_QUOTES, 'UTF-8') . '" placeholder="' . $placeholder . '" autocomplete="' . $auto . '"' . $req_attr . '>';
        }
        if ($desc !== '') {
            echo '<small class="field-hint">' . $desc . '</small>';
        }
        echo '</div>';
    }
    nx_reg_do_action('nx_register_form', $post_data);
}

global $nxdb, $table_prefix;
$error = '';
$success = '';
$registration_open = nx_reg_is_open();

$username_val = '';
$email_val = '';
$display_name_val = '';
$optional_values = [
    'first_name' => '',
    'last_name'  => '',
    'website'    => '',
    'bio'        => '',
    'facebook'   => '',
    'twitter'    => '',
    'linkedin'   => '',
    'instagram'  => '',
];

if (isset($_SESSION['user_id']) && !$registration_open) {
    header('Location: nx-admin/index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && !isset($_POST['nx_plugin_design_choice'])) {
    $posted_csrf = $_POST['nx_register_csrf'] ?? null;
    $username_raw = trim(nx_reg_post_text('username'));
    $username = strtolower($username_raw);
    $email = trim(nx_reg_post_text('email'));
    $password = nx_reg_post_text('password');
    $display_name_raw = trim(nx_reg_post_text('display_name', $username_raw));
    $display_name = $display_name_raw;
    $remember = isset($_POST['remember']);

    $username_val = $username_raw;
    $email_val = $email;
    $display_name_val = $display_name_raw;

    $optional_fields = [
        'first_name' => trim(nx_reg_post_text('first_name')),
        'last_name'  => trim(nx_reg_post_text('last_name')),
        'website'    => trim(nx_reg_post_text('website')),
        'bio'        => trim(nx_reg_post_text('bio')),
        'facebook'   => trim(nx_reg_post_text('facebook')),
        'twitter'    => trim(nx_reg_post_text('twitter')),
        'linkedin'   => trim(nx_reg_post_text('linkedin')),
        'instagram'  => trim(nx_reg_post_text('instagram')),
    ];
    $optional_values = $optional_fields;

    if (!$registration_open) {
        $error = 'User registration is currently disabled in General Settings.';
    } elseif (!nx_reg_verify_csrf($posted_csrf)) {
        $error = 'Security token mismatch. Please refresh and try again.';
    } elseif (!$username || !$email || !$password || !$display_name) {
        $error = 'Username, Email, Display Name and Password are required.';
    } elseif (!preg_match('/^[a-z0-9_-]{3,20}$/', $username)) {
        $error = 'Username must be 3-20 characters long and contain only lowercase letters, numbers, underscores, or hyphens.';
    } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $error = 'Invalid email address.';
    } elseif ($nxdb->get_row("users", 'username', $username)) {
        $error = 'Username already exists. Please choose another.';
    } elseif ($nxdb->get_row("users", 'email', $email)) {
        $error = 'Email is already registered.';
    } elseif (strlen($password) > 72 || str_contains($password, chr(0))) {
        $error = 'Password must not exceed 72 bytes or contain null characters.';
    } elseif (strlen($display_name) > 255 || strlen($email) > 254) {
        $error = 'Display name or email is too long.';
    } elseif (strlen($password) < 8) {
        $error = 'Password must be at least 8 characters long.';
    } else {
        $custom_fields = nx_reg_get_custom_fields();
        $custom_meta_to_save = [];
        foreach ($custom_fields as $field) {
            $f_name = (string)($field['name'] ?? $field['id']);
            $meta_key = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)($field['meta_key'] ?? $f_name));
            $f_val = $_POST[$f_name] ?? '';
            if (in_array($f_name, ['username','email','password','display_name','remember','nx_register_csrf'], true) || $meta_key === '' || str_starts_with($meta_key, '_') || in_array(strtolower($meta_key), ['role','user_role','capabilities','password','display_name','session_tokens'], true)) {
                $error = 'Invalid plugin registration field configuration.'; break;
            }
            if (!is_string($f_val) || strlen($f_val) > 65535) { $error = 'Invalid custom field value.'; break; }
            if (($field['type'] ?? '') === 'select' && $f_val !== '' && !array_key_exists($f_val, (array)($field['options'] ?? []))) { $error = 'Invalid selection.'; break; }
            if (!empty($field['required']) && (is_array($f_val) ? empty($f_val) : trim((string)$f_val) === '')) {
                $error = ($field['label'] ?? $f_name) . ' is required.';
                break;
            }
            if (is_callable($field['validator'] ?? null)) {
                $v_res = call_user_func($field['validator'], $f_val, $_POST, $username, $email);
                if (is_string($v_res) && $v_res !== '') {
                    $error = $v_res;
                    break;
                }
                if ($v_res === false) {
                    $error = 'Invalid value for ' . ($field['label'] ?? $f_name) . '.';
                    break;
                }
            }
            if ($meta_key !== '' && ($field['type'] ?? '') !== 'password' && ($field['save'] ?? true) !== false) {
                $custom_meta_to_save[$meta_key] = is_array($f_val) ? json_encode($f_val) : trim((string)$f_val);
            }
        }

        if (!$error) {
            $filtered_err = (string) nx_reg_apply_filters('nx_register_validate', '', $_POST, $username, $email);
            if ($filtered_err !== '') {
                $error = $filtered_err;
            }
        }
    }

    if (!$error) {
        foreach (['website','facebook','twitter','linkedin','instagram'] as $key) {
            $url = $optional_fields[$key];
            if ($url !== '' && (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(strtolower((string)parse_url($url, PHP_URL_SCHEME)), ['http','https'], true))) { $error = 'Please enter valid HTTP or HTTPS profile URLs.'; break; }
        }
    }
    if (!$error) {
        $hashed_password = password_hash($password, PASSWORD_DEFAULT);
        $assigned_role = nx_reg_resolve_role();

        $insert = $nxdb->insert("users", [
            'username'      => $username,
            'email'         => $email,
            'password'      => $hashed_password,
            'user_role'     => $assigned_role,
            'registered_at' => date('Y-m-d H:i:s'),
        ]);

        if (!$insert) {
            $error = 'Registration failed while creating the user account. Please try again.';
        } else {
            $user_id = (int) $insert;

            $nxdb->insert("usermeta", [
                'user_id'    => $user_id,
                'meta_key'   => 'display_name',
                'meta_value' => $display_name,
            ]);

            foreach ($optional_fields as $key => $value) {
                if ($value !== '') {
                    $nxdb->insert("usermeta", [
                        'user_id'    => $user_id,
                        'meta_key'   => $key,
                        'meta_value' => $value,
                    ]);
                }
            }

            foreach ($custom_meta_to_save as $m_key => $m_val) {
                if ($m_val !== '') {
                    $nxdb->insert("usermeta", [
                        'user_id'    => $user_id,
                        'meta_key'   => $m_key,
                        'meta_value' => $m_val,
                    ]);
                }
            }

            nx_mail_notification($email, 'welcome');
            $admin_mail = nx_mail_option('admin_email');
            if (filter_var($admin_mail, FILTER_VALIDATE_EMAIL)) nx_mail_notification($admin_mail, 'registration', $username);
            $hook_data = $_POST; unset($hook_data['password'], $hook_data['nx_register_csrf']);
            nx_reg_do_action('nx_user_register', $user_id, $assigned_role, $hook_data);

            if (!isset($_SESSION['user_id'])) {
                session_regenerate_id(true);
                $_SESSION['user_id'] = $user_id;
                $_SESSION['username'] = $username;
                $_SESSION['role'] = $assigned_role;
                $_SESSION['nx_auth_password_fingerprint'] = hash('sha256', $hashed_password);
                unset($_SESSION['nx_register_csrf'], $_SESSION['csrf_token']);

                if ($remember) {
                    $secret = '';
                     foreach (['NX_AUTH_KEY', 'AUTH_KEY'] as $key) {
                         if (defined($key) && is_string(constant($key)) && strlen(constant($key)) >= 32) { $secret = constant($key); break; }
                     }
                     if ($secret !== '') {
                    $expires = time() + (60 * 60 * 24 * 30);
                    $sig = hash_hmac('sha256', $user_id . '|' . $expires . '|' . hash('sha256', $hashed_password), $secret);
                    $token = base64_encode($user_id . ':' . $expires . ':' . $sig);
                    setcookie('remember_me', $token, [
                        'expires'  => $expires,
                        'path'     => '/',
                        'secure'   => $is_https,
                        'httponly' => true,
                        'samesite' => 'Lax',
                    ]);
                     }
                }

                $redirect_target = 'nx-admin/admin.php?page=profile';
                $redirect_target = (string) nx_reg_apply_filters('nx_register_redirect', $redirect_target, $user_id, $assigned_role);
                if (!preg_match('#^(?:index\.php|nx-admin/index\.php|nx-admin/admin\.php\?page=[a-zA-Z0-9_-]+(?:&type=[a-z0-9_-]{1,32})?)$#D', $redirect_target)) { $redirect_target = 'nx-admin/admin.php?page=profile'; }
                header('Location: ' . $redirect_target);
                exit;
            }

            $success = 'New user registered successfully with role: ' . $assigned_role . '.';
            $username_val = '';
            $email_val = '';
            $display_name_val = '';
            $optional_values = array_fill_keys(array_keys($optional_values), '');
        }
    }
}

// Collect plugin notices only when the registration page will render.
$error = (string) nx_reg_apply_filters('nx_register_errors', $error);
$success = (string) nx_reg_apply_filters('nx_register_success_message', $success);
$info = (string) nx_reg_apply_filters('nx_register_info_message', '');
$register_notices = [];
$queue = $_SESSION['nx_register_notices'] ?? [];
unset($_SESSION['nx_register_notices']);
foreach (is_array($queue) ? array_slice($queue, -10) : [] as $notice) {
    if (!is_array($notice) || !is_string($notice['message'] ?? null) ||
        !is_int($notice['time'] ?? null) || $notice['time'] > time() ||
        $notice['time'] < time() - 600 || strlen($notice['message']) > 2048 ||
        !in_array($notice['type'] ?? '', ['success', 'error', 'info'], true)) continue;
    $register_notices[] = $notice;
}

// Resolve exact same top icon, favicon, branding, and plugin design classes as nx-login.php
$default_favicon_url = nx_reg_resolve_default_favicon();
$default_logo_url = $default_favicon_url;

$customizer_icon = function_exists('get_option') ? trim((string) get_option('site_icon', '')) : '';
if ($customizer_icon !== '') {
    $resolved_icon = nx_reg_normalize_asset_url($customizer_icon, $default_favicon_url);
    $default_logo_url = $resolved_icon;
    $default_favicon_url = $resolved_icon;
}

$active_design = function_exists('nx_get_active_plugin_design') ? nx_get_active_plugin_design() : null;
if (function_exists('nx_design_detail')) {
    $design_logo = (string) nx_design_detail('branding.logo_url', $default_logo_url);
    $default_logo_url = nx_reg_normalize_asset_url($design_logo, $default_logo_url);

    $design_favicon = (string) nx_design_detail('branding.favicon_url', $default_favicon_url);
    $default_favicon_url = nx_reg_normalize_asset_url($design_favicon, $default_favicon_url);
}

$register_logo_url = (string) nx_reg_apply_filters('nx_login_logo_url', $default_logo_url);
$register_logo_url = nx_reg_normalize_asset_url($register_logo_url, nx_reg_resolve_default_favicon());

$favicon_url = (string) nx_reg_apply_filters('nx_login_favicon_url', $default_favicon_url);
$favicon_url = nx_reg_normalize_asset_url($favicon_url, nx_reg_resolve_default_favicon());
$fallback_favicon_url = nx_reg_resolve_default_favicon();

$site_title_opt = function_exists('get_option') ? trim((string) get_option('site_title', '')) : '';
$default_brand_title = function_exists('nx_design_detail')
    ? (string) nx_design_detail('branding.site_title', $site_title_opt !== '' ? $site_title_opt : 'Nextify CMS')
    : ($site_title_opt !== '' ? $site_title_opt : 'Nextify CMS');
$register_brand_title = (string) nx_reg_apply_filters('nx_login_logo_title', $default_brand_title);

$body_classes = ['nx-login-page', 'nx-register-page'];
if (!empty($active_design['body_class'])) {
    $body_classes[] = (string) $active_design['body_class'];
}
$body_classes = nx_reg_apply_filters('nx_login_body_class', $body_classes);
$body_class_str = is_array($body_classes)
    ? implode(' ', array_map(fn($c) => preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $c), $body_classes))
    : preg_replace('/[^a-zA-Z0-9 _-]/', '', (string) $body_classes);
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <title>Register &lsaquo; <?= htmlspecialchars($register_brand_title, ENT_QUOTES, 'UTF-8') ?></title>
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="theme-color" content="#f0f0f1">
    <link id="nx-register-favicon" rel="icon" href="<?= htmlspecialchars($favicon_url, ENT_QUOTES, 'UTF-8') ?>">
    <link id="nx-register-shortcut-icon" rel="shortcut icon" href="<?= htmlspecialchars($favicon_url, ENT_QUOTES, 'UTF-8') ?>">
    <link rel="apple-touch-icon" href="<?= htmlspecialchars($favicon_url, ENT_QUOTES, 'UTF-8') ?>">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600&display=swap" rel="stylesheet">
    <style>
        :root {
            --primary: #2271b1;
            --primary-dark: #135e96;
            --bg: #f0f0f1;
            --text: #1d2327;
            --muted: #50575e;
            --surface: #ffffff;
            --border: #8c8f94;
            --border-light: #dcdcde;
            --focus: #2271b1;
            --danger: #d63638;
            --success: #008a20;
        }

        @media (prefers-color-scheme: dark) {
            :root {
                --bg: #101517;
                --text: #f0f0f1;
                --muted: #a7aaad;
                --surface: #1d2327;
                --border: #50575e;
                --border-light: #2c3338;
                --primary: #3582c4;
                --primary-dark: #4f94d4;
                --focus: #4f94d4;
            }
        }

        *, *::before, *::after {
            box-sizing: border-box;
        }

        body {
            background-color: var(--bg);
            color: var(--text);
            font-family: 'Inter', -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            margin: 0;
            padding: max(16px, env(safe-area-inset-top)) max(16px, env(safe-area-inset-right)) max(24px, env(safe-area-inset-bottom)) max(16px, env(safe-area-inset-left));
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            min-height: 100dvh;
            -webkit-text-size-adjust: 100%;
        }

        .login-wrap {
            width: 100%;
            max-width: 420px;
        }

        .logo {
            text-align: center;
            margin-bottom: 20px;
        }

        .logo .nx-login-logo-link {
            display: inline-flex; align-items: center; justify-content: center;
            width: 72px; height: 72px; border-radius: 50%;
            background: #fff; border: 2px solid #aab6bf;
            color: #26323b; text-decoration: none; vertical-align: middle;
            box-sizing: border-box; overflow: hidden;
        }
        .logo .nx-login-logo-link svg {
            display: block !important; width: 42px !important; height: 42px !important;
            min-width: 42px !important; min-height: 42px !important;
            max-width: 42px !important; max-height: 42px !important;
            flex: 0 0 42px; margin: 0 !important; padding: 0 !important;
            background: transparent !important; border: 0 !important;
            box-shadow: none !important; color: #26323b !important;
        }
        .logo .nx-login-logo-link:focus-visible {
            outline: 2px solid var(--focus); outline-offset: 4px;
        }

        .login-panel {
            background: var(--surface);
            padding: 24px;
            border: 1px solid var(--border-light);
            border-radius: 8px;
            box-shadow: 0 4px 16px rgba(0, 0, 0, 0.08);
        }

        .field {
            margin-bottom: 18px;
        }

        label {
            display: block;
            margin-bottom: 6px;
            font-size: 14px;
            font-weight: 500;
            color: var(--text);
        }

        input[type="text"],
        input[type="email"],
        input[type="password"],
        input[type="url"],
        input[type="number"],
        input[type="tel"],
        select,
        textarea {
            width: 100%;
            min-height: 44px;
            padding: 10px 12px;
            border: 1px solid var(--border);
            border-radius: 6px;
            background: var(--surface);
            color: var(--text);
            font-family: inherit;
            font-size: 16px;
            line-height: 1.4;
            transition: border-color 0.15s ease, box-shadow 0.15s ease;
        }

        textarea {
            resize: vertical;
            min-height: 84px;
        }

        input[type="text"]:focus,
        input[type="email"]:focus,
        input[type="password"]:focus,
        input[type="url"]:focus,
        input[type="number"]:focus,
        input[type="tel"]:focus,
        select:focus,
        textarea:focus {
            border-color: var(--focus);
            outline: none;
            box-shadow: 0 0 0 3px rgba(34, 113, 177, 0.22);
        }

        .password-wrapper {
            position: relative;
            display: flex;
            align-items: center;
        }

        .password-wrapper input {
            padding-right: 48px;
            margin-bottom: 0;
        }

        .toggle-password {
            position: absolute;
            right: 4px;
            top: 50%;
            transform: translateY(-50%);
            min-width: 40px;
            min-height: 40px;
            border: none;
            background: transparent;
            color: var(--muted);
            cursor: pointer;
            font-size: 12px;
            font-weight: 600;
            border-radius: 4px;
        }

        .toggle-password:hover,
        .toggle-password:focus-visible {
            color: var(--primary);
            outline: 2px solid var(--focus);
        }

        .field-hint {
            display: block;
            margin-top: 5px;
            font-size: 12px;
            color: var(--muted);
        }

        .remember-row {
            margin: 14px 0 16px;
        }

        .remember-label {
            display: inline-flex;
            align-items: center;
            gap: 10px;
            min-height: 44px;
            margin: 0;
            font-weight: 400;
            cursor: pointer;
            user-select: none;
        }

        input[type="checkbox"] {
            width: 20px;
            height: 20px;
            margin: 0;
            accent-color: var(--primary);
            cursor: pointer;
        }

        .more-details-btn {
            display: flex; align-items: center; gap: 12px; width: 100%;
            margin: 0 0 16px; padding: 12px; text-align: left;
            background: var(--bg); border: 1px solid var(--border-light);
            border-radius: 8px; color: var(--text); font-family: inherit;
            cursor: pointer; transition: border-color .15s, background .15s;
        }
        .more-details-btn:hover, .more-details-btn[aria-expanded="true"] {
            border-color: var(--primary); background: var(--surface);
        }
        .more-details-btn:focus-visible { outline: 2px solid var(--focus); outline-offset: 3px; }
        .more-details-icon { display: grid; place-items: center; width: 38px; height: 38px; flex: 0 0 38px; border-radius: 6px; background: rgba(34,113,177,.10); color: var(--primary); }
        .more-details-copy { flex: 1; min-width: 0; display: flex; flex-direction: column; gap: 4px; }
        .more-details-copy strong { font-size: 14px; font-weight: 600; }
        .more-details-copy small { font-size: 12px; color: var(--muted); line-height: 1.4; }
        .more-details-chevron { flex: 0 0 18px; color: var(--muted); transition: transform .18s ease; }
        .more-details-btn[aria-expanded="true"] .more-details-chevron { transform: rotate(180deg); color: var(--primary); }
        .more-details-panel { padding-top: 12px; margin-bottom: 6px; border-top: 1px solid var(--border-light); }
        .more-details-panel[hidden] { display: none !important; }

        .submit-button {
            background: var(--primary);
            color: #ffffff;
            border: none;
            min-height: 46px;
            padding: 10px 16px;
            border-radius: 6px;
            cursor: pointer;
            font-size: 15px;
            font-weight: 600;
            width: 100%;
            transition: background-color 0.15s ease, opacity 0.15s ease;
        }

        .submit-button:hover {
            background: var(--primary-dark);
        }

        .submit-button:disabled {
            opacity: 0.7;
            cursor: not-allowed;
        }

        .message {
            padding: 12px 14px;
            margin-bottom: 18px;
            border-left: 4px solid;
            border-radius: 4px;
            font-size: 14px;
            line-height: 1.45;
        }

        .error {
            border-left-color: var(--danger);
            background: rgba(214, 54, 56, 0.08);
            color: var(--text);
        }

        .success {
            border-left-color: var(--success);
            background: rgba(0, 138, 32, 0.08);
            color: var(--text);
        }

        .login-footer {
            margin-top: 20px;
            text-align: center;
            font-size: 14px;
        }

        .login-footer p {
            margin: 8px 0;
        }

        .login-footer a {
            display: inline-flex;
            align-items: center;
            min-height: 36px;
            padding: 4px 8px;
            color: var(--muted);
            text-decoration: none;
        }

        .login-footer a:hover,
        .login-footer a:focus-visible {
            color: var(--primary);
            text-decoration: underline;
        }
    </style>
    <?php
    if (function_exists('nx_render_plugin_design_assets')) {
        nx_render_plugin_design_assets('login');
    }
    nx_reg_do_action('nx_login_head');
    ?>
</head>
<body class="<?= htmlspecialchars($body_class_str, ENT_QUOTES, 'UTF-8') ?>">
    <main class="login-wrap">
        <div class="logo">
            <a class="nx-login-logo-link" href="https://nextifycms.in/" aria-label="Nextify CMS" title="Nextify CMS">
                <?php if (function_exists('nx_icon')): ?>
                    <?= nx_icon('nextify', 42) ?>
                <?php else: ?>
                    <span>Nextify</span>
                <?php endif; ?>
            </a>
        </div>

        <section class="login-panel" aria-label="Register">
            <?php if ($error !== ''): ?>
                <div class="message error" role="alert"><?= htmlspecialchars($error, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <?php if ($success !== ''): ?>
                <div class="message success" role="status"><?= htmlspecialchars($success, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>

            <?php if ($info !== ''): ?>
                <div class="message" role="status" style="border-left-color:var(--primary)"><?= htmlspecialchars($info, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
            <?php endif; ?>
            <?php foreach ($register_notices as $notice): ?>
                <div class="message <?= $notice['type'] === 'info' ? '' : $notice['type'] ?>" role="<?= $notice['type'] === 'error' ? 'alert' : 'status' ?>" <?= $notice['type'] === 'info' ? 'style="border-left-color:var(--primary)"' : '' ?>><?= htmlspecialchars($notice['message'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') ?></div>
            <?php endforeach; ?>

            <?php if ($registration_open): ?>
                <?php
                // Render provider controls outside the password form to avoid nested forms.
                ob_start();
                try {
                    nx_reg_do_action('nx_login_form');
                    nx_reg_do_action('nx_register_social_buttons');
                    $social_markup = ob_get_clean();
                } catch (Throwable $e) {
                    ob_end_clean();
                    error_log('[Nextify Register] Social login rendering failed.');
                    $social_markup = '';
                }
                if (trim($social_markup) !== ''):
                ?>
                    <div class="nx-register-social" style="margin-bottom:18px;">
                        <?= $social_markup /* Trusted active plugin markup. */ ?>
                    </div>
                <?php endif; ?>
                <form method="post" id="registerForm" novalidate>
                    <input type="hidden" name="nx_register_csrf" value="<?= htmlspecialchars($csrf_token, ENT_QUOTES, 'UTF-8') ?>">

                    <div class="field">
                        <label for="username"><?php nx_reg_label('Username'); ?></label>
                        <input
                            type="text"
                            id="username"
                            name="username"
                            value="<?= htmlspecialchars($username_val, ENT_QUOTES, 'UTF-8') ?>"
                            autocomplete="username"
                            autocapitalize="none"
                            autocorrect="off"
                            spellcheck="false"
                            required
                            autofocus
                        >
                    </div>

                    <div class="field">
                        <label for="email"><?php nx_reg_label('Email Address'); ?></label>
                        <input
                            type="email"
                            id="email"
                            name="email"
                            value="<?= htmlspecialchars($email_val, ENT_QUOTES, 'UTF-8') ?>"
                            autocomplete="email"
                            required
                        >
                    </div>

                    <div class="field">
                        <label for="display_name"><?php nx_reg_label('Display Name'); ?></label>
                        <input
                            type="text"
                            id="display_name"
                            name="display_name"
                            value="<?= htmlspecialchars($display_name_val, ENT_QUOTES, 'UTF-8') ?>"
                            autocomplete="name"
                            required
                        >
                    </div>

                    <div class="field">
                        <label for="password"><?php nx_reg_label('Password'); ?></label>
                        <div class="password-wrapper">
                            <input
                                type="password"
                                id="password"
                                name="password"
                                autocomplete="new-password"
                                required
                            >
                            <button
                                type="button"
                                class="toggle-password"
                                id="togglePassword"
                                aria-label="Show password"
                                aria-pressed="false"
                            ><?php nx_reg_label('Show'); ?></button>
                        </div>
                        <small class="field-hint"><?php nx_reg_label('Must be at least 8 characters long.'); ?></small>
                    </div>

                    <?php nx_reg_render_custom_fields($_POST); ?>

                    <div class="remember-row">
                        <label class="remember-label" for="remember">
                            <input type="checkbox" id="remember" name="remember" <?= isset($_POST['remember']) ? 'checked' : '' ?>>
                            <span><?php nx_reg_label('Remember Me'); ?></span>
                        </label>
                    </div>

                    <button type="button" class="more-details-btn" id="toggleMoreDetails" aria-expanded="false" aria-controls="moreDetails">
                        <span class="more-details-icon" aria-hidden="true"><?= nx_icon('user-add-outline', ['size'=>22, 'class'=>'', 'stroke'=>1.8]) ?></span>
                        <span class="more-details-copy"><strong><?php nx_reg_label('More Details'); ?></strong><small><?php nx_reg_label('Add optional profile information'); ?></small></span>
                        <?= nx_icon('chevron-down-outline', ['size'=>18, 'class'=>'more-details-chevron', 'stroke'=>2]) ?>
                    </button>

                    <div id="moreDetails" class="more-details-panel" hidden>
                        <div class="field">
                            <label for="first_name"><?php nx_reg_label('First Name'); ?></label>
                            <input type="text" id="first_name" name="first_name" value="<?= htmlspecialchars($optional_values['first_name'], ENT_QUOTES, 'UTF-8') ?>" autocomplete="given-name">
                        </div>

                        <div class="field">
                            <label for="last_name"><?php nx_reg_label('Last Name'); ?></label>
                            <input type="text" id="last_name" name="last_name" value="<?= htmlspecialchars($optional_values['last_name'], ENT_QUOTES, 'UTF-8') ?>" autocomplete="family-name">
                        </div>

                        <div class="field">
                            <label for="website"><?php nx_reg_label('Website'); ?></label>
                            <input type="url" id="website" name="website" value="<?= htmlspecialchars($optional_values['website'], ENT_QUOTES, 'UTF-8') ?>" placeholder="https://example.com" autocomplete="url">
                        </div>

                        <div class="field">
                            <label for="bio"><?php nx_reg_label('Bio'); ?></label>
                            <textarea id="bio" name="bio" placeholder="Tell us something about yourself..."><?= htmlspecialchars($optional_values['bio'], ENT_QUOTES, 'UTF-8') ?></textarea>
                        </div>

                        <div class="field">
                            <label for="facebook"><?php nx_reg_label('Facebook URL'); ?></label>
                            <input type="url" id="facebook" name="facebook" value="<?= htmlspecialchars($optional_values['facebook'], ENT_QUOTES, 'UTF-8') ?>" placeholder="https://facebook.com/username">
                        </div>

                        <div class="field">
                            <label for="twitter"><?php nx_reg_label('Twitter URL'); ?></label>
                            <input type="url" id="twitter" name="twitter" value="<?= htmlspecialchars($optional_values['twitter'], ENT_QUOTES, 'UTF-8') ?>" placeholder="https://twitter.com/username">
                        </div>

                        <div class="field">
                            <label for="linkedin"><?php nx_reg_label('LinkedIn URL'); ?></label>
                            <input type="url" id="linkedin" name="linkedin" value="<?= htmlspecialchars($optional_values['linkedin'], ENT_QUOTES, 'UTF-8') ?>" placeholder="https://linkedin.com/in/username">
                        </div>

                        <div class="field">
                            <label for="instagram"><?php nx_reg_label('Instagram URL'); ?></label>
                            <input type="url" id="instagram" name="instagram" value="<?= htmlspecialchars($optional_values['instagram'], ENT_QUOTES, 'UTF-8') ?>" placeholder="https://instagram.com/username">
                        </div>
                    </div>

                    <button type="submit" class="submit-button" id="submitBtn"><?php nx_reg_label('Register'); ?></button>
                </form>
            <?php else: ?>
                <div class="message error" role="alert"><?php nx_reg_label('User registration is currently disabled.'); ?></div>
            <?php endif; ?>
        </section>

        <footer class="login-footer">
            <p><a href="nx-login.php">&larr; Back to Login</a></p>
            <p><a href="index.php">&larr; Go to site</a></p>
        </footer>
    </main>

    <script>
        (function () {
            const togglePwd = document.getElementById('togglePassword');
            const pwdInput = document.getElementById('password');
            const toggleMore = document.getElementById('toggleMoreDetails');
            const moreDiv = document.getElementById('moreDetails');
            const form = document.getElementById('registerForm');
            const submitBtn = document.getElementById('submitBtn');

            if (togglePwd && pwdInput) {
                togglePwd.addEventListener('click', function () {
                    const isHidden = pwdInput.type === 'password';
                    pwdInput.type = isHidden ? 'text' : 'password';
                    togglePwd.textContent = isHidden ? 'Hide' : 'Show';
                    togglePwd.setAttribute('aria-pressed', String(isHidden));
                    togglePwd.setAttribute('aria-label', isHidden ? 'Hide password' : 'Show password');
                });
            }

            if (toggleMore && moreDiv) {
                toggleMore.addEventListener('click', function () {
                    const isOpen = toggleMore.getAttribute('aria-expanded') === 'true';
                    moreDiv.hidden = isOpen;
                    toggleMore.setAttribute('aria-expanded', String(!isOpen));
                });
            }

            if (form && submitBtn) {
                form.addEventListener('submit', function () {
                    submitBtn.disabled = true;
                    submitBtn.textContent = 'Creating account...';
                });
            }
        })();
    </script>
    <?php
    if (function_exists('nx_render_plugin_design_scripts')) {
        nx_render_plugin_design_scripts('login');
    }
    ?>
</body>
</html>