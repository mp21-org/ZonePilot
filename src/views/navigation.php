<?php
declare(strict_types=1);
use function ZonePilot\View\csrfField;

$current = $view['current'];
?>
<aside class="sidebar">
    <div class="sidebar-top">
        <a class="brand" href="/"><span class="bi bi-diamond me-2" aria-hidden="true"></span>ZonePilot</a>
        <button class="btn btn-outline-light d-lg-none nav-toggle" type="button" data-bs-toggle="collapse"
                data-bs-target="#sidebar-content" aria-controls="sidebar-content" aria-expanded="false">
            <i class="bi bi-list" aria-hidden="true"></i> Menü
        </button>
    </div>
    <div id="sidebar-content" class="collapse d-lg-flex sidebar-content">
        <nav aria-label="Hauptnavigation">
            <div class="nav-label">VERWALTUNG</div>
            <a class="sidebar-link active" href="/" aria-current="true"><i class="bi bi-globe2" aria-hidden="true"></i> DNS-Zonen</a>
        </nav>
        <div class="sidebar-account">
            <div class="account-avatar" aria-hidden="true"><i class="bi bi-person"></i></div>
            <div class="account-info"><div class="account-email"><?=h($current['email'])?></div><small><?=h($current['role'])?></small></div>
            <form method="post" class="logout-form">
                <?php csrfField(); ?>
                <button class="btn btn-outline-light w-100" name="action" value="logout"><i class="bi bi-box-arrow-right me-2" aria-hidden="true"></i>Abmelden</button>
            </form>
        </div>
    </div>
</aside>
