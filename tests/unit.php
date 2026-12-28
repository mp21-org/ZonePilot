<?php
declare(strict_types=1);

require __DIR__.'/../src/PowerDns.php';
require __DIR__.'/../src/SecondaryFeed.php';

use ZonePilot\ApiError;
use ZonePilot\PowerDns;
use ZonePilot\SecondaryFeed;

$passed = $failed = 0;
function test(string $name, callable $fn): void {
    global $passed, $failed;
    try {
        $fn();
        ++$passed;
        echo "PASS $name\n";
    } catch (Throwable $e) {
        ++$failed;
        fwrite(STDERR, "FAIL $name: ".$e::class.': '.$e->getMessage()."\n");
    }
}
function eq(mixed $actual, mixed $expected): void {
    if ($actual !== $expected) {
        throw new RuntimeException('Expected '.var_export($expected,true).'; got '.var_export($actual,true));
    }
}
function rejects(callable $fn, string $class, ?string $message = null): void {
    try { $fn(); } catch (Throwable $e) {
        if (!$e instanceof $class || ($message !== null && $e->getMessage() !== $message)) {
            throw new RuntimeException('Unexpected exception: '.$e::class.': '.$e->getMessage(),0,$e);
        }
        return;
    }
    throw new RuntimeException('Expected exception: '.$class);
}
function fake(array &$calls, int $status = 200, string|false $body = '{}'): PowerDns {
    return new PowerDns('https://primary.example.test/', 'dummy-key', 'server id',
        function (string $method, string $url, array $headers, ?string $payload) use (&$calls, $status, $body): array {
            $calls[] = [$method,$url,$headers,$payload === null ? null : json_decode($payload,true,512,JSON_THROW_ON_ERROR)];
            return [$status,$body];
        });
}
const BASE = 'https://primary.example.test/api/v1/servers/server%20id/zones';
const HEADERS = ['X-API-Key: dummy-key','Content-Type: application/json','Accept: application/json'];

foreach ([
    'EXAMPLE.NET' => 'example.net.', ' example.net. ' => 'example.net.',
    '10.in-addr.arpa' => '10.in-addr.arpa.', '8.b.d.0.1.0.0.2.ip6.arpa' => '8.b.d.0.1.0.0.2.ip6.arpa.',
    'xn--bcher-kva.example' => 'xn--bcher-kva.example.', str_repeat('a',63).'.net' => str_repeat('a',63).'.net.',
] as $input => $output) {
    test("FQDN normalizes $input", fn()=>eq(PowerDns::fqdn($input),$output));
}
foreach (['', '.', 'a..net', 'example.net..', '-a.net', 'a-.net', 'a/b', 'bücher.net', str_repeat('a',64).'.net', str_repeat(str_repeat('a',63).'.',4).'net'] as $input) {
    test("reject invalid FQDN ".json_encode($input), fn()=>rejects(fn()=>PowerDns::fqdn($input),RuntimeException::class));
}
foreach (['@'=>'example.net.','WWW'=>'www.example.net.','_acme-challenge'=>'_acme-challenge.example.net.','*.example.net.'=>'*.example.net.','sub.example.net.'=>'sub.example.net.'] as $input => $output) {
    test("record owner $input",fn()=>eq(PowerDns::owner($input,'example.net.'),$output));
}
foreach (['','evil.net.','fakeexample.net.','a..b','a/b'] as $input) {
    test("reject owner ".json_encode($input),fn()=>rejects(fn()=>PowerDns::owner($input,'example.net.'),RuntimeException::class));
}
test('reject unconfigured API key',fn()=>rejects(fn()=>new PowerDns('https://example.test',''),RuntimeException::class));
test('reject non-HTTP API URL',fn()=>rejects(fn()=>new PowerDns('file:///etc/passwd','key'),RuntimeException::class));

