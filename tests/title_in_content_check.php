<?php
// af_telegram_alerts tests for title-in-content comparison
// Run: docker exec ttrss-app php -d zend.assertions=1 -d assert.exception=1 \
//   /var/www/html/tt-rss/plugins.local/af_telegram_alerts/tests/title_in_content_check.php

error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

class Plugin {}
class PluginHost {
    const HOOK_FILTER_TRIGGERED = 'hook_filter_triggered';
    const HOOK_PREFS_TABS = 'hook_prefs_tabs';
}
interface IHandler {}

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
    function get_pdo() {
        if (!property_exists($this, 'pdo') || $this->pdo === null) $this->pdo = new class {
            function prepare(string $sql) { return new class {
                function execute(array $p = []) { return true; }
                function fetch($m = 0) { return null; }
            }; }
        };
        return $this->pdo;
    }
}

require "/var/www/html/tt-rss/plugins.local/af_telegram_alerts/init.php";
$h = new FakeHost;
$tg = new Af_Telegram_Alerts;
$tg->init($h);

// Extract the comparison logic into a helper matching the plugin implementation.
// Keep in sync with hook_filter_triggered() in init.php.
function title_in_content($title, $normalized_content): bool {
    $title_cmp = $title !== "" ? rtrim($title, " .…") : "";
    if ($title_cmp === "") return false;
    $content_cmp = preg_replace("/\s+/u", "", $normalized_content);
    $title_cmp = preg_replace("/\s+/u", "", $title_cmp);
    if (function_exists("mb_stripos")) {
        return mb_stripos($content_cmp, $title_cmp, 0, "UTF-8") !== false;
    }
    return stripos($content_cmp, $title_cmp) !== false;
}

// Use reflection to call private make_description
$ref = new ReflectionMethod($tg, 'make_description');
$ref->setAccessible(true);
$mk = fn($c) => $ref->invoke($tg, $c);

// Test 1: REAL production case — title with \n and trailing "...",
// content with &#13; entities, punctuation glued to next word (nīcai.Izmēri)
$title1 = "Pārdod pārvietojamu tirdzniecības moduli. Ari piemērots noliktavai, birojam vai darbnīcai. \nIzmēri: 3, 10 × 2, 60 m, augstum ...";
$content1 = "&#13; &#13; &#13; Местонахождение:&#13; &#13; &#13; Рига, Станция-рынок [Карта]&#13; &#13; &#13; &#13; &#13; Площадь:&#13; &#13; &#13; 8 м2&#13; &#13; &#13; &#13; &#13; Цена:&#13; &#13; &#13; 1 000 €&#13; &#13; &#13; Фото:&#13; &#13; &#13; &#13; Pārdod pārvietojamu tirdzniecības moduli. Ari piemērots noliktavai, birojam vai darbnīcai.Izmēri: 3, 10 × 2, 60 m, augstums 2, 60 m.Uzbūvēts uz izturīga 70×40 mm metāla karkasa ar 50 mm siltinātiem sendvičpaneļiemIr ievilkta elektrība, rozetes un apgais…";
assert(title_in_content($title1, $mk($content1)) === true, "production_case_title_found");
echo "PASS production_case_title_found\n";

// Test 2: entities &#13; actually decoded by make_description
$out1 = $mk($content1);
assert(strpos($out1, "&#13;") === false, "entities_decoded_no_raw_cr_refs");
assert(strpos($out1, "Местонахождение:") !== false, "content_text_preserved");
echo "PASS entities_decoded\n";

// Test 3: simple title in content
assert(title_in_content("Simple title", $mk("Some content with Simple title in the middle")) === true, "simple_title_found");
echo "PASS simple_title_found\n";

// Test 4: title NOT in content -> not found
assert(title_in_content("Totally different title", $mk("Content without that phrase")) === false, "different_title_not_found");
echo "PASS different_title_not_found\n";

// Test 5: case-insensitive (Latvian/Cyrillic)
assert(title_in_content("PĀRDOD MODULI", $mk("text pārdod moduli text")) === true, "case_insensitive_lv");
echo "PASS case_insensitive_lv\n";

// Test 6: empty title -> no crash, false
assert(title_in_content("", $mk("content")) === false, "empty_title");
echo "PASS empty_title\n";

// Test 7: title == content (exact)
assert(title_in_content("Same text", $mk("Same text")) === true, "title_equals_content");
echo "PASS title_equals_content\n";

// Test 8: whitespace-only variants of title match
assert(title_in_content("Same   text\n", $mk("Same text")) === true, "title_extra_ws");
echo "PASS title_extra_ws\n";

// Test 9: make_description whitespace collapsed
$out9 = $mk("&#13; &#13; Test&#13; with&#13; entities&#13;");
assert(preg_match('/  /', $out9) === 0, "whitespace_collapsed");
echo "PASS whitespace_collapsed\n";

// Test 10: truncation at 500 chars
$out10 = $mk(str_repeat("a", 600));
assert(mb_strlen($out10, 'UTF-8') === 500, "truncated_to_500");
echo "PASS truncation_at_500\n";

// Test 11: td -> space (label:value on one line), tr/br -> newline (rows separated)
$html11 = '<tr><td>Местонахождение:</td><td>Рига, Дарзини [Карта]</td></tr>'
         . '<tr><td>Площадь:</td><td>24 м2</td></tr>';
$out11 = $mk($html11);
assert($out11 === "Местонахождение: Рига, Дарзини [Карта]\nПлощадь: 24 м2",
    "td_space_tr_newline, got: " . var_export($out11, true));
echo "PASS td_space_tr_newline\n";

// Test 12: br -> newline
$out12 = $mk("Line one<br>Line two<br/>Line three");
assert($out12 === "Line one\nLine two\nLine three", "br_newline, got: " . var_export($out12, true));
echo "PASS br_newline\n";

// Test 13: real sample01 ending — ss.com footer glued rows still separated
$out13 = $mk("Цена: 1 100 € <br><table><tr><td>Местонахождение:</td><td>Другой [Карта]</td></tr>"
           . "<tr><td>Площадь:</td><td>7 м2</td></tr><tr><td>Цена:</td><td>1 100 €</td></tr></table>");
assert(strpos($out13, "Площадь: 7 м2\nЦена: 1 100 €") !== false, "sample01_footer_rows, got: " . var_export($out13, true));
echo "PASS sample01_footer_rows\n";

echo "ALL_OK\n";
