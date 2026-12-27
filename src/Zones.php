<?php
declare(strict_types=1);
use ZonePilot\PowerDns;
function provision(array $user,string $name,string $mode,int $owner): void {
    $name=PowerDns::fqdn($name); if(env('PDNS_CATALOG')!=='' && $name===PowerDns::fqdn(env('PDNS_CATALOG'))) throw new RuntimeException('Reserved catalog name.'); if(!in_array($mode,['none','pull','catalog'],true)) throw new RuntimeException('Invalid secondary mode.');
    $catalog=$mode==='catalog'?PowerDns::fqdn(env('PDNS_CATALOG')):'';
    $ns=array_filter(array_map('trim',explode(',',env('PDNS_NAMESERVERS')))); if(count($ns)<2) throw new RuntimeException('Configure two nameservers.');
    $ips=array_filter(array_map('trim',explode(',',env('SECONDARY_AXFR_IPS'))));
    if($mode!=='none' && !$ips) throw new RuntimeException('Configure secondary AXFR IP addresses.');
    foreach($ips as $ip) if(!filter_var($ip,FILTER_VALIDATE_IP)) throw new RuntimeException('Invalid secondary IP configuration.');
    db()->beginTransaction();
    try {
        $target=query('SELECT * FROM users WHERE id=? AND active=1 FOR UPDATE',[$owner])->fetch();
        if (!$target || ($user['role']!=='admin' && $owner!=(int)$user['id'] && !($user['role']==='reseller' && $target['role']==='customer' && (int)$target['parent_id']===(int)$user['id']))) throw new RuntimeException('Invalid owner.');
        $count=(int)query('SELECT COUNT(*) FROM zones WHERE owner_id=?',[$owner])->fetchColumn();
        if($target['role']!=='admin' && $count>=(int)$target['zone_limit']) throw new RuntimeException('Zone quota reached.');
        query('INSERT INTO zones(name,owner_id,mode,catalog) VALUES (?,?,?,?)',[$name,$owner,$mode,$catalog?:null]); db()->commit();
    } catch(Throwable $e) { if(db()->inTransaction()) db()->rollBack(); throw $e; }
    try {
        pdns()->primary($name,$ns,'zonepilot-owner-'.$owner,$catalog);
        if($mode!=='none') { pdns()->metadata($name,'ALLOW-AXFR-FROM',$ips); pdns()->metadata($name,'ALSO-NOTIFY',$ips); }
        query("UPDATE zones SET state='active' WHERE name=?",[$name]); audit((int)$user['id'],'zone.create',$name);
    } catch(Throwable $e) { query("UPDATE zones SET state='error' WHERE name=?",[$name]); throw new RuntimeException('Provisioning incomplete. Administrator must reconcile the zone before retrying.',0,$e); }
}
function changeRecord(array $user,string $zone,string $owner,string $type,int $ttl,array $records): void {
    $z=authorized($user,PowerDns::fqdn($zone)); if($z['state']!=='active') throw new RuntimeException('Zone is not active.');
    // Serialize writes made through this application. PowerDNS remains authoritative.
    db()->beginTransaction();
    try { $locked=query('SELECT state FROM zones WHERE name=? FOR UPDATE',[$z['name']])->fetch(); if($locked['state']!=='active') throw new RuntimeException('Zone is not active.');
        pdns()->replace($z['name'],$owner,$type,$ttl,$records); audit((int)$user['id'],'rrset.change',$z['name']); db()->commit();
    } catch(Throwable $e) { if(db()->inTransaction()) db()->rollBack(); throw $e; }
}
