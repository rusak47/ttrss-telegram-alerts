<?php

namespace Controls {
    function submit_tag($s) { return "<button>$s</button>"; }
}

namespace {
    // Test: notify_label dropdown rendering and persistence
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

    function __($str) { return $str; }

    // Ensure no stale env state
    putenv("TG_ALERTS_ENDPOINT");
    putenv("TG_ALERTS_TOKEN");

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
    public static $rows = [];
    public static $calls = 0;
    public static function get_all($uid) {
        self::$calls++;
        return self::$rows;
    }
}

class UserHelper {
    const ACCESS_LEVEL_ADMIN = 10;
}

class FakeHost {
    public $storage = [];
    public ?FakePdo $pdo = null;
    public ?int $owner_uid = 1;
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
    function get_pdo() {
        if ($this->pdo === null) throw new RuntimeException("PDO not set in FakeHost");
        return $this->pdo;
    }
    function get_owner_uid(): ?int { return $this->owner_uid; }
}

// Mock PDO that maps ttrss_plugin_storage rows by (owner_uid, name) so the
// plugin's global storage helpers work in tests without a real DB.
class FakePdo {
    public array $rows = []; // [uid][name] => serialized content
    public array $execs = [];
    function __construct(array $rows = []) { $this->rows = $rows; }
    function prepare(string $sql): FakeStatement { return new FakeStatement($this, $sql); }
    function queryResult(string $sql, array $params): ?array {
        // SELECT DISTINCT owner_uid FROM ttrss_plugin_storage WHERE name = ?
        if (strpos($sql, "SELECT DISTINCT owner_uid FROM ttrss_plugin_storage") !== false) {
            $name = $params[0];
            $uids = [];
            foreach ($this->rows as $uid => $names) {
                if (isset($names[$name])) {
                    $uids[] = ["owner_uid" => (string)$uid];
                }
            }
            return $uids;
        }
        // SELECT content FROM ttrss_plugin_storage WHERE owner_uid = 0 AND name = ?
        if (strpos($sql, "SELECT content FROM ttrss_plugin_storage WHERE owner_uid = 0") !== false) {
            $name = $params[0];
            if (isset($this->rows[0][$name])) {
                return [["content" => $this->rows[0][$name]]];
            }
            return [];
        }
        // SELECT content FROM ttrss_plugin_storage WHERE owner_uid = ? AND name = ?
        if (strpos($sql, "SELECT content FROM ttrss_plugin_storage") !== false) {
            [$uid, $name] = $params;
            if (isset($this->rows[$uid][$name])) {
                return [["content" => $this->rows[$uid][$name]]];
            }
            return [];
        }
        // SELECT 1 FROM ttrss_plugin_storage WHERE owner_uid = 0 AND name = ? LIMIT 1
        if (strpos($sql, "SELECT 1 FROM ttrss_plugin_storage") !== false) {
            [$uid, $name] = $params;
            return isset($this->rows[$uid][$name]) ? [["1" => 1]] : [];
        }
        // UPDATE / INSERT / DELETE: record and mutate
        $this->execs[] = [$sql, $params];
        if (strpos($sql, "UPDATE ttrss_plugin_storage") !== false) {
            // NEW form: [$content, $owner_uid, $name]; OLD form: [$content, $name]
            $content = $params[0];
            $name = count($params) === 3 ? $params[2] : $params[1];
            $uid = count($params) === 3 ? (int)$params[1] : 0;
            $this->rows[$uid][$name] = $content;
            return null;
        }
        if (strpos($sql, "INSERT INTO ttrss_plugin_storage") !== false) {
            // NEW form: [$owner_uid, $name, $content]; OLD form: [$name, $content]
            $name = count($params) === 3 ? $params[1] : $params[0];
            $content = count($params) === 3 ? $params[2] : $params[1];
            $uid = count($params) === 3 ? (int)$params[0] : 0;
            $this->rows[$uid][$name] = $content;
            return null;
        }
        if (strpos($sql, "DELETE FROM ttrss_plugin_storage") !== false) {
            [$uid, $name] = $params;
            unset($this->rows[$uid][$name]);
            return null;
        }
        return null;
    }
}
class FakeStatement {
    public $pdo;
    public string $sql;
    public array $params = [];
    public ?array $result = null;
    function __construct(FakePdo $pdo, string $sql) { $this->pdo = $pdo; $this->sql = $sql; }
    function execute(array $params = []): bool {
        $this->params = $params;
        $this->result = $this->pdo->queryResult($this->sql, $params);
        return true;
    }
    function fetchAll(int $mode = 0): array { return $this->result ?: []; }
    function fetch(int $mode = 0): mixed { return $this->result ? ($this->result[0] ?? null) : null; }
    function rowCount(): int { return $this->result ? count($this->result) : 0; }
}

