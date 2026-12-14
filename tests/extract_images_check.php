<?php
// Test: extract_images prefers full-res link over thumbnail src

error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

// Stub classes
class Plugin {}
interface IHandler {}

class FakeHost {
    function add_filter_action($p, $name, $desc) {}
    function add_hook($type, $sender, $priority = 50) {}
}

require "/var/www/html/tt-rss/plugins.local/af_telegram_alerts/init.php";
$tg = new Af_Telegram_Alerts();

$ref = new ReflectionMethod($tg, 'extract_images');
$ref->setAccessible(true);
$extract = fn($c) => $ref->invoke($tg, $c);

// Test 1: a > img pattern - prefer the href (full-res)
$html1 = <<<HTML
<div class="material-icons">
<a href="https://i.ss.lv/gallery/8/1574/393487/bycycles-spare-parts-and-accessories-wheels-78697391.800.jpg" onclick="return false;">
<img src="https://i.ss.lv/gallery/8/1574/393487/bycycles-spare-parts-and-accessories-wheels-78697391.t.jpg" class="pic_thumbnail"/>
</a>
</div>
HTML;

$imgs = $extract($html1);
assert(count($imgs) === 1, "count_1");
assert($imgs[0] === "https://i.ss.lv/gallery/8/1574/393487/bycycles-spare-parts-and-accessories-wheels-78697391.800.jpg", "first_is_full_res");
echo "PASS a_img_prefers_href_full_res\n";

// Test 2: multiple linked images
$html2 = <<<HTML
<a href="img1.800.jpg"><img src="img1.t.jpg"/></a>
<a href="img2.800.jpg"><img src="img2.t.jpg"/></a>
HTML;

$imgs = $extract($html2);
assert(count($imgs) === 2, "count_2");
assert($imgs[0] === "img1.800.jpg" && $imgs[1] === "img2.800.jpg", "both_full_res");
echo "PASS multiple_full_res\n";

// Test 3: NO <a><img> pairs — falls back to bare <img>
$html3 = '<img src="bare_thumb.jpg"/>';
$imgs = $extract($html3);
assert($imgs === ["bare_thumb.jpg"], "bare_img");
echo "PASS bare_img_thumb\n";

// Test 4: mixed - but pass 1 found <a><img> so pass 2 SKIPPED entirely
$html4 = <<<HTML
<a href="full1.jpg"><img src="thumb1.jpg"/></a>
<img src="thumb2.jpg"/>
HTML;
$imgs = $extract($html4);
assert(count($imgs) === 1, "count_mixed_only_a_img");
assert($imgs[0] === "full1.jpg", "only_full_res_from_pass1");
echo "PASS mixed_early_return\n";

// Test 5: <a> without image extension -> fall through to pass 2 (bare <img> found)
$html5 = '<a href="page.html"><img src="thumb.jpg"/></a>';
$imgs = $extract($html5);
assert($imgs === ["thumb.jpg"], "non_image_href_falls_to_pass2");
echo "PASS non_image_href_falls_to_pass2\n";

// Test 6: empty content -> return empty array
$imgs = $extract("");
assert($imgs === [], "empty_content");
echo "PASS empty_content\n";

// Test 7: no images at all -> empty array
$imgs = $extract("<div>no images</div>");
assert($imgs === [], "no_images");
echo "PASS no_images\n";

echo "ALL_OK\n";