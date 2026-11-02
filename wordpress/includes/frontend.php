<?php
if (!defined('ABSPATH')) { exit; }

/** Anonymous public-page inspection. It never uses WordPress HTTP/auth filters. */
final class MoeVibe_Frontend {
    public static function available($scope) {
        return !is_multisite() && function_exists('curl_init') && function_exists('dns_get_record') && function_exists('mb_substr') && class_exists('DOMDocument');
    }
    public static function public_post($c,$id) {
        $post=MoeVibe_Content::post($c,$id);
        if($post->post_status!=='publish'||$post->post_password!==''||!is_post_publicly_viewable($post)) {
            throw new RuntimeException('Only publicly viewable, unprotected published content can be inspected.');
        }
        return $post;
    }
    public static function run($c,$tool,$args) {
        $post=self::public_post($c,$args['id']);
        if(!MoeVibe_Store::rate('frontend:'.$c['id'],20,MINUTE_IN_SECONDS)){throw new RuntimeException('Frontend inspection limit reached.');}
        $inspector=new MoeVibe_Frontend_Inspector();
        $result=$inspector->inspect(get_permalink($post),home_url('/'),function($url)use($c,$post){
            // A same-origin redirect must still address content inside this grant.
            $id=url_to_postid($url);
            if(!$id&&$url===get_permalink($post)){$id=(int)$post->ID;}
            if(!$id){throw new RuntimeException('Redirect does not identify permitted public content.');}
            $target=self::public_post($c,$id);
            if(rtrim($url,'/')!==rtrim(get_permalink($target),'/')){throw new RuntimeException('Redirect is not the permitted content permalink.');}
        });
        return array('post_id'=>(int)$post->ID)+$result;
    }
}

