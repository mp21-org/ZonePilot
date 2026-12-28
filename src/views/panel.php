<?php
declare(strict_types=1);
?>
<section class="card panel">
    <div class="card-header"><h2><?=h($view['title'])?></h2></div>
    <div class="card-body"><?php ($view['body'])(); ?></div>
</section>
