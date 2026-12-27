<?php
declare(strict_types=1);
require __DIR__.'/../src/PowerDns.php';
use ZonePilot\PowerDns;
function eq($a,$b): void { if($a!==$b) throw new RuntimeException('Assertion failed: '.var_export($a,true)); }
function rejects(callable $fn): void { try { $fn(); } catch(RuntimeException $e) { return; } throw new RuntimeException('Expected rejection'); }
eq(PowerDns::fqdn('EXAMPLE.NET'),'example.net.'); eq(PowerDns::owner('@','example.net.'),'example.net.'); eq(PowerDns::owner('_acme-challenge','example.net.'),'_acme-challenge.example.net.'); eq(PowerDns::owner('*.example.net.','example.net.'),'*.example.net.'); eq(PowerDns::fqdn('10.in-addr.arpa'),'10.in-addr.arpa.'); rejects(fn()=>PowerDns::fqdn('a..net')); rejects(fn()=>PowerDns::owner('evil.net.','example.net.')); rejects(fn()=>PowerDns::owner('fakeexample.net.','example.net.')); rejects(fn()=>PowerDns::fqdn('a/b')); echo "9 assertions passed\n";
