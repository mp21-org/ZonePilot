<?php
declare(strict_types=1);
use function ZonePilot\View\{panel, table, csrfField, hidden, field};

$dns = $view['dns'];
$selected = $view['selected'];
$current = $view['current'];
panel('DNS-Einträge', static function () use ($dns): void { ?>
    <p>Änderungen ersetzen jeweils das vollständige RRset (Name und Typ). Bestehende Werte mit angeben.</p>
    <?php table('DNS-Einträge', ['Name', 'Typ', 'TTL', 'Werte'], static function () use ($dns): void {
        foreach ($dns['rrsets'] ?? [] as $rr): ?>
            <tr>
                <td><?=h($rr['name'])?></td><td><span class="badge text-bg-light"><?=h($rr['type'])?></span></td><td><?=h($rr['ttl'])?></td>
                <td><?php foreach ($rr['records'] ?? [] as $r): ?><div><?=h($r['content'])?><?=($r['disabled'] ?? false) ? ' (deaktiviert)' : ''?></div><?php endforeach; ?></td>
            </tr>
        <?php endforeach;
    }); ?>
<?php }); ?>
<?php panel('RRset bearbeiten', static function () use ($selected): void {
    $types = ['A','AAAA','CNAME','MX','TXT','PTR','SRV','CAA','TLSA','SSHFP','NAPTR','HTTPS','SVCB','DS'];
    ?>
    <form method="post" class="row g-3">
        <?php csrfField(); hidden('zone', $selected['name']); ?>
        <div class="col-12 col-md"><?php field('owner', 'Name (@ oder relativ)', 'text', '', ['required' => true, 'placeholder' => 'www']); ?></div>
        <div class="col-12 col-md"><?php field('type', 'Typ', 'select', 'A', [], array_combine($types, $types)); ?></div>
        <div class="col-12 col-md"><?php field('ttl', 'TTL', 'number', '3600', ['min' => 0, 'max' => 2147483647, 'required' => true]); ?></div>
        <div class="col-12"><?php field('records', 'Werte (ein vollständiger DNS-Wert pro Zeile)', 'textarea', '', ['rows' => 4]); ?></div>
        <div class="col-12 d-flex flex-wrap gap-2">
            <button class="btn btn-primary" name="action" value="replace">RRset speichern / ersetzen</button>
            <button class="btn btn-outline-danger" name="action" value="delete-rrset">RRset löschen</button>
        </div>
    </form>
<?php }); ?>
<?php panel('DNSSEC', static function () use ($dns, $current, $selected): void { ?>
    <p><?=!empty($dns['dnssec']) ? 'Aktiv' : 'Nicht aktiv'?> · DS beim Registrar separat veröffentlichen.</p>
    <?php if ($current['role'] === 'admin' && empty($dns['dnssec'])): ?>
        <form method="post">
            <?php csrfField(); hidden('zone', $selected['name']); ?>
            <button class="btn btn-primary" name="action" value="dnssec">DNSSEC aktivieren</button>
        </form>
    <?php endif; ?>
<?php }); ?>
