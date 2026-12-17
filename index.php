<?php
/**
 * Front to the Nextify CMS application.
 *
 * @package Nextify
 */

// Define absolute path
define('NX_ABSPATH', __DIR__ . '/');

require_once NX_ABSPATH . 'nx-includes/auth/route.php';
if ($nx_auth_handler = nx_auth_maybe_dispatch()) { require $nx_auth_handler; exit; }

// Tell Nextify to load theme
define('NX_USE_THEMES', true);

// Load the CMS bootstrap
require_once NX_ABSPATH . 'nx-blog-header.php';