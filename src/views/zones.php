<?php
declare(strict_types=1);
use function ZonePilot\View\{panel, table, csrfField, hidden, field};

$zones = $view['zones'];
$current = $view['current'];
$stats = [
    ['Sichtbare Zonen', count($zones), 'bi-globe2'],
    ['Aktiv', count(array_filter($zones, fn($z) => $z['state'] === 'active')), 'bi-check-circle'],
    ['Secondary via Pull', count(array_filter($zones, fn($z) => $z['mode'] === 'pull')), 'bi-arrow-repeat'],
];
?>
<div class="row g-3 mb-4">
    <?php foreach ($stats as [$label, $count, $icon]): ?>
        <div class="col-12 col-sm-4">
            <div class="card stat-card h-100">
                <div class="card-body">
                    <div class="stat-heading"><span><?=h($label)?></span><i class="bi <?=h($icon)?>" aria-hidden="true"></i></div>
                    <div class="stat-value"><?=h($count)?></div>
                </div>
            </div>
        </div>
    <?php endforeach; ?>
</div>
<?php panel('Neue Zone', static function () use ($current): void { ?>
    <form method="post" class="row g-3 align-items-end">
        <?php csrfField(); hidden('action', 'create'); ?>
        <div class="col-12 col-md"><?php field('zone', 'Domain', 'text', '', ['placeholder' => 'example.net', 'required' => true]); ?></div>
        <div class="col-12 col-md"><?php field('mode', 'Secondary', 'select', 'none', [], ['none' => 'Keiner', 'pull' => 'PHP Pull', 'catalog' => 'Catalog Zone']); ?></div>
        <?php if ($current['role'] !== 'customer'): ?>
            <div class="col-12 col-md"><?php field('owner', 'Eigentümer-ID', 'number', $current['id'], ['min' => 1]); ?></div>
        <?php endif; ?>
        <div class="col-12 col-md-auto"><button type="submit" class="btn btn-primary"><i class="bi bi-plus-lg me-2" aria-hidden="true"></i>Zone anlegen</button></div>
    </form>
<?php }); ?>
<?php panel('DNS-Zonen', static function () use ($zones): void {
    table('DNS-Zonen', ['Zone', 'Status', 'Secondary', 'Eigentümer'], static function () use ($zones): void {
        foreach ($zones as $z):
            $badge = match ($z['state']) {
                'active' => 'text-bg-success',
                'error' => 'text-bg-danger',
                default => 'text-bg-secondary',
            };
        ?>
            <tr>
                <td><a class="zone-link" href="?zone=<?=rawurlencode($z['name'])?>"><?=h($z['name'])?></a></td>
                <td><span class="badge rounded-pill <?=h($badge)?>"><?=h($z['state'])?></span></td>
                <td><?=h($z['mode'])?></td>
                <td>#<?=h($z['owner_id'])?></td>
            </tr>
        <?php endforeach;
        if (!$zones): ?><tr><td colspan="4" class="text-secondary">Noch keine Zonen.</td></tr><?php endif;
    });
}); ?>
