<?php
declare(strict_types=1);
?>
<div class="table-responsive" role="region" aria-label="<?=h($view['caption'])?>" tabindex="0">
    <table class="table align-middle mb-0">
        <caption class="visually-hidden"><?=h($view['caption'])?></caption>
        <thead><tr>
            <?php foreach ($view['headings'] as $heading): ?><th scope="col"><?=h($heading)?></th><?php endforeach; ?>
        </tr></thead>
        <tbody><?php ($view['body'])(); ?></tbody>
    </table>
</div>
