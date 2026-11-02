<?php
if (!defined('ABSPATH')) { exit; }

/** Short native row transactions. External WordPress hook effects are never rollback guarantees. */
final class MoeVibe_Mutation {
    private static $active = false;

    public static function posts($ids, $callback, $author = null, $users = array()) {
        global $wpdb;
        if (self::$active) { throw new RuntimeException('Nested content transactions are unsupported.'); }
        $ids = array_values(array_unique(array_map('intval', $ids)));
        sort($ids, SORT_NUMERIC);
        $tables = array($wpdb->posts, $wpdb->postmeta, $wpdb->term_relationships);
        if ($author !== null) { $tables = array_merge($tables, array($wpdb->users, $wpdb->usermeta, $wpdb->links)); }
        foreach ($tables as $table) {
            $row = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $table));
            if (!$row || strtolower($row->Engine) !== 'innodb') { throw new RuntimeException('This write requires transactional core tables.'); }
        }
        if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false || $wpdb->query('START TRANSACTION') === false) {
            throw new RuntimeException('Could not establish the content transaction.');
        }
        self::$active = true;
        try {
            if ($author !== null) {
                sort($users, SORT_NUMERIC);
                foreach (array_unique($users) as $id) {
                    self::query($wpdb->prepare('SELECT ID FROM %i WHERE ID = %d FOR UPDATE', $wpdb->users, $id));
                    self::query($wpdb->prepare('SELECT umeta_id FROM %i WHERE user_id = %d FOR UPDATE', $wpdb->usermeta, $id));
                    clean_user_cache($id);
                    wp_cache_delete($id, 'user_meta');
                }
                // Lock the complete indexed author range, including gaps: a concurrent
                // insert or reassignment cannot silently expand the approved set.
                self::query($wpdb->prepare('SELECT ID FROM %i WHERE post_author = %d ORDER BY ID LIMIT 101 FOR UPDATE', $wpdb->posts, $author));
                $ids = array_map('intval', $wpdb->get_col(null));
                if (count($ids) > 100) { throw new RuntimeException('Reassign large accounts in the native administrator interface.'); }
                self::query($wpdb->prepare('SELECT link_id FROM %i WHERE link_owner = %d FOR UPDATE', $wpdb->links, $author));
            }
            foreach ($ids as $id) {
                self::query($wpdb->prepare('SELECT ID FROM %i WHERE ID = %d FOR UPDATE', $wpdb->posts, $id));
                self::query($wpdb->prepare('SELECT meta_id FROM %i WHERE post_id = %d FOR UPDATE', $wpdb->postmeta, $id));
                self::query($wpdb->prepare('SELECT term_taxonomy_id FROM %i WHERE object_id = %d FOR UPDATE', $wpdb->term_relationships, $id));
                clean_post_cache($id);
            }
            $result = $callback();
            self::query('COMMIT');
            return $result;
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            throw $error;
        } finally {
            self::$active = false;
            foreach ($ids as $id) { clean_post_cache($id); }
            foreach ($users as $id) { clean_user_cache($id); wp_cache_delete($id, 'user_meta'); }
        }
    }

    private static function query($sql) {
        global $wpdb;
        if ($wpdb->query($sql) === false) { throw new RuntimeException('The protected database operation failed.'); }
    }

    public static function run($tool, $args, $callback) {
        $action = MoeVibe_Management::action($tool);
        if ($action['module'] === 'MoeVibe_Content' && isset($args['id'])) {
            return self::posts(array_filter(array($args['id'], $args['revision_id'] ?? null)), $callback);
        }
        if ($tool === 'delete_user') {
            return self::posts(array(), $callback, $args['id'], array($args['id'], $args['reassign_to']));
        }
        return $callback();
    }
}
