<?php

class Af_Telegram_Alerts extends Plugin implements IHandler {
    private const PLUG_NAME = "Af_Telegram_Alerts";
    private const DEFAULT_ENDPOINT = "http://telegram-alerts:8080/events";
    private const DEFAULT_TOKEN_FILE = "/run/secrets/telegram-alerts-token";
    private ?int $bridge_down_until = null;
    /** @var PluginHost */
    private $host;
    private string $endpoint;
    private string $token_file;
    private bool $debug_enabled = false;

    function about() {
        return [
            0.1, //version
            "Telegram notification bridge", //description
            "rusak47" // author
        ];
    }

    function api_version() { return 2; }

    function init($host) {
        $this->host = $host;

        $this->resolveConfig();

        $host->add_filter_action(
            $this,
            "probe",
            "Route to Telegram bridge"
        );

        // Broadcast to all plugins listening to it whenever any filter matches an article
        // so it fires even when no filter explicitly invokes plugin
        $host->add_hook(
            PluginHost::HOOK_FILTER_TRIGGERED,
            $this
        );

        $host->add_hook(
            PluginHost::HOOK_PREFS_TABS,
            $this
        );
    }

    function csrf_ignore($method): bool {
        $csrf_ignored = array("index", "save");
        return array_search($method, $csrf_ignored) !== false;
    }

    function before(string $method): bool {
        return true;
    }

    function after(): bool {
        return true;
    }

    function hook_update_task($cli_options) {
        // Not used: hook_update_task is not invoked by TT-RSS core.
        // Labels sync is triggered directly from save() instead.
        return;
    }

    function hook_prefs_tabs(): void {
        ?>
        <div id="telegramAlertsTab" dojoType="dijit.layout.ContentPane"
            href="backend.php?op=Af_Telegram_Alerts"
            title="Telegram Alerts"></div>
        <?php
    }

    function save() : void {
        header('Content-Type: application/json');
        $host = $this->host ?: PluginHost::getInstance();
        $host->set($this, "endpoint", $_POST["endpoint"] ?? "");
        $host->set($this, "token_file", $_POST["token_file"] ?? "");
        $host->set($this, "sync_labels", $_POST["sync_labels"] ?? "0");
        $host->set($this, "debug", $_POST["debug"] ?? "0");
        $host->set($this, "notify_label", html_entity_decode($_POST["notify_label"] ?? "", ENT_QUOTES));

        $this->resolveConfig();

        /**
         * One-time label seed: when sync_labels flag is set, sends all available
         * labels as a separate event so the bridge can populate its catalog.
         * Fires exactly once from save() when checkbox is toggled on.
         */
        if (($_POST["sync_labels"] ?? "0") === "1") {
            $owner_uid = (int)($_SESSION["uid"] ?? 0);
            if ($owner_uid > 0) {
                $labels = Labels::get_all($owner_uid);
                $this->send_event([
                    "event" => "labels_sync",
                    "owner_uid" => $owner_uid,
                    "available_labels" => $labels,
                ]);
                // Auto-uncheck: only send once per toggle
                $host->set($this, "sync_labels", "0");
            }
        }

        $reply = ['success' => true, 'message' => __('Configuration saved.')];
        echo json_encode($reply);
    }

    private function has_plugin_action(array $article_filter_actions): bool {
        foreach ($article_filter_actions as $action) {
            if (($action["type"] ?? "") === "plugin" &&
                strpos($action["param"] ?? "", self::PLUG_NAME) !== false) {
                return true;
            }
        }

        return false;
    }

    // Resolve plugin configuration from host settings, env vars, or defaults.
    // Auto updated on save event
    private function resolveConfig(): void {
        $host = $this->host ?: PluginHost::getInstance();
        $this->endpoint = $host->get($this, "endpoint")
            ?: getenv("TG_ALERTS_ENDPOINT")
            ?: self::DEFAULT_ENDPOINT;
        $this->token_file = $host->get($this, "token_file")
            ?: getenv("TG_ALERTS_TOKEN_FILE")
            ?: self::DEFAULT_TOKEN_FILE;
        $this->debug_enabled = $host->get($this, "debug") === "1";
    }

