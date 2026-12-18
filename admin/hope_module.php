<?php
// Included from the authenticated admin shell, with menu-level permissions.
if($page==='hope_sync'){
    if($_SERVER['REQUEST_METHOD']==='POST' && ($_POST['act']??'')==='diagnose'){
        $_SESSION['hope_connection_report']=hope_connection_status();
        redirect('?page=hope_sync');
    }
    $report=$_SESSION['hope_connection_report']??null;
    echo '<section class="card"><h3>Status integrasi</h3><p>Database Dapur: <b>'.(hope_enabled()?'Aktif':'Belum aktif').'</b></p>';
    echo '<p>Token server: <b>'.(hope_dapur_token_ready()?'Tersedia':'Belum dikonfigurasi').'</b></p>';
    if(is_array($report)){
        $remote=$report['remote']??null;
        echo '<p>Terakhir diperiksa: '.e($report['checked_at']).'</p>';
        echo '<p>API HOPe: <b>'.($remote?'Terhubung':'Belum terhubung').'</b></p>';
        if($remote) echo '<p>Master HOPe: <b>'.(!empty($remote['catalog_ready'])?'Siap':'Belum siap').'</b> · Database penerimaan: <b>'.(!empty($remote['receipt_ready'])?'Aktif':'Belum aktif').'</b></p>';
        if(!empty($report['error'])) echo '<p role="alert">'.e($report['error']).'</p>';
    }
    echo '<form method="post">'.csrf_field().'<input type="hidden" name="act" value="diagnose"><button class="btn light">Periksa koneksi</button></form></section>';
}
if(!hope_enabled()){
    if($_SERVER['REQUEST_METHOD']==='POST'&&($_POST['act']??'')==='install_hope_schema'){
        if(!is_owner()){http_response_code(403);exit('Akses ditolak.');}
        if(($_POST['backup_confirmed']??'')!=='1'){flash('Konfirmasikan backup database terlebih dahulu.','err');redirect('?page='.$page);}
        try{hope_install_schema(db());flash('Tabel integrasi HOPE berhasil disiapkan.');}
        catch(Throwable $e){error_log('HOPE schema: '.$e->getMessage());flash('Migrasi belum selesai. Periksa log server dan izin CREATE TABLE database. Aman dicoba kembali.','err');}
        redirect('?page='.$page);
    }
    echo '<h2>Produksi HOPE</h2><div class="notice">Modul perlu aktivasi database. Tabel baru: '.count(hope_schema_missing(db())).' belum tersedia. Data dan tabel Adena existing tidak akan diubah.</div>';
    if(is_owner())echo '<form method="post" class="card">'.csrf_field().'<input type="hidden" name="act" value="install_hope_schema"><label><input type="checkbox" name="backup_confirmed" value="1" required> Saya sudah membuat backup database.</label><p><button class="btn" type="submit">Aktifkan / Migrasi HOPE</button></p></form>';
    else echo '<p>Hubungi Owner untuk mengaktifkan modul.</p>';
    return;
}
$uid=(int)($u['id']??0);
if($_SERVER['REQUEST_METHOD']==='POST'){
    try{
        $act=(string)($_POST['act']??''); $id=(int)($_POST['product_id']??0);
        $allowed=['hope_sync'=>['sync','configure'],'hope_bom'=>['bom'],'hope_production'=>['produce'],'hope_nonbom'=>['produce'],'hope_history'=>['reverse'],'hope_shipments'=>['draft','dispatch','retry'],'hope_shipment_history'=>['dispatch','retry','cancel_draft']];
        if(!in_array($act,$allowed[$page]??[],true)) throw new DomainException('Aksi tidak diizinkan.');
        if($act==='sync') { $n=hope_sync(); flash('Sinkronisasi selesai untuk '.$n.' produk. Periksa riwayat status bila ada peringatan.'); }
        elseif($act==='configure'){
            $method=(string)($_POST['method']??''); if(!in_array($method,['bom','non_bom','ready'],true)) throw new DomainException('Metode tidak valid.');
            hope_tx(function()use($id,$method){hope_product($id);execq('UPDATE hope_products SET production_method=?,transfer_price=? WHERE id=?',[$method,hope_cost($_POST['transfer_price']??null),$id]);});
        }elseif($act==='bom') hope_save_bom($id,hope_materials($_POST['raw_id']??[],$_POST['raw_qty']??[]));
        elseif($act==='produce'){
            $method=(string)($_POST['method']??'');
            if(($page==='hope_production')!==($method==='bom')) throw new DomainException('Metode tidak sesuai menu.');
            hope_produce($id,$method,hope_positive($_POST['qty']??null),hope_cost($_POST['waste']??0),hope_cost($_POST['extra']??0),hope_materials($_POST['raw_id']??[],$_POST['raw_qty']??[]),(string)($_POST['request_id']??''),$uid);
        }elseif($act==='draft') hope_draft($id,(int)($_POST['branch_id']??0),hope_positive($_POST['qty']??null),(string)($_POST['notes']??''),(string)($_POST['request_id']??''),$uid);
        elseif($act==='reverse'){if(!is_owner())throw new DomainException('Hanya owner dapat membatalkan produksi.');hope_reverse_production((int)($_POST['production_id']??0),$uid);}
        elseif($act==='dispatch') hope_dispatch((int)($_POST['shipment_id']??0));
        elseif($act==='retry') hope_retry((int)($_POST['shipment_id']??0));
        elseif($act==='cancel_draft') execq("UPDATE hope_shipments SET status='cancelled' WHERE id=? AND status='draft'",[(int)($_POST['shipment_id']??0)]);
        if($act!=='sync') flash('Transaksi HOPE berhasil disimpan.');
    }catch(Throwable $ex){flash($ex->getMessage(),'err');}
    redirect('?page='.$page);
}
$products=all('SELECT * FROM hope_products WHERE active=1 ORDER BY name');
$raw=all('SELECT id,name,unit FROM raw_materials WHERE is_active=1 ORDER BY name');
function hope_product_select(array $products): void {
    echo '<label>Produk HOPE<select name="product_id" required><option value="">Pilih produk</option>';
    foreach($products as $p) echo '<option value="'.(int)$p['id'].'">'.e($p['name'].' · '.$p['unit'].' · stok '.dec(hope_stock((int)$p['id'])['qty'])).'</option>';
    echo '</select></label>';
}
function hope_raw_inputs(array $raw): void {
    echo '<div class="table-scroll"><table><thead><tr><th>Bahan baku bersama</th><th>Jumlah</th></tr></thead><tbody>';
    for($i=0;$i<12;$i++){echo '<tr><td><select name="raw_id[]"><option value="">Pilih bahan</option>';foreach($raw as $r)echo '<option value="'.(int)$r['id'].'">'.e($r['name'].' ('.$r['unit'].')').'</option>';echo '</select></td><td><input type="number" min="0.0001" step="0.0001" name="raw_qty[]"></td></tr>';}echo '</tbody></table></div>';
}
function hope_form(string $act,bool $key=false): void {echo '<form method="post">'.csrf_field().'<input type="hidden" name="act" value="'.e($act).'">';if($key)echo '<input type="hidden" name="request_id" value="'.hope_request_id().'">';}
function hope_badge(): string {return '<span class="scope-badge hope">HOPE</span>';}
function hope_status(string $s): string {
    $labels=['draft'=>'Draft','pending_sync'=>'Menunggu sinkronisasi','sync_failed'=>'Gagal sinkronisasi','sent'=>'Menunggu penerimaan','partial'=>'Diterima sebagian','received'=>'Diterima','cancelled'=>'Dibatalkan'];
    return '<span class="hope-status '.e($s).'">'.e($labels[$s]??$s).'</span>';
}
function hope_shipment_action(array $s,string $act,string $label): void {
    hope_form($act);echo '<input type="hidden" name="shipment_id" value="'.(int)$s['id'].'"><button class="btn light">'.e($label).'</button></form>';
}
if($page==='hope_dashboard'){
    $last=one('SELECT * FROM hope_sync_logs ORDER BY id DESC LIMIT 1');$lastOk=one("SELECT created_at FROM hope_sync_logs WHERE status IN ('ok','partial') ORDER BY id DESC LIMIT 1");
    $ready=0;$value=0;$parts=['bom'=>0,'non_bom'=>0,'ready'=>0];
    foreach($products as $p){$stock=hope_stock((int)$p['id']);if($stock['qty']>0){$ready++;$value+=$stock['value'];$parts[$p['production_method']]++;}}
    $stats=[['Produk HOPE',count($products)],['Produksi Hari Ini',(int)one("SELECT COUNT(*) n FROM hope_productions WHERE created_at>=CURDATE() AND reversed_at IS NULL AND method<>'ready'")['n']],['Stok Siap Kirim',$ready],['Pengiriman',(int)one("SELECT COUNT(*) n FROM hope_shipments WHERE dispatched_at IS NOT NULL")['n']],['Menunggu Penerimaan',(int)one("SELECT COUNT(*) n FROM hope_shipments WHERE status IN ('sent','partial','pending_sync','sync_failed')")['n']],['Nilai Persediaan',rupiah($value)]];
    echo '<div class="hope-heading"><div><h2>Produksi HOPE</h2><p class="muted">Produksi dan pengiriman produk untuk HOPE Noodles</p></div><div class="hope-connection"><strong>'.e(!$last?'Belum tersinkronisasi':($last['status']==='ok'?'Sinkronisasi berhasil':($last['status']==='partial'?'Sinkronisasi perlu diperiksa':'Sinkronisasi gagal'))).'</strong><small>Integrasi otomatis · '.e($lastOk['created_at']??'-').'</small><a class="btn" href="?page=hope_sync">Sinkronisasi</a></div></div><div class="hope-stats">';
    foreach($stats as $i=>$stat)echo '<div class="hope-stat tone-'.$i.'"><span>'.e($stat[0]).'</span><strong>'.e((string)$stat[1]).'</strong></div>';echo '</div><div class="hope-panels"><section class="card"><h3>Akses Cepat</h3><div class="hope-quick">';
    foreach(['hope_production'=>'Produksi BOM','hope_nonbom'=>'Non-BOM / Barang Jadi','hope_shipments'=>'Pengiriman Stok','hope_sync'=>'Sinkronisasi Produk'] as $p=>$label)if(can($p==='hope_shipments'?'sales_distribution':($p==='hope_sync'?'products':'production')))echo '<a href="?page='.$p.'">'.e($label).'<b>⊕</b></a>';
    $total=max(1,$ready);$a=$parts['bom']/$total*100;$b=$a+$parts['non_bom']/$total*100;
    echo '</div></section><section class="card"><h3>Komposisi Stok Produk HOPE</h3><div class="hope-composition"><div class="hope-donut" style="--a:'.$a.'%;--b:'.$b.'%"><strong>'.$ready.'<small>Produk</small></strong></div><div>';
    foreach(['bom'=>'Hasil Produksi (BOM)','non_bom'=>'Hasil Produksi (Non-BOM)','ready'=>'Barang Jadi'] as $k=>$label)echo '<p>'.e($label).' <b>'.$parts[$k].' produk · '.round($parts[$k]/$total*100).'%</b></p>';
    echo '</div></div></section></div><section class="card"><h3>Aktivitas Terakhir</h3><div class="table-scroll"><table><tr><th>Waktu</th><th>Produk</th><th>Aktivitas</th><th>Jumlah</th><th>Status</th></tr>';
    $rows=all("SELECT p.created_at,h.name,h.unit,p.qty,p.method activity,IF(p.reversed_at IS NULL,'Selesai','Dibatalkan') status FROM hope_productions p JOIN hope_products h ON p.product_id=h.id UNION ALL SELECT s.created_at,h.name,h.unit,s.qty,'Pengiriman',s.status FROM hope_shipments s JOIN hope_products h ON s.product_id=h.id ORDER BY created_at DESC LIMIT 10");
    foreach($rows as $r)echo '<tr><td>'.e($r['created_at']).'</td><td>'.e($r['name']).' '.hope_badge().'</td><td>'.e($r['activity']).'</td><td>'.dec($r['qty']).' '.e($r['unit']).'</td><td>'.hope_status($r['status']).'</td></tr>';if(!$rows)echo '<tr><td colspan="5">Belum ada aktivitas.</td></tr>';echo '</table></div></section>';
}elseif($page==='hope_sync'){
    echo '<h2>Sinkronisasi Produk HOPE</h2>';
    $lastSync=one('SELECT status,detail,created_at FROM hope_sync_logs ORDER BY id DESC LIMIT 1');
    if($lastSync) echo '<p>Sinkronisasi terakhir '.e($lastSync['created_at']).' · '.e($lastSync['status']).' · '.e($lastSync['detail']).'</p>';
    hope_form('sync');echo '<button class="btn">Sinkronisasi sekarang</button></form><div class="table-scroll"><table><tr><th>Produk</th><th>ID HOPe</th><th>Stok</th><th>Metode dan harga transfer</th></tr>';
    foreach($products as $p){echo '<tr><td>'.e($p['name']).' '.hope_badge().(!empty($p['legacy_finished_id'])?'<small> · referensi legacy #'.(int)$p['legacy_finished_id'].'</small>':'').'</td><td>'.e($p['external_product_id']).'</td><td>'.dec(hope_stock((int)$p['id'])['qty']).' '.e($p['unit']).'</td><td>';hope_form('configure');echo '<input type="hidden" name="product_id" value="'.(int)$p['id'].'"><div class="actions"><select name="method">';foreach(['bom'=>'BOM','non_bom'=>'Non-BOM','ready'=>'Barang Jadi'] as $k=>$label)echo '<option value="'.$k.'" '.($p['production_method']===$k?'selected':'').'>'.$label.'</option>';echo '</select><input type="number" min="0" step="0.01" required name="transfer_price" value="'.e($p['transfer_price']??'').'"><button class="btn">Simpan</button></div></form></td></tr>';}echo '</table></div>';
}elseif($page==='hope_bom'){
    echo '<h2>Master BOM HOPE</h2><p>Jumlah bahan per satu unit hasil. Menyimpan akan mengganti resep untuk produksi berikutnya.</p>';hope_form('bom');hope_product_select($products);hope_raw_inputs($raw);echo '<button class="btn">Simpan BOM</button></form><h3>Resep tersimpan</h3><div class="table-scroll"><table><tr><th>Produk</th><th>Bahan bersama</th><th>Jumlah per unit</th></tr>';
    foreach(all('SELECT h.name product,r.name material,b.qty_per_unit,r.unit FROM hope_bom_items b JOIN hope_products h ON h.id=b.product_id JOIN raw_materials r ON r.id=b.raw_material_id ORDER BY h.name,r.name') as $r)echo '<tr><td>'.e($r['product']).' '.hope_badge().'</td><td>'.e($r['material']).' <span class="scope-badge shared">BERSAMA</span></td><td>'.dec($r['qty_per_unit']).' '.e($r['unit']).'</td></tr>';echo '</table></div>';
}elseif(in_array($page,['hope_production','hope_nonbom'],true)){
    $bom=$page==='hope_production';echo '<h2>'.($bom?'Produksi BOM HOPE':'Non-BOM / Barang Jadi').'</h2>';hope_form('produce',true);echo '<div class="form-grid">';hope_product_select(array_values(array_filter($products,fn($p)=>($p['production_method']==='bom')===$bom)));
    echo '<label>Metode<select name="method">'.($bom?'<option value="bom">BOM</option>':'<option value="non_bom">Non-BOM</option><option value="ready">Penerimaan barang jadi</option>').'</select></label><label>Hasil aktual<input type="number" name="qty" step="0.0001" min="0.0001" required></label><label>Waste<input type="number" name="waste" min="0" step="0.0001" value="0"></label><label>Biaya tambahan / total biaya barang jadi<input type="number" name="extra" min="0" step="0.01" value="0" required></label></div><p class="muted">BOM: kosongkan bahan untuk memakai resep. Non-BOM: masukkan pemakaian aktual. Barang jadi: kosongkan bahan.</p>';hope_raw_inputs($raw);echo '<button class="btn">Konfirmasi</button></form>';
}elseif($page==='hope_history'){
    echo '<h2>Riwayat Produksi & Penerimaan HOPE</h2><div class="table-scroll"><table><tr><th>Nomor</th><th>Produk</th><th>Metode</th><th>Hasil</th><th>HPP / unit</th><th>Waktu</th><th>Aksi</th></tr>';
    foreach(all('SELECT p.*,h.name,h.unit FROM hope_productions p JOIN hope_products h ON h.id=p.product_id ORDER BY p.id DESC LIMIT 500') as $r){echo '<tr><td>'.e($r['transaction_no']).'</td><td>'.e($r['name']).' '.hope_badge().'</td><td>'.e($r['method']).'</td><td>'.dec($r['qty']).' '.e($r['unit']).'</td><td>'.rupiah($r['unit_cost']).'</td><td>'.e($r['created_at']).'</td><td>';if($r['reversed_at'])echo 'Dibatalkan';elseif(is_owner()){hope_form('reverse');echo '<input type="hidden" name="production_id" value="'.(int)$r['id'].'"><button class="btn danger">Batalkan</button></form>';}echo '</td></tr>';}echo '</table></div>';
}else{
    echo '<h2>'.($page==='hope_shipments'?'Pengiriman Stok HOPE':'Riwayat Pengiriman HOPE').'</h2>';
    if($page==='hope_shipments'){hope_form('draft',true);echo '<div class="form-grid">';hope_product_select($products);echo '<label>Cabang HOPE<select name="branch_id" required><option value="">Pilih cabang</option>';foreach(all('SELECT * FROM hope_branches ORDER BY name') as $branch)echo '<option value="'.(int)$branch['id'].'">'.e($branch['name']).'</option>';echo '</select></label><label>Jumlah<input type="number" name="qty" min="0.0001" step="0.0001" required></label><label>Catatan<input name="notes" maxlength="500"></label></div><button class="btn">Simpan Draft</button></form>';}
    echo '<div class="table-scroll"><table><tr><th>Nomor</th><th>Produk</th><th>Dikirim</th><th>Diterima</th><th>Harga Transfer</th><th>Omset Diakui</th><th>Status</th><th>Aksi</th></tr>';
    foreach(all('SELECT s.*,p.name,(SELECT COALESCE(SUM(qty),0) FROM hope_receipts WHERE shipment_id=s.id) received_qty,(SELECT COALESCE(SUM(amount),0) FROM hope_receipts WHERE shipment_id=s.id) revenue FROM hope_shipments s JOIN hope_products p ON p.id=s.product_id ORDER BY s.id DESC LIMIT 500') as $s){echo '<tr><td>'.e($s['shipment_no']).'</td><td>'.e($s['name']).' '.hope_badge().'</td><td>'.dec($s['qty']).' '.e($s['unit']).'</td><td>'.dec($s['received_qty']).'</td><td>'.rupiah($s['transfer_price']).'</td><td>'.rupiah($s['revenue']).'</td><td>'.hope_status($s['status']).'</td><td><div class="actions">';if($s['status']==='draft'){hope_shipment_action($s,'dispatch','Kirim');if($page==='hope_shipment_history')hope_shipment_action($s,'cancel_draft','Batalkan');}if(in_array($s['status'],['pending_sync','sync_failed','sent','partial'],true))hope_shipment_action($s,'retry','Sinkronisasi');echo '</div></td></tr>';}echo '</table></div>';
}
