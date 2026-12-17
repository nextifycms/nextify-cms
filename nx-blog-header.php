<?php
/** Nextify CMS - Frontend Bootstrap and Request Router. @package Nextify */

// 1. Installation and absolute path.
if (!is_file(__DIR__ . '/nx-config.php')) {
    $entry = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? '/index.php'));
    header('Location: ' . rtrim($entry, '/') . '/install.php', true, 302);
    exit;
}
require_once __DIR__ . '/nx-config.php';
if (!defined('NX_ABSPATH')) define('NX_ABSPATH', __DIR__ . '/');
$abspath = rtrim(NX_ABSPATH, '/\\') . '/';

// 2. Database and existing modules. Never expose exception details publicly.
try {
    require_once $abspath . 'nx-includes/db.php';
    $nx = nx_db_connect();
    if (!$nx) throw new RuntimeException('Database connection failed');
    if (($_GET['nx_conn_message']??'')==='1') {
        ini_set('display_errors','0');
        ob_start();
        require_once $abspath.'nx-admin/nx-connector-engine.php';
        try { nx_conn_message_receive(); }
        catch (Throwable $error) {
            error_log('[Nextify connector] receive: '.get_class($error).' in '.basename($error->getFile()).':'.$error->getLine());
            nx_conn_message_reply(503,['success'=>false,'error'=>'Remote messaging unavailable.']);
        }
    }
    if (function_exists('nx_prime_frontend_options')) nx_prime_frontend_options();
    require_once $abspath . 'nx-includes/functions.php';
    require_once $abspath . 'nx-includes/nx-helper.php';
    require_once $abspath . 'nx-includes/nx-settings.php';
    require_once $abspath . 'nx-includes/nx-post-related.php';
    $GLOBALS['nx_configured_active_theme']=(string)get_option('active_theme','');
    if (isset($_GET['nx_live_preview'])) {
        require_once $abspath.'nx-includes/nx-customizer.php';
        nx_cz_preview_begin();
    }
    nx_initialize_extensions();
} catch (Throwable $e) {
    error_log('Nextify bootstrap: ' . $e->getMessage());
    http_response_code(503);
    header('Retry-After: 60');
    exit('Service temporarily unavailable.');
}

// 3. Native request utilities.
if (!function_exists('nx_decode_route_slug')) {
    function nx_decode_route_slug(string $value): string {
        if (preg_match('/%(?![0-9a-f]{2})/i', $value)) return '';
        $value = rawurldecode($value);
        if (strlen($value) > 1024 || !preg_match('//u', $value)
            || preg_match('~[\x00-\x1F\x7F/\\\\]~u', $value)
            || in_array($value, ['.', '..'], true)) return '';
        return trim($value);
    }
}
function nx_frontend_bad_request(): void {
    http_response_code(400);
    header('Content-Type: text/plain; charset=UTF-8');
    exit('Invalid request.');
}
function nx_frontend_relative_path(string $uri, string $site): ?string {
    $path = parse_url($uri, PHP_URL_PATH);
    if (!is_string($path) || strlen($path) > 8192 || !str_starts_with($path, '/')) return null;
    $base = trim((string) parse_url($site, PHP_URL_PATH), '/');
    $rel = trim($path, '/');
    if ($base !== '') {
        if ($rel === $base) $rel = '';
        elseif (str_starts_with($rel, $base . '/')) $rel = substr($rel, strlen($base) + 1);
        else return null;
    }
    if ($rel === 'index.php') $rel = '';
    elseif (str_starts_with($rel, 'index.php/')) $rel = substr($rel, 10);
    $rel = trim($rel, '/');
    if ($rel !== '') foreach (explode('/', $rel) as $part) {
        if (nx_decode_route_slug($part) === '') return null;
    }
    return $rel;
}
function nx_frontend_page($value): int {
    return is_scalar($value) && preg_match('/^[0-9]{1,7}$/D', (string)$value)
        ? min(1000000, max(1, (int)$value)) : 1;
}
// 4. Validate request before API dispatch.
$site_url = (string)get_option('site_url', defined('NX_RUNTIME_SITE_URL') ? NX_RUNTIME_SITE_URL : '');
$rel = nx_frontend_relative_path((string)($_SERVER['REQUEST_URI'] ?? '/'), $site_url);
if ($rel === null) nx_frontend_bad_request();
$route_keys = ['slug','post','post_type','post_type_archive','category','tag','author','s','paged','preview','nx_live_preview'];
foreach ($route_keys as $key) {
    if (isset($_GET[$key]) && (!is_scalar($_GET[$key]) || strlen((string)$_GET[$key]) > 4096)) nx_frontend_bad_request();
}
if (function_exists('nx_rest_maybe_serve')) nx_rest_maybe_serve();

