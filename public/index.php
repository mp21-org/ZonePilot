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
function token(): void { echo '<input type="hidden" name="csrf" value="'.h(csrf()).'">'; }
?>
<!doctype html><html lang="de"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><title>ZonePilot · DNS-Verwaltung</title><link rel="stylesheet" href="/assets/vendor/bootstrap/5.3.9/css/bootstrap.min.css"><link rel="stylesheet" href="/assets/vendor/bootstrap-icons/1.13.2/bootstrap-icons.min.css"><link rel="stylesheet" href="/style.css"><script src="/assets/vendor/bootstrap/5.3.9/js/bootstrap.bundle.min.js" defer></script></head><body>
<?php if (!$current): ?>
<main class="login"><div class="brand"><span class="bi bi-diamond me-2" aria-hidden="true"></span>ZonePilot</div><h1>DNS-Verwaltung</h1><p>Mit deinem Konto anmelden.</p><?php if($error): ?><div class="error"><?=h($error)?></div><?php endif; ?><form method="post"><?php token(); ?><input type="hidden" name="action" value="login"><label>E-Mail<input type="email" name="email" required autocomplete="username"></label><label>Passwort<input type="password" name="password" required autocomplete="current-password"></label><button>Anmelden</button></form></main>
<?php else: ?>
<aside><div class="brand"><span class="bi bi-diamond me-2" aria-hidden="true"></span>ZonePilot</div><div class="navlabel">VERWALTUNG</div><a class="nav" href="/">DNS-Zonen</a><div class="account"><?=h($current['email'])?><small><?=h($current['role'])?></small><form method="post"><?php token(); ?><button class="secondary" name="action" value="logout">Abmelden</button></form></div></aside>
<main class="workspace"><header><div><span class="eyebrow">DNS / Zonen</span><h1><?=h($selected['name']??'Zonenübersicht')?></h1></div><a href="/" class="link">Alle Zonen</a></header>
<?php if($error): ?><div class="error"><?=h($error)?></div><?php endif; ?>
<?php if(!$selected): ?><div class="stats"><section><small>Sichtbare Zonen</small><strong><?=count($zones)?></strong></section><section><small>Aktiv</small><strong><?=count(array_filter($zones,fn($z)=>$z['state']==='active'))?></strong></section><section><small>Secondary via Pull</small><strong><?=count(array_filter($zones,fn($z)=>$z['mode']==='pull'))?></strong></section></div>
<section><h2>Neue Zone</h2><form class="inline" method="post"><?php token(); ?><input type="hidden" name="action" value="create"><label>Domain<input name="zone" placeholder="example.net" required></label><label>Secondary<select name="mode"><option value="none">Keiner</option><option value="pull">PHP Pull</option><option value="catalog">Catalog Zone</option></select></label><?php if($current['role']!=='customer'): ?><label>Eigentümer-ID<input name="owner" type="number" min="1" value="<?=h($current['id'])?>"></label><?php endif; ?><button>Zone anlegen</button></form></section>
<section><h2>DNS-Zonen</h2><div class="tablewrap"><table><thead><tr><th>Zone</th><th>Status</th><th>Secondary</th><th>Eigentümer</th></tr></thead><tbody><?php foreach($zones as $z): ?><tr><td><a href="?zone=<?=rawurlencode($z['name'])?>"><?=h($z['name'])?></a></td><td><span class="pill <?=h($z['state'])?>"><?=h($z['state'])?></span></td><td><?=h($z['mode'])?></td><td>#<?=h($z['owner_id'])?></td></tr><?php endforeach; ?><?php if(!$zones): ?><tr><td colspan="4">Noch keine Zonen.</td></tr><?php endif; ?></tbody></table></div></section>
<?php elseif($dns): ?><section><h2>DNS-Einträge</h2><p>Änderungen ersetzen jeweils das vollständige RRset (Name und Typ). Bestehende Werte mit angeben.</p><div class="tablewrap"><table><thead><tr><th>Name</th><th>Typ</th><th>TTL</th><th>Werte</th></tr></thead><tbody><?php foreach($dns['rrsets']??[] as $rr): ?><tr><td><?=h($rr['name'])?></td><td><?=h($rr['type'])?></td><td><?=h($rr['ttl'])?></td><td><?php foreach($rr['records']??[] as $r): ?><div><?=h($r['content'])?><?=($r['disabled']??false)?' (deaktiviert)':''?></div><?php endforeach; ?></td></tr><?php endforeach; ?></tbody></table></div></section>
<section><h2>RRset bearbeiten</h2><form method="post"><?php token(); ?><input type="hidden" name="zone" value="<?=h($selected['name'])?>"><div class="inline"><label>Name (@ oder relativ)<input name="owner" required placeholder="www"></label><label>Typ<select name="type"><?php foreach(['A','AAAA','CNAME','MX','TXT','PTR','SRV','CAA','TLSA','SSHFP','NAPTR','HTTPS','SVCB','DS'] as $type): ?><option><?=h($type)?></option><?php endforeach; ?></select></label><label>TTL<input type="number" name="ttl" min="0" max="2147483647" value="3600" required></label></div><label>Werte (ein vollständiger DNS-Wert pro Zeile)<textarea name="records" rows="4"></textarea></label><div class="actions"><button name="action" value="replace">RRset speichern / ersetzen</button><button class="danger" name="action" value="delete-rrset">RRset löschen</button></div></form></section>
<section><h2>DNSSEC</h2><p><?=!empty($dns['dnssec'])?'Aktiv':'Nicht aktiv'?> · DS beim Registrar separat veröffentlichen.</p><?php if($current['role']==='admin' && empty($dns['dnssec'])): ?><form method="post"><?php token(); ?><input type="hidden" name="zone" value="<?=h($selected['name'])?>"><button name="action" value="dnssec">DNSSEC aktivieren</button></form><?php endif; ?></section>
<?php else: ?><section><h2>Zone nicht bereit</h2><p>Der Administrator muss den Status prüfen: <?=h($selected['state'])?>.</p></section><?php endif; ?>
</main><?php endif; ?></body></html>
