<?php
// Read-only display in the global product and inventory menus.
if(hope_enabled()){
    echo '<section class="card"><h3>Produk dan Persediaan HOPE</h3><div class="table-scroll"><table><tr><th>Produk</th><th>Identitas</th><th>Stok</th><th>HPP / unit</th><th>Harga transfer</th></tr>';
    foreach(all('SELECT * FROM hope_products WHERE active=1 ORDER BY name') as $p){
        $st=hope_stock((int)$p['id']);
        echo '<tr><td>'.e($p['name']).'</td><td><span class="scope-badge hope">HOPE</span></td><td>'.dec($st['qty']).' '.e($p['unit']).'</td><td>'.($st['qty']>0?rupiah($st['value']/$st['qty']):'–').'</td><td>'.($p['transfer_price']===null?'–':rupiah($p['transfer_price'])).'</td></tr>';
    }
    echo '</table></div><a class="btn light" href="?page=hope_sync">Master Produk HOPE</a></section>';
}
