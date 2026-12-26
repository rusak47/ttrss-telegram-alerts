<?php

namespace Controls {
    function submit_tag($s) { return "<button>$s</button>"; }
}

namespace {
// Test: tg_chat_id persistence + automatic link event on save()
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

function __($str) { return $str; }

putenv("TG_ALERTS_ENDPOINT");
putenv("TG_ALERTS_TOKEN");

class UserHelper {
    const ACCESS_LEVEL_ADMIN = 10;
}

class Logger {
    public static function log($level, $msg) {}
}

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
    public static function get_all($uid) { return self::$rows; }
}

class FakeHost {
    public $storage = [];
    public ?FakePdo $pdo = null;
    public ?int $owner_uid = 1;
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

class FakePdo {
    public array $rows = [];
    function __construct(array $rows = []) { $this->rows = $rows; }
    function prepare(string $sql): FakeStatement { return new FakeStatement($this, $sql); }
    function queryResult(string $sql, array $params): ?array {
        if (strpos($sql, "SELECT content FROM ttrss_plugin_storage") !== false) {
            $uid = $params[0] ?? 0;
            $name = $params[1] ?? "";
            if (isset($this->rows[$uid][$name])) {
                return [["content" => $this->rows[$uid][$name]]];
            }
            return [];
        }
        if (strpos($sql, "UPDATE ttrss_plugin_storage") !== false) {
            $content = $params[0];
            $name = count($params) === 3 ? $params[2] : $params[1];
            $uid = count($params) === 3 ? (int)$params[1] : 0;
            $this->rows[$uid][$name] = $content;
            return null;
        }
        if (strpos($sql, "INSERT INTO ttrss_plugin_storage") !== false) {
            $name = count($params) === 3 ? $params[1] : $params[0];
            $content = count($params) === 3 ? $params[2] : $params[1];
            $uid = count($params) === 3 ? (int)$params[0] : 0;
            $this->rows[$uid][$name] = $content;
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
    function fetch(int $mode = 0): mixed { return $this->result ? ($this->result[0] ?? null) : null; }
}

require "/var/www/html/tt-rss/plugins.local/af_telegram_alerts/init.php";

// Subclass that intercepts outbound payloads via the http_post seam.
class LinkTestPlugin extends Af_Telegram_Alerts {
    public array $outbound = [];
    public int $next_status = 202;
    public function http_post(string $endpoint, string $token, string $payload): array {
        $this->outbound[] = json_decode($payload, true);
        return [$this->next_status, '{"ok":true}', ""];
    }
}

$host = new FakeHost();
$host->pdo = new FakePdo();
$tg = new LinkTestPlugin();
$hostProp = new ReflectionProperty('Af_Telegram_Alerts', 'host');
$hostProp->setAccessible(true);
$hostProp->setValue($tg, $host);

$saveRef = new ReflectionMethod($tg, 'save');
$saveRef->setAccessible(true);
$ftProp = new ReflectionProperty('Af_Telegram_Alerts', 'failure_timestamp');
$ftProp->setAccessible(true);
$rtProp = new ReflectionProperty('Af_Telegram_Alerts', 'recovery_timestamp');
$rtProp->setAccessible(true);

$_SESSION["uid"] = 7;

function call_save(LinkTestPlugin $tg, array $post) {
    global $saveRef;
    $_POST = $post;
    ob_start();
    $saveRef->invoke($tg);
    ob_end_clean();
}

// 1) Fresh save with chat ID: one link event, correct payload shape
$_POST = ["endpoint" => "http://x:8080/events", "token" => "t", "sync_labels" => "0",
          "notify_label" => "", "tg_chat_id" => "12345"];
call_save($tg, $_POST);
$link_events = array_values(array_filter($tg->outbound, fn($e) => ($e["event"] ?? "") === "link"));
assert(count($link_events) === 1, "fresh_chat_id_one_link_event");
assert($link_events[0]["chat_id"] === 12345, "chat_id_is_int");
assert($link_events[0]["owner_uid"] === 7, "owner_uid_is_session_uid");
$label_events = array_values(array_filter($tg->outbound, fn($e) => ($e["event"] ?? "") === "labels_sync"));
assert(count($label_events) === 1, "fresh_link_triggers_labels_sync");
assert($label_events[0]["owner_uid"] === 7, "labels_sync_owner_uid");
assert(isset($label_events[0]["available_labels"]), "labels_sync_has_available_labels");
assert($host->get($tg, "tg_chat_id") === "12345", "chat_id_persisted_to_host");
echo "PASS save_new_chat_id_sends_link\n";

// 2) Unchanged value: zero new link events
$n = count($tg->outbound);
call_save($tg, $_POST);
assert(count($tg->outbound) === $n, "unchanged_chat_id_no_event");
echo "PASS unchanged_chat_id_no_event\n";

// 3) value1 -> value2: one more link event
$_POST["tg_chat_id"] = "67890";
call_save($tg, $_POST);
$n = count($tg->outbound);
assert($tg->outbound[count($tg->outbound) - 1]["event"] === "link", "value2_sends_link");
assert($tg->outbound[count($tg->outbound) - 1]["chat_id"] === 67890, "value2_chat_id_correct");
echo "PASS value_change_sends_link\n";

// 4) link 409: success-equivalent, no outage timestamps written
$host->pdo = new FakePdo();
$host->set($tg, "failure_timestamp", null);
$host->set($tg, "recovery_timestamp", null);
$tg->next_status = 409;
$_POST["tg_chat_id"] = "11111";
$ft = $ftProp->getValue($tg);
$rt = $rtProp->getValue($tg);
call_save($tg, $_POST);
assert($ftProp->getValue($tg) === $ft, "409_no_failure_timestamp_written");
assert($rtProp->getValue($tg) === $rt, "409_no_recovery_timestamp_written");
echo "PASS link_409_no_outage_state\n";

// 5) link 202 while outage recorded: recovery timestamp IS set
$host->pdo = new FakePdo([7 => ["Af_Telegram_Alerts" => serialize([])]]);
$host->set($tg, "failure_timestamp", time() - 3600);
$host->set($tg, "recovery_timestamp", null);
$tg->next_status = 202;
$_POST["tg_chat_id"] = "22222";
call_save($tg, $_POST);
assert($ftProp->getValue($tg) !== null, "failure_timestamp_kept");
assert($rtProp->getValue($tg) !== null, "recovery_timestamp_set_after_202");
echo "PASS link_202_sets_recovery_when_outage\n";

// 6) Non-numeric chat ID: stored but no link event
$tg->outbound = [];
$tg->next_status = 202;
$host->pdo = new FakePdo();
$host->set($tg, "tg_chat_id", "22222");
$host->set($tg, "failure_timestamp", null);
$host->set($tg, "recovery_timestamp", null);
$_POST["tg_chat_id"] = "abc";
call_save($tg, $_POST);
assert($host->get($tg, "tg_chat_id") === "abc", "non_numeric_stored");
assert(count(array_filter($tg->outbound, fn($e) => ($e["event"] ?? "") === "link")) === 0, "non_numeric_no_link_event");
echo "PASS non_numeric_chat_id_no_event\n";

// 7) Missing POST key: stored value untouched, no event
$tg->outbound = [];
$host->set($tg, "tg_chat_id", "33333");
$_POST = ["endpoint" => "http://x:8080/events", "token" => "t", "sync_labels" => "0", "notify_label" => ""];
call_save($tg, $_POST);
assert($host->get($tg, "tg_chat_id") === "33333", "missing_key_keeps_stored_value");
assert(count($tg->outbound) === 0, "missing_key_no_event");
echo "PASS missing_post_key_keeps_value\n";

// 8) Global mode (TG_ALERTS_ENDPOINT set): link still uses session uid
putenv("TG_ALERTS_ENDPOINT=http://global-bridge:8080/events");
$host->pdo = new FakePdo([0 => ["Af_Telegram_Alerts" => serialize([])]]);
$host->set($tg, "tg_chat_id", "");
$tg->outbound = [];
$tg->next_status = 202;
$_POST["tg_chat_id"] = "44444";
call_save($tg, $_POST);
$gl = array_values(array_filter($tg->outbound, fn($e) => ($e["event"] ?? "") === "link"));
assert(count($gl) === 1, "global_mode_link_event_sent");
assert($gl[0]["owner_uid"] === 7, "global_mode_owner_uid_is_saving_user");
putenv("TG_ALERTS_ENDPOINT");
echo "PASS global_mode_link_owner_uid\n";

// 9) index() form: field always rendered, even when endpoint/token are env-driven
putenv("TG_ALERTS_ENDPOINT=http://env-bridge:8080/events");
putenv("TG_ALERTS_TOKEN=env-token");
$host->pdo = new FakePdo();
$_SESSION["access_level"] = 0; // non-admin: env hints/headers hidden, chat field must still show
$indexRef = new ReflectionMethod($tg, 'index');
$indexRef->setAccessible(true);
$host->set($tg, "tg_chat_id", "55555");
ob_start();
$indexRef->invoke($tg);
$html = ob_get_clean();
assert(strpos($html, 'name="tg_chat_id"') !== false, "chat_field_always_rendered");
assert(strpos($html, 'value="55555"') !== false, "chat_field_shows_stored_value");
putenv("TG_ALERTS_ENDPOINT");
putenv("TG_ALERTS_TOKEN");
echo "PASS chat_field_rendered_always\n";

// 10) hook_filter_triggered: no event when tg_chat_id empty; one event when set
$tg->outbound = [];
$host->set($tg, "notify_label", "test");
$host->set($tg, "tg_chat_id", "");
$resolveRef = new ReflectionMethod($tg, 'resolveConfig');
$resolveRef->setAccessible(true);
$resolveRef->invoke($tg);
$filterRef = new ReflectionMethod($tg, 'hook_filter_triggered');
$filterRef->setAccessible(true);
$article = ["guid" => "g", "title" => "T", "content" => "<p>body</p>", "link" => "http://l", "timestamp" => 1];
$actions = [["type" => "label", "param" => "test"]];
$filterRef->invoke($tg, 1, 7, $article, [], [], $actions);
assert(count($tg->outbound) === 0, "no_event_without_chat_id");
$host->set($tg, "tg_chat_id", "99999");
$resolveRef->invoke($tg);
$filterRef->invoke($tg, 1, 7, $article, [], [], $actions);
assert(count($tg->outbound) === 1, "event_sent_with_chat_id");
echo "PASS filter_triggered_requires_chat_id\n";

// 11) save() with sync_labels=1 and empty chat ID: no labels_sync event, flag stays 1 (not auto-unchecked)
$tg->outbound = [];
$host->pdo = new FakePdo();
$host->set($tg, "tg_chat_id", "");
$_POST = ["endpoint" => "http://x:8080/events", "token" => "t", "sync_labels" => "1",
          "notify_label" => "", "tg_chat_id" => ""];
call_save($tg, $_POST);
assert(count($tg->outbound) === 0, "no_labels_sync_without_chat_id");
assert($host->get($tg, "sync_labels") === "1", "sync_flag_not_unchecked_when_disabled");
echo "PASS labels_sync_requires_chat_id\n";

// 12) runResend per-user with empty chat ID: skipped
putenv("TG_ALERTS_ENDPOINT");
$host->pdo = new FakePdo([7 => ["Af_Telegram_Alerts" => serialize([
    "failure_timestamp" => time() - 3600,
    "recovery_timestamp" => time(),
    "notify_label" => "test",
    "tg_chat_id" => "",
])]]);
$runRef = new ReflectionMethod($tg, 'runResend');
$runRef->setAccessible(true);
$r = $runRef->invoke($tg, 7);
assert($r["skipped"] === true, "resend_skipped_without_chat_id");
assert(strpos($r["reason"], "No Telegram chat ID") !== false, "resend_skip_reason_mentions_chat_id");
echo "PASS resend_requires_chat_id\n";

// 13) index() hides sync/resend blocks completely when chat ID is empty
$host->pdo = new FakePdo();
$host->set($tg, "tg_chat_id", "");
$host->set($tg, "failure_timestamp", time() - 3600);
$host->set($tg, "notify_label", "test");
$resolveRef->invoke($tg);
ob_start();
$indexRef->invoke($tg);
$html = ob_get_clean();
assert(strpos($html, 'name="sync_labels"') === false, "sync_block_hidden_without_chat_id");
assert(strpos($html, 'Sync all labels once') === false, "sync_header_hidden");
assert(strpos($html, 'Resend unread articles') === false, "resend_block_hidden_without_chat_id");
assert(strpos($html, 'Recovery / Resend') === false, "recovery_header_hidden");
assert(strpos($html, 'name="tg_chat_id"') !== false, "chat_field_still_shown");
echo "PASS sync_and_recovery_blocks_hidden_without_chat_id\n";

// 14) chat ID only saved when link succeeds; not saved on failure
$host->pdo = new FakePdo();
$host->set($tg, "tg_chat_id", "");
$tg->outbound = [];
$tg->next_status = 202; // success case
$_POST = ["endpoint" => "http://x:8080/events", "token" => "t", "sync_labels" => "0",
          "notify_label" => "", "tg_chat_id" => "77777"];
call_save($tg, $_POST);
assert($host->get($tg, "tg_chat_id") === "77777", "chat_id_saved_on_202");
assert(count(array_filter($tg->outbound, fn($e) => ($e["event"] ?? "") === "link")) === 1, "link_sent_on_change");

// failure case: chat ID NOT saved
$host->pdo = new FakePdo();
$host->set($tg, "tg_chat_id", "");
$tg->outbound = [];
$tg->next_status = 500; // failure
$_POST["tg_chat_id"] = "88888";
call_save($tg, $_POST);
assert($host->get($tg, "tg_chat_id") === "", "chat_id_not_saved_on_500");
echo "PASS chat_id_saved_only_on_success\n";

// 15) "Send link event" button: appears only when chat ID is set
$host->pdo = new FakePdo();
$host->set($tg, "tg_chat_id", "12345");
$_SESSION["access_level"] = 0;
$indexRef = new ReflectionMethod($tg, 'index');
$indexRef->setAccessible(true);
ob_start();
$indexRef->invoke($tg);
$html = ob_get_clean();
assert(strpos($html, 'relink: "1"') !== false || strpos($html, 'Send link event') !== false, "link_button_shown_with_chat_id");
assert(strpos($html, 're-sends the link event') !== false, "link_button_has_help_text");

// button hidden when no chat ID
$host->set($tg, "tg_chat_id", "");
ob_start();
$indexRef->invoke($tg);
$html = ob_get_clean();
assert(strpos($html, 'Send link event') === false, "link_button_hidden_without_chat_id");
echo "PASS link_button_visibility\n";

// 16) relink button: reports real bridge result, not just "sent"
$host->pdo = new FakePdo();
$host->set($tg, "tg_chat_id", "12345");

// successful bridge response
$tg->next_status = 202;
$tg->next_body = '{"ok":true}';
$_POST = ["relink" => "1"];
$out = call_save($tg, $_POST);
$data = json_decode($out, true);
assert($data["success"] === true, "relink_reports_success_on_202");
assert($data["message"] === "Link event sent.", "relink_success_message");
assert($tg->outbound[count($tg->outbound)-1]["event"] === "link", "relink_sends_link_event");
assert($tg->outbound[count($tg->outbound)-2]["event"] === "labels_sync", "relink_triggers_labels_sync");

// bridge down (500)
$tg->next_status = 500;
$tg->next_body = '{"ok":false}';
$_POST = ["relink" => "1"];
$out = call_save($tg, $_POST);
$data = json_decode($out, true);
assert($data["success"] === false, "relink_reports_failure_on_500");
assert(strpos($data["message"], "bridge unavailable") !== false, "relink_failure_message");

echo "PASS relink_reports_bridge_result\n";

echo "ALL_OK\n";
}
