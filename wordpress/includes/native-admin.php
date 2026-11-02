<?php
if (!defined('ABSPATH')) { exit; }

/** Explicit, expiring delegation of the owner's native single-site dashboard. */
final class MoeVibe_Native_Admin {
    const SCOPE = 'site:admin';
    const KIND = 'admin-session';
    const ACTION = 'moevibe-admin-session';
    const CLAIM_COOKIE = 'moevibe_admin_claim';
    const MARKER = 'moevibe_admin_session';

    public static function boot() {
        add_action('login_form_'.self::ACTION, array(__CLASS__, 'landing'));
        add_filter('determine_current_user', array(__CLASS__, 'authenticate'), 1000);
    }

    private static function origin($url) {
        $p=wp_parse_url($url);
        return is_array($p)&&isset($p['scheme'],$p['host']) ? strtolower($p['scheme'].'://'.$p['host']).(isset($p['port'])?':'.$p['port']:'') : '';
    }

    public static function available($scope) {
        return !is_multisite() && self::origin(site_url('/'))===self::origin(home_url('/'))
            && wp_parse_url(site_url('/'), PHP_URL_SCHEME)==='https';
    }

    private static function authority($c) {
        if (!self::available(self::SCOPE) || !MoeVibe_Store::ready() || !MoeVibe_Registry::allows($c, 'create_admin_session')) {
            throw new RuntimeException('Native dashboard access has not been explicitly granted for this site.');
        }
        $owner=get_userdata((int)$c['owner_id']);
        if (!$owner || !in_array('administrator',$owner->roles,true)) {
            throw new RuntimeException('Native dashboard delegation requires an existing site administrator.');
        }
        return array('owner_id'=>(int)$owner->ID,'blog_id'=>get_current_blog_id(),
            'grant_revision'=>(int)($c['data']['grant_revision']??1),'policy_revision'=>(int)($c['data']['policy_revision']??1),
            'capabilities'=>MoeVibe_Management::revision($owner->allcaps),
            'origin'=>self::origin(site_url('/')));
    }

    private static function row($c,$id) {
        $r=MoeVibe_Store::get(self::KIND,$id);
        if (!$r || $r['connection_id']!==$c['id'] || (int)$r['owner_id']!==(int)$c['owner_id']) {
            throw new RuntimeException('Dashboard session is unavailable.');
        }
        return $r;
    }

    private static function connection($r) {
        $c=MoeVibe_Store::connection($r['connection_id']);
        if (!$c) { throw new RuntimeException('Dashboard connection is no longer active.'); }
        $c['token_scopes']=$r['data']['token_scopes'];
        if (!hash_equals(MoeVibe_Management::revision($r['data']['authority']),MoeVibe_Management::revision(self::authority($c)))) {
            throw new RuntimeException('Dashboard authorization changed. Request a new session after reviewing the connection.');
        }
        return $c;
    }

    public static function prepare($c,$tool,$a) {
        if ($tool==='create_admin_session') {
            return array('authority'=>self::authority($c),'minutes'=>$a['minutes']??15,
                'access'=>'native_site_administrator','range'=>'current_site',
                'notice'=>'原生後台具有授權管理員的完整網站權限，包含私人內容、外掛設定與刪除。後台操作不經 MCP 逐筆核准與資料範圍限制；不能代替本人核准 MoeVibe 授權或待核准操作。');
        }
        $r=self::row($c,$a['session_id']);
        return array('session_id'=>$r['id'],'connection_id'=>$r['connection_id'],'owner_id'=>(int)$r['owner_id']);
    }

