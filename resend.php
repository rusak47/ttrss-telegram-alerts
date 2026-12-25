<?php
/*
 * resend.php — standalone auto-recovery / resend trigger for af_telegram_alerts.
 *
 * Runs outside backend.php / TT-RSS daemon (HOOK_UPDATE_TASK does not fire in
 * --daemon-loop), intended to be invoked periodically by an external scheduler
 * or the in-container background loop defined in scripts/updater_with_loop.sh.
 *
 * Mode detection: TG_ALERTS_ENDPOINT env var.
 *   - set         -> global mode, shared bridge, timestamps under uid 0
 *   - not set     -> per-user mode, timestamps per user's plugin_storage row
 *
 * Output: JSON to stdout.
 *
 * Usage (inside ttrss-app container):
 *   TG_ALERTS_ENDPOINT=http://telegram-alerts:8080/events \
 *   TG_ALERTS_TOKEN=... php85 plugins.local/af_telegram_alerts/resend.php
 */

define('DISABLE_SESSIONS', true);

$ttrss_root = dirname(dirname(__DIR__));
chdir($ttrss_root);
require_once $ttrss_root . '/include/autoload.php';

// Skip Config::sanity_check() — it exits(1) on unwritable cache dirs in CLI,
// which blocks resend.  We don't need the cache dirs for this script.

// Establish DB connection.
Db::pdo();

$host = PluginHost::getInstance();
$_SESSION ??= [];
$host->load("Af_Telegram_Alerts", PluginHost::KIND_ALL, 0);

$plugins = $host->get_plugins();
$plugin = $plugins["Af_Telegram_Alerts"] ?? null;

if (!$plugin) {
    fwrite(STDERR, "Af_Telegram_Alerts plugin not found\n");
    exit(1);
}

$is_global = getenv("TG_ALERTS_ENDPOINT") !== false && getenv("TG_ALERTS_ENDPOINT") !== "";

if ($is_global) {
    $result = $plugin->runResend(null);
    echo json_encode($result) . "\n";
} else {
    // Per-user mode: iterate every user that has an outage recorded.
    $pdo = $host->get_pdo();
    $sth = $pdo->query("SELECT DISTINCT owner_uid FROM ttrss_plugin_storage WHERE name = 'Af_Telegram_Alerts'");
    $uids = $sth->fetchAll(PDO::FETCH_COLUMN);

    $results = [];
    foreach ($uids as $uid) {
        $r = $plugin->runResend((int)$uid);
        $results[] = ["owner_uid" => (int)$uid] + $r;
    }
    echo json_encode($results) . "\n";
}
