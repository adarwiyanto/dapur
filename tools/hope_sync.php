<?php
// CLI only: schedule periodically on the Dapur server; no public HTTP trigger.
if(PHP_SAPI!=='cli'){http_response_code(403);exit;}
require_once __DIR__.'/../core/hope_engine.php';
if(!hope_enabled()){fwrite(STDERR,"Migration HOPE belum dipasang.\n");exit(1);}
$failed=false;
try{hope_sync();}catch(Throwable $e){$failed=true;fwrite(STDERR,"Master HOPE gagal: ".$e->getMessage()."\n");}
foreach(all("SELECT id FROM hope_shipments WHERE status IN ('pending_sync','sync_failed','sent','partial') AND (last_attempt_at IS NULL OR last_attempt_at<DATE_SUB(NOW(),INTERVAL 1 MINUTE)) ORDER BY id LIMIT 100") as $s){
 try{hope_retry((int)$s['id']);}catch(Throwable $e){$failed=true;fwrite(STDERR,'Pengiriman #'.$s['id'].": ".$e->getMessage()."\n");}
}

if($failed) exit(1);