    public static function run($c,$tool,$a) {
        if ($tool==='create_admin_session') {
            $before=self::prepare($c,$tool,$a);
            $id=MoeVibe_Store::id();$ticket=bin2hex(random_bytes(32));
            $r=MoeVibe_Store::put(self::KIND,$id,array('ticket_hash'=>hash('sha256',$ticket),
                'authority'=>$before['authority'],'minutes'=>$before['minutes'],'token_scopes'=>$c['token_scopes']),
                array('status'=>'ready','connection_id'=>$c['id'],'owner_id'=>$c['owner_id'],'expires_at'=>time()+300));
            MoeVibe_Store::audit('admin_session.created',$c['id'],$id);
            return array('session_id'=>$id,'status'=>'ready','expires_at'=>gmdate('c',(int)$r['expires_at']),
                'session_minutes'=>$before['minutes'],'access'=>'native_site_administrator','range'=>'current_site',
                // Fragments are not sent to HTTP servers, access logs or Referer headers.
                'login_url'=>site_url('wp-login.php?action='.self::ACTION,'login').'#id='.rawurlencode($id).'&ticket='.$ticket,
                'instructions'=>'在獨立瀏覽器工作階段開啟這個一次性連結。它提供完整網站管理權限；不要把連結寫入檔案或分享。後台操作仍須符合使用者交辦範圍，不能核准自己的 MoeVibe 操作。');
        }
        $r=self::row($c,$a['session_id']);
        if ($tool==='revoke_admin_session') {
            self::revoke($r);
            return array('session_id'=>$r['id'],'status'=>'revoked');
        }
        if ($tool==='read_admin_session') {
            $status=$r['status'];
            if (in_array($status,array('ready','active'),true)) {
                try {
                    if ((int)$r['expires_at']<=time()) { $status='expired'; }
                    else { self::connection($r); }
                } catch (Throwable $e) { $status='invalidated'; }
            }
            return array('session_id'=>$r['id'],'status'=>$status,'expires_at'=>gmdate('c',(int)$r['expires_at']),
                'access'=>'native_site_administrator','range'=>'current_site');
        }
        throw new InvalidArgumentException('Unknown native dashboard action.');
    }

    /** Consume once under the same site lock used by grant changes. Never return a ticket on read. */
    public static function consume($id,$ticket) {
        if (!is_string($id)||!preg_match('/^[a-f0-9-]{36}$/D',$id)||!is_string($ticket)||!preg_match('/^[a-f0-9]{64}$/D',$ticket)) {
            throw new RuntimeException('Invalid or expired dashboard link.');
        }
        return MoeVibe_Store::lock(function()use($id,$ticket){
            $r=MoeVibe_Store::get(self::KIND,$id);
            if (!$r || $r['status']!=='ready' || (int)$r['expires_at']<=time()
                || !hash_equals($r['data']['ticket_hash']??'',hash('sha256',$ticket))) {
                throw new RuntimeException('Invalid or expired dashboard link.');
            }
            self::connection($r);
            $expires=time()+$r['data']['minutes']*MINUTE_IN_SECONDS;
            $manager=WP_Session_Tokens::get_instance((int)$r['owner_id']);
            $token=$manager->create($expires);
            try {
                $session=$manager->get($token);$session[self::MARKER]=$id;$manager->update($token,$session);
                $data=$r['data'];unset($data['ticket_hash']);$data['session_token']=MoeVibe_Store::seal($token);
                if (!MoeVibe_Store::transition(self::KIND,$id,'ready',array('status'=>'active','data'=>$data,'expires_at'=>$expires))) {
                    throw new RuntimeException('Dashboard link was already consumed.');
                }
            } catch (Throwable $e) { $manager->destroy($token);throw $e; }
            MoeVibe_Store::audit('admin_session.started',$r['connection_id'],$id);
            return array('owner_id'=>(int)$r['owner_id'],'token'=>$token,'expires_at'=>$expires,'session_id'=>$id);
        });
    }

    private static function markers($user_id) {
        $out=array();
        foreach(array('auth','secure_auth','logged_in')as $scheme) {
            $cookie=wp_parse_auth_cookie('', $scheme);
            if (!$cookie) { continue; }
            $user=get_user_by('login',$cookie['username']);
            if (!$user || (int)$user->ID!==$user_id) { continue; }
            $session=WP_Session_Tokens::get_instance($user_id)->get($cookie['token']);
            if (!empty($session[self::MARKER])) { $out[$cookie['token']]=$session[self::MARKER]; }
        }
        return $out;
    }

    public static function authenticate($user_id) {
        $user_id=(int)$user_id;
        if (!$user_id) { return $user_id; }
        foreach(self::markers($user_id)as $token=>$id) {
            try {
                $r=MoeVibe_Store::get(self::KIND,$id);
                if (!$r || $r['status']!=='active' || (int)$r['owner_id']!==$user_id || (int)$r['expires_at']<=time()) {
                    throw new RuntimeException('Dashboard session ended.');
                }
                self::connection($r);
            } catch (Throwable $e) {
                WP_Session_Tokens::get_instance($user_id)->destroy($token);
                return 0;
            }
        }
        return $user_id;
    }

    public static function assert_owner_session() {
        if (self::markers(get_current_user_id())) {
            throw new RuntimeException('請由網站本人使用自己的登入工作階段核准；受委派後台不能自行核准或變更 MoeVibe 授權。');
        }
    }

