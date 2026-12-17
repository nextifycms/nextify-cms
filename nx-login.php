<?php
// Compatibility entry point. Canonical authentication route: /login.
require_once __DIR__ . '/nx-includes/auth/route.php';
nx_auth_legacy('login');