    function index(): void {
        $host = $this->host ?: PluginHost::getInstance();
        $sync_labels = $host->get($this, "sync_labels") ?: "0";

        $this->resolveConfig(); //NB: may be called before init
        $debug = $this->debug_enabled ? "1" : "0";
        $endpoint = $this->endpoint;
        $token_file = $this->token_file;

        $owner_uid = (int)($_SESSION["uid"] ?? 0);
        $rawLabels = [];
        if ($owner_uid > 0 && class_exists("Labels")) {
            $rawLabels = Labels::get_all($owner_uid) ?: [];
        }
        // Normalize to array of ['caption' => ...] (TT-RSS Labels::get_all returns flat strings or rows)
        $labels = array_map(function ($l) {
            if (is_array($l)) {
                return ['caption' => $l['caption'] ?? $l['name'] ?? (string)$l];
            }
            return ['caption' => (string)$l];
        }, $rawLabels);
        $notify_label = $host->get($this, "notify_label") ?? "";

        ?>
        <form dojoType="dijit.form.Form" style="max-width: 500px;">
            <input dojoType="dijit.form.TextBox" style="display:none" name="op" value="Af_Telegram_Alerts"/>
            <input dojoType="dijit.form.TextBox" style="display:none" name="method" value="index"/>
            <input dojoType="dijit.form.TextBox" style="display:none" name="plugin" value="Af_Telegram_Alerts"/>

            <header><?= __("Bridge endpoint URL:") ?></header>
            <div style="margin-bottom: 10px;">
                <input dojoType="dijit.form.TextBox"
                    name="endpoint"
                    style="width: 100%;"
                    value="<?= htmlspecialchars($endpoint) ?>"/>
            </div>

            <header><?= __("Token file path:") ?></header>
            <div style="margin-bottom: 10px;">
                <input dojoType="dijit.form.TextBox"
                    name="token_file"
                    style="width: 100%;"
                    value="<?= htmlspecialchars($token_file) ?>"/>
            </div>

            <header><?= __("Sync all labels once:") ?></header>
            <div style="margin-bottom: 15px;">
                <input dojoType="dijit.form.CheckBox"
                    name="sync_labels"
                    value="1"
                    <?php if ($sync_labels === "1"): ?>checked<?php endif; ?>/>
                <label style="display: inline; margin-left: 5px;"><?= __("Send full label list as seed event (one-time).") ?></label>
            </div>

            <header><?= __("Notify label:") ?></header>
            <div style="margin-bottom: 15px;">
                <select dojoType="dijit.form.Select" name="notify_label" style="width: 100%;">
                    <option value=""<?php if ($notify_label === ""): ?> selected<?php endif; ?>><?= __("None selected") ?></option>
                    <?php foreach ($labels as $label): ?>
                        <?php $caption = (string)($label["caption"] ?? ""); ?>
                        <?php if ($caption !== ""): ?>
                            <option value="<?= htmlspecialchars($caption) ?>"<?php if ($caption === $notify_label): ?> selected<?php endif; ?>><?= htmlspecialchars($caption) ?></option>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </select>
                <?php if (empty($labels)): ?>
                    <div style="font-size: 11px; color: gray;"><?= __("No labels available for this user.") ?></div>
                <?php endif; ?>
            </div>

            <header><?= __("Debug logging:") ?></header>
            <div style="margin-bottom: 15px;">
                <input dojoType="dijit.form.CheckBox"
                    name="debug"
                    value="1"
                    <?php if ($debug === "1"): ?>checked<?php endif; ?>/>
                <label style="display: inline; margin-left: 5px;"><?= __("Enable verbose debug logs (article payloads, matched filters, event JSON).") ?></label>
            </div>

            <?= \Controls\submit_tag(__("Save")) ?>

            <script type="dojo/method" event="onSubmit" args="evt">
                evt.preventDefault();
                if (this.validate()) {
                    Notify.progress('Saving...', true);
                    // Override method to save for XHR POST
                    dojo.query("input[name='method']").attr("value", "save");
                    xhr.post("backend.php", this.getValues(), (reply) => {
                        Notify.info(reply.message || reply);
                    });
                }
            </script>
        </form>
        <?php
    }

    private function is_debug_enabled(): bool {
        return $this->debug_enabled;
    }

