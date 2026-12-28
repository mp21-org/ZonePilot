<?php
declare(strict_types=1);
namespace ZonePilot;
use RuntimeException;
final class ApiError extends RuntimeException {
    public function __construct(public readonly int $status) { parent::__construct('PowerDNS request failed (HTTP '.$status.').'); }
}
final class PowerDns {
    public function __construct(private string $base, private string $key, private string $server = 'localhost', private ?\Closure $transport = null) {
        if (!preg_match('~^https?://~i', $base) || $key === '') throw new RuntimeException('Invalid PowerDNS configuration.');
    }
    public function request(string $method, string $path, ?array $data = null): array {
        $url = rtrim($this->base, '/').'/api/v1/servers/'.rawurlencode($this->server).$path;
        $headers = ['X-API-Key: '.$this->key, 'Content-Type: application/json', 'Accept: application/json'];
        $payload = $data === null ? null : json_encode($data, JSON_THROW_ON_ERROR);
        // Injectable transport isolates the HTTP boundary in unit tests.
        [$status, $body] = $this->transport === null
            ? self::send($method, $url, $headers, $payload)
            : ($this->transport)($method, $url, $headers, $payload);
        if ($body === false || $status < 200 || $status >= 300) throw new ApiError($status);
        if ($body === '') return [];
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($decoded)) throw new RuntimeException('Unexpected PowerDNS response.');
        return $decoded;
    }
    private static function send(string $method, string $url, array $headers, ?string $payload): array {
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST=>$method, CURLOPT_RETURNTRANSFER=>true, CURLOPT_CONNECTTIMEOUT=>5, CURLOPT_TIMEOUT=>30, CURLOPT_FOLLOWLOCATION=>false, CURLOPT_HTTPHEADER=>$headers]);
        if ($payload !== null) curl_setopt($ch, CURLOPT_POSTFIELDS, $payload);
        $body = curl_exec($ch);
        return [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $body];
    }
    public static function fqdn(string $name): string {
        $name = strtolower(trim($name));
        if (str_ends_with($name, '.')) $name = substr($name, 0, -1);
        if (strlen($name)>253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $name)) throw new RuntimeException('Invalid DNS name (use ASCII/Punycode).');
        return $name.'.';
    }
    public static function owner(string $name, string $zone): string {
        $name = strtolower(trim($name));
        if ($name === '@') return $zone;
        if (!str_ends_with($name,'.')) $name .= '.'.$zone;
        if (strlen($name)>254 || !preg_match('/^(?:\*\.)?(?:[a-z0-9_][a-z0-9_-]{0,62}\.)+$/D',$name) || ($name !== $zone && !str_ends_with($name,'.'.$zone))) throw new RuntimeException('Invalid record owner.');
        return $name;
    }
    private function path(string $zone): string { return '/zones/'.rawurlencode(self::fqdn($zone)); }
    public function zone(string $zone): array { return $this->request('GET',$this->path($zone)); }
    public function zones(): array { return $this->request('GET','/zones'); }
    public function primary(string $zone, array $ns, string $account, string $catalog = ''): array {
        $data = ['name'=>self::fqdn($zone),'kind'=>'Master','nameservers'=>array_map(self::fqdn(...),$ns),'account'=>$account,'soa_edit_api'=>'DEFAULT','api_rectify'=>true];
        if ($catalog !== '') $data['catalog']=self::fqdn($catalog);
        return $this->request('POST','/zones',$data);
    }
    public function secondary(string $zone,array $masters,string $account): array { return $this->request('POST','/zones',['name'=>self::fqdn($zone),'kind'=>'Slave','masters'=>$masters,'account'=>$account]); }
    public function replace(string $zone,string $name,string $type,int $ttl,array $contents): void {
        $type=strtoupper($type);
        if (!in_array($type,['A','AAAA','CNAME','MX','TXT','PTR','SRV','CAA','TLSA','SSHFP','NAPTR','HTTPS','SVCB','DS'],true)) throw new RuntimeException('Unsupported record type.');
        if ($ttl<0 || $ttl>2147483647) throw new RuntimeException('Invalid TTL.');
        $name=self::owner($name,self::fqdn($zone));
        $records=[]; foreach ($contents as $value) {
            if ($value==='' || preg_match('/[\r\n\x00]/',$value)) throw new RuntimeException('Invalid record value.');
            if ($type==='A' && !filter_var($value,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)) throw new RuntimeException('Invalid IPv4.');
            if ($type==='AAAA' && !filter_var($value,FILTER_VALIDATE_IP,FILTER_FLAG_IPV6)) throw new RuntimeException('Invalid IPv6.');
            $records[]=['content'=>$value,'disabled'=>false];
        }
        if ($type==='CNAME' && (count($records)>1 || $name===self::fqdn($zone))) throw new RuntimeException('Invalid CNAME.');
        $rr=['name'=>$name,'type'=>$type,'changetype'=>$records?'REPLACE':'DELETE'];
        if ($records) { $rr['ttl']=$ttl; $rr['records']=$records; }
        $this->request('PATCH',$this->path($zone),['rrsets'=>[$rr]]);
    }
    public function update(string $zone,array $fields): void { $this->request('PUT',$this->path($zone),$fields); }
    public function metadata(string $zone,string $kind,array $values): void { $this->request('PUT',$this->path($zone).'/metadata/'.rawurlencode($kind),['kind'=>$kind,'metadata'=>$values]); }
    public function retrieve(string $zone): void { $this->request('PUT',$this->path($zone).'/axfr-retrieve'); }
    public function notify(string $zone): void { $this->request('PUT',$this->path($zone).'/notify'); }
    public function delete(string $zone): void { $this->request('DELETE',$this->path($zone)); }
}
