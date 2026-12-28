<?php
declare(strict_types=1);

require_once __DIR__.'/../../src/bootstrap.php';
require_once __DIR__.'/../../src/Zones.php';

use PHPUnit\Framework\TestCase;
use ZonePilot\PowerDns;

final class DatabaseTest extends TestCase
{
    private static function denied(callable $fn, string $message): void
    {
        try {
            $fn();
        } catch (RuntimeException $e) {
            self::assertSame($message, $e->getMessage());
            return;
        }
        self::fail("Expected denial: $message");
    }

    private static function fixture(string $email, string $role, int $limit, ?int $parent = null): array
    {
        query('INSERT INTO users(email,password_hash,role,zone_limit,parent_id) VALUES (?,?,?,?,?)',
            [$email,password_hash('CI-only-password-123!',PASSWORD_DEFAULT),$role,$limit,$parent]);
        return query('SELECT * FROM users WHERE id=?',[db()->lastInsertId()])->fetch();
    }

    // One stateful scenario: the subsequent feed, DNS and browser checks use these fixtures.
    public function testDatabaseAndPowerDnsScenario(): void
    {
        if (env('DB_DSN') !== 'mysql:host=db;dbname=zonepilot;charset=utf8mb4' || env('PDNS_URL') !== 'http://primary:8081') {
            throw new RuntimeException('Run only in the isolated CI compose stack.');
        }
        self::assertSame(0, (int)query('SELECT COUNT(*) FROM users')->fetchColumn(), 'fresh MariaDB schema');
        $a=self::fixture('admin@example.test','admin',100);
        $r=self::fixture('reseller@example.test','reseller',2);
        $c=self::fixture('customer@example.test','customer',2,(int)$r['id']);
        $o=self::fixture('other@example.test','customer',1);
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
        self::assertCount(3, visible($a), 'admin sees all zones');
        self::assertCount(2, visible($r), 'reseller sees customer zones');
        self::assertCount(2, visible($c), 'customer sees own zones');
        self::assertCount(1, visible($o), 'unrelated tenant isolated');
        self::denied(fn()=>authorized($o,'pull.example.test.'),'Zone not available.');
        self::denied(fn()=>provision($r,'forbidden.example.test','none',(int)$o['id']),'Invalid owner.');
        self::denied(fn()=>provision($c,'quota.example.test','none',(int)$c['id']),'Zone quota reached.');
        self::denied(fn()=>changeRecord($o,'pull.example.test','@','A',60,['192.0.2.77']),'Zone not available.');
        self::assertSame(3, (int)query("SELECT COUNT(*) FROM zones WHERE state='active'")->fetchColumn(), 'active zones persisted');
        self::assertSame(3, (int)query("SELECT COUNT(*) FROM audit_log WHERE action='zone.create'")->fetchColumn(), 'creation audit records');
        self::assertSame('catalog.example.test.', ($primary->zone('member.example.test')['catalog']??null), 'real catalog membership');

        changeRecord($c,'pull.example.test','@','A',60,['192.0.2.10','192.0.2.11']);
        changeRecord($c,'pull.example.test','@','AAAA',60,['2001:db8::10']);
        changeRecord($r,'member.example.test','@','A',60,['192.0.2.12']);
        changeRecord($o,'other.example.test','@','TXT',60,['"<script>alert(1)</script>"']);
        self::assertSame(4, (int)query("SELECT COUNT(*) FROM audit_log WHERE action='rrset.change'")->fetchColumn(), 'record audit entries');

        $rrsets=$primary->zone('pull.example.test')['rrsets'];
        $aRecords=array_values(array_filter($rrsets,fn($rr)=>$rr['type']==='A'&&$rr['name']==='pull.example.test.'));
        $ips=array_column($aRecords[0]['records'],'content');sort($ips);
        self::assertSame(['192.0.2.10','192.0.2.11'], $ips, 'actual multivalue RRset via PowerDNS API');
        $meta=$primary->request('GET','/zones/pull.example.test./metadata/ALLOW-AXFR-FROM');
        $allowed=$meta['metadata'];sort($allowed);
        self::assertSame(['172.29.244.11','172.29.244.12'], $allowed, 'actual AXFR ACL');

        query('INSERT INTO secondary_nodes(name,token_hash) VALUES (?,?)',['ci-node',hash('sha256',str_repeat('a',64))]);
        $pull->secondary('stale.example.test',['172.29.244.10'],'zonepilot-pull:ci-node');
    }
}
