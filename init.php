<?php

class Af_Telegram_Alerts extends Plugin {

    function init($host) {

        $host->add_filter_action(
            $this,
            "probe",
            "Log article payload (test)"
        );

        $host->add_hook(
            PluginHost::HOOK_FILTER_TRIGGERED,
            $this
        );
    }

    function about() {
        return [
            0.1,
            "Telegram notification bridge",
            "Local"
        ];
    }

    function api_version() {
        return 2;
    }

    function hook_filter_triggered(
        $feed_id,
        $owner_uid,
        $article,
        $matched_filters,
        $matched_rules,
        $article_filter_actions
    ) {
        // Collect label assignments from all matched filter actions.
        $labels = [];

        foreach ($article_filter_actions as $action) {
            if (($action["type"] ?? "") !== "label") {
                continue;
            }

            $label = trim((string)($action["param"] ?? ""));

            if ($label !== "") {
                $labels[$label] = $label;
            }
        }

        // No label assignment means no notification event.
        if (empty($labels)) {
            return;
        }

        $event = [
            "event" => "article_labels_matched",
            "feed_id" => (int)$feed_id,
            "owner_uid" => (int)$owner_uid,
            "article" => [
                "guid" => $article["guid"] ?? null,
                "guid_hashed" => $article["guid_hashed"] ?? null,
                "title" => $article["title"] ?? "",
                "link" => $article["link"] ?? "",
                "timestamp" => $article["timestamp"] ?? null
            ],
            "labels" => array_values($labels)
        ];

        error_log(
            "[NOTIFY_EVENT] " .
            json_encode($event, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)
        );

        // Keep the original diagnostic log while testing.
        error_log(
            "[TG_FILTER_TRIGGERED] " .
            json_encode([
                "feed_id" => $feed_id,
                "owner_uid" => $owner_uid,
                "article" => $article,
                "matched_filters" => $matched_filters,
                "matched_rules" => $matched_rules,
                "actions" => $article_filter_actions
            ], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR)
        );
    }
}
?>
