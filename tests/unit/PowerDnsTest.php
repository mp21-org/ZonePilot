<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ZonePilot\ApiError;
use ZonePilot\PowerDns;

final class PowerDnsTest extends TestCase
{
    private static function fake(array &$calls, int $status = 200, string|false $body = '{}'): PowerDns
    {
        return new PowerDns('https://primary.example.test/', 'dummy-key', 'server id',
            function (string $method, string $url, array $headers, ?string $payload) use (&$calls, $status, $body): array {
                $calls[] = [$method,$url,$headers,$payload === null ? null : json_decode($payload,true,512,JSON_THROW_ON_ERROR)];
                return [$status,$body];
            });
    }
    private const BASE = 'https://primary.example.test/api/v1/servers/server%20id/zones';
    private const HEADERS = ['X-API-Key: dummy-key','Content-Type: application/json','Accept: application/json'];

    public static function fqdnCases(): iterable
    {
        foreach ([
            'EXAMPLE.NET' => 'example.net.', ' example.net. ' => 'example.net.',
            '10.in-addr.arpa' => '10.in-addr.arpa.', '8.b.d.0.1.0.0.2.ip6.arpa' => '8.b.d.0.1.0.0.2.ip6.arpa.',
            'xn--bcher-kva.example' => 'xn--bcher-kva.example.', str_repeat('a',63).'.net' => str_repeat('a',63).'.net.',
        ] as $input => $output) {
            yield $input => [$input, $output];
        }
    }

    #[DataProvider('fqdnCases')]
    public function testFqdnNormalizes(string $input, string $output): void
    {
        self::assertSame($output, PowerDns::fqdn($input));
    }

    public static function invalidFqdnCases(): iterable
    {
        foreach (['', '.', 'a..net', 'example.net..', '-a.net', 'a-.net', 'a/b', 'bücher.net', str_repeat('a',64).'.net', str_repeat(str_repeat('a',63).'.',4).'net'] as $input) {
            yield json_encode($input, JSON_THROW_ON_ERROR) => [$input];
        }
    }

    #[DataProvider('invalidFqdnCases')]
    public function testRejectInvalidFqdn(string $input): void
    {
        $this->expectException(RuntimeException::class);
        PowerDns::fqdn($input);
    }

    public static function ownerCases(): iterable
    {
        foreach (['@'=>'example.net.','WWW'=>'www.example.net.','_acme-challenge'=>'_acme-challenge.example.net.','*.example.net.'=>'*.example.net.','sub.example.net.'=>'sub.example.net.'] as $input => $output) {
            yield $input => [$input, $output];
        }
    }

    #[DataProvider('ownerCases')]
    public function testRecordOwner(string $input, string $output): void
    {
        self::assertSame($output, PowerDns::owner($input, 'example.net.'));
    }

    public static function invalidOwnerCases(): iterable
    {
        foreach (['','evil.net.','fakeexample.net.','a..b','a/b'] as $input) {
            yield json_encode($input, JSON_THROW_ON_ERROR) => [$input];
        }
    }

    #[DataProvider('invalidOwnerCases')]
    public function testRejectInvalidOwner(string $input): void
    {
        $this->expectException(RuntimeException::class);
        PowerDns::owner($input, 'example.net.');
    }

    public function testRejectUnconfiguredApiKey(): void
    {
        $this->expectException(RuntimeException::class);
        new PowerDns('https://example.test', '');
    }

    public function testRejectNonHttpApiUrl(): void
    {
        $this->expectException(RuntimeException::class);
        new PowerDns('file:///etc/passwd', 'key');
    }

    public function testGetZoneAndUrlHeaderEncoding(): void
    {
        $calls=[];$api=self::fake($calls,200,'{"name":"example.net."}');
        self::assertSame(['name'=>'example.net.'], $api->zone('EXAMPLE.NET'));
        self::assertSame([['GET',self::BASE.'/example.net.',self::HEADERS,null]], $calls);
    }

    public function testListZones(): void
    {
        $calls=[];$api=self::fake($calls,200,'[{"name":"example.net."}]');
        self::assertSame([['name'=>'example.net.']], $api->zones());
        self::assertSame([['GET',self::BASE,self::HEADERS,null]], $calls);
    }

    public function testPrimaryPayload(): void
    {
        $calls=[];$api=self::fake($calls,201);
        $api->primary('EXAMPLE.NET',['NS1.EXAMPLE.NET','ns2.example.net.'],'owner','CATALOG.EXAMPLE.NET');
        self::assertSame([['POST',self::BASE,self::HEADERS,['name'=>'example.net.','kind'=>'Master','nameservers'=>['ns1.example.net.','ns2.example.net.'],'account'=>'owner','soa_edit_api'=>'DEFAULT','api_rectify'=>true,'catalog'=>'catalog.example.net.']]], $calls);
    }

    public function testPrimaryWithoutCatalog(): void
    {
        $calls=[];self::fake($calls,201)->primary('example.net',['ns1.example.net','ns2.example.net'],'owner');
        self::assertSame(false, array_key_exists('catalog',$calls[0][3]));
    }

