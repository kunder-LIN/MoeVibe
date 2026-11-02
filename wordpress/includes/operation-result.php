<?php
if (!defined('ABSPATH')) { exit; }

/** Business outcome shared by operation receipts and queued child operations. */
final class MoeVibe_Operation_Result {
    public static function status($result) {
        $data = $result['data'] ?? $result;
        if (!is_array($data)) { return 'unknown'; }
        if (isset($data['outcome'])) {
            return in_array($data['outcome'], array('succeeded', 'failed', 'partial', 'unknown'), true) ? $data['outcome'] : 'unknown';
        }
        foreach (array('deployment_accepted', 'built', 'passed') as $flag) {
            if (array_key_exists($flag, $data) && $data[$flag] === false) { return 'failed'; }
        }
        if (($data['complete'] ?? true) === false) {
            foreach ($data['items'] ?? array() as $item) { if (($item['status'] ?? '') === 'succeeded') { return 'partial'; } }
            return 'unknown';
        }
        if (in_array($data['status'] ?? '', array('unknown', 'failed', 'partial'), true)) { return $data['status']; }
        // A queued job is successfully submitted, not necessarily completed.
        return 'succeeded';
    }
}
