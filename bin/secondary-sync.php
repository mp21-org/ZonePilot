<?php
declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
use ZonePilot\PowerDns;
use ZonePilot\ApiError;
try {
    $args=array_slice($argv,1); if(array_diff($args,['--apply'])) throw new RuntimeException('Usage: secondary-sync.php [--apply]'); $apply=in_array('--apply',$args,true);
    $url=env('FEED_URL'); $node=env('FEED_NODE'); $token=env('FEED_TOKEN');
    if(strtolower((string)parse_url($url,PHP_URL_SCHEME))!=='https'||$node===''||!preg_match('/^[a-f0-9]{64}$/D',$token)) throw new RuntimeException('Configure HTTPS feed URL, node and token.');
    $masters=array_values(array_filter(array_map('trim',explode(',',env('PRIMARY_IPS')))));
    if(!$masters) throw new RuntimeException('Configure primary IPs.'); foreach($masters as $ip) if(!filter_var($ip,FILTER_VALIDATE_IP)) throw new RuntimeException('Invalid primary IP.');
    $lock=fopen(env('SYNC_LOCK','/tmp/zonepilot-secondary.lock'),'c'); if(!$lock||!flock($lock,LOCK_EX|LOCK_NB)) throw new RuntimeException('Sync already running or lock inaccessible.');
    $ch=curl_init($url); curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_TIMEOUT=>30,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$token,'Accept: application/json']]);
    $body=curl_exec($ch); if($body===false || curl_getinfo($ch,CURLINFO_RESPONSE_CODE)!==200 || strlen($body)>16000000) throw new RuntimeException('Feed unavailable or invalid. No changes made.');
    $feed=json_decode($body,true,512,JSON_THROW_ON_ERROR);
    if(($feed['version']??null)!==1||($feed['complete']??null)!==true||($feed['node']??null)!==$node||!is_array($feed['zones']??null)||!array_is_list($feed['zones'])) throw new RuntimeException('Invalid feed.');
    $wanted=[]; foreach($feed['zones'] as $name) { if(!is_string($name)||PowerDns::fqdn($name)!==$name||isset($wanted[$name])) throw new RuntimeException('Invalid or duplicate zone.'); $wanted[$name]=true; }
    $tag='zonepilot-pull:'.$node; $api=pdns(); $existing=[]; foreach($api->zones() as $z) { if(!is_string($z['name']??null)) throw new RuntimeException('Invalid PowerDNS zone response.'); $existing[$z['name']]=$z; }
    $failed=0; foreach($wanted as $name=>$_) {
        try {
            if(!isset($existing[$name])) { echo ($apply?'CREATE ':'PLAN CREATE ').$name."\n"; if($apply) { $api->secondary($name,$masters,$tag); $api->retrieve($name); } continue; }
            $z=$existing[$name]; if(($z['account']??'')!==$tag||!in_array($z['kind']??'',['Slave','Secondary'],true)) { echo 'CONFLICT '.$name." (not managed)\n"; $failed++; continue; }
            $full=$api->zone($name); $actual=$full['masters']??[]; $expected=$masters; sort($actual); sort($expected);
            if($actual!==$expected) { echo ($apply?'UPDATE ':'PLAN UPDATE ').$name."\n"; if($apply) $api->update($name,['masters'=>$masters]); }
        } catch(Throwable $e) { fwrite(STDERR,'FAILED '.$name.' '.$e->getMessage()."\n"); $failed++; }
    }
    foreach($existing as $name=>$z) if(($z['account']??'')===$tag && !isset($wanted[$name])) echo 'STALE '.$name." (manual review; never deleted automatically)\n";
    echo count($wanted)." wanted; $failed conflicts/errors.\n"; exit($failed?1:0);
} catch(Throwable $e) { fwrite(STDERR,$e->getMessage()."\n"); exit(1); }