    public function testSecondaryPayload(): void
    {
        $calls=[];self::fake($calls,201)->secondary('example.net',['192.0.2.1','2001:db8::1'],'zonepilot-pull:ns2');
        self::assertSame([['POST',self::BASE,self::HEADERS,['name'=>'example.net.','kind'=>'Slave','masters'=>['192.0.2.1','2001:db8::1'],'account'=>'zonepilot-pull:ns2']]], $calls);
    }

    public function testMultivalueRrsetReplacement(): void
    {
        $calls=[];self::fake($calls,204,'')->replace('example.net','WWW','a',3600,['192.0.2.1','192.0.2.2']);
        self::assertSame([['PATCH',self::BASE.'/example.net.',self::HEADERS,['rrsets'=>[['name'=>'www.example.net.','type'=>'A','changetype'=>'REPLACE','ttl'=>3600,'records'=>[['content'=>'192.0.2.1','disabled'=>false],['content'=>'192.0.2.2','disabled'=>false]]]]]]], $calls);
    }

    public function testIpv6RrsetAndZeroTtl(): void
    {
        $calls=[];self::fake($calls,204,'')->replace('example.net','@','AAAA',0,['2001:db8::10']);
        self::assertSame([['content'=>'2001:db8::10','disabled'=>false]], $calls[0][3]['rrsets'][0]['records']);
        self::assertSame(0, $calls[0][3]['rrsets'][0]['ttl']);
    }

    public function testTxtQuoting(): void
    {
        $calls=[];self::fake($calls,204,'')->replace('example.net','@','TXT',60,['"v=spf1 -all"']);
        self::assertSame('"v=spf1 -all"', $calls[0][3]['rrsets'][0]['records'][0]['content']);
    }

    public function testRrsetDeletion(): void
    {
        $calls=[];self::fake($calls,204,'')->replace('example.net','www','AAAA',3600,[]);
        self::assertSame([['PATCH',self::BASE.'/example.net.',self::HEADERS,['rrsets'=>[['name'=>'www.example.net.','type'=>'AAAA','changetype'=>'DELETE']]]]], $calls);
    }

    public function testMetadataDnssecRetrievalNotifyAndDeletion(): void
    {
        $calls=[];$api=self::fake($calls,204,'');
        $api->metadata('example.net','ALLOW-AXFR-FROM',['192.0.2.2']);
        $api->update('example.net',['dnssec'=>true]);
        $api->retrieve('example.net');$api->notify('example.net');$api->delete('example.net');
        self::assertSame([
            ['PUT',self::BASE.'/example.net./metadata/ALLOW-AXFR-FROM',self::HEADERS,['kind'=>'ALLOW-AXFR-FROM','metadata'=>['192.0.2.2']]],
            ['PUT',self::BASE.'/example.net.',self::HEADERS,['dnssec'=>true]],
            ['PUT',self::BASE.'/example.net./axfr-retrieve',self::HEADERS,null],
            ['PUT',self::BASE.'/example.net./notify',self::HEADERS,null],
            ['DELETE',self::BASE.'/example.net.',self::HEADERS,null],
        ], $calls);
    }

    public static function invalidRrsetCases(): iterable
    {
        foreach ([
            ['www','SOA',3600,['x']], ['www','A',-1,['192.0.2.1']],
            ['www','A',2147483648,['192.0.2.1']], ['www','A',60,['2001:db8::1']],
            ['www','AAAA',60,['192.0.2.1']], ['www','TXT',60,["a\nb"]],
            ['www','TXT',60,["a\0b"]], ['www','TXT',60,['']],
            ['@','CNAME',60,['target.example.net.']],
            ['www','CNAME',60,['a.example.net.','b.example.net.']],
            ['example.org.','A',60,['192.0.2.1']],
        ] as $args) {
            yield [$args];
        }
    }

    #[DataProvider('invalidRrsetCases')]
    public function testRejectInvalidRrsetBeforeTransport(array $args): void
    {
        $calls = [];
        $api = self::fake($calls);
        $this->expectException(RuntimeException::class);
        try {
            $api->replace('example.net', ...$args);
        } finally {
            self::assertSame([], $calls);
        }
    }

    public static function httpErrorCases(): iterable
    {
        foreach ([0,301,401,404,422,503] as $status) {
            yield "HTTP $status" => [$status];
        }
    }

    #[DataProvider('httpErrorCases')]
    public function testHttpErrorRaisesApiError(int $status): void
    {
        $calls = [];
        $api = self::fake($calls, $status, $status === 0 ? false : '{"error":"secret detail"}');
        try {
            $api->zones();
            self::fail('Expected ApiError');
        } catch (ApiError $e) {
            self::assertSame($status, $e->status);
            self::assertSame("PowerDNS request failed (HTTP $status).", $e->getMessage());
        }
    }

    public function testInvalidApiJsonRejected(): void
    {
        $calls = [];
        $this->expectException(JsonException::class);
        self::fake($calls, 200, 'invalid')->zones();
    }

    public function testScalarApiJsonRejected(): void
    {
        $calls = [];
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessageMatches('/^Unexpected PowerDNS response\.$/D');
        self::fake($calls, 200, 'null')->zones();
    }
}