    private function make_description($content) {
        // Same break-preserving strategy as feediron fi_mod_xpath plain_text:
        // block-level boundaries become line breaks, table cells become spaces
        // (so "label: value" pairs stay on one line), all other tags stripped.
        $html = html_entity_decode((string)$content, ENT_QUOTES | ENT_XML1, "UTF-8");

        // Block-level separators -> placeholder (strip_tags would eat real breaks).
        $html = preg_replace(
            '#<(?:br(?:\s[^>]*)?/?|/(?:p|div|tr|table|li|h[1-6]))>#i',
            "\x01BR\x01",
            $html
        );
        // Table cells: space keeps "label: value" contiguous on one line.
        $html = preg_replace('#</(?:td|th)>#i', ' ', $html);

        $html = strip_tags($html);
        $html = preg_replace('/\s+/u', ' ', $html);
        $html = preg_replace('/ ?\x01BR\x01 ?/', "\n", $html);
        $html = preg_replace('/\n{2,}/', "\n", $html);
        $html = preg_replace('/^(?:\n)+|(?:\n)+$/', '', $html);
        $description = trim($html ?? "");

        // Limit to 500 Unicode characters (499 + 1-char ellipsis).
        if (function_exists("mb_strlen") &&
            function_exists("mb_substr")) {

            if (mb_strlen($description, "UTF-8") > 500) {
                $description = mb_substr($description, 0, 499, "UTF-8") . "…";
            }

        } else {
            // UTF-8-safe fallback when mbstring is unavailable.
            $count = preg_match_all('/./us', $description, $characters);

            if ($count !== false && $count > 500) {
                $description = implode(
                    "",
                    array_slice($characters[0], 0, 499)
                ) . "…";
            }
        }

        return $description;
    }

    // Extract image src URLs from article content, preserving order, deduplicated.
    // If an <img> is wrapped in <a href="..."> pointing to a .jpg/.png/.webp,
    // use that full-resolution URL instead of the thumbnail src.
    private function extract_images($content): array {
        $imgs = [];

        // Pass 1: <a href><img src></a> pattern — prefer the href (full-res).
        // If any href is an image file (jpg/png/webp/gif/bmp), use those and skip pass 2.
        $pattern = '/<a\s[^>]*\bhref\s*=\s*("|\')(.*?)\1[^>]*>\s*<img\b[^>]*\bsrc\s*=\s*("|\')(.*?)\3/is';
        $matches = [];
        if (preg_match_all($pattern, (string)$content, $matches) && count($matches[2]) > 0) {
            for ($i = 0; $i < count($matches[2]); $i++) {
                $href = html_entity_decode(trim($matches[2][$i]), ENT_QUOTES, "UTF-8");
                if ($href !== "" && preg_match('/\.(jpe?g|png|webp|gif|bmp)$/i', $href)) {
                    $imgs[$href] = true;
                } else {
                    $src = html_entity_decode(trim($matches[4][$i] ?? ""), ENT_QUOTES, "UTF-8");
                    if ($src !== "") {
                        $imgs[$src] = true;
                    }
                }
            }
            if ($imgs) {
                return array_keys($imgs);
            }
        }

        // Pass 2: no valid full-res links found — fall back to bare <img> src.
        if (preg_match_all('/<img\b[^>]*\bsrc\s*=\s*("|\')(.*?)\1/i', (string)$content, $matches)) {
            foreach ($matches[2] as $src) {
                $src = html_entity_decode(trim($src), ENT_QUOTES, "UTF-8");
                if ($src !== "") {
                    $imgs[$src] = true;
                }
            }
        }

        return $imgs ? array_keys($imgs) : [];
    }

    // Called directly by RSSUtils, not via PluginHost hook mechanism.
    // Runs when a filter action has type:"plugin" AND param:"Af_Telegram_Alerts:probe".
    // Have a limited information regarding matching filters and corresponding actions.
    // Dummy method used to keep filter setting and limit hook_filter_triggered articles
    function hook_article_filter_action($article, $action) {
        return $article;
    }

