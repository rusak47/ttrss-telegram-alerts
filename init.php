<?php

class Af_Telegram_Alerts extends Plugin implements IHandler {
    private const PLUG_NAME = "Af_Telegram_Alerts";
    private const DEFAULT_ENDPOINT = "http://telegram-alerts:8080/events";
    private ?int $bridge_down_until = null;
    /** @var PluginHost */
    private $host;
    private string $endpoint;
    private string $token;
    private bool $token_from_env = false;
    private bool $endpoint_from_env = false;
    private bool $is_global_mode = false;
    private bool $debug_enabled = false;
    private string $notify_label = "";
    private string $tg_chat_id = "";
    private ?int $owner_uid = null;
    private ?int $failure_timestamp = null;
    private ?int $recovery_timestamp = null;

    function about() {
        return [
            0.1, //version
            "Telegram notification bridge", //description
            "rusak47", // author
        ];
    }

    function api_version() { return 2; }

    function init($host) {
        $this->host = $host;

        $this->resolveConfig();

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

    // PLACEHOLDER for a real automatic resend trigger.
    // Not registered / never fired: it's a CLI-only concept (HOOK_UPDATE_TASK doesn't
    // run in the production --daemon-loop updater) and "hook_before_update_resend_task"
    // isn't a real TT-RSS hook. Kept as a stub so a proper automatic trigger (global config
    // + per-user outage windows, plus a scheduler/cron that calls handleResend()) can be
    // wired in later. Current resend path is manual only: UI button + save(resend=1).
    function hook_before_update_resend_task() {
        $this->resolveConfig();
        $this->_error_log("[TG-RESEND] hook_update_task fired: failure=" . ($this->failure_timestamp ?? "null") . " recovery=" . ($this->recovery_timestamp ?? "null"));
        if ($this->failure_timestamp !== null && $this->recovery_timestamp !== null) {
            $this->handleResend();
        }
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

        if (($_POST["resend"] ?? "") === "1") {
            $this->resolveConfig();
            $this->handleResend();
            return;
        }

        if (($_POST["relink"] ?? "") === "1") {
            $this->resolveConfig();
            if ($this->tg_chat_id !== "" && preg_match('/^-?\d+$/', $this->tg_chat_id)) {
                $owner_uid = (int)($_SESSION["uid"] ?? 0);
                if ($owner_uid > 0) {
                    $sent = $this->send_event([
                        "event" => "link",
                        "chat_id" => (int)$this->tg_chat_id,
                        "owner_uid" => $owner_uid,
                    ], true);
                    if ($sent) {
                        $reply = ['success' => true, 'message' => __('Link event sent.')];
                        // follow-up label sync on successful link/relink
                        $labels = Labels::get_all($owner_uid);
                        $this->send_event([
                            "event" => "labels_sync",
                            "owner_uid" => $owner_uid,
                            "available_labels" => $labels,
                        ]);
                    } else {
                        $reply = ['success' => false, 'message' => __('Telegram chat ID not linked: bridge unavailable or rejected.')];
                    }
                } else {
                    $reply = ['success' => false, 'message' => __('No owner session available.')];
                }
            } else {
                $reply = ['success' => false, 'message' => __('No chat ID configured yet.')];
            }
            echo json_encode($reply);
            return;
        }

        if (!$this->endpoint_from_env) {
            $host->set($this, "endpoint", $_POST["endpoint"] ?? "");
        }
        if (!$this->token_from_env) {
            $host->set($this, "token", $_POST["token"] ?? "");
        }

        $prev_chat_id = (string)($host->get($this, "tg_chat_id") ?? "");
        $posted_chat_id = trim((string)($_POST["tg_chat_id"] ?? ""));

        $this->resolveConfig();

        $chat_id_error = null;
        if ($posted_chat_id !== "") {
            if (!preg_match('/^-?\d+$/', $posted_chat_id)) {
                $chat_id_error = __('Invalid Telegram chat ID: must be numeric.');
            } elseif ($prev_chat_id !== $posted_chat_id) {
                $owner_uid = (int)($_SESSION["uid"] ?? 0);
                if ($owner_uid > 0) {
                    $sent = $this->send_event([
                        "event" => "link",
                        "chat_id" => (int)$posted_chat_id,
                        "owner_uid" => $owner_uid,
                    ], true);
                    if ($sent) {
                        $host->set($this, "tg_chat_id", $posted_chat_id);
                        $this->tg_chat_id = $posted_chat_id;
                        // follow-up label sync on successful initial link
                        $labels = Labels::get_all($owner_uid);
                        $this->send_event([
                            "event" => "labels_sync",
                            "owner_uid" => $owner_uid,
                            "available_labels" => $labels,
                        ]);
                    } else {
                        $chat_id_error = __('Telegram chat ID not saved: link failed (bridge unavailable or rejected).');
                    }
                }
            }
        }

        $host->set($this, "sync_labels", $this->tg_chat_id !== "" ? ($_POST["sync_labels"] ?? "0") : "0");
        $host->set($this, "notify_label", html_entity_decode($_POST["notify_label"] ?? "", ENT_QUOTES));

        $this->resolveConfig();

        /**
         * One-time label seed: when sync_labels flag is set, sends all available
         * labels as a separate event so the bridge can populate its catalog.
         * Fires exactly once from save() when checkbox is toggled on.
         */
        if (($this->tg_chat_id !== "" ? ($_POST["sync_labels"] ?? "0") : "0") === "1") {
            $owner_uid = (int)($_SESSION["uid"] ?? 0);
            if ($owner_uid > 0 && $this->tg_chat_id !== "") {
                $labels = Labels::get_all($owner_uid);
                $this->send_event([
                    "event" => "labels_sync",
                    "owner_uid" => $owner_uid,
                    "available_labels" => $labels,
                ]);
                $host->set($this, "sync_labels", "0");
            }
        }

        if ($chat_id_error !== null) {
            $reply = ['success' => false, 'message' => $chat_id_error];
        } else {
            $reply = ['success' => true, 'message' => __('Configuration saved.')];
        }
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

        $env_endpoint = getenv("TG_ALERTS_ENDPOINT");
        $this->endpoint_from_env = ($env_endpoint !== false && $env_endpoint !== "");
        $this->is_global_mode = $this->endpoint_from_env;

        if ($this->endpoint_from_env) {
            $this->endpoint = $env_endpoint;
        } else {
            $this->endpoint = $host->get($this, "endpoint") ?: self::DEFAULT_ENDPOINT;
        }

        $env_token = getenv("TG_ALERTS_TOKEN");
        $this->token_from_env = ($env_token !== false && $env_token !== "");
        if ($this->token_from_env) {
            $this->token = $env_token;
        } else {
            $this->token = $host->get($this, "token") ?: "";
        }

        $this->debug_enabled = filter_var(getenv("TG_ALERTS_DEBUG"), FILTER_VALIDATE_BOOLEAN);
        $this->notify_label = $host->get($this, "notify_label") ?? "";
        $this->tg_chat_id = (string)($host->get($this, "tg_chat_id") ?? "");

        if ($this->is_global_mode) {
            $ts = $this->get_global_timestamp($host, "failure_timestamp");
            $this->failure_timestamp = $ts ? (int)$ts : null;
            $ts = $this->get_global_timestamp($host, "recovery_timestamp");
            $this->recovery_timestamp = $ts ? (int)$ts : null;
        } else {
            $this->failure_timestamp = $host->get($this, "failure_timestamp") ? (int)$host->get($this, "failure_timestamp") : null;
            $this->recovery_timestamp = $host->get($this, "recovery_timestamp") ? (int)$host->get($this, "recovery_timestamp") : null;
        }
    }

    private function get_global_timestamp($host, string $key): ?string {
        $pdo = $host->get_pdo();
        $sth = $pdo->prepare("SELECT content FROM ttrss_plugin_storage WHERE owner_uid = 0 AND name = ?");
        $sth->execute([self::PLUG_NAME]);
        $row = $sth->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $data = @unserialize($row["content"]);
        if (!is_array($data)) return null;
        return $data[$key] ?? null;
    }

    private function set_global_timestamp($host, string $key, ?int $value): void {
        $this->set_storage_field($host->get_pdo(), 0, $key, $value);
    }

    // Read a single field from a user's plugin_storage row (serialized array).
    private function get_storage_field($pdo, int $owner_uid, string $key) {
        $sth = $pdo->prepare("SELECT content FROM ttrss_plugin_storage WHERE owner_uid = ? AND name = ?");
        $sth->execute([$owner_uid, self::PLUG_NAME]);
        $row = $sth->fetch(PDO::FETCH_ASSOC);
        if (!$row) return null;
        $data = @unserialize($row["content"]);
        if (!is_array($data)) return null;
        return $data[$key] ?? null;
    }

    // Write a single field to a user's plugin_storage row (upsert).
    private function set_storage_field($pdo, int $owner_uid, string $key, ?int $value): void {
        $sth = $pdo->prepare("SELECT content FROM ttrss_plugin_storage WHERE owner_uid = ? AND name = ?");
        $sth->execute([$owner_uid, self::PLUG_NAME]);
        $row = $sth->fetch(PDO::FETCH_ASSOC);
        $data = $row ? (@unserialize($row["content"]) ?: []) : [];
        $data[$key] = $value;
        $content = serialize($data);

        if ($row) {
            $sth = $pdo->prepare("UPDATE ttrss_plugin_storage SET content = ? WHERE owner_uid = ? AND name = ?");
            $sth->execute([$content, $owner_uid, self::PLUG_NAME]);
        } else {
            $sth = $pdo->prepare("INSERT INTO ttrss_plugin_storage (owner_uid, name, content) VALUES (?, ?, ?)");
            $sth->execute([$owner_uid, self::PLUG_NAME, $content]);
        }
    }

    function index(): void {
        $host = $this->host ?: PluginHost::getInstance();
        $sync_labels = $host->get($this, "sync_labels") ?: "0";

        $this->resolveConfig(); //NB: may be called before init
        $endpoint = $this->endpoint;
        $token = $this->token;
        $is_admin = (int)($_SESSION["access_level"] ?? 0) >= UserHelper::ACCESS_LEVEL_ADMIN;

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
        $notify_label = $this->notify_label;

        ?>
        <form dojoType="dijit.form.Form" style="max-width: 500px;">
            <input dojoType="dijit.form.TextBox" style="display:none" name="op" value="Af_Telegram_Alerts"/>
            <input dojoType="dijit.form.TextBox" style="display:none" name="method" value="index"/>
            <input dojoType="dijit.form.TextBox" style="display:none" name="plugin" value="Af_Telegram_Alerts"/>

            <?php if (!$this->endpoint_from_env || $is_admin): ?>
            <header><?= __("Bridge endpoint URL:") ?></header>
            <div style="margin-bottom: 10px;">
                <?php if ($this->endpoint_from_env): ?>
                    <p><?= htmlspecialchars($this->endpoint) ?></p>
                <?php else: ?>
                    <input dojoType="dijit.form.TextBox"
                        name="endpoint"
                        style="width: 100%;"
                        value="<?= htmlspecialchars($endpoint) ?>"/>
                <?php endif; ?>
            </div>
        <?php endif; ?>

        <?php if (!$this->token_from_env || $is_admin): ?>
            <header><?= __("Bridge token:") ?></header>
            <div style="margin-bottom: 10px;">
                <?php if ($this->token_from_env): ?>
                    <p><?= __("Set via TG_ALERTS_TOKEN environment variable.") ?></p>
                <?php else: ?>
                    <input dojoType="dijit.form.TextBox"
                        name="token"
                        style="width: 100%;"
                        value="<?= htmlspecialchars($token) ?>"/>
                <?php endif; ?>
            </div>
        <?php endif; ?>

            <header><?= __("Telegram chat ID:") ?></header>
            <div style="margin-bottom: 10px;">
                <input dojoType="dijit.form.TextBox"
                    name="tg_chat_id"
                    style="width: 100%;"
                    value="<?= htmlspecialchars($this->tg_chat_id) ?>"/>
                <div style="font-size: 11px; color: gray; margin-top: 4px;">
                    <?= __("Numeric Telegram user ID from the bot. Saved changes trigger a one-shot link to your chat (run /start in the bot first). Events, label syncing, and recovery resend are disabled until a valid chat ID is set.") ?>
                </div>
                <?php if ($this->tg_chat_id !== ""): ?>
                    <div style="margin-top: 8px;">
                        <button type="button" style="font-size: 11px; padding: 4px 10px;"
                            onclick="Notify.progress('Sending link event...', true); xhr.post('backend.php', {op: 'Af_Telegram_Alerts', plugin: 'Af_Telegram_Alerts', method: 'save', relink: '1'}, function(reply) { Notify.info(reply.message || reply); });">
                            <?= __("Send link event") ?>
                        </button>
                        <span style="font-size: 11px; color: gray; margin-left: 6px;"><?= __("Re-sends the link event to the bridge.") ?></span>
                    </div>
                <?php endif; ?>
            </div>

            <?php if ($this->tg_chat_id !== ""): ?>
            <header><?= __("Sync all labels once:") ?></header>
            <div style="margin-bottom: 15px;">
                <input dojoType="dijit.form.CheckBox"
                    name="sync_labels"
                    value="1"
                    <?php if ($sync_labels === "1"): ?>checked<?php endif; ?>/>
                <label style="display: inline; margin-left: 5px;"><?= __("Send full label list as seed event (one-time).") ?></label>
            </div>
            <?php endif; ?>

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

        <?php if ($this->failure_timestamp !== null && $this->tg_chat_id !== ""): ?>
            <header><?= __("Recovery / Resend:") ?></header>
            <div style="margin-bottom: 15px; background: #f9f9f9; padding: 10px; border: 1px solid #ddd; border-radius: 4px;">
                <p><?= sprintf(__("Bridge was down since %s"), date("m-d H:i:s", $this->failure_timestamp)) ?></p>
                <?php if ($this->notify_label === ""): ?>
                    <p style="color: orange;"><?= __("Warning: No notify label selected. Resend will be skipped.") ?></p>
                <?php endif; ?>
                <button type="button" style="margin-top: 8px;"
                    onclick="Notify.progress('Resending unread articles...', true); xhr.post('backend.php', {op: 'Af_Telegram_Alerts', plugin: 'Af_Telegram_Alerts', method: 'save', resend: '1'}, function(reply) { Notify.info(reply.message || reply); });">
                    <?= __("Resend unread articles") ?>
                </button>
            </div>
        <?php endif; ?>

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
        if (empty($this->notify_label)) {
            $this->_debug_log("[TG_NOTIFY_NO_LABEL] No notify_label selected - recovery/resend will not work for this event.");
            if (class_exists("Logger")) {
                Logger::log(E_USER_NOTICE, "TG_DELIVERY: No notify_label selected — set it in plugin settings for recovery resend.");
            }
            return;
        }

        if ($this->tg_chat_id === "") {
            $this->_debug_log("[TG_NOTIFY_NO_CHAT] No Telegram chat ID configured - event skipped.");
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

        // Guard: only proceed if article have a matched label configured for notifications
        if (empty($labels) || empty($labels[$this->notify_label])){
            return;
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
        
        $event = $this->build_notify_event($feed_id, $owner_uid, $article, $matched_filters, $matched_rules, $labels);
        $this->send_event($event);
    }

    // Shared: builds the notify event payload for an article.
    // Used by hook_filter_triggered() and by handleResend() for recovery resend.
    private function build_notify_event(
        int $feed_id,
        int $owner_uid,
        array $article,
        array $matched_filters = [],
        array $matched_rules = [],
        array $labels = []
    ): array {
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

        return $event;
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

    // Write a timestamp in the correct scope: global (uid 0), explicit CLI
    // owner_uid, or the current PluginHost owner (web request).
    private function set_user_timestamp(string $key, ?int $value): void {
        $host = $this->host ?: PluginHost::getInstance();
        if ($this->is_global_mode) {
            $this->set_global_timestamp($host, $key, $value);
        } elseif ($this->owner_uid !== null) {
            $this->set_storage_field($host->get_pdo(), $this->owner_uid, $key, $value);
        } else {
            $host->set($this, $key, $value);
        }
    }

    // $link: link-event semantics — 409 (chat already bound) and 404 (subscriber
    // unknown, /start not run yet) are expected states, not outages: they never
    // touch failure/recovery timestamps and do not re-arm the circuit breaker.
    private function send_event($event, bool $link = false) {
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

        if ($this->notify_label !== "" && isset($event["labels"]) && count($event["labels"]) > 1) { //keep at least 1 label
            $event["labels"] = array_values(array_filter(
                $event["labels"],
                fn($l) => $l !== $this->notify_label
            ));
        }

        $endpoint = $this->endpoint;
        $token = $this->token;

        $payload = json_encode($event, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($payload === false) {
            $this->_error_log("[TG_DELIVERY] json_encode failed: " . json_last_error_msg());
            return false;
        }

        [$http_code, $response, $error] = $this->http_post($endpoint, $token, $payload);

        if ($response === false || $http_code >= 500) {
            $this->_error_log("[TG_DELIVERY] Failed: HTTP " . $http_code . " " . $error . " " . $response);
            $this->bridge_down_until = time() + 60;
            if ($this->failure_timestamp === null) {
                $this->failure_timestamp = time();
                $this->set_user_timestamp("failure_timestamp", $this->failure_timestamp);
            }
            return false;
        }

        if ($http_code !== 202) {
            if ($link) {
                if ($http_code === 409) {
                    $this->_error_log("[TG_LINK] Chat already bound (HTTP 409); binding left unchanged.");
                    return true;
                }
                if ($http_code === 404) {
                    $this->_error_log("[TG_LINK] Rejected (HTTP 404): subscriber unknown — run /start in the bot first.");
                } else {
                    $this->_error_log("[TG_DELIVERY] Rejected: HTTP " . $http_code . " " . $response);
                }
            } else {
                $this->_error_log("[TG_DELIVERY] Rejected: HTTP " . $http_code . " " . $response);
            }
            return false;
        }

        $this->bridge_down_until = null;
        if ($this->failure_timestamp !== null && $this->recovery_timestamp === null) {
            $this->recovery_timestamp = time();
            $this->set_user_timestamp("recovery_timestamp", $this->recovery_timestamp);
        }
        $this->_error_log("[TG_DELIVERY] Accepted: " . $response);
        return true;
    }

    // Transport seam: real curl by default; a test subclass can override
    // to intercept outbound payloads without a network.
    protected function http_post(string $endpoint, string $token, string $payload): array {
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

        return [$http_code, $response, $error];
    }

    public function handleResend(): void {
        echo json_encode($this->runResend((int)($_SESSION["uid"] ?? 0)));
    }

    // Core resend logic shared by the web UI (save(resend=1)) and the standalone
    // resend.php CLI script. Returns a result array instead of echoing JSON so it
    // can be reused from CLI without a session.
    //
    // $owner_uid: explicit user id for per-user mode. Ignored in global mode.
    public function runResend(?int $owner_uid = null): array {
        $host = $this->host ?: PluginHost::getInstance();
        $pdo = $host->get_pdo();

        if ($this->is_global_mode) {
            $failure_ts = (int)($this->get_global_timestamp($host, "failure_timestamp") ?? null);
            $recovery_ts = (int)($this->get_global_timestamp($host, "recovery_timestamp") ?? null);

            if ($failure_ts === null) {
                return ["skipped" => true, "reason" => "No outage recorded", "message" => "No outage recorded", "sent" => 0, "failed" => 0];
            }

            $recovery_for_query = $recovery_ts ?? (time() + 3200);

            // Global mode: iterate every user who has a notify_label configured.
            // Outage timestamps are global (uid 0), but each user resends only
            // articles matching their own notify_label — we are notifying that
            // specific user, not the system user.
            $sth = $pdo->prepare(
                "SELECT DISTINCT owner_uid FROM ttrss_plugin_storage WHERE name = ?"
            );
            $sth->execute([self::PLUG_NAME]);
            $uids = $sth->fetchAll(PDO::FETCH_COLUMN);

            $total_sent = 0;
            $total_failed = 0;
            $skipped = [];
            foreach ($uids as $uid_str) {
                $uid = (int)$uid_str;
                // Skip system user (uid 0) — it is only used for global timestamps,
                // notifications are never sent to it.
                if ($uid === 0) {
                    continue;
                }
                $label = (string)($this->get_storage_field($pdo, $uid, "notify_label") ?? "");
                if ($label === "") {
                    $skipped[] = ["owner_uid" => $uid, "reason" => "No notify_label selected"];
                    continue;
                }

            $this->owner_uid = $uid;
            $this->notify_label = $label;

            $chat_id = (string)($this->get_storage_field($pdo, $uid, "tg_chat_id") ?? "");
            if ($chat_id === "") {
                $skipped[] = ["owner_uid" => $uid, "reason" => "No Telegram chat ID configured — resend skipped."];
                continue;
            }

            $r = $this->resend_articles_for_user($pdo, $uid, $label, $failure_ts, $recovery_for_query);
                $total_sent += $r["sent"];
                $total_failed += $r["failed"];
            }

            $cleared = false;
            if ($total_sent > 0) {
                $this->failure_timestamp = null;
                $this->recovery_timestamp = null;
                $this->set_global_timestamp($host, "failure_timestamp", null);
                $this->set_global_timestamp($host, "recovery_timestamp", null);
                $cleared = true;
            }

            $result = [
                "success" => $total_failed === 0,
                "message" => sprintf("Resent %d article(s), %d failed.", $total_sent, $total_failed),
                "sent" => $total_sent,
                "failed" => $total_failed,
                "cleared" => $cleared,
                "skipped" => false,
            ];
            if (!empty($skipped)) {
                $result["skipped_users"] = $skipped;
            }
            return $result;
        }

        // Per-user mode: single user, per-user timestamps and notify_label.
        $uid = $owner_uid ?? (int)($_SESSION["uid"] ?? 0);
        $notify_label = (string)($this->get_storage_field($pdo, $uid, "notify_label") ?? "");
        $failure_ts = (int)($this->get_storage_field($pdo, $uid, "failure_timestamp") ?? null);
        $recovery_ts = (int)($this->get_storage_field($pdo, $uid, "recovery_timestamp") ?? null);

        if ($failure_ts === null) {
            return ["skipped" => true, "reason" => "No outage recorded", "message" => "No outage recorded", "sent" => 0, "failed" => 0];
        }

        $recovery_for_query = $recovery_ts ?? (time() + 3200);

        if ($notify_label === "") {
            return ["skipped" => true, "reason" => "No notify_label selected — resend skipped.", "message" => "No notify_label selected — resend skipped.", "sent" => 0, "failed" => 0];
        }

        $chat_id = (string)($this->get_storage_field($pdo, $uid, "tg_chat_id") ?? "");
        if ($chat_id === "") {
            return ["skipped" => true, "reason" => "No Telegram chat ID configured — resend skipped.", "message" => "No Telegram chat ID configured — resend skipped.", "sent" => 0, "failed" => 0];
        }

        $this->owner_uid = $uid;
        $this->notify_label = $notify_label;

        $r = $this->resend_articles_for_user($pdo, $uid, $notify_label, $failure_ts, $recovery_for_query);

        $cleared = false;
        if ($r["sent"] > 0) {
            $this->failure_timestamp = null;
            $this->recovery_timestamp = null;
            $this->set_storage_field($pdo, $uid, "failure_timestamp", null);
            $this->set_storage_field($pdo, $uid, "recovery_timestamp", null);
            $cleared = true;
        }

        return [
            "success" => $r["failed"] === 0,
            "message" => sprintf("Resent %d article(s), %d failed.", $r["sent"], $r["failed"]),
            "sent" => $r["sent"],
            "failed" => $r["failed"],
            "cleared" => $cleared,
            "skipped" => false,
        ];
    }

    // Run the unread-articles query for one user in the given outage window and
    // send each matching article. Shared by both global and per-user paths.
    private function resend_articles_for_user($pdo, int $uid, string $notify_label, int $failure_ts, int $recovery_ts): array {
        $sql = "
            SELECT e.id, e.guid, e.title, e.content, e.link, e.updated, e.date_entered, ue.owner_uid,
                   array_agg(l.caption ORDER BY l.caption) as labels
            FROM ttrss_entries e
            JOIN ttrss_user_entries ue ON ue.ref_id = e.id
            JOIN ttrss_user_labels2 ul ON ul.article_id = e.id
            JOIN ttrss_labels2 l ON l.id = ul.label_id
            WHERE ue.unread = true AND e.date_entered > ? AND e.date_entered < ?
            AND ue.owner_uid = ?
            GROUP BY e.id, e.guid, e.title, e.content, e.link, e.updated, e.date_entered, ue.owner_uid
            HAVING array_agg(l.caption)::text[] @> ARRAY[?]::text[]
            ORDER BY e.date_entered ASC
        ";
        $sth = $pdo->prepare($sql);
        $failure_date = date("Y-m-d H:i:s", $failure_ts);
        $recovery_date = date("Y-m-d H:i:s", $recovery_ts - 60);
        $sth->execute([$failure_date, $recovery_date, $uid, $notify_label]);
        $articles = $sth->fetchAll(PDO::FETCH_ASSOC);

        $sent = 0;
        $failed = 0;
        foreach ($articles as $row) {
            $row_owner_uid = (int)$row["owner_uid"];
            $date_entered = trim((string)($row["date_entered"] ?? ""));
            $article = [
                "guid" => $row["guid"],
                "title" => $row["title"],
                "content" => $date_entered . "<br>" . ($row["content"] ?? ""),
                "link" => $row["link"],
                "timestamp" => $row["updated"],
                "guid_hashed" => null,
                "owner_uid" => $row_owner_uid,
            ];
            $labelsRaw = $row["labels"] ?? "";
            if (is_string($labelsRaw) && preg_match('/^\{(.*)\}$/', $labelsRaw, $m)) {
                $labels = $m[1] !== "" ? explode(',', $m[1]) : [];
            } else {
                $labels = $labelsRaw ?: [];
            }
            $labelsMap = array_combine($labels, $labels);
            $event = $this->build_notify_event(0, $row_owner_uid, $article, [], [], $labelsMap ?: [$notify_label => $notify_label]);
            if ($this->send_event($event)) {
                $sent++;
            } else {
                $failed++;
            }
        }

        return ["sent" => $sent, "failed" => $failed];
    }

}