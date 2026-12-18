<?php
require_once __DIR__.'/../core/hope_engine.php';
function check(bool $ok,string $name): void {if(!$ok)throw new RuntimeException($name);echo "OK: $name\n";}
check(hope_positive('1.23456')===1.2346,'quantity precision');
check(hope_cost('20000.15')===20000.15,'transfer price precision');
foreach([0,-1,'abc','0.000001',INF] as $invalid){
    try{hope_positive($invalid);throw new RuntimeException('Invalid quantity accepted');}catch(DomainException $e){echo "OK: invalid quantity rejected\n";}
}
check(hope_materials([2,1,2],['1.25','2','1.75'])===[1=>2.0,2=>3.0],'duplicate material rows aggregated in lock order');
check(hope_key(str_repeat('a',32))===str_repeat('a',32),'idempotency identity valid');
check(str_starts_with(hope_number('HSH'),'HSH-'),'separate transaction number');
require_once __DIR__.'/../core/sales_calculator.php';
$sales=sales_calculate([['qty'=>2,'price'=>10000,'discount_type'=>'percent','discount_value'=>10]]);
check($sales['total']===18000.0,'existing Adena sales calculation unchanged');
