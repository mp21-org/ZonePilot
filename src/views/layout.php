<?php
declare(strict_types=1);
use function ZonePilot\View\render;

$current = $view['current'];
$title = $view['title'];
?>
<!doctype html>
<html lang="de">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?=h($title)?> · ZonePilot</title>
    <link rel="stylesheet" href="/assets/vendor/bootstrap/5.3.9/css/bootstrap.min.css">
    <link rel="stylesheet" href="/assets/vendor/bootstrap-icons/1.13.2/bootstrap-icons.min.css">
    <link rel="stylesheet" href="/style.css">
    <script src="/assets/vendor/bootstrap/5.3.9/js/bootstrap.bundle.min.js" defer></script>
</head>
<body>
<a class="skip-link" href="#main-content">Zum Inhalt springen</a>
<?php if ($current): ?>
    <div class="app-shell">
        <?php render('navigation', ['current' => $current]); ?>
        <main class="workspace" id="main-content" tabindex="-1">
            <header class="page-header">
                <div>
                    <div class="eyebrow">DNS / Zonen</div>
                    <h1><?=h($title)?></h1>
                </div>
                <?php if ($view['selected']): ?>
                    <a href="/" class="btn btn-outline-secondary"><i class="bi bi-arrow-left me-2" aria-hidden="true"></i>Alle Zonen</a>
                <?php endif; ?>
            </header>
            <?php render('alert', ['message' => $view['error']]); ?>
            <?php render($view['content'], $view); ?>
        </main>
    </div>
<?php else: ?>
    <main class="login-shell" id="main-content" tabindex="-1">
        <?php render('login', $view); ?>
    </main>
<?php endif; ?>
</body>
</html>
