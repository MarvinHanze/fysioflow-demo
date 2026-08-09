<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/partials.php';
requireAuth();

$db = getDb();
$user = currentUser();
$planId = (int) ($_GET['id'] ?? 0);

$stmt = $db->prepare(
    'SELECT t.*, p.name AS patient_name, u.name AS therapist_name FROM fysio_treatment_plans t
     JOIN fysio_patients p ON p.id = t.patient_id JOIN fysio_users u ON u.id = t.therapist_id WHERE t.id = ?'
);
$stmt->execute([$planId]);
$plan = $stmt->fetch();

if (!$plan || !canAccessPatient($db, (int) $plan['patient_id'], $user)) {
    http_response_code(404);
    renderAdminStart('behandelplannen');
    echo '<div class="fy-panel"><p>Behandelplan niet gevonden of geen toegang.</p></div>';
    renderAdminEnd();
    exit;
}

$message = '';
$msgType = 'success';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'update_status') {
    verifyCSRF();
    if (!canWriteClinical() || (int) $plan['therapist_id'] !== (int) $user['id']) {
        $message = 'Alleen de behandelend fysiotherapeut mag de status wijzigen.';
        $msgType = 'error';
    } else {
        $newStatus = $_POST['status'] ?? '';
        if (in_array($newStatus, ['actief', 'afgerond', 'gestaakt'], true)) {
            $db->prepare('UPDATE fysio_treatment_plans SET status = ? WHERE id = ?')->execute([$newStatus, $planId]);
            $plan['status'] = $newStatus;
            $message = 'Status bijgewerkt.';
        }
    }
}

$stmt = $db->prepare(
    'SELECT s.*, a.appt_date, a.start_time FROM fysio_sessions s
     JOIN fysio_appointments a ON a.id = s.appointment_id
     WHERE s.treatment_plan_id = ? ORDER BY a.appt_date, a.start_time'
);
$stmt->execute([$planId]);
$sessions = $stmt->fetchAll();

$stmt = $db->prepare(
    "SELECT a.* FROM fysio_appointments a
     LEFT JOIN fysio_sessions s ON s.appointment_id = a.id
     WHERE a.treatment_plan_id = ? AND a.status = 'afgerond' AND s.id IS NULL ORDER BY a.appt_date"
);
$stmt->execute([$planId]);
$pendingReports = $stmt->fetchAll();

$stmt = $db->prepare(
    'SELECT pe.*, e.name AS exercise_name, e.icon_key FROM fysio_patient_exercises pe
     JOIN fysio_exercises e ON e.id = pe.exercise_id WHERE pe.treatment_plan_id = ? AND pe.active = 1'
);
$stmt->execute([$planId]);
$exercises = $stmt->fetchAll();

renderAdminStart('behandelplannen');
?>
<?php if ($message): ?>
    <div class="fy-flash fy-flash--<?= $msgType === 'error' ? 'error' : 'success' ?>"><?= e($message) ?></div>
<?php endif; ?>

<div style="margin-bottom:1.25rem;">
    <a href="behandelplannen.php" class="fy-muted" style="text-decoration:none;font-size:.85rem;"><?= hz_icon('arrow-left') ?> Terug naar behandelplannen</a>
</div>

<div class="fy-progress-header">
    <div>
        <h1 style="margin:0;font-size:1.4rem;"><?= e($plan['complaint']) ?></h1>
        <p class="fy-muted" style="margin:.3rem 0 0;">
            <a href="patient.php?id=<?= (int) $plan['patient_id'] ?>" style="color:var(--fy-mint-dark);text-decoration:none;font-weight:600;"><?= e($plan['patient_name']) ?></a>
            &middot; <?= e($plan['therapist_name']) ?> &middot; gestart <?= nl_datum($plan['started_at']) ?>
        </p>
        <?php if ($plan['goals']): ?><p class="fy-muted" style="margin:.3rem 0 0;">Doel: <?= e($plan['goals']) ?></p><?php endif; ?>
    </div>
    <div style="display:flex;align-items:center;gap:.75rem;">
        <?= treatmentPlanStatusBadge($plan['status']) ?>
        <?php if (canWriteClinical() && (int) $plan['therapist_id'] === (int) $user['id'] && $plan['status'] === 'actief'): ?>
        <form method="post" style="display:inline-flex;gap:.4rem;">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="update_status">
            <button type="submit" name="status" value="afgerond" class="fy-btn fy-btn--sky fy-btn--sm">Traject afronden</button>
            <button type="submit" name="status" value="gestaakt" class="fy-btn fy-btn--ghost fy-btn--sm" data-hz-confirm="Dit traject staken?">Staken</button>
        </form>
        <?php endif; ?>
    </div>
