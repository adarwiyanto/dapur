<?php
declare(strict_types=1);
require_once __DIR__.'/helpers.php';
require_once __DIR__.'/hope_schema.php';
require_once __DIR__.'/hope_dapur_connection.php';

const HOPE_API = 'https://hopenoodles.my.id/api/dapur.php';
function hope_enabled(): bool { return !hope_schema_missing(db()); }
function hope_request_id(): string { return bin2hex(random_bytes(16)); }
function hope_number(string $prefix): string { return $prefix.'-'.date('Ymd').'-'.strtoupper(bin2hex(random_bytes(8))); }
function hope_tx(callable $fn) {
    db()->beginTransaction();
    try { $result=$fn(); db()->commit(); return $result; }
    catch(Throwable $e){ if(db()->inTransaction()) db()->rollBack(); throw $e; }
}
function hope_positive($value): float {
    if(!is_numeric($value) || !is_finite((float)$value) || (float)$value<=0 || (float)$value>999999999) throw new DomainException('Jumlah tidak valid.');
    $qty=round((float)$value,4); if($qty<=0) throw new DomainException('Jumlah terlalu kecil.'); return $qty;
}
function hope_cost($value): float {
    if(!is_numeric($value) || !is_finite((float)$value) || (float)$value<0 || (float)$value>999999999) throw new DomainException('Biaya tidak valid.');
    return round((float)$value,2);
}
function hope_key(string $key): string {
    if(!preg_match('/^[a-f0-9]{32}$/D',$key)) throw new DomainException('Identitas transaksi tidak valid.');
    return $key;
}
function hope_api(string $action, ?array $body=null): array {
    if (!in_array($action, ['status','products','shipment'], true)) throw new InvalidArgumentException('Aksi API tidak valid.');
    return hope_dapur_request(HOPE_API.'?action='.rawurlencode($action), $body);
}
function hope_connection_status(): array {
    $report = ['checked_at'=>date('Y-m-d H:i:s'), 'local_schema'=>false, 'token'=>hope_dapur_token_ready(), 'remote'=>null, 'error'=>''];
    try { $report['local_schema'] = hope_enabled(); }
    catch (Throwable $e) { $report['error'] = 'Pemeriksaan database Dapur gagal.'; }
    try { $report['remote'] = hope_api('status'); }
    catch (Throwable $e) { $report['error'] .= ($report['error'] !== '' ? ' ' : '').$e->getMessage(); }
    return $report;
}
function hope_sync(): int {
    try{
        $response=hope_api('products'); $products=$response['products']??null;
        if(!is_array($products)) throw new RuntimeException('Format master produk HOPE tidak valid.');
        $branches=$response['branches']??[];
        $count=hope_tx(function()use($products,$branches){
            foreach($branches as $b) if((int)($b['id']??0)>0 && trim((string)($b['branch_name']??''))!=='') execq('INSERT INTO hope_branches(id,name) VALUES(?,?) ON DUPLICATE KEY UPDATE name=VALUES(name)',[(int)$b['id'],$b['branch_name']]);
            $n=0; $warnings=[]; $rawCount=0;
            foreach($products as $p){
                if(($p['product_type']??'')!=='raw_material') continue;
                $rawCount++;
                $id=(int)($p['id']??0); $name=trim((string)($p['name']??'')); $unit=trim((string)($p['base_unit']??''));
                if($id<=0 || $name==='' || $unit==='' || strlen($unit)>40 || strlen($name)>180){
                    $warnings[]='Identitas produk tidak valid (ID '.$id.').'; continue;
                }
                $existing=one('SELECT id,unit FROM hope_products WHERE external_product_id=?',[$id]);
                if($existing && $existing['unit']!==$unit){
                    execq('UPDATE hope_products SET active=0 WHERE id=?',[(int)$existing['id']]);
                    $warnings[]='Satuan produk #'.$id.' berubah. Produk dinonaktifkan sampai rekonsiliasi.'; continue;
                }
                $legacy=all("SELECT id FROM finished_products WHERE source_store_id IS NULL AND source_product_id LIKE ? AND SUBSTRING_INDEX(source_product_id,':',-1)=?",['HOPE:%',(string)$id]);
                if(count($legacy)>1) $warnings[]='Referensi legacy produk #'.$id.' ambigu. Stok lama tidak dipindahkan.';
                $legacyId=count($legacy)===1 ? (int)$legacy[0]['id'] : null;
                execq("INSERT INTO hope_products(external_product_id,name,unit,last_synced_at,legacy_finished_id) VALUES(?,?,?,NOW(),?) ON DUPLICATE KEY UPDATE name=VALUES(name),last_synced_at=NOW(),active=1",[$id,$name,$unit,$legacyId]);
                $n++;
            }
            if($rawCount===0) $warnings[]='API tidak mengembalikan bahan baku.';
            $detail=$n.' produk raw_material disinkronkan.';
            if($warnings) $detail.=' '.count($warnings).' peringatan. '.implode(' ',array_slice($warnings,0,4));
            execq("INSERT INTO hope_sync_logs(status,detail) VALUES(?,?)",[$warnings?'partial':'ok',substr($detail,0,500)]);
            return $n;
        }); return $count;
    }catch(Throwable $e){ execq("INSERT INTO hope_sync_logs(status,detail) VALUES('failed',?)",[substr($e->getMessage(),0,500)]); throw $e; }
}
function hope_product(int $id): array {
    if(!db()->inTransaction()) throw new LogicException('Transaksi diperlukan.');
    $p=one('SELECT * FROM hope_products WHERE id=? AND active=1 FOR UPDATE',[$id]);
    if(!$p) throw new DomainException('Produk HOPE tidak aktif.');
    return $p;
}
function hope_stock(int $id): array {
    $r=one('SELECT COALESCE(SUM(qty_delta),0) qty,COALESCE(SUM(value_delta),0) value FROM hope_stock_ledger WHERE product_id=?',[$id]);
    return ['qty'=>(float)$r['qty'],'value'=>(float)$r['value']];
}
function hope_movement(int $id,string $kind,int $ref,float $qty,float $value): void {
    execq('INSERT INTO hope_stock_ledger(product_id,movement,ref_id,qty_delta,value_delta) VALUES(?,?,?,?,?)',[$id,$kind,$ref,$qty,$value]);
}
function hope_materials(array $ids,array $qty): array {
    $out=[];
    foreach($ids as $i=>$id){$id=(int)$id; if(!$id) continue; $out[$id]=($out[$id]??0)+hope_positive($qty[$i]??null);}
    ksort($out); return $out;
}
function hope_save_bom(int $id,array $materials): void {
    if(!$materials) throw new DomainException('BOM membutuhkan bahan.');
    hope_tx(function()use($id,$materials){
        hope_product($id);
        foreach($materials as $rid=>$qty) if(!one('SELECT id FROM raw_materials WHERE id=? AND is_active=1',[$rid])) throw new DomainException('Bahan tidak valid.');
        execq('DELETE FROM hope_bom_items WHERE product_id=?',[$id]);
        foreach($materials as $rid=>$qty) execq('INSERT INTO hope_bom_items(product_id,raw_material_id,qty_per_unit) VALUES(?,?,?)',[$id,$rid,$qty]);
    });
}
function hope_produce(int $id,string $method,float $qty,float $waste,float $extra,array $materials,string $key,int $uid): int {
    hope_key($key); if(!in_array($method,['bom','non_bom','ready'],true)) throw new DomainException('Metode tidak valid.');
    return hope_tx(function()use($id,$method,$qty,$waste,$extra,$materials,$key,$uid){
        $p=hope_product($id); $old=one('SELECT id FROM hope_productions WHERE request_id=?',[$key]); if($old) return (int)$old['id'];
        if($p['production_method']!==$method) throw new DomainException('Metode produksi berbeda dari master.');
        if($method==='bom' && !$materials) foreach(all('SELECT * FROM hope_bom_items WHERE product_id=? ORDER BY raw_material_id',[$id]) as $r) $materials[(int)$r['raw_material_id']]=round((float)$r['qty_per_unit']*($qty+$waste),4);
        if($method==='ready' && $materials) throw new DomainException('Penerimaan barang jadi tidak memakai bahan.');
        if($method!=='ready' && !$materials) throw new DomainException('Pemakaian bahan wajib diisi.');
        $cost=$extra; $costs=[]; ksort($materials);
        foreach($materials as $rid=>$used){
            $raw=one('SELECT * FROM raw_materials WHERE id=? AND is_active=1 FOR UPDATE',[$rid]);
            if(!$raw || $used<=0 || inventory_current_qty('raw',(int)$rid)+0.00001<$used) throw new DomainException('Stok bahan tidak cukup.');
            $costs[$rid]=(float)$raw['last_cost']; $cost+=$used*$costs[$rid];
        }
        $cost=round($cost,2); $no=hope_number('HPR');
        execq('INSERT INTO hope_productions(transaction_no,request_id,product_id,method,qty,waste,additional_cost,total_cost,unit_cost,created_by) VALUES(?,?,?,?,?,?,?,?,?,?)',[$no,$key,$id,$method,$qty,$waste,$extra,$cost,$cost/$qty,$uid]);
        $pid=(int)db()->lastInsertId();
        foreach($materials as $rid=>$used){
            execq('INSERT INTO hope_production_items(production_id,raw_material_id,qty,unit_cost) VALUES(?,?,?,?)',[$pid,$rid,$used,$costs[$rid]]);
            add_ledger('raw',(int)$rid,'hope_production','hope_productions',$pid,0,$used,$costs[$rid],$no,$uid);
        }
        hope_movement($id,'production',$pid,$qty,$cost); return $pid;
    });
}
function hope_draft(int $id,int $branch,float $qty,string $notes,string $key,int $uid): int {
    hope_key($key); if($branch<=0||!one('SELECT id FROM hope_branches WHERE id=?',[$branch])) throw new DomainException('Cabang HOPE belum tersinkronisasi.');
    return hope_tx(function()use($id,$branch,$qty,$notes,$key,$uid){
        $p=hope_product($id); $old=one('SELECT id FROM hope_shipments WHERE request_id=?',[$key]); if($old) return (int)$old['id'];
        if($p['transfer_price']===null) throw new DomainException('Harga transfer HOPE belum diatur.');
        execq('INSERT INTO hope_shipments(shipment_no,request_id,product_id,external_product_id,branch_id,qty,unit,transfer_price,notes,created_by) VALUES(?,?,?,?,?,?,?,?,?,?)',[hope_number('HSH'),$key,$id,$p['external_product_id'],$branch,$qty,$p['unit'],$p['transfer_price'],substr($notes,0,500),$uid]);
        return (int)db()->lastInsertId();
    });
}
function hope_dispatch(int $id): void {
    hope_tx(function()use($id){
        $s=one('SELECT * FROM hope_shipments WHERE id=? FOR UPDATE',[$id]); if(!$s) throw new DomainException('Pengiriman tidak ditemukan.');
        if($s['status']!=='draft') return;
        hope_product((int)$s['product_id']); $stock=hope_stock((int)$s['product_id']); $qty=(float)$s['qty'];
        if($stock['qty']+0.00001<$qty || $stock['qty']<=0) throw new DomainException('Stok HOPE tidak cukup.');
        $cost=$stock['value']/$stock['qty']; hope_movement((int)$s['product_id'],'dispatch',$id,-$qty,-$qty*$cost);
        execq("UPDATE hope_shipments SET status='pending_sync',dispatched_at=NOW(),unit_cost=? WHERE id=?",[$cost,$id]);
    });
    hope_retry($id);
}
function hope_retry(int $id): void {
    $s=one('SELECT * FROM hope_shipments WHERE id=?',[$id]); if(!$s || !in_array($s['status'],['pending_sync','sync_failed','sent','partial'],true)) return;
    try{
        $response=hope_api('shipment',['shipment_no'=>$s['shipment_no'],'product_id'=>(int)$s['external_product_id'],'branch_id'=>(int)$s['branch_id'],'qty'=>(float)$s['qty'],'unit'=>$s['unit'],'unit_cost'=>(float)$s['unit_cost'],'transfer_price'=>(float)$s['transfer_price']]);
        execq("UPDATE hope_shipments SET status=IF(status IN ('pending_sync','sync_failed'),'sent',status),last_attempt_at=NOW() WHERE id=?",[$id]);
        foreach($response['receipts']??[] as $r) hope_receive($s['shipment_no'],$r);
    }catch(Throwable $e){execq("UPDATE hope_shipments SET status=IF(status IN ('pending_sync','sync_failed'),'sync_failed',status),last_attempt_at=NOW() WHERE id=?",[$id]);throw $e;}
}
function hope_receive(string $no,array $r): void {
    $key=(string)($r['receipt_key']??''); $qty=hope_positive($r['qty']??null); $date=(string)($r['received_at']??''); $by=trim((string)($r['received_by']??''));
    $dt=DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$date);
    if(!preg_match('/^[A-Za-z0-9_-]{12,80}$/D',$key)||!$dt||$dt->format('Y-m-d H:i:s')!==$date||$date>date('Y-m-d H:i:s')||$by==='') throw new DomainException('Konfirmasi penerimaan tidak valid.');
    hope_tx(function()use($no,$key,$qty,$date,$by){
        $s=one('SELECT * FROM hope_shipments WHERE shipment_no=? FOR UPDATE',[$no]); if(!$s||!in_array($s['status'],['sent','partial','received','pending_sync','sync_failed'],true)) throw new DomainException('Pengiriman belum dikonfirmasi.');
        $old=one('SELECT * FROM hope_receipts WHERE receipt_key=?',[$key]); if($old){if((int)$old['shipment_id']!==(int)$s['id']||abs((float)$old['qty']-$qty)>0.00001||$old['received_at']!==$date) throw new DomainException('Konflik identitas penerimaan.'); return;}
        if($date<$s['dispatched_at']) throw new DomainException('Tanggal penerimaan mendahului pengiriman.');
        $done=(float)one('SELECT COALESCE(SUM(qty),0) q FROM hope_receipts WHERE shipment_id=?',[$s['id']])['q'];
        if($done+$qty>(float)$s['qty']+0.00001) throw new DomainException('Penerimaan melebihi pengiriman.');
        execq('INSERT INTO hope_receipts(shipment_id,receipt_key,qty,amount,received_at,received_by) VALUES(?,?,?,?,?,?)',[$s['id'],$key,$qty,round($qty*(float)$s['transfer_price'],2),$date,substr($by,0,180)]);
        execq('UPDATE hope_shipments SET status=? WHERE id=?',[abs($done+$qty-(float)$s['qty'])<0.00001?'received':'partial',$s['id']]);
    });
}
function hope_revenue(string $start,string $end): array {
    // A missing unrelated module table must not hide receipts already recognized.
    if(!table_exists('hope_receipts')) return ['amount'=>0.0,'count'=>0];
    $r=one('SELECT COALESCE(SUM(amount),0) amount,COUNT(*) count FROM hope_receipts WHERE received_at>=? AND received_at<?',[$start,$end]);
    return ['amount'=>(float)$r['amount'],'count'=>(int)$r['count']];
}
function hope_reverse_production(int $pid,int $uid): void {
    hope_tx(function()use($pid,$uid){
        $row=one('SELECT * FROM hope_productions WHERE id=? FOR UPDATE',[$pid]);
        if(!$row||$row['reversed_at']!==null) throw new DomainException('Transaksi tidak ditemukan atau sudah dibatalkan.');
        $id=(int)$row['product_id']; hope_product($id);
        $stock=hope_stock($id);
        // Conservative: never reverse a batch after any later outflow from its stock.
        $movement=one("SELECT id FROM hope_stock_ledger WHERE product_id=? AND movement='production' AND ref_id=?",[$id,$pid]);
        if(!$movement||one('SELECT id FROM hope_stock_ledger WHERE product_id=? AND id>? AND qty_delta<0 LIMIT 1',[$id,$movement['id']])||$stock['qty']+0.00001<(float)$row['qty']||$stock['value']+0.01<(float)$row['total_cost'])throw new DomainException('Stok sudah dipakai/dikirim; lakukan rekonsiliasi dahulu.');
        foreach(all('SELECT * FROM hope_production_items WHERE production_id=? ORDER BY raw_material_id',[$pid]) as $r) add_ledger('raw',(int)$r['raw_material_id'],'hope_production_reversal','hope_productions',$pid,(float)$r['qty'],0,(float)$r['unit_cost'],$row['transaction_no'],$uid);
        hope_movement($id,'production_reversal',$pid,-(float)$row['qty'],-(float)$row['total_cost']);
        execq('UPDATE hope_productions SET reversed_at=NOW() WHERE id=?',[$pid]);
        execq('INSERT INTO audit_logs(user_id,action,description) VALUES(?,?,?)',[$uid,'hope_production_reversal',$row['transaction_no']]);
    });
}