require "/var/www/html/tt-rss/plugins.local/af_telegram_alerts/init.php";

$host = new FakeHost();
$tg = new Af_Telegram_Alerts();
$hostProp = new ReflectionProperty($tg, 'host');
$hostProp->setAccessible(true);
$hostProp->setValue($tg, $host);

$indexRef = new ReflectionMethod($tg, 'index');
$indexRef->setAccessible(true);
$saveRef = new ReflectionMethod($tg, 'save');
$saveRef->setAccessible(true);

$_SESSION["uid"] = 1;

// save() persists notify_label (with HTML entity decoding for round-trip)
$_POST = [
    "endpoint" => "http://test:8080/events",
    "token_file" => "/tmp/token",
    "token" => "test-token",
    "sync_labels" => "0",
    "debug" => "0",
    "notify_label" => "important",
];
ob_start();
$saveRef->invoke($tg);
ob_end_clean();
assert($host->get($tg, "notify_label") === "important", "save_persists_notify_label");
echo "PASS save_persists_notify_label\n";

// save() HTML-decodes escaped caption on round-trip
$_POST["notify_label"] = "B &lt;tag&gt; &amp; &quot;quote&quot;";
ob_start();
$saveRef->invoke($tg);
ob_end_clean();
assert($host->get($tg, "notify_label") === "B <tag> & \"quote\"", "save_decodes_html_entities");
echo "PASS save_decodes_html_entities\n";

// save() empty selection persists empty string
$_POST["notify_label"] = "";
ob_start();
$saveRef->invoke($tg);
ob_end_clean();
assert($host->get($tg, "notify_label") === "", "save_persists_empty_notify_label");
echo "PASS save_persists_empty_notify_label\n";

// index() renders dropdown with labels and correct selection
$host->set($tg, "notify_label", "B <tag> & \"quote\"");
Labels::$rows = [
    ["id" => 1, "caption" => "A label"],
    ["id" => 2, "caption" => "B <tag> & \"quote\""],
    ["id" => 3, "caption" => ""],
];
ob_start();
$indexRef->invoke($tg);
$html = ob_get_clean();
assert(strpos($html, 'name="notify_label"') !== false, "index_renders_select");
assert(strpos($html, 'value="A label"') !== false, "index_lists_caption");
assert(strpos($html, 'value="B &lt;tag&gt; &amp; &quot;quote&quot;"') !== false, "index_escapes_caption");
assert(strpos($html, '<option value=""') !== false, "index_has_empty_option");
preg_match_all('/<option([^>]*)>/', $html, $m);
$selected = array_values(array_filter($m[1], fn($a) => strpos($a, 'selected') !== false));
assert(count($selected) === 1, "exactly_one_selected");
assert(strpos($selected[0], 'B &lt;tag&gt; &amp; &quot;quote&quot;') !== false, "correct_caption_selected");
assert(strpos($html, 'No labels available') === false, "no_hint_when_labels_exist");
echo "PASS index_renders_dropdown\n";

// index() with no labels: hint shown, only empty option
Labels::$rows = [];
ob_start();
$indexRef->invoke($tg);
$html = ob_get_clean();
assert(strpos($html, 'No labels available') !== false, "hint_shown_when_empty");
preg_match_all('/<option/', $html, $m2);
assert(count($m2[0]) === 1, "only_empty_option_when_no_labels");
echo "PASS index_handles_empty_labels\n";

// index() without session uid: skips Labels::get_all
$before = Labels::$calls;
unset($_SESSION["uid"]);
ob_start();
$indexRef->invoke($tg);
$html = ob_get_clean();
assert(Labels::$calls === $before, "skips_get_all_without_uid");
assert(strpos($html, 'name="notify_label"') !== false, "still_renders_select");
echo "PASS index_handles_missing_uid\n";

// flat-string Labels stub (as in settings_check.php) still works
$_SESSION["uid"] = 1;
Labels::$rows = ["label-1", "label-2"];
ob_start();
$indexRef->invoke($tg);
$html = ob_get_clean();
assert(strpos($html, 'value="label-1"') !== false, "flat_string_labels_work");
echo "PASS index_handles_flat_string_labels\n";

