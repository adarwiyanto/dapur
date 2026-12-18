<?php
declare(strict_types=1);
require_once __DIR__.'/../core/hope_engine.php';
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
function hope_status_response(array $data, int $code=200): never {
    http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
}
if($_SERVER['REQUEST_METHOD']!=='GET') hope_status_response(['ok'=>false],405);
$header=(string)($_SERVER['HTTP_AUTHORIZATION']??$_SERVER['REDIRECT_HTTP_AUTHORIZATION']??'');
if($header==='' && function_exists('apache_request_headers')){
    foreach(apache_request_headers() as $name=>$value) if(strtolower((string)$name)==='authorization') $header=(string)$value;
}
if(!hope_dapur_token_ready() || !hash_equals('Bearer '.hope_dapur_token(),$header)) hope_status_response(['ok'=>false],401);
try {
    $ready=hope_enabled();
    hope_status_response(['ok'=>true,'engine_ready'=>$ready]);
} catch(Throwable $e) {
    error_log('HOPE status: '.$e->getMessage());
    hope_status_response(['ok'=>false],503);
}