    private static function revoke($r) {
        if (!empty($r['data']['session_token'])) {
            WP_Session_Tokens::get_instance((int)$r['owner_id'])->destroy(MoeVibe_Store::open($r['data']['session_token']));
        }
        $data=$r['data'];unset($data['ticket_hash'],$data['session_token']);
        MoeVibe_Store::update(self::KIND,$r['id'],array('status'=>'revoked','data'=>$data));
        MoeVibe_Store::audit('admin_session.revoked',$r['connection_id'],$r['id']);
    }

    public static function revoke_all() {
        foreach(array('ready','active')as $status) {
            foreach(MoeVibe_Store::find(self::KIND,array('status'=>$status),0)as $r) { self::revoke($r); }
        }
    }

    public static function validate_claim_request($origin,$cookie,$challenge) {
        if (!is_ssl() || !is_string($origin) || $origin!==self::origin(site_url('/'))
            || !is_string($cookie) || !is_string($challenge) || !preg_match('/^[a-f0-9]{48}$/D',$cookie)
            || !hash_equals($cookie,$challenge)) { throw new RuntimeException('Invalid dashboard sign-in request.'); }
    }

    private static function claim_cookie($value,$expires) {
        setcookie(self::CLAIM_COOKIE,$value,array('expires'=>$expires,'path'=>'/','secure'=>true,'httponly'=>true,'samesite'=>'Strict'));
    }

    public static function landing() {
        MoeVibe_HTTP::headers();
        $origin=self::origin(site_url('/'));$p=wp_parse_url(site_url('/'));
        $host=strtolower($p['host'].(isset($p['port'])?':'.$p['port']:''));
        if (!self::available(self::SCOPE)||!MoeVibe_Store::ready()||strtolower($_SERVER['HTTP_HOST']??'')!==$host) {
            wp_die('網站管理入口目前不可用。','MoeVibe',array('response'=>403));
        }
        try {
            if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
                self::validate_claim_request($_SERVER['HTTP_ORIGIN']??'',$_COOKIE[self::CLAIM_COOKIE]??'',$_POST['challenge']??'');
                $session=self::consume($_POST['session_id']??'',$_POST['ticket']??'');
                self::claim_cookie('',time()-3600);
                wp_set_auth_cookie($session['owner_id'],false,true,$session['token']);
                wp_safe_redirect(admin_url(),303);exit;
            }
            if (($_SERVER['REQUEST_METHOD']??'GET')!=='GET') { throw new RuntimeException('Unsupported method.'); }
            $challenge=bin2hex(random_bytes(24));self::claim_cookie($challenge,time()+300);
            $nonce=base64_encode(random_bytes(24));
            header("Content-Security-Policy: default-src 'none'; script-src 'nonce-".$nonce."'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
            header('Content-Type: text/html; charset=utf-8');
            echo '<!doctype html><html lang="zh-Hant"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>MoeVibe 網站管理</title><body><main><h1>開啟網站後台</h1><p>這個工作階段使用已授權的網站管理員權限，並會自動到期。</p><form method="post" action="'.esc_url(site_url('wp-login.php?action='.self::ACTION,'login')).'"><input type="hidden" name="session_id"><input type="hidden" name="ticket"><input type="hidden" name="challenge" value="'.esc_attr($challenge).'"><button type="submit" disabled>進入網站管理</button></form><p id="status">正在確認連結。</p></main><script nonce="'.esc_attr($nonce).'">';
            echo 'const p=new URLSearchParams(location.hash.slice(1));history.replaceState(null,"",location.pathname+location.search);const id=p.get("id")||"",ticket=p.get("ticket")||"";if(/^[a-f0-9-]{36}$/.test(id)&&/^[a-f0-9]{64}$/.test(ticket)){document.querySelector("[name=session_id]").value=id;document.querySelector("[name=ticket]").value=ticket;document.querySelector("button").disabled=false;document.getElementById("status").textContent="請在此瀏覽器完成這次登入。";}else{document.getElementById("status").textContent="連結不完整或已失效，請回到 MoeVibe 重新確認。";}';
            echo '</script></body></html>';exit;
        } catch (Throwable $e) {
            // Never reflect supplied tickets, cookies, request bodies or exception details.
            wp_die('這個網站管理連結已使用、失效，或登入要求不符。請回到 MoeVibe 查詢工作階段狀態。','MoeVibe',array('response'=>403));
        }
    }
}