/** Protected I/O seams permit synthetic tests; the public tool constructs this class directly. */
class MoeVibe_Frontend_Inspector {
    const MAX_BYTES=524288;
    const MAX_HEADERS=16384;
    const MAX_REDIRECTS=3;
    const TIMEOUT=10;
    protected function now(){return microtime(true);}
    private function remaining($deadline){$left=$deadline-$this->now();if($left<=0){throw new RuntimeException('Frontend inspection timed out.');}return $left;}
    private function origin($url) {
        $p=parse_url($url);
        if(!$p||!isset($p['scheme'],$p['host'])||!in_array(strtolower($p['scheme']),array('http','https'),true)
            ||isset($p['user'])||isset($p['pass'])||isset($p['fragment'])||strlen($url)>2048
            ||preg_match('~[\\\\\x00-\x20\x7f]~',rawurldecode($url))) {throw new RuntimeException('Unsafe frontend URL.');}
        $scheme=strtolower($p['scheme']);$host=strtolower($p['host']);$port=$p['port']??($scheme==='https'?443:80);
        if($port!==($scheme==='https'?443:80)||!preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}$/D',$host)){
            throw new RuntimeException('Frontend inspection requires a public DNS host and its standard HTTP(S) port.');
        }
        // Only WordPress plain permalinks may contain a query. Never follow nonce/token URLs.
        if(isset($p['query'])&&!preg_match('/^(p|page_id)=[1-9][0-9]*$/D',$p['query'])){throw new RuntimeException('Frontend URL query is not a public permalink.');}
        $path=rawurldecode($p['path']??'/');
        if(str_contains($path,'%')||preg_match('~(?:^|/)(?:wp-admin|wp-login\.php|wp-json|moevibe)(?:/|$)|(?:^|/)\.\.(?:/|$)~i',$path)){
            throw new RuntimeException('Only public frontend paths may be inspected.');
        }
        return array($scheme,$host,$port);
    }
    private static function in_network($ip,$cidr) {
        list($network,$bits)=explode('/',$cidr);$a=inet_pton($ip);$b=inet_pton($network);
        if($a===false||$b===false||strlen($a)!==strlen($b)){return false;}
        $bytes=intdiv((int)$bits,8);$rest=(int)$bits%8;
        return substr($a,0,$bytes)===substr($b,0,$bytes)&&(!$rest||((ord($a[$bytes])^ord($b[$bytes]))&(255<<(8-$rest)))===0);
    }
    public static function public_address($ip) {
        if(!filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_NO_PRIV_RANGE|FILTER_FLAG_NO_RES_RANGE)){return false;}
        $blocked=array('0.0.0.0/8','100.64.0.0/10','192.0.0.0/24','192.0.2.0/24','192.88.99.0/24','198.18.0.0/15','198.51.100.0/24','203.0.113.0/24','224.0.0.0/4','240.0.0.0/4',
            '2001::/23','2001:db8::/32','2002::/16','3fff::/20');
        if(str_contains($ip,':')&&!self::in_network($ip,'2000::/3')){return false;}
        foreach($blocked as $range){if(self::in_network($ip,$range)){return false;}}return true;
    }
    protected function resolve($host,$depth=0) {
        if($depth>4){throw new RuntimeException('DNS alias limit reached.');}
        $records=@dns_get_record($host,DNS_A|DNS_AAAA|DNS_CNAME);
        if(!$records||count($records)>32){throw new RuntimeException('Frontend DNS is unavailable.');}
        $ips=array();
        foreach($records as $r){
            if(isset($r['ip'])){$ips[]=$r['ip'];}elseif(isset($r['ipv6'])){$ips[]=$r['ipv6'];}
            elseif(($r['type']??'')==='CNAME'){
                $alias=rtrim($r['target'],'.');
                if(!preg_match('/^[a-z0-9.-]{1,253}$/iD',$alias)){throw new RuntimeException('Invalid DNS alias.');}
                $ips=array_merge($ips,$this->resolve($alias,$depth+1));
            }
        }
        return array_values(array_unique($ips));
    }
    private function redirect($url,$location) {
        if($location===''||strlen($location)>2048||preg_match('~[\\\\\x00-\x20\x7f]~',$location)){throw new RuntimeException('Invalid redirect.');}
        if(preg_match('~^https?://~i',$location)){return $location;}
        $p=parse_url($url);$base=$p['scheme'].'://'.$p['host'];
        if(str_starts_with($location,'//')){return $p['scheme'].':'.$location;}
        if(str_starts_with($location,'/')){return $base.$location;}
        if(str_starts_with($location,'?')){return $base.($p['path']??'/').$location;}
        if(preg_match('~^[a-z][a-z0-9+.-]*:~i',$location)){throw new RuntimeException('Invalid redirect scheme.');}
        return $base.preg_replace('~/[^/]*$~','/',($p['path']??'/')).$location;
    }
    protected function request($url,$ips,$seconds,$max_bytes) {
        $p=parse_url($url);$scheme=strtolower($p['scheme']);$host=strtolower($p['host']);$port=$p['port']??($scheme==='https'?443:80);
        // Normalize the authority used by both cURL and its DNS override. Mixed-case
        // HTTPS must not accidentally pin port 80 while cURL resolves port 443 again.
        $url=$scheme.'://'.$host.':'.$port.($p['path']??'/').(isset($p['query'])?'?'.$p['query']:'');
        $addresses=array_map(fn($ip)=>str_contains($ip,':')?'['.$ip.']':$ip,$ips);
        $body='';$headers=array();$header_bytes=0;$overflow=false;
        $ch=curl_init();
        $options=array(CURLOPT_URL=>$url,CURLOPT_HTTPGET=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_MAXREDIRS=>0,
            CURLOPT_PROXY=>'',CURLOPT_NOPROXY=>'*',CURLOPT_NETRC=>CURL_NETRC_IGNORED,
            CURLOPT_RESOLVE=>array($host.':'.$port.':'.implode(',',$addresses)),
            CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2,CURLOPT_CONNECTTIMEOUT_MS=>min(3000,(int)ceil($seconds*1000)),
            CURLOPT_TIMEOUT_MS=>(int)ceil($seconds*1000),CURLOPT_ENCODING=>'identity',CURLOPT_USERAGENT=>'MoeVibe-Frontend-Inspector',
            CURLOPT_HTTPHEADER=>array('Accept: text/html','Cache-Control: no-cache'),
            CURLOPT_HEADERFUNCTION=>function($handle,$line)use(&$headers,&$header_bytes,&$overflow){
                $header_bytes+=strlen($line);if($header_bytes>self::MAX_HEADERS){$overflow=true;return 0;}
                if(preg_match('~^HTTP/\S+\s+\d{3}~',$line)){$headers=array();}
                elseif(str_contains($line,':')){list($key,$value)=explode(':',$line,2);$key=strtolower(trim($key));if(in_array($key,array('content-type','location','x-robots-tag'),true)){$headers[$key][]=trim($value);}}
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION=>function($handle,$chunk)use(&$body,&$overflow,$max_bytes){if(strlen($body)+strlen($chunk)>$max_bytes){$overflow=true;return 0;}$body.=$chunk;return strlen($chunk);});
        $ca=ABSPATH.WPINC.'/certificates/ca-bundle.crt';if(is_file($ca)){$options[CURLOPT_CAINFO]=$ca;}
        if(!curl_setopt_array($ch,$options)){throw new RuntimeException('Frontend HTTP transport is unavailable.');}
        $ok=curl_exec($ch);$status=curl_getinfo($ch,CURLINFO_RESPONSE_CODE);$peer=curl_getinfo($ch,CURLINFO_PRIMARY_IP);
        if($overflow){throw new RuntimeException('Frontend response exceeds the inspection size limit.');}
        if($ok===false){throw new RuntimeException('Anonymous frontend request failed or timed out.');}
        return array('status'=>$status,'headers'=>$headers,'body'=>$body,'peer'=>$peer);
    }
    public function inspect($url,$home,$authorize) {
        $deadline=$this->now()+self::TIMEOUT;$origin=$this->origin($home);$chain=array();$seen=array();$bytes=0;
        $base_path=rtrim(rawurldecode(parse_url($home,PHP_URL_PATH)?:'/'),'/');
        for($hop=0;$hop<=self::MAX_REDIRECTS;$hop++){
            if($this->origin($url)!==$origin||isset($seen[$url])){throw new RuntimeException('Cross-origin or repeated redirect rejected.');}
            $path=rawurldecode(parse_url($url,PHP_URL_PATH)?:'/');
            if($base_path!==''&&$path!==$base_path&&!str_starts_with($path,$base_path.'/')){throw new RuntimeException('URL is outside the WordPress site path.');}
            $authorize($url);$seen[$url]=true;$this->remaining($deadline);
            $ips=$this->resolve($origin[1]);
            if(!$ips||count($ips)>32){throw new RuntimeException('No bounded public DNS answer.');}
            foreach($ips as $ip){if(!self::public_address($ip)){throw new RuntimeException('Non-public DNS address rejected.');}}
            $response=$this->request($url,$ips,$this->remaining($deadline),self::MAX_BYTES-$bytes);$this->remaining($deadline);
            if(!self::public_address($response['peer'])||!in_array(inet_pton($response['peer']),array_map('inet_pton',$ips),true)){throw new RuntimeException('Frontend peer differs from the validated DNS addresses.');}
            $bytes+=strlen($response['body']);if($bytes>self::MAX_BYTES){throw new RuntimeException('Frontend response exceeds the inspection size limit.');}
            $status=(int)$response['status'];$chain[]=array('url'=>$url,'status'=>$status);
            if(in_array($status,array(301,302,303,307,308),true)){
                $locations=$response['headers']['location']??array();if(count($locations)!==1){throw new RuntimeException('Redirect requires one unambiguous location.');}
                $url=$this->redirect($url,$locations[0]);continue;
            }
            $result=array('evidence'=>'server_output','rendered'=>false,'untrusted_content'=>true,'checked_at'=>gmdate('c'),
                'url'=>$url,'status'=>$status,'redirects'=>$chain,'response_bytes'=>$bytes,
                'limits'=>array('max_bytes'=>self::MAX_BYTES,'http_budget_seconds'=>self::TIMEOUT,'max_redirects'=>self::MAX_REDIRECTS),
                'notice'=>'匿名訪客的伺服器輸出；未執行 JavaScript，也未驗證實際畫面或互動。');
            if($status<200||$status>=300){return $result+array('summary'=>null,'issue'=>'http_status');}
            $types=$response['headers']['content-type']??array();
            if(count($types)!==1||!preg_match('~^text/html(?:\s*;|$)~i',$types[0])){throw new RuntimeException('Frontend response is not HTML.');}
            return $result+array('summary'=>$this->summarize($response['body']),'http_robots'=>array_map(fn($v)=>self::text($v,300),array_slice($response['headers']['x-robots-tag']??array(),0,5)));
        }
        throw new RuntimeException('Frontend redirect limit reached.');
    }
    private static function text($value,$limit=300){return mb_substr(trim(preg_replace('/\s+/u',' ',wp_strip_all_tags($value))??''),0,$limit);}
    private static function public_url($value) {
        $p=parse_url($value);if(!$p||isset($p['user'])||isset($p['pass'])){return null;}
        if(isset($p['scheme'])&&!in_array(strtolower($p['scheme']),array('http','https'),true)){return null;}
        // URL query/fragment values may contain tracking IDs or signed credentials.
        return self::text((isset($p['host'])?($p['scheme']??'https').'://'.$p['host']:'').($p['path']??''),500);
    }
    private function summarize($html) {
        $doc=new DOMDocument();$doc->resolveExternals=false;$doc->substituteEntities=false;
        if(!@$doc->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING)){throw new RuntimeException('Frontend HTML could not be parsed.');}
        $out=array('title'=>self::text($doc->getElementsByTagName('title')->item(0)->textContent??''),'meta'=>array(),'headings'=>array(),'images'=>array());
        foreach($doc->getElementsByTagName('meta')as $tag){
            $key=strtolower($tag->getAttribute('name')?:$tag->getAttribute('property'));
            if(!in_array($key,array('description','robots','og:title','og:description','og:image','og:url','og:type'),true)){continue;}
            if(count($out['meta'])>=24){break;}$value=$tag->getAttribute('content');
            $out['meta'][]=array('name'=>$key,'value'=>in_array($key,array('og:image','og:url'),true)?self::public_url($value):self::text($value));
        }
        $out['canonical']=array();foreach($doc->getElementsByTagName('link')as $tag){if(strtolower($tag->getAttribute('rel'))==='canonical'&&count($out['canonical'])<5){$out['canonical'][]=self::public_url($tag->getAttribute('href'));}}
        $xpath=new DOMXPath($doc);foreach($xpath->query('//h1|//h2')as $tag){if(count($out['headings'])>=10){break;}$out['headings'][]=array('level'=>$tag->tagName,'text'=>self::text($tag->textContent,160));}
        $images=$doc->getElementsByTagName('img');$out['image_count']=$images->length;$out['images_without_alt']=0;
        foreach($images as $tag){if(!$tag->hasAttribute('alt')){$out['images_without_alt']++;}if(count($out['images'])<10){$out['images'][]=array('src'=>self::public_url($tag->getAttribute('src')),'alt'=>self::text($tag->getAttribute('alt'),120));}}
        $out['script_count']=$doc->getElementsByTagName('script')->length;
        return $out;
    }
}