// build_notify_event extracts article notification logic
$article = [
    "guid" => "test-guid",
    "title" => "Test Title",
    "content" => "<p>Test content</p>",
    "link" => "https://example.com",
    "timestamp" => 1234567890,
];
$notify_label = "test";
$labels = ["test" => "test", "other" => "other"];
$buildRef = new ReflectionMethod($tg, 'build_notify_event');
$buildRef->setAccessible(true);
$event = $buildRef->invoke($tg, 1, 1, $article, [], [], $labels);
assert($event["event"] === "article_labels_matched", "build_event_has_event_type");
assert($event["article"]["guid"] === "test-guid", "build_event_includes_guid");
assert($event["article"]["title"] === "Test Title", "build_event_includes_title");
assert(in_array("test", $event["labels"]), "build_event_includes_labels");
echo "PASS build_notify_event\n";

// handleResend returns no outage message when failure_timestamp is null
$host->set($tg, "failure_timestamp", null);
$host->set($tg, "notify_label", "test");
$host->pdo = new FakePdo([]); // no uid-1 row => no outage
$_SESSION["uid"] = 1;
$_POST = ["resend" => "1"];
ob_start();
$saveRef->invoke($tg);
$resp = json_decode(ob_get_clean(), true);
assert($resp["message"] === "No outage recorded", "resend_handles_no_failure");
echo "PASS resend_handles_no_failure\n";

// handleResend with empty notify_label logs warning and returns
$host->pdo = new FakePdo([1 => ["Af_Telegram_Alerts" => serialize(["notify_label" => "", "failure_timestamp" => time() - 3600])]]);
$host->set($tg, "failure_timestamp", time() - 3600);
$host->set($tg, "last_resend_at", null);
$host->set($tg, "notify_label", "");
$_POST = ["resend" => "1"];
ob_start();
$saveRef->invoke($tg);
$resp = json_decode(ob_get_clean(), true);
assert($resp["message"] === "No notify_label selected — resend skipped.", "resend_empty_label_warns");
echo "PASS resend_empty_label_warns\n";

// index() shows resend button whenever failure_timestamp is set (no "already resent" gating)
$host->set($tg, "failure_timestamp", time() - 3600);
$host->set($tg, "last_resend_at", time());
$host->set($tg, "notify_label", "test");
Labels::$rows = [["id" => 1, "caption" => "test"]];
ob_start();
$indexRef->invoke($tg);
$html = ob_get_clean();
assert(strpos($html, 'Resend unread articles') !== false, "resend_button_shown_when_failure_timestamp");
echo "PASS resend_button_shown_when_failure_timestamp\n";

// index() hides resend button when no failure recorded
    $host->set($tg, "failure_timestamp", null);
    ob_start();
    $indexRef->invoke($tg);
    $html = ob_get_clean();
    assert(strpos($html, 'Resend unread articles') === false, "resend_button_hidden_when_no_failure");
    echo "PASS resend_button_hidden_when_no_failure\n";

// TG_ALERTS_TOKEN env var takes precedence and hides the token field
putenv("TG_ALERTS_TOKEN=env-secret-token");
ob_start();
$indexRef->invoke($tg);
$html = ob_get_clean();
assert(strpos($html, 'Set via TG_ALERTS_TOKEN') !== false, "token_from_env_shows_hint");
assert(strpos($html, 'name="token"') === false, "token_field_hidden_when_env");
$tokenProp = new ReflectionProperty($tg, 'token');
$tokenProp->setAccessible(true);
assert($tokenProp->getValue($tg) === "env-secret-token", "token_value_from_env");

// save() does not overwrite per-user token when env token is in use
$host->set($tg, "token", "stale-value");
$_POST = ["token" => "user-typed-token", "endpoint" => "http://x", "notify_label" => ""];
ob_start();
$saveRef->invoke($tg);
ob_end_clean();
assert($host->get($tg, "token") === "stale-value", "save_skips_token_when_env");

// without env token, the field renders and save() persists it
putenv("TG_ALERTS_TOKEN");
ob_start();
$indexRef->invoke($tg);
$html = ob_get_clean();
assert(strpos($html, 'name="token"') !== false, "token_field_shown_without_env");
assert(strpos($html, 'Set via TG_ALERTS_TOKEN') === false, "no_env_hint_without_env");
$_POST = ["token" => "user-typed-token", "endpoint" => "http://x", "notify_label" => ""];
ob_start();
$saveRef->invoke($tg);
ob_end_clean();
assert($host->get($tg, "token") === "user-typed-token", "save_persists_token_without_env");
echo "PASS token_env_var_behavior\n";

