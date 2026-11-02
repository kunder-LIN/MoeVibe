<?php
if (!defined('ABSPATH')) { exit; }

/** Expiring exports only; retained drafts and recovery backups are never swept. */
final class MoeVibe_Artifacts {
    public static function put($kind,$id,$data,$fields,$external=null) {
        if(!in_array($kind,array('code-package','package'),true)){throw new InvalidArgumentException('Unsupported transient artifact.');}
        return MoeVibe_Store::lock(function()use($kind,$id,$data,$fields,$external){
            self::cleanup_locked();
            $bytes=strlen(wp_json_encode($data))+($kind==='package'?2*(int)($data['manifest']['bytes']??0):0);
            self::capacity($fields['connection_id'],$bytes);
            if($external!==null){MoeVibe_Recovery::ready();moevibe_recovery_save($id,$external);}
            try{return MoeVibe_Store::put($kind,$id,$data,$fields);}
            catch(Throwable $error){if($external!==null){self::remove_package_file($id);}throw $error;}
        },'artifact-store');
    }
    public static function usage($connection=null) {
        global $wpdb;
        $sql="SELECT COUNT(*) AS count, COALESCE(SUM(OCTET_LENGTH(data) + CASE WHEN kind='package' THEN 2 * COALESCE(JSON_EXTRACT(data, '$.manifest.bytes'),0) ELSE 0 END),0) AS bytes FROM %i WHERE kind IN ('code-package','package')";
        $args=array(MoeVibe_Store::table());
        if($connection!==null){$sql.=' AND connection_id=%s';$args[]=$connection;}
        $row=$wpdb->get_row($wpdb->prepare($sql,...$args),ARRAY_A);
        if(!$row||$wpdb->last_error!==''){throw new RuntimeException('Artifact usage unavailable.');}
        return array_map('intval',$row);
    }
    private static function capacity($connection,$bytes) {
        foreach(array(null,$connection)as $scope){
            $usage=self::usage($scope);$limit=MoeVibe_Limits::get($scope===null?'artifact_site_bytes':'artifact_connection_bytes');
            if($usage['bytes']+$bytes>$limit||$usage['count']>=($scope===null?500:100)){
                throw new RuntimeException('Temporary artifact capacity reached. Wait for cleanup or ask the owner to adjust capacity. Retained drafts and backups are not deleted.');
            }
        }
    }
    public static function cleanup() { return MoeVibe_Store::lock(array(__CLASS__,'cleanup_locked'),'artifact-store'); }
    public static function cleanup_locked() {
        global $wpdb;
        $rows=$wpdb->get_results($wpdb->prepare("SELECT id,kind FROM %i WHERE kind IN ('code-package','package') AND expires_at>0 AND expires_at<=%d ORDER BY expires_at,id LIMIT 100",MoeVibe_Store::table(),time()),ARRAY_A);
        if($rows===null){throw new RuntimeException('Artifact cleanup query failed.');}
        foreach($rows as $row){
            if($row['kind']==='package'){
                try{if(!self::remove_package_file($row['id'])){continue;}}
                catch(Throwable $error){continue;} // Keep the pointer for a later safe retry.
            }
            if($wpdb->delete(MoeVibe_Store::table(),array('id'=>$row['id'],'kind'=>$row['kind']))===false){throw new RuntimeException('Artifact cleanup failed.');}
        }
    }
    private static function remove_package_file($id) {
        if(!preg_match('/^[a-f0-9-]{36}$/D',$id)){return false;}
        $root=MoeVibe_Recovery::ready();$path=$root.'/'.$id.'.sealed';
        if(is_link($path)){return false;}
        if(!file_exists($path)){return true;}
        if(!is_file($path)){return false;}
        $data=moevibe_recovery_read($id);
        if(($data['status']??'')!=='package'||($data['manifest']['package_id']??'')!==$id){return false;}
        if(is_file($root.'/active')&&trim(file_get_contents($root.'/active'))===$id){return false;}
        return unlink($path);
    }
}
