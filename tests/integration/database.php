<?php
declare(strict_types=1);
require __DIR__.'/../../src/bootstrap.php';
require __DIR__.'/../../src/Zones.php';

use ZonePilot\PowerDns;

function expect(bool $condition, string $label): void {
    if (!$condition) throw new RuntimeException("FAIL: $label");
    echo "PASS: $label\n";
}
function denied(callable $fn, string $message): void {
    try { $fn(); } catch (RuntimeException $e) {
        expect($e->getMessage()===$message,$message);
        return;
    }
    throw new RuntimeException("Expected denial: $message");
}
function fixture(string $email,string $role,int $limit,?int $parent=null): array {
    query('INSERT INTO users(email,password_hash,role,zone_limit,parent_id) VALUES (?,?,?,?,?)',
        [$email,password_hash('CI-only-password-123!',PASSWORD_DEFAULT),$role,$limit,$parent]);
    return query('SELECT * FROM users WHERE id=?',[db()->lastInsertId()])->fetch();
}

if (env('DB_DSN') !== 'mysql:host=db;dbname=zonepilot;charset=utf8mb4' || env('PDNS_URL') !== 'http://primary:8081') {
    throw new RuntimeException('Run only in the isolated CI compose stack.');
}
expect((int)query('SELECT COUNT(*) FROM users')->fetchColumn()===0,'fresh MariaDB schema');
$a=fixture('admin@example.test','admin',100);
$r=fixture('reseller@example.test','reseller',2);
$c=fixture('customer@example.test','customer',2,(int)$r['id']);
$o=fixture('other@example.test','customer',1);
$primary=pdns();
$pull=new PowerDns('http://pull:8081',env('PDNS_KEY'));
$catalog=new PowerDns('http://catalog:8081',env('PDNS_KEY'));

$primary->request('POST','/zones',['name'=>'catalog.example.test.','kind'=>'Producer','nameservers'=>['invalid.']]);
$primary->metadata('catalog.example.test.','ALLOW-AXFR-FROM',['172.29.244.12']);
$primary->metadata('catalog.example.test.','ALSO-NOTIFY',['172.29.244.12']);
$catalog->request('POST','/zones',['name'=>'catalog.example.test.','kind'=>'Consumer','masters'=>['172.29.244.10']]);

provision($r,'pull.example.test','pull',(int)$c['id']);
provision($c,'member.example.test','catalog',(int)$c['id']);
provision($o,'other.example.test','none',(int)$o['id']);
expect(count(visible($a))===3,'admin sees all zones');
expect(count(visible($r))===2,'reseller sees customer zones');
expect(count(visible($c))===2,'customer sees own zones');
expect(count(visible($o))===1,'unrelated tenant isolated');
denied(fn()=>authorized($o,'pull.example.test.'),'Zone not available.');
denied(fn()=>provision($r,'forbidden.example.test','none',(int)$o['id']),'Invalid owner.');
denied(fn()=>provision($c,'quota.example.test','none',(int)$c['id']),'Zone quota reached.');
denied(fn()=>changeRecord($o,'pull.example.test','@','A',60,['192.0.2.77']),'Zone not available.');
expect((int)query("SELECT COUNT(*) FROM zones WHERE state='active'")->fetchColumn()===3,'active zones persisted');
expect((int)query("SELECT COUNT(*) FROM audit_log WHERE action='zone.create'")->fetchColumn()===3,'creation audit records');
expect(($primary->zone('member.example.test')['catalog']??null)==='catalog.example.test.','real catalog membership');

changeRecord($c,'pull.example.test','@','A',60,['192.0.2.10','192.0.2.11']);
changeRecord($c,'pull.example.test','@','AAAA',60,['2001:db8::10']);
changeRecord($r,'member.example.test','@','A',60,['192.0.2.12']);
changeRecord($o,'other.example.test','@','TXT',60,['"<script>alert(1)</script>"']);
expect((int)query("SELECT COUNT(*) FROM audit_log WHERE action='rrset.change'")->fetchColumn()===4,'record audit entries');

$rrsets=$primary->zone('pull.example.test')['rrsets'];
$aRecords=array_values(array_filter($rrsets,fn($rr)=>$rr['type']==='A'&&$rr['name']==='pull.example.test.'));
$ips=array_column($aRecords[0]['records'],'content');sort($ips);
expect($ips===['192.0.2.10','192.0.2.11'],'actual multivalue RRset via PowerDNS API');
$meta=$primary->request('GET','/zones/pull.example.test./metadata/ALLOW-AXFR-FROM');
$allowed=$meta['metadata'];sort($allowed);
expect($allowed===['172.29.244.11','172.29.244.12'],'actual AXFR ACL');

query('INSERT INTO secondary_nodes(name,token_hash) VALUES (?,?)',['ci-node',hash('sha256',str_repeat('a',64))]);
$pull->secondary('stale.example.test',['172.29.244.10'],'zonepilot-pull:ci-node');
echo "Database/API integration passed.\n";