// TG_ALERTS_ENDPOINT env var hides the endpoint field
putenv("TG_ALERTS_ENDPOINT=http://env-bridge:9999/events");
$host->pdo = new FakePdo();
ob_start();
$indexRef->invoke($tg);
$html = ob_get_clean();
assert(strpos($html, 'Set via TG_ALERTS_ENDPOINT') !== false, "endpoint_from_env_shows_hint");
assert(strpos($html, 'name="endpoint"') === false, "endpoint_field_hidden_when_env");
$epProp = new ReflectionProperty($tg, 'endpoint');
$epProp->setAccessible(true);
assert($epProp->getValue($tg) === "http://env-bridge:9999/events", "endpoint_value_from_env");

// save() does not overwrite per-user endpoint when env endpoint is in use
$host->pdo = new FakePdo();
$host->set($tg, "endpoint", "stale-value");
$_POST = ["endpoint" => "user-typed-endpoint", "notify_label" => ""];
ob_start();
$saveRef->invoke($tg);
ob_end_clean();
assert($host->get($tg, "endpoint") === "stale-value", "save_skips_endpoint_when_env");

// without env endpoint, the field renders and save() persists it
putenv("TG_ALERTS_ENDPOINT");
ob_start();
$indexRef->invoke($tg);
$html = ob_get_clean();
assert(strpos($html, 'name="endpoint"') !== false, "endpoint_field_shown_without_env");
assert(strpos($html, 'Set via TG_ALERTS_ENDPOINT') === false, "no_endpoint_env_hint");
$_POST = ["endpoint" => "user-typed-endpoint", "notify_label" => ""];
ob_start();
$saveRef->invoke($tg);
ob_end_clean();
assert($host->get($tg, "endpoint") === "user-typed-endpoint", "save_persists_endpoint_without_env");
echo "PASS endpoint_env_var_behavior\n";

// Env-var hint and token field are admin-only; endpoint value shown to admins
putenv("TG_ALERTS_TOKEN=env-secret-token");
putenv("TG_ALERTS_ENDPOINT=http://env-bridge:9999/events");
$_SESSION["access_level"] = 0; // non-admin
ob_start();
$indexRef->invoke($tg);
$html = ob_get_clean();
assert(strpos($html, 'Bridge token:') === false, "token_header_hidden_for_non_admin");
assert(strpos($html, 'Set via TG_ALERTS_TOKEN') === false, "token_hint_hidden_for_non_admin");
assert(strpos($html, 'Bridge endpoint URL:') === false, "endpoint_header_hidden_for_non_admin");
assert(strpos($html, 'name="token"') === false, "token_field_hidden_for_non_admin");
assert(strpos($html, 'name="endpoint"') === false, "endpoint_field_hidden_for_non_admin");

// admin sees the endpoint value and token hint
$_SESSION["access_level"] = UserHelper::ACCESS_LEVEL_ADMIN;
ob_start();
$indexRef->invoke($tg);
$html = ob_get_clean();
assert(strpos($html, 'Bridge endpoint URL:') !== false, "endpoint_header_shown_for_admin");
assert(strpos($html, 'http://env-bridge:9999/events') !== false, "endpoint_value_shown_for_admin");
assert(strpos($html, 'Bridge token:') !== false, "token_header_shown_for_admin");
assert(strpos($html, 'Set via TG_ALERTS_TOKEN') !== false, "token_hint_shown_for_admin");
echo "PASS admin_only_visibility\n";

// back to non-admin without env for subsequent clean state
putenv("TG_ALERTS_TOKEN");
putenv("TG_ALERTS_ENDPOINT");
$_SESSION["access_level"] = 0;

$resolveRef = new ReflectionMethod($tg, 'resolveConfig');
$resolveRef->setAccessible(true);

// TG_ALERTS_DEBUG enables debug without UI checkbox
putenv("TG_ALERTS_DEBUG=1");
$idxProp = new ReflectionProperty($tg, 'debug_enabled');
$idxProp->setAccessible(true);
$resolveRef->invoke($tg);
assert($idxProp->getValue($tg) === true, "debug_enabled_via_env_1");

putenv("TG_ALERTS_DEBUG=true");
$resolveRef->invoke($tg);
assert($idxProp->getValue($tg) === true, "debug_enabled_via_env_true");

putenv("TG_ALERTS_DEBUG=0");
$resolveRef->invoke($tg);
assert($idxProp->getValue($tg) === false, "debug_disabled_via_env_0");

