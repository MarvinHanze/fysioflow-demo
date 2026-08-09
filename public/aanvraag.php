<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/partials.php'; // voor hz_icon() en algemene helpers — géén renderAdminStart/End
// Bewust GEEN requireAuth(): dit is de publieke, niet-ingelogde afspraak-aanvraagpagina.

$confirmed = false;
$rateLimited = false;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'request') {
    verifyCSRF();
    $db = getDb();

    if (!checkAndLogRequestAttempt($db, clientIp())) {
        $rateLimited = true;
    } else {
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $phone = trim((string) ($_POST['phone'] ?? ''));
        $complaint = trim((string) ($_POST['complaint'] ?? ''));
        $preferredPeriod = trim((string) ($_POST['preferred_period'] ?? ''));

        if ($name !== '' && $email !== '' && $complaint !== '') {
            $db->prepare(
                'INSERT INTO fysio_appointment_requests (name, email, phone, complaint, preferred_period) VALUES (?, ?, ?, ?, ?)'
            )->execute([$name, $email, $phone, $complaint, $preferredPeriod]);
            $confirmed = true;
        }
    }
}
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Afspraak aanvragen — <?= e(PRACTICE_NAME) ?></title>
    <base href="/fysioflow/">
    <link rel="stylesheet" href="assets/css/style.css">
</head>
<body>

<div class="fy-public-hero">
    <span class="fy-logo-badge"><?= hz_icon('activity') ?> <?= e(PRACTICE_NAME) ?></span>
    <h1>Vraag eenvoudig een afspraak aan</h1>
    <p>Vul je gegevens en klacht in — we nemen binnen 1 werkdag contact met je op om een moment in te plannen. Geen account nodig.</p>
</div>

<div class="fy-public-shell">
    <div class="fy-panel">
        <?php if ($confirmed): ?>
            <div class="fy-confirm-card">
                <div class="fy-confirm-icon"><?= hz_icon('check-circle') ?></div>
                <h2>Aanvraag ontvangen!</h2>
                <p class="fy-muted">Bedankt voor je aanvraag. Onze praktijkondersteuning neemt binnen 1 werkdag contact met je op om een afspraak in te plannen.</p>
                <a href="aanvraag.php" class="fy-btn fy-btn--ghost" style="margin-top:1rem;">Nog een aanvraag indienen</a>
            </div>
        <?php else: ?>
            <?php if ($rateLimited): ?>
                <p style="color:#b91c1c;background:var(--fy-red-soft);border-radius:8px;padding:.75rem 1rem;margin-bottom:1rem;">
                    Er zijn zojuist te veel aanvragen vanaf jouw verbinding geregistreerd. Probeer het over een uur opnieuw.
                </p>
            <?php elseif ($_SERVER['REQUEST_METHOD'] === 'POST'): ?>
                <p style="color:#b91c1c;background:var(--fy-red-soft);border-radius:8px;padding:.75rem 1rem;margin-bottom:1rem;">
                    Vul in ieder geval je naam, e-mailadres en klacht in.
                </p>
            <?php endif; ?>
            <form method="post">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="request">
                <div class="fy-field">
                    <label for="name">Volledige naam *</label>
                    <input type="text" id="name" name="name" required autocomplete="name">
                </div>
                <div class="fy-form-grid">
                    <div class="fy-field">
                        <label for="email">E-mailadres *</label>
                        <input type="email" id="email" name="email" required autocomplete="email">
                    </div>
                    <div class="fy-field">
                        <label for="phone">Telefoonnummer</label>
                        <input type="tel" id="phone" name="phone" autocomplete="tel">
                    </div>
                </div>
                <div class="fy-field">
                    <label for="complaint">Klacht / reden van aanmelding *</label>
                    <textarea id="complaint" name="complaint" rows="3" required placeholder="bijv. Pijn in linkerknie na hardlopen, sinds 3 weken"></textarea>
                </div>
                <div class="fy-field">
                    <label for="preferred_period">Voorkeursperiode (optioneel)</label>
                    <input type="text" id="preferred_period" name="preferred_period" placeholder="bijv. doordeweeks in de ochtend">
                </div>
                <button type="submit" class="fy-btn fy-btn--primary" style="width:100%;">Aanvraag versturen <?= hz_icon('arrow-right') ?></button>
            </form>
        <?php endif; ?>
    </div>
</div>

</body>
</html>