</div>

<div class="fy-panel fy-chart-card" style="margin-bottom:1.5rem;">
    <h3 style="margin-top:0;font-size:1rem;"><?= e($plan['measure_label']) ?> over tijd</h3>
    <?php if (count($sessions) < 2): ?>
        <p class="fy-muted">Nog niet genoeg sessies voor een voortgangsgrafiek.</p>
    <?php else: ?>
        <canvas id="chartProgress" role="img" aria-label="Lijngrafiek van de meetwaarde over tijd"></canvas>
    <?php endif; ?>
</div>

<?php if ($pendingReports && canWriteClinical() && (int) $plan['therapist_id'] === (int) $user['id']): ?>
<div class="fy-panel" style="margin-bottom:1.5rem;border-left:3px solid var(--fy-amber);">
    <h3 style="margin-top:0;font-size:1rem;">Nog te verslaan</h3>
    <ul style="margin:0;padding-left:1.2rem;">
        <?php foreach ($pendingReports as $pr): ?>
            <li style="margin-bottom:.4rem;">
                <?= nl_datum($pr['appt_date']) ?> —
                <a href="sessieverslag.php?appointment_id=<?= (int) $pr['id'] ?>" style="color:var(--fy-mint-dark);font-weight:600;">Sessieverslag invullen</a>
            </li>
        <?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<div class="fy-panel" style="margin-bottom:1.5rem;">
    <h3 style="margin-top:0;font-size:1rem;">Sessiehistorie</h3>
    <?php if (!$sessions): ?>
        <p class="fy-muted">Nog geen sessieverslagen.</p>
    <?php else: ?>
        <?php foreach (array_reverse($sessions) as $s): ?>
            <div class="fy-soep-block" style="margin-bottom:1.25rem;">
                <p style="font-weight:600;margin-bottom:.4rem;"><?= nl_datum($s['appt_date']) ?> <span class="fy-muted" style="font-weight:400;">— <?= e($plan['measure_label']) ?>: <?= $s['measure_value'] !== null ? number_format((float) $s['measure_value'], 1, ',', '.') : '-' ?></span></p>
                <h5>Subjectief</h5><p><?= e($s['subjective'] ?: '-') ?></p>
                <h5>Objectief</h5><p><?= e($s['objective'] ?: '-') ?></p>
                <h5>Evaluatie</h5><p><?= e($s['evaluation'] ?: '-') ?></p>
                <h5>Plan</h5><p><?= e($s['plan'] ?: '-') ?></p>
            </div>
        <?php endforeach; ?>
    <?php endif; ?>
</div>

<div class="fy-panel">
    <h3 style="margin-top:0;font-size:1rem;">Toegewezen oefeningen bij dit plan</h3>
    <?php if (!$exercises): ?>
        <p class="fy-muted">Geen oefeningen toegewezen bij dit specifieke plan.</p>
    <?php else: ?>
        <div class="fy-grid-3">
            <?php foreach ($exercises as $ex): ?>
                <div class="fy-exercise-card">
                    <div class="fy-exercise-card__icon"><?= hz_icon($ex['icon_key']) ?></div>
                    <h4><?= e($ex['exercise_name']) ?></h4>
                    <p class="fy-exercise-card__meta"><?= (int) $ex['sets'] ?> x <?= (int) $ex['reps'] ?></p>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>
</div>

<?php
$jsonFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
$chartLabels = array_map(static fn ($s) => date('j/n', strtotime($s['appt_date'])), $sessions);
$chartData = array_map(static fn ($s) => $s['measure_value'] !== null ? round((float) $s['measure_value'], 1) : null, $sessions);
?>
<script>
(function () {
    if (typeof Chart === 'undefined') return;
    var ctx = document.getElementById('chartProgress');
    if (!ctx) return;
    new Chart(ctx, {
        type: 'line',
        data: {
            labels: <?= json_encode($chartLabels, $jsonFlags) ?>,
            datasets: [{
                label: <?= json_encode($plan['measure_label'], $jsonFlags) ?>,
                data: <?= json_encode($chartData, $jsonFlags) ?>,
                borderColor: '#0d9488',
                backgroundColor: 'rgba(13,148,136,.12)',
                fill: true,
                tension: .3,
                pointRadius: 4,
                pointBackgroundColor: '#0d9488',
            }]
        },
        options: { plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, suggestedMax: 10 } } }
    });
})();
</script>

<?php renderAdminEnd(); ?>
