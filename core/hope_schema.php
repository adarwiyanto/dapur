<?php
declare(strict_types=1);
require_once __DIR__.'/db.php';

const HOPE_SCHEMA_TABLES=['hope_products','hope_bom_items','hope_productions','hope_production_items','hope_stock_ledger','hope_shipments','hope_receipts','hope_sync_logs','hope_branches'];

function hope_schema_missing(PDO $db): array {
    $q=$db->prepare('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ('.implode(',',array_fill(0,count(HOPE_SCHEMA_TABLES),'?')).')');
    $q->execute(HOPE_SCHEMA_TABLES);
    return array_values(array_diff(HOPE_SCHEMA_TABLES,$q->fetchAll(PDO::FETCH_COLUMN)));
}

// Explicitly invoked by an authenticated Owner, never from a public API.
// Only new module tables are permitted; no existing records are altered.
function hope_install_schema(PDO $db): void {
    if($db->inTransaction())throw new LogicException('Migrasi tidak dapat dijalankan di dalam transaksi.');
    $lock='adena_hope_schema_20261218';
    $q=$db->prepare('SELECT GET_LOCK(?,10)');$q->execute([$lock]);
    if((int)$q->fetchColumn()!==1)throw new RuntimeException('Migrasi sedang dijalankan. Coba kembali.');
    try{
        if(!hope_schema_missing($db))return;
        $sql=file_get_contents(__DIR__.'/../updates/20261218_hope_engine.sql');
        if($sql===false)throw new RuntimeException('File migration tidak ditemukan.');
        $sql=preg_replace('/^\s*--.*$/m','',$sql);
        $statements=array_values(array_filter(array_map('trim',explode(';',$sql))));
        $seen=[];
        foreach($statements as $statement){
            if(!preg_match('/^CREATE TABLE IF NOT EXISTS ([a-z_]+)\s*\(/i',$statement,$m)||!in_array($m[1],HOPE_SCHEMA_TABLES,true))throw new RuntimeException('Migration tidak sesuai daftar tabel HOPE.');
            $seen[]=$m[1];
        }
        if(array_diff(HOPE_SCHEMA_TABLES,$seen))throw new RuntimeException('File migration tidak lengkap.');
        foreach($statements as $statement)$db->exec($statement);
        if(hope_schema_missing($db))throw new RuntimeException('Sebagian tabel belum terbentuk.');
    }finally{
        $q=$db->prepare('SELECT RELEASE_LOCK(?)');$q->execute([$lock]);
    }
}