// 5. Resolve native routes. Pretty paths take precedence over query selectors.
$options = nx_permalink_rules();
$types = function_exists('get_post_types') && function_exists('get_post_type_object') ? get_post_types() : [];
$route = nx_frontend_route($rel, $options, is_array($types) ? $types : []);
if (function_exists('nx_apply_filters')) $route = nx_apply_filters('nx_frontend_route', $route, $rel);
if (!is_array($route)) nx_render_404();
// Redirect short aliases to the selected canonical permalink, without caching a
// destination that could change later. The default /p/ URL is served directly.
$isShort=!empty($route['_nx_short']);
unset($route['_nx_short']);
if ($isShort && in_array($_SERVER['REQUEST_METHOD']??'GET',['GET','HEAD'],true) && isset($route['post'],$route['post_type'])) {
    $post=nx_load_single_published_post(null,(int)$route['post'],(string)$route['post_type']);
    if ($post) {
        $destination=nx_seo_url(get_permalink($post));
        $destParts=parse_url($destination);
        $siteParts=parse_url($site_url);
        $destRel=$destination!=='' ? nx_frontend_relative_path($destination,$site_url) : null;
        if ($destination!=='' && is_array($destParts) && is_array($siteParts) && strcasecmp($destParts['host']??'',$siteParts['host']??'')===0
            && ($destParts['port']??null)===($siteParts['port']??null) && $destRel!==null && $destRel!==$rel
            && !headers_sent()) {
            $tracking=nx_short_tracking_query($_GET);
            if ($tracking!=='') {
                $parts=explode('#',$destination,2);
                $destination=$parts[0].(str_contains($parts[0],'?')?'&':'?').$tracking.(isset($parts[1])?'#'.$parts[1]:'');
            }
            header('Cache-Control: no-store');
            header('Location: '.$destination,true,302);
            exit;
        }
    }
}

if ($rel !== '') {
    foreach (['slug','post','post_type','post_type_archive','category','tag','author','s'] as $key) unset($_GET[$key]);
    $_GET = array_replace($_GET, $route);
}
if (isset($_GET['paged'])) $_GET['paged'] = nx_frontend_page($_GET['paged']);
if (isset($_GET['post']) && !preg_match('/^[1-9][0-9]{0,17}$/D', (string)$_GET['post'])) nx_frontend_bad_request();
$selectors = array_filter(['slug','post','category','tag','author','s','post_type_archive'], static fn($key)=>isset($_GET[$key]) && $_GET[$key] !== '');
if (count($selectors) > 1) nx_frontend_bad_request();
define('NX_FRONTEND_ROUTED', true);
if (function_exists('nx_do_action')) nx_do_action('nx_frontend_routed', $route, $rel);

// 6. Existing native theme dispatcher remains responsible for published content.
require_once $abspath . 'nx-includes/api/nx-errors.php';
$nx_recovery_theme = (string)get_option('active_theme','');
if (empty($GLOBALS['nx_live_preview_options']) && $nx_recovery_theme !== '' && nx_theme_compatibility(nx_get_theme_dir($nx_recovery_theme))) {
    if (!nx_extension_disable('theme',$nx_recovery_theme,'incompatible_version')) { http_response_code(503); exit('Theme recovery could not be saved.'); }
}
nx_load_theme();
