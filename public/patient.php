<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/partials.php';
requireAuth();

$db = getDb();
$user = currentUser();
$patientId = (int) ($_GET['id'] ?? 0);

if ($patientId <= 0 || !canAccessPatient($db, $patientId, $user)) {
    http_response_code(404);
    renderAdminStart('patienten');
    echo '<div class="fy-panel"><p>Patiënt niet gevonden of geen toegang.</p></div>';
    renderAdminEnd();
    exit;
}

$stmt = $db->prepare('SELECT p.*, u.name AS therapist_name FROM fysio_patients p LEFT JOIN fysio_users u ON u.id = p.primary_therapist_id WHERE p.id = ?');
$stmt->execute([$patientId]);
$patient = $stmt->fetch();

$stmt = $db->prepare(
    'SELECT t.*, u.name AS therapist_name FROM fysio_treatment_plans t JOIN fysio_users u ON u.id = t.therapist_id WHERE t.patient_id = ? ORDER BY t.started_at DESC'
);
$stmt->execute([$patientId]);
$plans = $stmt->fetchAll();

$stmt = $db->prepare(
    'SELECT pe.*, e.name AS exercise_name, e.category, e.icon_key FROM fysio_patient_exercises pe
     JOIN fysio_exercises e ON e.id = pe.exercise_id WHERE pe.patient_id = ? AND pe.active = 1 ORDER BY pe.assigned_at DESC'
);
$stmt->execute([$patientId]);
$exercises = $stmt->fetchAll();

$invoices = [];
if (canManagePractice()) {
    $stmt = $db->prepare('SELECT * FROM fysio_invoices WHERE patient_id = ? ORDER BY created_at DESC');
    $stmt->execute([$patientId]);
    $invoices = $stmt->fetchAll();
}

renderAdminStart('patienten');
?>

<div style="margin-bottom:1.25rem;">
    <a href="patienten.php" class="fy-muted" style="text-decoration:none;font-size:.85rem;"><?= hz_icon('arrow-left') ?> Terug naar patiënten</a>
</div>

<div class="fy-flex-between" style="margin-bottom:1.5rem;">
    <div>
        <h1 style="margin:0;font-size:1.4rem;"><?= e($patient['name']) ?></h1>
        <p class="fy-muted" style="margin:.2rem 0 0;">Hoofdbehandelaar: <?= e($patient['therapist_name'] ?? 'nog niet toegewezen') ?></p>
    </div>
    <?php if (canWriteClinical()): ?>
    <a href="behandelplannen.php?patient_id=<?= (int) $patientId ?>" class="fy-btn fy-btn--primary"><?= hz_icon('plus') ?> Nieuw behandelplan</a>
    <?php endif; ?>
</div>

<div class="fy-grid-3" style="grid-template-columns: 1fr 1fr; margin-bottom:1.5rem;">
    <div class="fy-panel">
        <h3 style="margin-top:0;font-size:1rem;">Contactgegevens</h3>
        <p style="margin:.3rem 0;"><?= hz_icon('user', 'hz-icon') ?> <?= e($patient['email'] ?: '-') ?></p>
        <p style="margin:.3rem 0;"><?= hz_icon('activity', 'hz-icon') ?> <?= e($patient['phone'] ?: '-') ?></p>
        <p style="margin:.3rem 0;"><?= hz_icon('calendar', 'hz-icon') ?> <?= $patient['date_of_birth'] ? nl_datum($patient['date_of_birth']) : '-' ?></p>
        <p style="margin:.3rem 0;"><?= hz_icon('receipt', 'hz-icon') ?> <?= e($patient['insurer'] ?: '-') ?> <?= $patient['insurance_number'] ? '(' . e($patient['insurance_number']) . ')' : '' ?></p>
    </div>
    <div class="fy-panel">
        <h3 style="margin-top:0;font-size:1rem;">Verwijzing</h3>
        <p style="margin:.3rem 0;"><span class="fy-muted">Door:</span> <?= e($patient['referral_source'] ?: '-') ?></p>
        <p style="margin:.3rem 0;"><span class="fy-muted">Reden:</span> <?= e($patient['referral_reason'] ?: '-') ?></p>
    </div>
</div>

<div class="fy-panel" style="margin-bottom:1.5rem;">
    <h3 style="margin-top:0;font-size:1rem;">Behandelplannen</h3>
    <?php if (!$plans): ?>
        <p class="fy-muted">Nog geen behandelplan voor deze patiënt.</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
            <table class="fy-table">
                <thead><tr><th>Klacht</th><th>Behandelaar</th><th>Gestart</th><th>Status</th><th></th></tr></thead>
                <tbody>
                <?php foreach ($plans as $pl): ?>
                    <tr>
                        <td><?= e($pl['complaint']) ?></td>
                        <td class="fy-muted"><?= e($pl['therapist_name']) ?></td>
                        <td class="fy-muted"><?= nl_datum($pl['started_at']) ?></td>
                        <td><?= treatmentPlanStatusBadge($pl['status']) ?></td>
                        <td><a href="behandelplan.php?id=<?= (int) $pl['id'] ?>" class="fy-btn fy-btn--ghost fy-btn--sm">Bekijken</a></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<div class="fy-panel" style="margin-bottom:1.5rem;">
    <h3 style="margin-top:0;font-size:1rem;">Toegewezen oefeningen</h3>
    <?php if (!$exercises): ?>
        <p class="fy-muted">Geen actieve oefeningen toegewezen.</p>
    <?php else: ?>
        <div class="fy-grid-3">
            <?php foreach ($exercises as $ex): ?>
                <div class="fy-exercise-card">
                    <div class="fy-exercise-card__icon"><?= hz_icon($ex['icon_key']) ?></div>
                    <h4><?= e($ex['exercise_name']) ?></h4>
                    <p class="fy-exercise-card__meta"><?= (int) $ex['sets'] ?> x <?= (int) $ex['reps'] ?>, <?= (int) $ex['frequency_per_week'] ?>x per week</p>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php if (canManagePractice()): ?>
<div class="fy-panel">
    <h3 style="margin-top:0;font-size:1rem;">Facturen</h3>
    <?php if (!$invoices): ?>
        <p class="fy-muted">Nog geen declaraties voor deze patiënt.</p>
    <?php else: ?>
        <div style="overflow-x:auto;">
            <table class="fy-table">
                <thead><tr><th>Omschrijving</th><th>Bedrag</th><th>Verzekeraar</th><th>Status</th></tr></thead>
                <tbody>
                <?php foreach ($invoices as $inv): ?>
                    <tr>
                        <td><?= e($inv['description']) ?></td>
                        <td><?= nl_euro((float) $inv['amount']) ?></td>
                        <td class="fy-muted"><?= e($inv['insurer'] ?: '-') ?></td>
                        <td><?= claimStatusBadge($inv['claim_status']) ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
<?php endif; ?>

<?php renderAdminEnd(); ?>
