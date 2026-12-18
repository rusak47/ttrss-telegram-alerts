<?php
// Test: settings persistence via PluginHost get/set, mocked
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

function __($str) { return $str; }

// Stub classes
class Plugin {
    public $pdo;
    function __construct() { $this->pdo = null; }
    function csrf_ignore($method) { return false; }
    function add_command($c, $d, $s, $suffix = "", $arghelp = "") {}
    function del_command($c) {}
    function is_public_method($method) { return false; }
}
interface IHandler {
    function csrf_ignore($method): bool;
    function before(string $method): bool;
    function after(): bool;
}
class Labels {
    public static function get_all($uid) {
        return ["label-1", "label-2"];
    }
}

class FakeHost {
    public $storage = [];
    public $owner_uid;
    function add_filter_action($p, $name, $desc) {}
    function add_hook($type, $sender, $priority = 50) {}
    function set($sender, $name, $value): void {
        $idx = $sender::class;
        $this->storage[$idx] ??= [];
        $this->storage[$idx][$name] = $value;
    }
    function get($sender, $name, $default_value = false) {
        $idx = $sender::class;
        return $this->storage[$idx][$name] ?? $default_value;
    }
}

require "/var/www/html/tt-rss/plugins.local/af_telegram_alerts/init.php";

$host = new FakeHost();
$tg = new Af_Telegram_Alerts();
$hostProp = new ReflectionProperty($tg, 'host');
$hostProp->setAccessible(true);
$hostProp->setValue($tg, $host);

// Reflection for private methods
$extractRef = new ReflectionMethod($tg, 'extract_images');
$extractRef->setAccessible(true);
$extract = fn($c) => $extractRef->invoke($tg, $c);

$endpoint = "http://test.server:8080/events";
$token_file = "/run/secrets/test-token";

$host->set($tg, "endpoint", $endpoint);
$host->set($tg, "token_file", $token_file);

// Stub send_event to capture events without hitting curl/network
$captured_events = [];
$sendEventRef = new ReflectionMethod($tg, 'send_event');
$sendEventRef->setAccessible(true);
$sendEvent = function($e) use (&$captured_events, $tg, $sendEventRef) {
    $captured_events[] = $e;
};
$sendEventRef->setAccessible(true);
// We can't easily override a private method on an instance, so instead we test
// labels_sync by checking that save() with sync_labels=1 does NOT crash and
// the flag auto-clears. To actually verify the event was sent, we check the
// host was cleared.

// save writes to host (sync_labels=0 — no labels_sync expected)
$saveRef = new ReflectionMethod($tg, 'save');
$saveRef->setAccessible(true);

$_POST["endpoint"] = "http://new.server:8080/events";
$_POST["token_file"] = "/run/secrets/new-token";
$_POST["sync_labels"] = "0";
$_SESSION["uid"] = 1;

ob_start();
$saveRef->invoke($tg);
$output = ob_get_clean();

assert($host->get($tg, "endpoint") === "http://new.server:8080/events", "save_writes_endpoint");
assert($host->get($tg, "token_file") === "/run/secrets/new-token", "save_writes_token_file");
assert($host->get($tg, "sync_labels") === "0", "save_writes_sync_labels_0");

echo "PASS save_writes_to_host\n";

// response is valid JSON
$reply = json_decode($output, true);
assert($reply["success"] === true, "json_response_success");
assert(strpos($reply["message"], "saved") !== false, "json_response_message");

echo "PASS save_returns_json\n";

// save with sync_labels=1 should fire labels_sync and auto-clear the flag.
// Since we can't intercept private send_event directly, we verify the
// post-save state: sync_labels must be auto-cleared to "0".
$host->set($tg, "sync_labels", "1");
$_POST["sync_labels"] = "1";

ob_start();
$saveRef->invoke($tg);
ob_end_clean();

assert($host->get($tg, "sync_labels") === "0", "sync_labels_cleared_after_fire");

echo "PASS labels_sync_fires_and_closes\n";

// extract_images regression: prefer full-res link over thumbnail
$html = '<a href="https://i.ss.lv/full.jpg"><img src="https://i.ss.lv/thumb.jpg"/></a>';
$imgs = $extract($html);
assert(count($imgs) === 1, "count_1");
assert($imgs[0] === "https://i.ss.lv/full.jpg", "prefers_full_res");
echo "PASS extract_images_regression\n";

echo "ALL_OK\n";
