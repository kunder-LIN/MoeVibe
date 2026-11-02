<?php
if (!defined('ABSPATH')) { exit; }

/** Encrypted, connection-owned chunks. Never write partial images into public uploads. */
final class MoeVibe_Media_Transfer {
    const CHUNK=98304;
    public static function available($scope) { return !is_multisite(); }
    private static function record($c,$id) {
        $r=MoeVibe_Store::get('media-transfer',$id);
        if(!$r||$r['connection_id']!==$c['id']||!MoeVibe_Store::active($r)||$r['status']!=='active'){throw new RuntimeException('Upload expired, consumed or unavailable to this connection.');}
        return $r;
    }
    public static function model($r) { return array('upload_id'=>$r['id'],'filename'=>$r['data']['filename'],'bytes'=>$r['data']['bytes'],'sha256'=>$r['data']['sha256'],'received_bytes'=>$r['data']['received'],'chunk_bytes'=>self::CHUNK,'expires_at'=>gmdate('c',(int)$r['expires_at'])); }
    public static function prepare($c,$tool,$a) {
        if($tool==='begin_media_upload'){
            if($a['bytes']>MoeVibe_Limits::get('media_bytes')){throw new InvalidArgumentException('Image exceeds the owner-configured upload limit.');}
            $name=sanitize_file_name($a['filename']);if(!preg_match('/\.(png|jpe?g|webp)$/i',$name)){throw new InvalidArgumentException('Only PNG, JPEG and WebP are supported.');}
            global $wpdb;$total=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE kind='media-transfer' AND status='active' AND expires_at>%d",MoeVibe_Store::table(),time()));
            $own=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE kind='media-transfer' AND status='active' AND expires_at>%d AND connection_id=%s",MoeVibe_Store::table(),time(),$c['id']));
            if($own>=3||$total>=24){throw new RuntimeException('Finish or cancel an existing upload first.');}
            return array('filename'=>$name,'bytes'=>$a['bytes'],'sha256'=>$a['sha256']);
        }
        $r=self::record($c,$a['upload_id']);
        if($tool==='append_media_upload'){
            $bytes=base64_decode($a['data_base64'],true);
            if($bytes===false||!strlen($bytes)||strlen($bytes)>self::CHUNK||!hash_equals($a['sha256'],hash('sha256',$bytes))){throw new InvalidArgumentException('Invalid upload chunk.');}
            if($a['offset']!==$r['data']['received']||$a['offset']+strlen($bytes)>$r['data']['bytes']){throw new RuntimeException('Upload offset conflict; read the original operation before retrying.');}
        }
        return self::model($r);
    }
    public static function run($c,$tool,$a) {
        if($tool==='read_media_upload'){return self::model(self::record($c,$a['upload_id']));}
        $state=self::prepare($c,$tool,$a);
        if($tool==='begin_media_upload'){
            $id=MoeVibe_Store::id();$r=MoeVibe_Store::put('media-transfer',$id,$state+array('received'=>0,'chunks'=>array()),array('connection_id'=>$c['id'],'owner_id'=>$c['owner_id'],'expires_at'=>min(time()+3600,$c['token_expires'])));return self::model($r);
        }
        $r=self::record($c,$a['upload_id']);$d=$r['data'];
        if($tool==='cancel_media_upload'){self::consume($c,$r['id']);return array('upload_id'=>$r['id'],'cancelled'=>true);}
        $id=MoeVibe_Store::id();MoeVibe_Store::put('media-chunk',$id,array('sealed'=>MoeVibe_Store::seal(array('bytes'=>$a['data_base64']))),array('connection_id'=>$c['id'],'owner_id'=>$c['owner_id'],'expires_at'=>$r['expires_at']));
        $d['chunks'][]=$id;$d['received']+=strlen(base64_decode($a['data_base64'],true));MoeVibe_Store::update('media-transfer',$r['id'],array('data'=>$d));
        return self::model(self::record($c,$r['id']));
    }
    public static function image($c,$id) {
        MoeVibe_Management::scope($c,'media:upload');$r=self::record($c,$id);$d=$r['data'];
        if($d['received']!==$d['bytes']||$d['bytes']>MoeVibe_Limits::get('media_bytes')){throw new RuntimeException('Upload is incomplete or over the current limit.');}
        MoeVibe_Limits::memory($d['bytes']*5+100663296);$bytes='';
        foreach($d['chunks']as $chunk){$part=MoeVibe_Store::get('media-chunk',$chunk);if(!$part||$part['connection_id']!==$c['id']||!MoeVibe_Store::active($part)){throw new RuntimeException('Upload chunk is unavailable.');}$raw=base64_decode(MoeVibe_Store::open($part['data']['sealed'])['bytes'],true);if($raw===false){throw new RuntimeException('Upload chunk is corrupt.');}$bytes.=$raw;}
        if(strlen($bytes)!==$d['bytes']||!hash_equals($d['sha256'],hash('sha256',$bytes))){throw new RuntimeException('Assembled image integrity failed.');}
        return array('filename'=>$d['filename'],'data_base64'=>base64_encode($bytes),'sha256'=>$d['sha256']);
    }
    public static function consume($c,$id) {
        $r=self::record($c,$id);foreach($r['data']['chunks']as $chunk){MoeVibe_Store::update('media-chunk',$chunk,array('status'=>'consumed','data'=>array(),'expires_at'=>time()));}
        MoeVibe_Store::update('media-transfer',$id,array('status'=>'consumed','data'=>array(),'expires_at'=>time()));
    }
}
