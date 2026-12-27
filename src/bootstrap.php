<?php
declare(strict_types=1);
use ZonePilot\PowerDns;
require_once __DIR__.'/PowerDns.php';
function env(string $key,string $default=''): string { $v=getenv($key); return $v===false?$default:$v; }
function db(): PDO { static $pdo; return $pdo ??= new PDO(env('DB_DSN','mysql:host=127.0.0.1;dbname=zonepilot;charset=utf8mb4'),env('DB_USER','zonepilot'),env('DB_PASSWORD'),[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_EMULATE_PREPARES=>false,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]); }
function pdns(): PowerDns { return new PowerDns(env('PDNS_URL','http://127.0.0.1:8081'),env('PDNS_KEY'),env('PDNS_SERVER','localhost')); }
function query(string $sql,array $args=[]): PDOStatement { $s=db()->prepare($sql); $s->execute($args); return $s; }
function audit(?int $actor,string $action,string $target): void { query('INSERT INTO audit_log(actor_id,action,target) VALUES (?,?,?)',[$actor,$action,$target]); }
function visible(array $user): array { return match($user['role']) { 'admin'=>query('SELECT * FROM zones ORDER BY name')->fetchAll(), 'reseller'=>query('SELECT z.* FROM zones z JOIN users u ON z.owner_id=u.id WHERE u.id=? OR u.parent_id=? ORDER BY z.name',[$user['id'],$user['id']])->fetchAll(), default=>query('SELECT * FROM zones WHERE owner_id=? ORDER BY name',[$user['id']])->fetchAll() }; }
function authorized(array $user,string $name): array { foreach(visible($user) as $z) if ($z['name']===$name) return $z; throw new RuntimeException('Zone not available.'); }
function csrf(): string { return $_SESSION['csrf'] ??= bin2hex(random_bytes(32)); }
function verifyCsrf(): void { if (!is_string($_POST['csrf']??null)||!hash_equals(csrf(),$_POST['csrf'])) throw new RuntimeException('Invalid CSRF token.'); }
function h(mixed $v): string { return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
function post(string $key,string $default=''): string { $v=$_POST[$key]??$default; if(!is_string($v)) throw new RuntimeException('Invalid input.'); return trim($v); }
function user(): ?array { return isset($_SESSION['uid']) ? (query('SELECT id,email,role,parent_id,zone_limit FROM users WHERE id=? AND active=1',[$_SESSION['uid']])->fetch() ?: null) : null; }
