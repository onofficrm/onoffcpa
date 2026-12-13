#!/usr/bin/env php
<?php
/**
 * 광고주 정리 CLI (주대성·이동훈·admin 유지)
 *
 * Usage:
 *   php scripts/cleanup-merchants-keep-only.php
 *   php scripts/cleanup-merchants-keep-only.php --dry-run
 */
$root = realpath(__DIR__ . '/..');
if ($root === false) {
    fwrite(STDERR, "Project root not found.\n");
    exit(1);
}

$_SERVER['REQUEST_METHOD'] = 'POST';
$_REQUEST['action'] = 'run';

chdir($root);
$_SERVER['SCRIPT_FILENAME'] = $root . '/plugin/linkconnect/install/cleanup_merchants_keep_only.php';
include $root . '/plugin/linkconnect/install/cleanup_merchants_keep_only.php';