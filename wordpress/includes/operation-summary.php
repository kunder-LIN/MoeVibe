<?php
if (!defined('ABSPATH')) { exit; }

/** Bounded proposal descriptions, encrypted with the operation and permission-filtered on read. */
final class MoeVibe_Operation_Summary {
    public static function label($tool) {
        $action=MoeVibe_Management::action($tool);
        $names=array('create_draft'=>'新增草稿','update_draft'=>'修改草稿','trash_draft'=>'草稿移到垃圾桶',
            'trash_code_workspace'=>'程式草稿移到垃圾桶','restore_code_workspace'=>'還原程式草稿');
        return $names[$tool]??$action['label']??'網站操作';
    }
    public static function proposal($tool,$args) {
        $action=MoeVibe_Management::action($tool);
        $label=self::label($tool);
        $target=array();
        foreach(array('id','menu_id','item_id','revision_id')as $key){if(isset($args[$key])&&is_int($args[$key])){$target[$key]=$args[$key];}}
        foreach(array('workspace_id','backup_id','job_id','archive_id','package_id','upload_id')as $key){if(isset($args[$key])&&preg_match('/^[a-zA-Z0-9_-]{1,96}$/D',$args[$key])){$target[$key]=$args[$key];}}
        if(isset($args['slug'])&&str_contains($tool,'plugin')&&preg_match('/^[a-zA-Z0-9._-]{1,100}$/D',$args['slug'])){$target['plugin']=$args['slug'];}
        if(isset($args['target'])&&preg_match('~^(plugin|theme):[a-zA-Z0-9._/-]{1,120}$~D',$args['target'])){$target['package']=$args['target'];}
        if(!$target){$target['kind']=in_array($tool,array('create_draft','create_content'),true)?'new_draft':'site_or_new_object';}
        $labels=array('title'=>'標題','content'=>'內文','excerpt'=>'摘要','description'=>'描述','name'=>'名稱','status'=>'狀態','author'=>'作者','slug'=>'網址名稱','term_ids'=>'分類關聯','image_id'=>'分享圖片','noindex'=>'搜尋索引','canonical_path'=>'標準網址','redirect_path'=>'轉址','changes'=>'程式檔案變更','data_base64'=>'圖片資料','role'=>'角色','email'=>'電子郵件欄位','url'=>'連結','version'=>'版本');
        $changes=array();
        foreach(array_keys($args)as $key){
            if(in_array($key,array('request_id','revision','id','workspace_id','backup_id','job_id','target','menu_id','item_id','revision_id'),true)){continue;}
            // Only field names, never submitted content, credentials or personal values.
            $changes[]=$labels[$key]??$key;if(count($changes)>=12){break;}
        }
        if(!$changes){$changes[]=$label;}
        $impact=$action['description']??($tool==='trash_draft'?'草稿移到垃圾桶；可於保留期限內還原。':'只影響本連線的草稿，尚未發布。');
        return array('action'=>$tool,'label'=>$label,'target'=>$target,'changes'=>$changes,'impact'=>mb_substr($impact,0,400));
    }
    public static function next_step($status) {
        return match($status){
            'pending'=>'開啟核准入口核對本次修改；目前尚未執行。核准後查詢這筆操作的結果。',
            'succeeded'=>'操作已完成；查看結果及目標內容。若回覆包含背景工作 ID，繼續查詢該工作的完成狀態。',
            'failed'=>'操作回報失敗；查看結果與診斷，再決定下一步。',
            'partial'=>'只有部分項目完成；逐項核對結果與網站現況，勿自動重送整批。',
            'executing','unknown'=>'先查詢這筆操作及網站現況；勿以新的 request_id 自動重送。',
            'denied'=>'這筆修改已拒絕，未執行；需要修改時提出新的申請。',
            'cancelled'=>'連線或申請已失效，這筆修改未執行。',
            'expired'=>'這筆申請已到期，未執行；先讀取最新內容，再提出申請。',
            default=>'查詢這筆操作的目前狀態。'
        };
    }
}
