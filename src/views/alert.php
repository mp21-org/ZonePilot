<?php
declare(strict_types=1);
?>
<?php if ($view['message'] !== ''): ?>
    <div class="alert alert-danger" role="alert">
        <i class="bi bi-exclamation-circle me-2" aria-hidden="true"></i><?=h($view['message'])?>
    </div>
<?php endif; ?>
