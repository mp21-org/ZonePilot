<?php
declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php'; require __DIR__.'/../src/Zones.php';
use ZonePilot\PowerDns;
ini_set('session.use_strict_mode','1'); ini_set('session.use_only_cookies','1');
session_set_cookie_params(['httponly'=>true,'secure'=>env('COOKIE_SECURE','1')==='1','samesite'=>'Strict','path'=>'/']);
session_start(); header('Cache-Control: no-store'); header('X-Content-Type-Options: nosniff'); header('X-Frame-Options: DENY'); header("Content-Security-Policy: default-src 'self'; style-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
$error=''; $current=null; $zones=[]; $selected=null; $dns=null;
try {
$current=user();
if ($_SERVER['REQUEST_METHOD']==='POST') {
    verifyCsrf(); $action=post('action');
    if ($action==='login' && !$current) {
        $ip=hash('sha256',$_SERVER['REMOTE_ADDR']??'unknown');
        query('INSERT INTO login_attempts(client_hash,attempts) VALUES (?,1) ON DUPLICATE KEY UPDATE attempts=IF(window_start < NOW()-INTERVAL 15 MINUTE,1,attempts+1),window_start=IF(window_start < NOW()-INTERVAL 15 MINUTE,NOW(),window_start)',[$ip]);
        if ((int)query('SELECT attempts FROM login_attempts WHERE client_hash=?',[$ip])->fetchColumn()>10) throw new RuntimeException('Zu viele Anmeldeversuche. Bitte später erneut versuchen.');
        $candidate=query('SELECT * FROM users WHERE email=? AND active=1',[post('email')])->fetch();
        if (!$candidate || !password_verify(is_string($_POST['password']??null)?$_POST['password']:'',$candidate['password_hash'])) throw new RuntimeException('Anmeldung fehlgeschlagen.');
        session_regenerate_id(true); $_SESSION=['uid'=>$candidate['id']]; query('DELETE FROM login_attempts WHERE client_hash=?',[$ip]); audit((int)$candidate['id'],'login','');
    } elseif ($current && $action==='logout') { $_SESSION=[]; session_destroy(); }
    elseif ($current && $action==='create') { provision($current,post('zone'),post('mode','none'),(int)post('owner',(string)$current['id'])); }
    elseif ($current && in_array($action,['replace','delete-rrset'],true)) {
        $values=$action==='delete-rrset'?[]:array_values(array_unique(array_filter(array_map('trim',preg_split('/\R/',post('records'))),fn($v)=>$v!=='')));
        if ($action==='replace' && !$values) throw new RuntimeException('Mindestens ein Wert erforderlich.');
        $ttl=post('ttl','3600'); if(!ctype_digit($ttl)) throw new RuntimeException('Invalid TTL.');
        changeRecord($current,post('zone'),post('owner'),post('type'),(int)$ttl,$values);
        header('Location: ?zone='.rawurlencode(post('zone')),true,303); exit;
    } elseif ($current && $action==='dnssec' && $current['role']==='admin') {
        $z=authorized($current,PowerDns::fqdn(post('zone'))); if($z['state']!=='active') throw new RuntimeException('Zone not active.'); pdns()->update($z['name'],['dnssec'=>true]); audit((int)$current['id'],'dnssec.enable',$z['name']);
        header('Location: ?zone='.rawurlencode($z['name']),true,303); exit;
    } else throw new RuntimeException('Aktion nicht erlaubt.');
    header('Location: /',true,303); exit;
}
} catch(Throwable $e) { $error=$e instanceof PDOException?'Datenbankfehler.':($e instanceof RuntimeException?$e->getMessage():'Anfrage fehlgeschlagen.'); error_log($e::class); }
try { if($current) { $zones=visible($current); if(isset($_GET['zone']) && is_string($_GET['zone'])) { $selected=authorized($current,PowerDns::fqdn($_GET['zone'])); if($selected['state']==='active') $dns=pdns()->zone($selected['name']); } } } catch(Throwable $e) { $error='Zone konnte nicht geladen werden.'; }
require_once __DIR__.'/../src/View.php';

\ZonePilot\View\render('layout', [
    'current' => $current,
    'error' => $error,
    'zones' => $zones,
    'selected' => $selected,
    'dns' => $dns,
    'title' => $current ? ($selected['name'] ?? 'Zonenübersicht') : 'DNS-Verwaltung',
    'content' => !$current ? 'login' : (!$selected ? 'zones' : ($dns ? 'zone' : 'unavailable')),
]);
