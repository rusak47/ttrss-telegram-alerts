<?php

namespace Controls {
    function submit_tag($s) { return "<button>$s</button>"; }
}

namespace {
    // Test: notify_label dropdown rendering and persistence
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
    public static $rows = [];
    public static $calls = 0;
    public static function get_all($uid) {
        self::$calls++;
        return self::$rows;
    }
}

class FakeHost {
    public $storage = [];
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

$indexRef = new ReflectionMethod($tg, 'index');
$indexRef->setAccessible(true);
$saveRef = new ReflectionMethod($tg, 'save');
$saveRef->setAccessible(true);

$_SESSION["uid"] = 1;

// save() persists notify_label (with HTML entity decoding for round-trip)
$_POST = [
    "endpoint" => "http://test:8080/events",
    "token_file" => "/tmp/token",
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

    echo "ALL_OK\n";
}
