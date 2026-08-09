<?php
declare(strict_types=1);

function renderAdminStart(string $active): void
{
    $user = currentUser() ?? ['name' => 'Gast', 'role' => ''];
    $role = (string) $user['role'];
    $navItems = [
        ['dashboard', 'index.php', 'bar-chart', 'Dashboard', true],
        ['patienten', 'patienten.php', 'users', 'Patiënten', true],
        ['agenda', 'agenda.php', 'calendar', 'Agenda', true],
        ['behandelplannen', 'behandelplannen.php', 'clipboard-list', 'Behandelplannen', true],
        ['oefeningen', 'oefeningen.php', 'dumbbell', 'Oefeningen', true],
        ['facturatie', 'facturatie.php', 'receipt', 'Facturatie', canManagePractice()],
        ['aanvragen', 'aanvragen.php', 'document', 'Aanvragen', canManagePractice()],
        ['gebruikers', 'gebruikers.php', 'users', 'Gebruikers', $role === 'beheerder'],
        ['instellingen', 'instellingen.php', 'settings', 'Instellingen', $role === 'beheerder'],
    ];
    ?>
    <!DOCTYPE html>
    <html lang="nl">
    <head>
        <meta charset="UTF-8">
        <meta name="viewport" content="width=device-width, initial-scale=1.0">
        <title><?= e(PRACTICE_NAME) ?> — Beheer</title>
        <base href="/fysioflow/">
        <link rel="stylesheet" href="assets/css/style.css">
        <script src="https://cdn.jsdelivr.net/npm/chart.js@4"></script>
    </head>
    <body>
    <div class="fy-app-shell">
        <aside class="fy-app-sidebar">
            <div class="fy-brand">
                <span class="fy-brand-mark"><?= hz_icon('activity', 'hz-icon') ?></span>
                <span>FysioFlow</span>
            </div>
            <nav>
                <?php foreach ($navItems as [$key, $href, $icon, $label, $allowed]): ?>
                    <?php if (!$allowed) { continue; } ?>
                    <a class="fy-nav-item <?= $active === $key ? 'fy-is-active' : '' ?>" href="<?= e($href) ?>"><?= hz_icon($icon) ?> <?= e($label) ?></a>
                <?php endforeach; ?>
                <a class="fy-nav-item" href="aanvraag.php" target="_blank"><?= hz_icon('arrow-right') ?> Publieke aanvraagpagina</a>
                <a class="fy-nav-item" href="logout.php"><?= hz_icon('x') ?> Uitloggen</a>
            </nav>
        </aside>
        <main class="fy-app-main">
            <div class="fy-app-topbar">
                <div>
                    <span class="fy-badge fy-badge--<?= roleBadgeClass($role) ?>" style="margin-bottom:.35rem;display:inline-flex;"><?= e(roleLabel($role)) ?></span>
                </div>
                <span style="color:var(--fy-ink-soft);font-size:.9rem;"><?= e($user['name']) ?></span>
            </div>
    <?php
}

function renderAdminEnd(): void
{
    ?>
        </main>
    </div>
    <script src="assets/js/app.js"></script>
    </body>
    </html>
    <?php
}

function roleBadgeClass(string $role): string
{
    return match ($role) {
        'fysiotherapeut' => 'mint',
        'praktijkmanager' => 'sky',
        'beheerder' => 'amber',
        default => 'muted',
    };
}

function appointmentStatusBadge(string $status): string
{
    $map = [
        'bevestigd' => ['mint', 'Bevestigd'],
        'afgerond' => ['muted', 'Afgerond'],
        'geannuleerd' => ['red', 'Geannuleerd'],
        'no_show' => ['amber', 'No-show'],
    ];
    [$cls, $label] = $map[$status] ?? ['muted', ucfirst($status)];
    return '<span class="fy-badge fy-badge--' . $cls . '">' . e($label) . '</span>';
}

function treatmentPlanStatusBadge(string $status): string
{
    $map = [
        'actief' => ['mint', 'Actief'],
        'afgerond' => ['muted', 'Afgerond'],
        'gestaakt' => ['red', 'Gestaakt'],
    ];
    [$cls, $label] = $map[$status] ?? ['muted', ucfirst($status)];
    return '<span class="fy-badge fy-badge--' . $cls . '">' . e($label) . '</span>';
}

function claimStatusBadge(string $status): string
{
    $map = [
        'open' => ['muted', 'Open'],
        'ingediend' => ['sky', 'Ingediend'],
        'geaccepteerd' => ['mint', 'Geaccepteerd'],
        'afgewezen' => ['red', 'Afgewezen'],
    ];
    [$cls, $label] = $map[$status] ?? ['muted', ucfirst($status)];
    return '<span class="fy-badge fy-badge--' . $cls . '">' . e($label) . '</span>';
}

function requestStatusBadge(string $status): string
{
    $map = [
        'nieuw' => ['sky', 'Nieuw'],
        'ingepland' => ['mint', 'Ingepland'],
        'afgewezen' => ['red', 'Afgewezen'],
    ];
    [$cls, $label] = $map[$status] ?? ['muted', ucfirst($status)];
    return '<span class="fy-badge fy-badge--' . $cls . '">' . e($label) . '</span>';
}
