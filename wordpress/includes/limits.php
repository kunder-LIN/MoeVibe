<?php
if (!defined('ABSPATH')) { exit; }

final class MoeVibe_Limits {
    public static function specification() {
        return array(
            'media_bytes'=>array(16777216,1048576,33554432,'分段圖片上傳'),
            'source_bytes'=>array(1048576,196608,2097152,'原始碼單檔'),
            'workspace_bytes'=>array(16777216,4194304,33554432,'工作區總量'),
            'database_bytes'=>array(268435456,16777216,1073741824,'資料庫備份'),
            'database_rows'=>array(1000000,10000,5000000,'資料庫每表列數'),
            'backup_bytes'=>array(536870912,134217728,2147483648,'核心檔案備份'),
            'artifact_connection_bytes'=>array(268435456,16777216,1073741824,'每連線暫存封裝總量'),
            'artifact_site_bytes'=>array(1073741824,16777216,2147483648,'全站暫存封裝總量')
        );
    }
    public static function get($name) {
        $s=self::specification()[$name]??null;if(!$s){throw new InvalidArgumentException('Unknown capacity limit.');}
        $v=get_option('moevibe_capacity_v1',array())[$name]??$s[0];
        return is_int($v)&&$v>=$s[1]&&$v<=$s[2]?$v:$s[0];
    }
    public static function save($values) {
        MoeVibe_Management::cap('manage_options');$out=array();
        foreach(self::specification()as $name=>$s){$v=$values[$name]??null;if(!is_int($v)||$v<$s[1]||$v>$s[2]){throw new InvalidArgumentException('Capacity is outside the supported bounds.');}$out[$name]=$v;}
        if($out['workspace_bytes']<$out['source_bytes']){throw new InvalidArgumentException('Workspace must fit at least one source file.');}
        if($out['artifact_site_bytes']<$out['artifact_connection_bytes']){throw new InvalidArgumentException('Site artifact capacity must cover one connection.');}
        update_option('moevibe_capacity_v1',$out,false);
    }
    public static function memory($required) {
        $limit=wp_convert_hr_to_bytes(ini_get('memory_limit'));
        if($limit>0&&memory_get_usage(true)+$required>$limit){throw new RuntimeException('The operation exceeds available PHP memory. Reduce the file or ask the owner to configure more worker memory.');}
    }
}