test('GET zone and URL/header encoding',function(){
    $calls=[];$api=fake($calls,200,'{"name":"example.net."}');
    eq($api->zone('EXAMPLE.NET'),['name'=>'example.net.']);
    eq($calls,[['GET',BASE.'/example.net.',HEADERS,null]]);
});
test('list zones',function(){
    $calls=[];$api=fake($calls,200,'[{"name":"example.net."}]');
    eq($api->zones(),[['name'=>'example.net.']]);
    eq($calls,[['GET',BASE,HEADERS,null]]);
});
test('primary payload with normalized nameservers and catalog',function(){
    $calls=[];$api=fake($calls,201);
    $api->primary('EXAMPLE.NET',['NS1.EXAMPLE.NET','ns2.example.net.'],'owner','CATALOG.EXAMPLE.NET');
    eq($calls,[['POST',BASE,HEADERS,['name'=>'example.net.','kind'=>'Master','nameservers'=>['ns1.example.net.','ns2.example.net.'],'account'=>'owner','soa_edit_api'=>'DEFAULT','api_rectify'=>true,'catalog'=>'catalog.example.net.']]]);
});
test('primary without catalog omits optional property',function(){
    $calls=[];fake($calls,201)->primary('example.net',['ns1.example.net','ns2.example.net'],'owner');
    eq(array_key_exists('catalog',$calls[0][3]),false);
});
test('secondary payload supports v4 and v6 primary addresses',function(){
    $calls=[];fake($calls,201)->secondary('example.net',['192.0.2.1','2001:db8::1'],'zonepilot-pull:ns2');
    eq($calls,[['POST',BASE,HEADERS,['name'=>'example.net.','kind'=>'Slave','masters'=>['192.0.2.1','2001:db8::1'],'account'=>'zonepilot-pull:ns2']]]);
});
test('RRset replaces all A values, not just one',function(){
    $calls=[];fake($calls,204,'')->replace('example.net','WWW','a',3600,['192.0.2.1','192.0.2.2']);
    eq($calls,[['PATCH',BASE.'/example.net.',HEADERS,['rrsets'=>[['name'=>'www.example.net.','type'=>'A','changetype'=>'REPLACE','ttl'=>3600,'records'=>[['content'=>'192.0.2.1','disabled'=>false],['content'=>'192.0.2.2','disabled'=>false]]]]]]]);
});
test('IPv6 RRset replacement and zero TTL',function(){
    $calls=[];fake($calls,204,'')->replace('example.net','@','AAAA',0,['2001:db8::10']);
    eq($calls[0][3]['rrsets'][0]['records'],[['content'=>'2001:db8::10','disabled'=>false]]);
    eq($calls[0][3]['rrsets'][0]['ttl'],0);
});
test('TXT content preserves DNS quotes',function(){
    $calls=[];fake($calls,204,'')->replace('example.net','@','TXT',60,['"v=spf1 -all"']);
    eq($calls[0][3]['rrsets'][0]['records'][0]['content'],'"v=spf1 -all"');
});
test('RRset deletion omits TTL and records',function(){
    $calls=[];fake($calls,204,'')->replace('example.net','www','AAAA',3600,[]);
    eq($calls,[['PATCH',BASE.'/example.net.',HEADERS,['rrsets'=>[['name'=>'www.example.net.','type'=>'AAAA','changetype'=>'DELETE']]]]]);
});
foreach ([
    ['www','SOA',3600,['x']], ['www','A',-1,['192.0.2.1']],
    ['www','A',2147483648,['192.0.2.1']], ['www','A',60,['2001:db8::1']],
    ['www','AAAA',60,['192.0.2.1']], ['www','TXT',60,["a\nb"]],
    ['www','TXT',60,["a\0b"]], ['www','TXT',60,['']],
    ['@','CNAME',60,['target.example.net.']],
    ['www','CNAME',60,['a.example.net.','b.example.net.']],
    ['example.org.','A',60,['192.0.2.1']],
] as $i=>$args) {
    test("invalid RRset $i rejected before transport",function()use($args){
        $calls=[];$api=fake($calls);
        rejects(fn()=>$api->replace('example.net',...$args),RuntimeException::class);
        eq($calls,[]);
    });
}
test('metadata, DNSSEC update, retrieval, NOTIFY and deletion',function(){
    $calls=[];$api=fake($calls,204,'');
    $api->metadata('example.net','ALLOW-AXFR-FROM',['192.0.2.2']);
    $api->update('example.net',['dnssec'=>true]);
    $api->retrieve('example.net');$api->notify('example.net');$api->delete('example.net');
    eq($calls,[
        ['PUT',BASE.'/example.net./metadata/ALLOW-AXFR-FROM',HEADERS,['kind'=>'ALLOW-AXFR-FROM','metadata'=>['192.0.2.2']]],
        ['PUT',BASE.'/example.net.',HEADERS,['dnssec'=>true]],
        ['PUT',BASE.'/example.net./axfr-retrieve',HEADERS,null],
        ['PUT',BASE.'/example.net./notify',HEADERS,null],
        ['DELETE',BASE.'/example.net.',HEADERS,null],
    ]);
});
foreach ([0,301,401,404,422,503] as $status) {
    test("PowerDNS HTTP $status raises ApiError",function()use($status){
        $calls=[];$api=fake($calls,$status,$status===0?false:'{"error":"secret detail"}');
        try { $api->zones(); } catch (ApiError $e) {
            eq($e->status,$status);eq($e->getMessage(),"PowerDNS request failed (HTTP $status).");return;
        }
        throw new RuntimeException('Expected ApiError');
    });
}
test('invalid API JSON rejected',function(){
    $calls=[];rejects(fn()=>fake($calls,200,'invalid')->zones(),JsonException::class);
});
test('scalar API JSON rejected',function(){
    $calls=[];rejects(fn()=>fake($calls,200,'null')->zones(),RuntimeException::class,'Unexpected PowerDNS response.');
});

function snapshot(array $zones = [], array $override = []): string {
    return json_encode(array_replace(['version'=>1,'complete'=>true,'node'=>'ns2','zones'=>$zones],$override),JSON_THROW_ON_ERROR);
}
test('secondary valid snapshot including reverse zone',fn()=>eq(SecondaryFeed::parse(snapshot(['example.net.','10.in-addr.arpa.']),'ns2'),['example.net.'=>true,'10.in-addr.arpa.'=>true]));
test('secondary empty snapshot accepted (no requested zones)',fn()=>eq(SecondaryFeed::parse(snapshot(),'ns2'),[]));
foreach ([
    'wrong version'=>snapshot([],['version'=>2]),
    'incomplete'=>snapshot([],['complete'=>false]),
    'wrong node'=>snapshot([],['node'=>'ns3']),
    'not a list'=>snapshot([],['zones'=>['bad'=>'example.net.']]),
    'duplicate'=>snapshot(['example.net.','example.net.']),
    'non-canonical'=>snapshot(['EXAMPLE.NET.']),
    'missing dot'=>snapshot(['example.net']),
    'invalid name'=>snapshot(['a..net.']),
    'invalid type'=>snapshot([42]),
    'non-object'=>'null',
] as $label=>$body) {
    test("secondary rejects $label",fn()=>rejects(fn()=>SecondaryFeed::parse($body,'ns2'),RuntimeException::class));
}
test('secondary rejects broken JSON',fn()=>rejects(fn()=>SecondaryFeed::parse('{','ns2'),JsonException::class));

echo "\n$passed passed, $failed failed\n";
exit($failed === 0 ? 0 : 1);
