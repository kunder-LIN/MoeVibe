<?php
if (!defined('ABSPATH')) { exit; }
final class MoeVibe_Busy_Exception extends RuntimeException {}
final class MoeVibe_Rate_Exception extends RuntimeException {}

/** Durable records, short policy locks and separately named execution locks. */
final class MoeVibe_Store {
    const VERSION = '0.4.0-alpha.20';
    const SETTINGS = 'moevibe_mcp_settings_v1';
    public static function table() { global $wpdb; return $wpdb->prefix . 'moevibe_records'; }
    public static function install() {
        global $wpdb;
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $table = self::table();
        dbDelta("CREATE TABLE $table (
            id varchar(96) NOT NULL,
            kind varchar(24) NOT NULL,
            status varchar(24) NOT NULL,
            owner_id bigint unsigned NOT NULL DEFAULT 0,
            subject_id bigint unsigned NOT NULL DEFAULT 0,
            connection_id varchar(96) NOT NULL DEFAULT '',
            expires_at bigint unsigned NOT NULL DEFAULT 0,
            created_at bigint unsigned NOT NULL,
            updated_at bigint unsigned NOT NULL,
            data longtext NOT NULL,
            PRIMARY KEY  (id),
            KEY kind_status (kind,status),
            KEY kind_owner_created (kind,owner_id,created_at),
            KEY connection_id (connection_id),
            KEY expires_at (expires_at)
        ) ENGINE=InnoDB " . $wpdb->get_charset_collate() . ';');
        if (self::transactional()) { self::migrate_persistent_auth(); update_option('moevibe_schema_version', self::VERSION, false); }
    }
    /** Preserve identities/scopes and never resurrect expired, revoked or unavailable grants. */
    public static function migrate_persistent_auth() {
        if(get_option('moevibe_persistent_auth_v1')==='1'){return;}
        self::lock(function(){
            global $wpdb;
            if($wpdb->query('START TRANSACTION')===false){throw new RuntimeException('Authorization migration unavailable.');}
            try{
                foreach(self::find('connection',array('status'=>'active','live'=>true),0)as $c){
                    if(self::connection_state($c)!=='active'||!empty($c['data']['archived_at'])){continue;}
                    self::update('connection',$c['id'],array('expires_at'=>0));
                    foreach(self::find('refresh',array('connection_id'=>$c['id'],'status'=>'active','live'=>true),0)as $r){
                        if(($r['data']['grant_revision']??1)!==($c['data']['grant_revision']??1)){continue;}
                        $data=$r['data'];$data['lifetime']='until_revoked';
                        self::update('refresh',$r['id'],array('data'=>$data,'expires_at'=>0));
                    }
                    self::audit('connection.lifetime_extended',$c['id']);
                }
                if($wpdb->query('COMMIT')===false){throw new RuntimeException('Authorization migration commit unavailable.');}
            }catch(Throwable $e){$wpdb->query('ROLLBACK');throw $e;}
            update_option('moevibe_persistent_auth_v1','1',false);
        });
    }
    public static function transactional() {
        global $wpdb;
        foreach (array(self::table(), $wpdb->posts) as $table) {
            $row = $wpdb->get_row($wpdb->prepare('SHOW TABLE STATUS WHERE Name = %s', $table));
            if (!$row || strtolower($row->Engine) !== 'innodb') { return false; }
        }
        return true;
    }
    public static function settings() {
        return array_merge(array('enabled' => false, 'registration' => true), (array) get_option(self::SETTINGS, array()));
    }
    public static function ready() {
        return self::settings()['enabled'] && is_ssl() && wp_parse_url(home_url('/'),PHP_URL_SCHEME)==='https' && self::transactional() && function_exists('openssl_encrypt');
    }
    public static function id() { return wp_generate_uuid4(); }
    public static function put($kind, $id, $data, $fields = array()) {
        global $wpdb;
        $record = array_merge(array('id' => $id, 'kind' => $kind, 'status' => 'active', 'owner_id' => 0,
            'subject_id' => 0, 'connection_id' => '', 'expires_at' => 0, 'created_at' => time(), 'updated_at' => time(),
            'data' => wp_json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)), $fields);
        if ($wpdb->insert(self::table(), $record) !== 1) { throw new RuntimeException('MoeVibe record could not be stored.'); }
        return self::get($kind, $id);
    }
    public static function get($kind, $id) {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE id = %s AND kind = %s', self::table(), $id, $kind), ARRAY_A);
        if (!$row) { return null; }
        $row['data'] = json_decode($row['data'], true) ?? array();
        return $row;
    }
    public static function update($kind, $id, $fields) {
        global $wpdb;
        if (isset($fields['data'])) { $fields['data'] = wp_json_encode($fields['data'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES); }
        $fields['updated_at'] = time();
        if ($wpdb->update(self::table(), $fields, array('id' => $id, 'kind' => $kind)) === false) {
            throw new RuntimeException('MoeVibe record could not be updated.');
        }
    }
    public static function rows($kind, $limit = 100) {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM %i WHERE kind = %s ORDER BY created_at DESC, id DESC LIMIT %d', self::table(), $kind, $limit), ARRAY_A);
        foreach ($rows as &$row) { $row['data'] = json_decode($row['data'], true) ?? array(); }
        return $rows;
    }
    public static function transition($kind,$id,$from,$fields) {
        global $wpdb;
        if(isset($fields['data'])){$fields['data']=wp_json_encode($fields['data'],JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);}
        $fields['updated_at']=time();
        $changed=$wpdb->update(self::table(),$fields,array('kind'=>$kind,'id'=>$id,'status'=>$from));
        if($changed===false){throw new RuntimeException('Record transition failed.');}
        return $changed===1;
    }
    /** Filter BEFORE limiting. Zero limit is used for owner-scoped dynamic permission projections. */
    public static function find($kind, $filters=array(), $limit=100, $offset=0) {
        global $wpdb;
        $where='kind = %s';$args=array(self::table(),$kind);
        foreach($filters as $key=>$value){
            if(in_array($key,array('owner_id','subject_id'),true)){$where.=' AND '.$key.' = %d';$args[]=(int)$value;}
            elseif(in_array($key,array('connection_id','status'),true)){$where.=' AND '.$key.' = %s';$args[]=$value;}
            elseif($key==='live'){$where.=" AND (expires_at = 0 OR expires_at > %d)";$args[]=time();}
            elseif($key==='workspace_id'){$where.=" AND JSON_UNQUOTE(JSON_EXTRACT(data, '$.workspace_id')) = %s";$args[]=$value;}
            elseif($key==='archived'){$where.=" AND COALESCE(JSON_EXTRACT(data, '$.archived_at'), 0) ".($value?'> 0':'= 0');}
            else{throw new InvalidArgumentException('Unsupported record filter.');}
        }
        $sql='SELECT * FROM %i WHERE '.$where.' ORDER BY created_at DESC, id DESC';
        if($limit>0){$sql.=' LIMIT %d OFFSET %d';$args[]=min(1000,(int)$limit);$args[]=max(0,(int)$offset);}
        $rows=$wpdb->get_results($wpdb->prepare($sql,...$args),ARRAY_A);
        if($rows===null){throw new RuntimeException('Records unavailable.');}
        foreach($rows as &$row){$row['data']=json_decode($row['data'],true)??array();}return $rows;
    }
    public static function rows_for($kind,$owner_id,$limit=100,$offset=0,$filters=array()) {
        return self::find($kind,array_merge($filters,array('owner_id'=>(int)$owner_id)),$limit,$offset);
    }
    public static function count_for($kind,$owner_id,$status=null) {
        global $wpdb;$args=array(self::table(),$kind,(int)$owner_id);$sql='SELECT COUNT(*) FROM %i WHERE kind=%s AND owner_id=%d';
        if($status!==null){$sql.=' AND status=%s';$args[]=$status;}return (int)$wpdb->get_var($wpdb->prepare($sql,...$args));
    }
    public static function cancel_pending($connection_id) {
        global $wpdb;
        if ($wpdb->query($wpdb->prepare("UPDATE %i SET status='cancelled', data='{}', updated_at=%d WHERE kind='operation' AND status='pending' AND connection_id=%s",self::table(),time(),$connection_id))===false) {
            throw new RuntimeException('Pending operations could not be cancelled.');
        }
    }
    public static function active($record) {
        return $record && $record['status'] === 'active' && (!$record['expires_at'] || (int) $record['expires_at'] > time());
    }
    public static function connection($id) {
        $connection = self::get('connection', $id);
        return self::connection_state($connection)==='active'?$connection:null;
    }
    public static function connection_state($connection) {
        if(!$connection){return 'unavailable';}
        if($connection['status']!=='active'){return $connection['status']==='revoked'?'revoked':'unavailable';}
        if($connection['expires_at'] && (int)$connection['expires_at']<=time()){return 'expired';}
        // An owner losing admin privileges also invalidates the connection.
        if (!user_can((int) $connection['owner_id'], 'manage_options')) { return 'owner_unavailable'; }
        $user = get_user_by('id', (int) $connection['subject_id']);
        if (!MoeArt_Site_Bridge::dedicated_user($user)) { return 'account_unavailable'; }
        return 'active';
    }
    /** Caller holds the site lock and has checked the owner session + CSRF. */
    public static function archive_connection($id,$owner_id,$archive=true) {
        $row=self::get('connection',$id);
        if(!$row || (int)$row['owner_id']!==(int)$owner_id){throw new RuntimeException('Connection unavailable.');}
        if($archive && !in_array(self::connection_state($row),array('revoked','expired'),true)){throw new RuntimeException('Only expired or revoked connections can be archived.');}
        $data=$row['data'];$data['archived_at']=$archive?time():0;
        self::update('connection',$id,array('data'=>$data));
        self::audit($archive?'connection.archived':'connection.unarchived',$id);
    }
    public static function archived_removal_selection($owner_id,$scope,$ids) {
        if(!in_array($scope,array('selected','all'),true)){
            throw new MoeVibe_Archive_Exception('請返回已封存分頁重新選取連線。');
        }
        $selected=array();
        if($scope==='selected'){
            if(!is_array($ids)||!$ids){throw new MoeVibe_Archive_Exception('請先勾選要刪除的連線。');}
            foreach($ids as $id){
                if(!is_string($id)||$id===''||strlen($id)>96){throw new MoeVibe_Archive_Exception('選取的連線無效，請重新勾選。');}
                $selected[$id]=true;
            }
        }
        $targets=array();
        foreach(self::rows_for('connection',$owner_id,0,0,array('archived'=>true)) as $row){
            if($scope==='selected'&&!isset($selected[$row['id']])){continue;}
            if(in_array(self::connection_state($row),array('revoked','expired'),true)){$targets[]=$row;}
        }
        if(!$targets||($scope==='selected'&&count($targets)!==count($selected))){
            throw new MoeVibe_Archive_Exception('封存清單已變更，請返回已封存分頁重新核對。');
        }
        return $targets;
    }
    public static function archived_removal_action($scope,$rows) {
        $snapshot=array();
        foreach($rows as $row){
            $snapshot[$row['id']]=array($row['owner_id'],$row['subject_id'],$row['status'],$row['expires_at'],$row['data']['archived_at'],
                $row['data']['owner_label']??'',$row['data']['label']??'');
        }
        ksort($snapshot,SORT_STRING);
        return 'moevibe_delete_archived_'.$scope.'_'.hash('sha256',wp_json_encode($snapshot));
    }
    /** The owner reviews a specific set, even when it spans multiple pages. */
    public static function delete_archived_connections($owner_id,$scope,$ids,$review_nonce) {
        return self::lock(function() use($owner_id,$scope,$ids,$review_nonce){
            global $wpdb;
            if(!self::transactional()||$wpdb->query('START TRANSACTION')===false){throw new RuntimeException('Connection removal transaction unavailable.');}
            try{
                $rows=self::archived_removal_selection($owner_id,$scope,$ids);
                if(!wp_verify_nonce($review_nonce,self::archived_removal_action($scope,$rows))){
                    throw new MoeVibe_Archive_Exception('封存清單已變更或確認頁已過期，請重新核對後再刪除。');
                }
                foreach($rows as $row){
                    $deleted=$wpdb->query($wpdb->prepare(
                        "DELETE FROM %i WHERE kind='connection' AND owner_id=%d AND id=%s AND status=%s AND expires_at=%d
                         AND JSON_EXTRACT(data,'$.archived_at')=%d",
                        self::table(),$owner_id,$row['id'],$row['status'],$row['expires_at'],$row['data']['archived_at']
                    ));
                    if($deleted!==1){throw new MoeVibe_Archive_Exception('封存清單已變更，請重新核對後再刪除。');}
                    self::cancel_pending($row['id']);
                    self::audit('connection.deleted',$row['id']);
                }
                if($wpdb->query('COMMIT')===false){throw new RuntimeException('Connection removal commit unavailable.');}
                return count($rows);
            }catch(Throwable $error){$wpdb->query('ROLLBACK');throw $error;}
        });
    }
    public static function lock($callback, $resource = null) {
        global $wpdb;
        $name = 'moevibe_' . substr(hash('sha256', $wpdb->prefix . DB_NAME . ($resource === null ? '' : ':'.$resource)), 0, 40);
        if ((int) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $name)) !== 1) {
            throw new MoeVibe_Busy_Exception('MoeVibe is busy. Check operation state before retrying.');
        }
        try { return $callback(); } finally { $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name)); }
    }
    public static function seal($value) {
        $nonce = random_bytes(12); $tag = '';
        $cipher = openssl_encrypt(wp_json_encode($value), 'aes-256-gcm', hash('sha256', wp_salt('auth') . 'moevibe-storage-v1', true), OPENSSL_RAW_DATA, $nonce, $tag, 'moevibe-v1');
        if ($cipher === false) { throw new RuntimeException('Encryption unavailable.'); }
        return base64_encode($nonce . $tag . $cipher);
    }
    public static function open($value) {
        $raw = base64_decode($value, true);
        if ($raw === false || strlen($raw) < 28) { throw new RuntimeException('Invalid encrypted record.'); }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', hash('sha256', wp_salt('auth') . 'moevibe-storage-v1', true), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), 'moevibe-v1');
        if ($plain === false) { throw new RuntimeException('Cannot decrypt record; site keys may have changed.'); }
        return json_decode($plain, true, 64, JSON_THROW_ON_ERROR);
    }
    public static function audit($action, $connection = '', $object = '') {
        // Deliberately excludes request bodies, cookies, tokens and client IPs.
        self::put('audit', self::id(), array('action' => $action, 'object' => (string) $object),
            array('owner_id' => get_current_user_id(), 'connection_id' => $connection, 'expires_at' => time() + 90 * DAY_IN_SECONDS));
    }
    /** Filter before LIMIT so ordinary operations cannot hide OAuth diagnostics. */
    public static function audit_rows($oauth_only=false) {
        global $wpdb;
        $sql="SELECT * FROM %i WHERE kind='audit'";
        if($oauth_only){$sql.=" AND JSON_UNQUOTE(JSON_EXTRACT(data, '$.action')) LIKE 'oauth.%%'";}
        $rows=$wpdb->get_results($wpdb->prepare($sql.' ORDER BY created_at DESC, id DESC LIMIT 200',self::table()),ARRAY_A);
        if(!is_array($rows)){throw new RuntimeException('Audit unavailable.');}
        foreach($rows as &$row){$row['data']=json_decode($row['data'],true)??array();}return $rows;
    }
    public static function rate($bucket, $limit, $seconds) {
        global $wpdb;
        $id = 'rate_' . hash_hmac('sha256', $bucket . ':' . (int) floor(time() / $seconds), wp_salt('nonce'));
        $sql = $wpdb->prepare('INSERT INTO %i (id,kind,status,data,expires_at,created_at,updated_at) VALUES (%s, %s, %s, %s, %d, %d, %d) ON DUPLICATE KEY UPDATE data = CAST(data AS UNSIGNED) + 1',
            self::table(), $id, 'rate', 'active', '1', time() + $seconds * 2, time(), time());
        if ($wpdb->query($sql) === false) { return false; }
        return (int) $wpdb->get_var($wpdb->prepare('SELECT data FROM %i WHERE id = %s', self::table(), $id)) <= $limit;
    }
    public static function cleanup() {
        global $wpdb;
        MoeVibe_Artifacts::cleanup();
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE kind IN ('device','device_user') AND expires_at < %d LIMIT 2000",self::table(),time()));
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE kind='rotation' AND expires_at < %d LIMIT 1000",self::table(),time()));
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE kind IN ('media-transfer','media-chunk','plugin-transfer','plugin-chunk') AND expires_at < %d LIMIT 2000",self::table(),time()));
        // Retain operation receipts; erase only their encrypted previews when expired.
        $wpdb->query($wpdb->prepare("UPDATE %i SET data = '{}', status = 'expired' WHERE kind = 'consent' AND expires_at < %d", self::table(), time()));
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE expires_at > 0 AND expires_at < %d AND kind IN ('rate','access','code','refresh','audit','consent','client','admin-session') LIMIT 1000", self::table(), time() - DAY_IN_SECONDS));
        $wpdb->query($wpdb->prepare("UPDATE %i SET status = 'expired', data = '{}' WHERE kind = 'operation' AND status = 'pending' AND expires_at < %d", self::table(), time()));
        $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE kind = 'operation' AND updated_at < %d LIMIT 500", self::table(), time() - 30 * DAY_IN_SECONDS));
    }
}
