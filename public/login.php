<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';

if (isLoggedIn()) {
    header('Location: ' . BASE . '/index.php');
    exit;
}

$error = '';
$maxAttempts = 5;
$windowMinutes = 15;
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCSRF();
    $db = getDb();
    $email = trim((string) ($_POST['email'] ?? ''));
    $password = (string) ($_POST['password'] ?? '');
    $ip = clientIp();

    if (recentLoginFailures($db, $email, $windowMinutes) >= $maxAttempts) {
        $error = "Te veel mislukte inlogpogingen voor dit account. Probeer het over $windowMinutes minuten opnieuw.";
    } else {
        $stmt = $db->prepare('SELECT * FROM fysio_users WHERE email = ? AND active = 1');
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password'])) {
            clearLoginFailures($db, $email);
            session_regenerate_id(true);
            $_SESSION['fysio_user'] = [
                'id' => (int) $user['id'],
                'name' => $user['name'],
                'email' => $user['email'],
                'role' => $user['role'],
            ];
            header('Location: ' . BASE . '/index.php');
            exit;
        }
        logLoginFailure($db, $email, $ip);
        $error = 'Ongeldige inloggegevens.';
    }
}
?>
<!DOCTYPE html>
<html lang="nl">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Inloggen — <?= e(PRACTICE_NAME) ?></title>
    <base href="/fysioflow/">
    <link rel="stylesheet" href="assets/css/style.css">
    <style>
        .fy-login-scene {
            min-height: 100vh;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 2rem 1.5rem;
            background:
                radial-gradient(circle at 12% 15%, rgba(13,148,136,.14) 0%, transparent 45%),
                radial-gradient(circle at 88% 20%, rgba(14,165,233,.16) 0%, transparent 50%),
                radial-gradient(circle at 50% 100%, rgba(34,197,94,.10) 0%, transparent 55%),
                var(--fy-bg);
            position: relative;
            overflow: hidden;
        }
        .fy-blob { position: absolute; border-radius: 50%; filter: blur(2px); opacity: .55; z-index: 0; }
        .fy-blob--1 { width: 260px; height: 260px; background: radial-gradient(circle, rgba(13,148,136,.22), transparent 70%); top: -80px; left: -80px; }
        .fy-blob--2 { width: 320px; height: 320px; background: radial-gradient(circle, rgba(14,165,233,.20), transparent 70%); bottom: -120px; right: -100px; }
        .fy-login-card {
            position: relative; z-index: 1;
            max-width: 420px; width: 100%;
            background: var(--fy-white);
            border-radius: 28px;
            padding: 2.5rem 2.25rem;
            box-shadow: 0 20px 50px -20px rgba(15,55,50,.35), 0 2px 8px rgba(15,55,50,.08);
            border: 1px solid var(--fy-border);
        }
        .fy-login-mark {
            width: 68px; height: 68px; margin: 0 auto 1rem;
            border-radius: 20px;
            background: linear-gradient(155deg, var(--fy-mint), var(--fy-mint-dark));
            display: flex; align-items: center; justify-content: center;
            box-shadow: 0 10px 24px -8px rgba(15,118,110,.55);
        }
        .fy-login-header { text-align: center; margin-bottom: 1.75rem; }
        .fy-login-header p { color: var(--fy-ink-soft); font-size: .9rem; margin-top: .15rem; }
        .fy-error-msg { color: #b91c1c; font-size: .88rem; margin-bottom: 1rem; background: rgba(239,68,68,.08); border-radius: 12px; padding: .6rem .8rem; }
        .fy-login-footer { text-align: center; margin-top: 1.25rem; font-size: .8rem; color: var(--fy-ink-soft); }
        .fy-login-footer a { color: var(--fy-mint-dark); text-decoration: none; font-weight: 600; }
        .fy-demo-accounts { margin-top: .35rem; font-size: .78rem; line-height: 1.7; }
    </style>
</head>
<body>
    <div class="fy-login-scene">
        <div class="fy-blob fy-blob--1"></div>
        <div class="fy-blob fy-blob--2"></div>
        <div class="fy-login-card">
            <div class="fy-login-header">
                <div class="fy-login-mark">
                    <svg width="34" height="34" viewBox="0 0 24 24" fill="none" stroke="#fff" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">
                        <polyline points="22 12 18 12 15 21 9 3 6 12 2 12"/>
                    </svg>
                </div>
                <h2 class="fy-heading" style="margin:0;font-size:1.4rem;"><?= e(PRACTICE_NAME) ?></h2>
                <p>Log in op je praktijkomgeving</p>
            </div>
            <?php if ($error): ?>
                <p class="fy-error-msg"><?= e($error) ?></p>
            <?php endif; ?>
            <form method="post">
                <?= csrfField() ?>
                <div class="fy-field">
                    <label for="email">E-mailadres</label>
                    <input type="email" id="email" name="email" required value="sanne@fysiovitaal.nl">
                </div>
                <div class="fy-field">
                    <label for="password">Wachtwoord</label>
                    <input type="password" id="password" name="password" required value="demo123">
                </div>
                <button type="submit" class="fy-btn fy-btn--primary" style="width:100%;border-radius:14px;padding:.75rem;font-size:.95rem;">Inloggen</button>
            </form>
            <div class="fy-login-footer">
                <p style="margin-bottom:.25rem;font-weight:600;">Demo-accounts (wachtwoord: demo123)</p>
                <p class="fy-demo-accounts">
                    sanne@fysiovitaal.nl — Fysiotherapeut<br>
                    tom@fysiovitaal.nl — Praktijkmanager<br>
                    marieke@fysiovitaal.nl — Beheerder
                </p>
            </div>
            <p class="fy-login-footer" style="margin-top:.5rem;">
                <a href="aanvraag.php">Bekijk de publieke aanvraagpagina &rarr;</a>
            </p>
        </div>
    </div>
</body>
</html>