    // Is fired by any matching filter (Global broadcast)
    // So articles are filtered out by filter assigned for hook_article_filter_action
    function hook_filter_triggered(
        $feed_id,
        $owner_uid,
        $article,
        $matched_filters,
        $matched_rules,
        $article_filter_actions
    ) {
        // Guard: only proceed if a filter explicitly invokes this plugin via
        // a type:"plugin" action with param containing plugin name.
        if (!$this->has_plugin_action($article_filter_actions)) {
            return;
        }

        // Collect and deduplicate assigned labels.
        $labels = [];

        foreach ($article_filter_actions as $action) {
            // Suppress notifications if any matched filter requests deletion.
            if (($action["type"] ?? "") === "filter") {
                $this->_debug_log("[TG_NOTIFY_SKIPPED] Delete action detected. Feed ID: " . $feed_id);
                return;

            } elseif (($action["type"] ?? "") !== "label") {
                continue;
            }

            $label = trim((string)($action["param"] ?? ""));

            if ($label !== "") {
                $labels[$label] = $label;
            }
        }

        $this->_debug_log(
            "[TG_FILTER_ACTIONS] " .
            json_encode(
                $article_filter_actions,
                JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR
            )
        );
        $this->_debug_log(
            "[TG_MATCHED_FILTERS] " .
            json_encode(
                $matched_filters,
                JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR
            )
        );

        // No label assignment means no notification event (subscribing not possible).
        if (empty($labels)) {
            $this->_error_log("[TG_NOTIFY_NO_LBLS] skip entry with no labels");
            return;
        }
        $this->_debug_log("[TG_NOTIFY_CONTENT] " . $article["content"]);

        // Case-insensitive comparison, including Latvian and Cyrillic text.
        $normalized_content = $this->make_description($article["content"] ?? "");
        $title = $article["title"] ?? "";
        $title_cmp = $title !== "" ? rtrim($title, " .…") : "";
        if ($title_cmp !== "") {
            // Strip ALL whitespace from both for robust substring match
            // (handles newline/space/punctuation differences between title and content)
            $content_cmp = preg_replace("/\s+/u", "", $normalized_content);
            $title_cmp = preg_replace("/\s+/u", "", $title_cmp);
            if (function_exists("mb_stripos")) {
                if (mb_stripos($content_cmp, $title_cmp, 0, "UTF-8") !== false) {
                    $title = "";
                }
            } elseif (stripos($content_cmp, $title_cmp) !== false) {
                $title = "";
            }
        }

        $event = [
            "event" => "article_labels_matched",
            "feed_id" => (int)$feed_id,
            "owner_uid" => (int)$owner_uid,
            "article" => [
                "guid" => $article["guid"] ?? null,
                "guid_hashed" => $article["guid_hashed"] ?? null,
                "title" => $title,
                "description" => $normalized_content,
                "link" => $article["link"] ?? "",
                "timestamp" => $article["timestamp"] ?? null,
                "imgs" => $this->extract_images($article["content"] ?? "")
            ],
            "labels" => array_values($labels)
        ];

        $this->_debug_log(
            "[TG_NOTIFY_EVENT] " .
            json_encode(
                $event,
                JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR
            )
        );

        $this->send_event($event);
    }

    // Timestamped logger: prepends [MM-dd H:i:s] and delegates to native error_log.
    private function _error_log(string $message): void {
        error_log("[" . date("m-d H:i:s") . "] " . $message);
    }

    // Debug-only logger: writes only when debug setting is enabled.
    private function _debug_log(string $message): void {
        if ($this->is_debug_enabled()) {
            $this->_error_log($message);
        }
    }

    private function send_event($event) {
        if ($this->bridge_down_until !== null && time() < $this->bridge_down_until) {
            $remaining = $this->bridge_down_until - time();
            $minutes = floor($remaining / 60);
            $seconds = $remaining % 60;
            $human_time = $minutes > 0
                ? sprintf("%d minute%s, %d second%s", $minutes, $minutes > 1 ? "s" : "", $seconds, $seconds > 1 ? "s" : "")
                : sprintf("%d second%s", $seconds, $seconds > 1 ? "s" : "");
            $this->_error_log("[TG_DELIVERY] Skipping send (circuit breaker active, bridge down in " . $human_time . ").");
            return false;
        }

        //$this->resolveConfig(); //may it be called before init?
        $endpoint = $this->endpoint;
        $token_file = $this->token_file;

        if (!is_readable($token_file)) {
            $this->_error_log("[TG_DELIVERY] Token file is not readable.");
            return false;
        }

        $raw = file_get_contents($token_file);
        if ($raw === false || trim($raw) === "") {
            $this->_error_log("[TG_DELIVERY] Token file is empty or unreadable.");
            return false;
        }
        $token = trim($raw);

        $payload = json_encode($event, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($payload === false) {
            $this->_error_log("[TG_DELIVERY] json_encode failed: " . json_last_error_msg());
            return false;
        }

        $ch = curl_init($endpoint);

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $payload,
            CURLOPT_HTTPHEADER => [
                "Content-Type: application/json",
                "Authorization: Bearer " . $token
            ],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_TIMEOUT => 5
        ]);

        $response = curl_exec($ch);
        $http_code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);

        curl_close($ch);

        if ($response === false || $http_code !== 202) {
            $this->_error_log("[TG_DELIVERY] Failed: HTTP " . $http_code . " " . $error . " " . $response);
            $this->bridge_down_until = time() + 60;
            return false;
        }

        $this->bridge_down_until = null;
        $this->_error_log("[TG_DELIVERY] Accepted: " . $response);
        return true;
    }

}