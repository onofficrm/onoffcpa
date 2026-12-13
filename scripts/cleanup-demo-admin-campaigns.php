#!/usr/bin/env php
<?php
/**
 * 데모광고주·admin 광고상품 정리 CLI
 *
 * Usage:
 *   php scripts/cleanup-demo-admin-campaigns.php
 *   php scripts/cleanup-demo-admin-campaigns.php --dry-run
 */
$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Project root not found.\n");
    exit(1);
}

$_SERVER['REQUEST_METHOD'] = 'POST';
$_REQUEST['action'] = 'run';

chdir($root);
$_SERVER['SCRIPT_FILENAME'] = $root . '/plugin/linkconnect/install/cleanup_demo_admin_campaigns.php';
include $root . '/plugin/linkconnect/install/cleanup_demo_admin_campaigns.php';