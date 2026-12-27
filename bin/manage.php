<?php
declare(strict_types=1);
require __DIR__.'/../src/bootstrap.php';
try {
switch ($argv[1]??'') {
case 'migrate': db()->exec(file_get_contents(__DIR__.'/../install/schema.sql')); echo "Schema ready.\n"; break;
case 'user':
    [$cmd,$op,$email,$role,$limit,$parent]=array_pad($argv,6,null);
    if (!filter_var($email,FILTER_VALIDATE_EMAIL)||!in_array($role,['admin','reseller','customer'],true)||!ctype_digit((string)$limit)) throw new RuntimeException('Usage: user EMAIL ROLE LIMIT [PARENT_ID]; password via stdin.');
    if ($parent!==null && ($role!=='customer'||!query("SELECT id FROM users WHERE id=? AND role='reseller'",[$parent])->fetch())) throw new RuntimeException('Parent must be reseller of customer.');
    $pw=rtrim((string)fgets(STDIN),"\r\n"); if(strlen($pw)<14) throw new RuntimeException('Password must be at least 14 bytes.');
    query('INSERT INTO users(email,password_hash,role,zone_limit,parent_id) VALUES (?,?,?,?,?)',[$email,password_hash($pw,PASSWORD_DEFAULT),$role,(int)$limit,$parent]); echo 'Created user #'.db()->lastInsertId()."\n"; break;
case 'node':
    $name=$argv[2]??''; if(!preg_match('/^[a-zA-Z0-9_-]{1,80}$/D',$name)) throw new RuntimeException('Invalid node name.');
    $token=bin2hex(random_bytes(32)); query('INSERT INTO secondary_nodes(name,token_hash) VALUES (?,?)',[$name,hash('sha256',$token)]); echo "Save token now: $token\n"; break;
case 'revoke-node': query('UPDATE secondary_nodes SET active=0 WHERE name=?',[$argv[2]??'']); break;
default: echo "Commands: migrate | user EMAIL ROLE LIMIT [PARENT_ID] | node NAME | revoke-node NAME\n"; exit(1);
}
} catch(Throwable $e) { fwrite(STDERR,$e->getMessage()."\n"); exit(1); }
