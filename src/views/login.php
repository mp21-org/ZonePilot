<?php
declare(strict_types=1);
use function ZonePilot\View\{render, csrfField, hidden, field};
?>
<div class="login card">
    <div class="card-body">
        <div class="brand"><span class="bi bi-diamond me-2" aria-hidden="true"></span>ZonePilot</div>
        <h1>DNS-Verwaltung</h1>
        <p>Mit deinem Konto anmelden.</p>
        <?php render('alert', ['message' => $view['error']]); ?>
        <form method="post" class="d-grid gap-3">
            <?php csrfField(); hidden('action', 'login'); ?>
            <?php field('email', 'E-Mail', 'email', '', ['required' => true, 'autocomplete' => 'username']); ?>
            <?php field('password', 'Passwort', 'password', '', ['required' => true, 'autocomplete' => 'current-password']); ?>
            <button class="btn btn-primary" type="submit">Anmelden</button>
        </form>
    </div>
</div>
