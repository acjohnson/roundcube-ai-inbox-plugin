<?php

/**
 * Loads the real Roundcube framework, so the plugin runs against the actual
 * html and database classes rather than stand-ins.
 *
 * Set ROUNDCUBE_DIR to a Roundcube source checkout. Defaults to the install
 * this plugin sits in (plugins/ai_inbox/).
 */

$roundcube = getenv('ROUNDCUBE_DIR') ?: dirname(__DIR__, 4);

if (!is_file($roundcube . '/program/lib/Roundcube/bootstrap.php')) {
    fwrite(STDERR, "Roundcube not found in '$roundcube'. Set ROUNDCUBE_DIR to a Roundcube source checkout.\n");
    exit(1);
}

// Keep the tests away from the configuration of a real install
define('RCUBE_CONFIG_DIR', __DIR__ . '/config/');

require_once $roundcube . '/program/lib/Roundcube/bootstrap.php';
require_once dirname(__DIR__, 2) . '/ai_inbox.php';
