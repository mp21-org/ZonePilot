<?php
declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
header('Content-Type: application/json'); header('Cache-Control: no-store');
try {
    $auth=$_SERVER['HTTP_AUTHORIZATION']??'';
    if (!preg_match('/^Bearer ([a-f0-9]{64})$/D',$auth,$m) || !($node=query('SELECT name FROM secondary_nodes WHERE token_hash=? AND active=1',[hash('sha256',$m[1])])->fetch())) { http_response_code(401); echo '{"error":"unauthorized"}'; exit; }
    $zones=query("SELECT name FROM zones WHERE mode='pull' AND state='active' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    echo json_encode(['version'=>1,'complete'=>true,'node'=>$node['name'],'zones'=>$zones],JSON_THROW_ON_ERROR);
} catch(Throwable $e) { http_response_code(503); error_log($e::class); echo '{"error":"unavailable"}'; }
