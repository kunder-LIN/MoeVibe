<?php
if (!defined('ABSPATH')) { exit; }

/** Stream native InnoDB rows into private authenticated records; never return rows to AI. */
final class MoeVibe_Database_Snapshot {
    private static function chunk($table,$rows) {
        $id=MoeVibe_Store::id();$digest=hash('sha256',wp_json_encode($rows,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
        moevibe_recovery_save($id,array('status'=>'backup-database-rows','table'=>$table,'rows'=>$rows));
        return array('record'=>$id,'rows'=>count($rows),'sha256'=>$digest);
    }
    public static function capture($persist=false) {
        global $wpdb;$names=$wpdb->get_col($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($wpdb->prefix).'%'));sort($names);
        $tables=array();$total=0;$db=$wpdb->dbh;$maxBytes=MoeVibe_Limits::get('database_bytes');$maxRows=MoeVibe_Limits::get('database_rows');
        if(!($db instanceof mysqli)){throw new RuntimeException('Streaming backups require the native mysqli driver.');}
        foreach($names as $table){
            if($table===MoeVibe_Store::table()){continue;}
            if(!preg_match('/^[a-zA-Z0-9_]+$/D',$table)){throw new RuntimeException('Unsupported database table name.');}
            $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=%s AND TABLE_NAME=%s',DB_NAME,$table));
            if(strtoupper((string)$engine)!=='INNODB'){throw new RuntimeException('Consistent streaming backup requires InnoDB tables. Use a host backup for other storage engines.');}
        }
        if(!$db->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ')||!$db->query('START TRANSACTION WITH CONSISTENT SNAPSHOT, READ ONLY')){throw new RuntimeException('Unable to start a consistent database snapshot.');}
        try{
            foreach($names as $table){
                if($table===MoeVibe_Store::table()){continue;}
                $schema=$db->query('SHOW CREATE TABLE `'.$table.'`')->fetch_row()[1];$schema=preg_replace('/ AUTO_INCREMENT=\d+/','',$schema);
                $fields=$db->query('SHOW COLUMNS FROM `'.$table.'`')->fetch_all(MYSQLI_ASSOC);$columns=array_column($fields,'Field');
                foreach($columns as $column){if(!preg_match('/^[A-Za-z0-9_]+$/D',$column)){throw new RuntimeException('Unsupported column.');}}
                $order=implode(',',array_map(fn($n)=>'`'.$n.'`',$columns));$result=$db->query('SELECT * FROM `'.$table.'` ORDER BY '.$order,MYSQLI_USE_RESULT);
                $hash=hash_init('sha256');$count=0;$group=array();$size=0;$chunks=array();$total+=strlen($schema);
                try{
                    while($row=$result->fetch_assoc()){
                        if($table===$wpdb->options&&(str_starts_with($row['option_name'],'_transient_')||str_starts_with($row['option_name'],'_site_transient_')||str_starts_with($row['option_name'],'moevibe_'))){continue;}
                        $encoded=wp_json_encode($row,JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR);$bytes=strlen($encoded);$total+=$bytes;$count++;
                        if($bytes>8388608||$total>$maxBytes||$count>$maxRows){throw new RuntimeException('Database snapshot exceeds the configured bound or 8 MiB per row.');}
                        hash_update($hash,strlen($encoded).':'.$encoded);
                        if($persist){
                            if($group&&$size+$bytes>1048576){$chunks[]=self::chunk($table,$group);$group=array();$size=0;}
                            $group[]=$row;$size+=$bytes;
                        }
                    }
                }finally{$result->free();}
                if($persist&&$group){$chunks[]=self::chunk($table,$group);}
                $tables[$table]=array('schema'=>$schema,'row_count'=>$count,'rows_sha256'=>hash_final($hash));
                if($persist){$tables[$table]['row_chunks']=$chunks;}
            }
            if(!$db->commit()){throw new RuntimeException('Unable to finish the consistent database snapshot.');}return $tables;
        }catch(Throwable $e){$db->rollback();throw $e;}
    }
    public static function digest($tables) {
        foreach($tables as &$table){unset($table['row_chunks']);}unset($table);return MoeVibe_Management::revision($tables);
    }
}
