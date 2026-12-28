<?php
declare(strict_types=1);
use function ZonePilot\View\panel;

panel('Zone nicht bereit', static function () use ($view): void { ?>
    <p>Der Administrator muss den Status prüfen: <?=h($view['selected']['state'])?>.</p>
<?php }); ?>
