<?php
if (!defined('ABSPATH')) { exit; }

/** Public GitHub releases only. Remote text, redirects and credentials never enter receipts. */
final class MoeVibe_Update_Exception extends RuntimeException {}

final class MoeVibe_GitHub_Releases {
    const JSON_LIMIT = 2097152;
    const CHECKSUM_LIMIT = 65536;
    const VERSION_PATTERN = '/^(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)\.(0|[1-9][0-9]*)(?:-(?:alpha|beta|rc)\.(?:0|[1-9][0-9]*)(?:\.(?:0|[1-9][0-9]*))*)?$/D';

    public static function repository($value) {
        if (!is_string($value)) { throw new MoeVibe_Update_Exception('請填寫 GitHub 儲存庫的「擁有者／名稱」。'); }
        $value = trim($value);
        if (!preg_match('~^[a-zA-Z0-9][a-zA-Z0-9-]{0,38}/[a-zA-Z0-9_-][a-zA-Z0-9_.-]{0,99}$~D', $value) || str_contains($value, '..')) {
            throw new MoeVibe_Update_Exception('儲存庫格式須為 owner/repository，不含網址、權杖或查詢參數。');
        }
        return strtolower($value);
    }
    private static function request($url, $limit, $asset=false) {
        $origin=$url;
        for ($hop=0; $hop<4; $hop++) {
            $p = wp_parse_url($url);
            $hosts = $asset ? ($hop===0 ? array('github.com') : array('github.com','release-assets.githubusercontent.com','objects.githubusercontent.com')) : array('api.github.com');
            if (!$p || ($p['scheme']??'')!=='https' || !in_array($p['host']??'', $hosts, true) || isset($p['user']) || isset($p['pass']) || isset($p['fragment']) || (isset($p['port']) && $p['port']!==443)) {
                throw new MoeVibe_Update_Exception('GitHub 下載位置不符合允許的來源。');
            }
            // GitHub may normalize repository casing, but cannot change the asset/repository.
            if ($asset && $hop>0 && $p['host']==='github.com' && strcasecmp($url,$origin)!==0) {
                throw new MoeVibe_Update_Exception('GitHub 重新導向不可變更儲存庫或資產。');
            }
            $headers = array('Accept'=>$asset?'application/octet-stream':'application/vnd.github+json');
            if (!$asset) { $headers['X-GitHub-Api-Version']='2022-11-28'; }
            $response = wp_safe_remote_get($url, array('timeout'=>25, 'redirection'=>0, 'sslverify'=>true,
                'limit_response_size'=>$limit+1, 'cookies'=>array(), 'headers'=>$headers,
                'user-agent'=>'MoeVibe/'.MoeVibe_Store::VERSION, 'reject_unsafe_urls'=>true));
            if (is_wp_error($response)) { throw new MoeVibe_Update_Exception('無法連上 GitHub，請稍後檢查網路與主機連線限制。'); }
            $status = (int)wp_remote_retrieve_response_code($response);
            if ($asset && in_array($status, array(301,302,303,307,308), true)) {
                $url = wp_remote_retrieve_header($response, 'location');
                if (!is_string($url) || strlen($url)>8192) { throw new MoeVibe_Update_Exception('GitHub 下載重新導向無效。'); }
                continue;
            }
            if ($status===403 || $status===429) { throw new MoeVibe_Update_Exception('GitHub 暫時限制請求；下次排程會再檢查。'); }
            if ($status!==200) { throw new MoeVibe_Update_Exception('讀取 GitHub 失敗，請確認儲存庫及 Release 資產已公開。'); }
            $body = wp_remote_retrieve_body($response);
            if (!is_string($body) || strlen($body)>$limit) { throw new MoeVibe_Update_Exception('GitHub 回應超過允許大小。'); }
            return $body;
        }
        throw new MoeVibe_Update_Exception('GitHub 下載重新導向過多。');
    }
    private static function json($bytes) {
        try { return json_decode($bytes, true, 32, JSON_THROW_ON_ERROR); }
        catch (Throwable $error) { throw new MoeVibe_Update_Exception('GitHub 發布資料不是有效的 JSON。'); }
    }
    private static function asset($assets, $repository, $tag, $name, $limit) {
        if (!is_array($assets) || count($assets)>100) { throw new MoeVibe_Update_Exception('Release 資產清單無效。'); }
        $found = array_values(array_filter($assets, fn($a)=>is_array($a)&&($a['name']??null)===$name));
        if (count($found)!==1) { throw new MoeVibe_Update_Exception('新版缺少唯一的外掛 ZIP 或校驗清單。'); }
        $a = $found[0];
        $url = 'https://github.com/'.$repository.'/releases/download/'.$tag.'/'.$name;
        if (($a['state']??'')!=='uploaded' || !is_int($a['size']??null) || $a['size']<1 || $a['size']>$limit || !is_string($a['browser_download_url']??null) || strcasecmp($a['browser_download_url'],$url)!==0) {
            throw new MoeVibe_Update_Exception('Release 資產的大小或下載來源不符。');
        }
        $digest = $a['digest']??null;
        if ($digest!==null && (!is_string($digest) || !preg_match('/^sha256:[a-f0-9]{64}$/D',$digest))) {
            throw new MoeVibe_Update_Exception('GitHub 資產校驗格式無效。');
        }
        return array('url'=>$url,'bytes'=>$a['size'],'digest'=>$digest===null?null:substr($digest,7));
    }
    public static function latest($repository, $channel, $installed) {
        $repository = self::repository($repository);
        if (!in_array($channel,array('stable','prerelease'),true)) { throw new MoeVibe_Update_Exception('更新頻道無效。'); }
        // Bounded listing: inspect the 20 most recent releases, then compare versions.
        $releases = self::json(self::request('https://api.github.com/repos/'.$repository.'/releases?per_page=20',self::JSON_LIMIT));
        if (!is_array($releases) || !array_is_list($releases) || count($releases)>20) { throw new MoeVibe_Update_Exception('GitHub Release 清單格式無效。'); }
        $selected = null; $version = null; $tag = null;
        foreach ($releases as $r) {
            if (!is_array($r) || ($r['draft']??true)!==false || !is_bool($r['prerelease']??null) || !is_string($r['tag_name']??null)) { continue; }
            $t = $r['tag_name']; $v = str_starts_with($t,'v')?substr($t,1):$t;
            if (strlen($v)>80 || !preg_match(self::VERSION_PATTERN,$v)) { continue; }
            if ($channel==='stable' && ($r['prerelease'] || str_contains($v,'-'))) { continue; }
            if (version_compare($v,$installed,'<=') || ($version!==null && version_compare($v,$version,'<='))) { continue; }
            $selected=$r; $version=$v; $tag=$t;
        }
        if ($selected===null) { return null; }
        $filename='moevibe-wordpress-'.$version.'.zip';
        $zip=self::asset($selected['assets']??null,$repository,$tag,$filename,MoeVibe_Plugin_Update::MAX_ZIP);
        $checksum=self::asset($selected['assets']??null,$repository,$tag,'checksums-'.$version.'.json',self::CHECKSUM_LIMIT);
        $bytes=self::request($checksum['url'],self::CHECKSUM_LIMIT,true);
        if (strlen($bytes)!==$checksum['bytes'] || ($checksum['digest']!==null && !hash_equals($checksum['digest'],hash('sha256',$bytes)))) {
            throw new MoeVibe_Update_Exception('校驗清單的大小或 SHA-256 不符。');
        }
        $items=self::json($bytes);
        if (!is_array($items) || !array_is_list($items) || count($items)>100) { throw new MoeVibe_Update_Exception('校驗清單格式無效。'); }
        $found=array_values(array_filter($items,fn($item)=>is_array($item)&&($item['file']??null)===$filename));
        if (count($found)!==1 || ($found[0]['bytes']??null)!==$zip['bytes'] || !is_string($found[0]['sha256']??null) || !preg_match('/^[a-f0-9]{64}$/D',$found[0]['sha256'])) {
            throw new MoeVibe_Update_Exception('外掛 ZIP 缺少有效的大小與 SHA-256。');
        }
        $sha=$found[0]['sha256'];
        if ($zip['digest']!==null && !hash_equals($zip['digest'],$sha)) { throw new MoeVibe_Update_Exception('GitHub 與發布清單的 SHA-256 不一致。'); }
        return array('repository'=>$repository,'version'=>$version,'tag'=>$tag,'bytes'=>$zip['bytes'],'sha256'=>$sha,
            'url'=>$zip['url'],'release_url'=>'https://github.com/'.$repository.'/releases/tag/'.$tag,
            'key'=>hash('sha256',$repository.'|'.$tag.'|'.$sha));
    }
    public static function download($release) {
        $repository=self::repository($release['repository']??null);
        $version=$release['version']??''; $tag=$release['tag']??'';
        if (!is_string($version) || !preg_match(self::VERSION_PATTERN,$version) || !in_array($tag,array($version,'v'.$version),true)
            || !is_int($release['bytes']??null) || $release['bytes']<1 || $release['bytes']>MoeVibe_Plugin_Update::MAX_ZIP
            || !is_string($release['sha256']??null) || !preg_match('/^[a-f0-9]{64}$/D',$release['sha256'])) {
            throw new MoeVibe_Update_Exception('待更新套件資料無效，請重新檢查。');
        }
        // Reconstruct the URL; never accept a persisted or caller-provided download URL.
        $url='https://github.com/'.$repository.'/releases/download/'.$tag.'/moevibe-wordpress-'.$version.'.zip';
        $bytes=self::request($url,MoeVibe_Plugin_Update::MAX_ZIP,true);
        if (strlen($bytes)!==$release['bytes'] || !hash_equals($release['sha256'],hash('sha256',$bytes))) {
            throw new MoeVibe_Update_Exception('下載套件的大小或 SHA-256 不符，已停止安裝。');
        }
        return $bytes;
    }
}