putenv("TG_ALERTS_DEBUG"); // empty/unset
$resolveRef->invoke($tg);
assert($idxProp->getValue($tg) === false, "debug_disabled_when_no_env");
echo "PASS debug_env_var_behavior\n";

// ---- Global mode (TG_ALERTS_ENDPOINT set) ----
putenv("TG_ALERTS_ENDPOINT=http://global-bridge:8080/events");

$gmProp = new ReflectionProperty($tg, 'is_global_mode');
$gmProp->setAccessible(true);

// In global mode timestamps live under uid 0 (system user).
$fakePdo = new FakePdo([0 => ["Af_Telegram_Alerts" => serialize(["failure_timestamp" => 1000000000])]]);
$host->pdo = $fakePdo;
$resolveRef->invoke($tg);
assert($gmProp->getValue($tg) === true, "global_mode_detected_from_env");

// Failure timestamp read from uid 0 row
$glob = $fakePdo->rows[0]["Af_Telegram_Alerts"] ? unserialize($fakePdo->rows[0]["Af_Telegram_Alerts"]) : [];
assert(($glob["failure_timestamp"] ?? null) === 1000000000, "global_mode_reads_uid0_failure");

// The in-memory property reflects the uid0 value
$ftProp = new ReflectionProperty($tg, 'failure_timestamp');
$ftProp->setAccessible(true);
assert($ftProp->getValue($tg) === 1000000000, "global_mode_reads_failure_from_uid0");

// Missing uid0 row => null
$fakePdo2 = new FakePdo([]);
$host->pdo = $fakePdo2;
$resolveRef->invoke($tg);
assert($ftProp->getValue($tg) === null, "global_mode_null_when_no_uid0_row");

// No env -> back to per-user mode
putenv("TG_ALERTS_ENDPOINT");
$host->pdo = null;
$resolveRef->invoke($tg);
assert($gmProp->getValue($tg) === false, "global_mode_off_without_env");

echo "PASS global_mode_storage\n";

// ---- runResend() core logic (CLI-compatible) ----
$runRef = new ReflectionMethod($tg, 'runResend');
$runRef->setAccessible(true);

// Global mode: no outage in uid0 row => skipped
putenv("TG_ALERTS_ENDPOINT=http://global-bridge:8080/events");
$host->pdo = new FakePdo([]);
$resolveRef->invoke($tg);
$r = $runRef->invoke($tg, null);
assert($r["skipped"] === true && $r["reason"] === "No outage recorded", "runresend_global_no_outage");
assert($r["sent"] === 0 && $r["failed"] === 0, "runresend_global_no_outage_zero");
echo "PASS runresend_global_no_outage\n";

// Global mode: outage present but users have no notify_label => skipped_users array
// uid 0 (system) excluded even if it has no notify_label
$host->pdo = new FakePdo([
    0 => ["Af_Telegram_Alerts" => serialize(["failure_timestamp" => time() - 3600, "recovery_timestamp" => time()])],
    1 => ["Af_Telegram_Alerts" => serialize(["notify_label" => ""])],
]);
$resolveRef->invoke($tg);
$r = $runRef->invoke($tg, null);
assert($r["skipped"] === false, "runresend_global_processes_despite_skip");
assert(isset($r["skipped_users"]), "runresend_global_has_skipped_users_array");
assert(count($r["skipped_users"]) === 1 && $r["skipped_users"][0]["owner_uid"] === 1, "runresend_global_excludes_uid0");
echo "PASS runresend_global_iterates_users\n";

// Per-user mode: no row for uid => skipped
putenv("TG_ALERTS_ENDPOINT");
$host->pdo = new FakePdo([]);
$resolveRef->invoke($tg);
$r = $runRef->invoke($tg, 5);
assert($r["skipped"] === true && $r["reason"] === "No outage recorded", "runresend_peruser_no_outage");
echo "PASS runresend_peruser_no_outage\n";

// Per-user mode: outage + no notify_label => skipped, notify_label read from storage
$host->pdo = new FakePdo([5 => ["Af_Telegram_Alerts" => serialize(["failure_timestamp" => time() - 3600, "recovery_timestamp" => time(), "notify_label" => ""])]]);
$resolveRef->invoke($tg);
$r = $runRef->invoke($tg, 5);
assert($r["skipped"] === true && $r["reason"] === "No notify_label selected — resend skipped.", "runresend_peruser_no_label");
echo "PASS runresend_peruser_no_label\n";

// restore clean state
putenv("TG_ALERTS_ENDPOINT");
$host->pdo = null;

echo "ALL_OK\n";
}
