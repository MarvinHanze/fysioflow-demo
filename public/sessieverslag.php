<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/partials.php';
requireRole(['fysiotherapeut']);

$db = getDb();
$user = currentUser();
$appointmentId = (int) ($_GET['appointment_id'] ?? $_POST['appointment_id'] ?? 0);

$stmt = $db->prepare(
    'SELECT a.*, p.name AS patient_name, t.measure_label FROM fysio_appointments a
     JOIN fysio_patients p ON p.id = a.patient_id
     LEFT JOIN fysio_treatment_plans t ON t.id = a.treatment_plan_id
     WHERE a.id = ?'
);
$stmt->execute([$appointmentId]);
$appt = $stmt->fetch();

if (!$appt || (int) $appt['therapist_id'] !== (int) $user['id']) {
    http_response_code(404);
    renderAdminStart('behandelplannen');
    echo '<div class="fy-panel"><p>Afspraak niet gevonden of geen toegang.</p></div>';
    renderAdminEnd();
    exit;
}
if (!$appt['treatment_plan_id']) {
    renderAdminStart('behandelplannen');
    echo '<div class="fy-panel"><p>Deze afspraak hoort niet bij een behandelplan — er is geen sessieverslag nodig.</p></div>';
    renderAdminEnd();
    exit;
}

$message = '';
$msgType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save') {
    verifyCSRF();
    $subjective = trim((string) ($_POST['subjective'] ?? ''));
    $objective = trim((string) ($_POST['objective'] ?? ''));
    $evaluation = trim((string) ($_POST['evaluation'] ?? ''));
    $planText = trim((string) ($_POST['plan_text'] ?? ''));
    $measureValue = $_POST['measure_value'] !== '' ? (float) $_POST['measure_value'] : null;

    $existing = $db->prepare('SELECT id FROM fysio_sessions WHERE appointment_id = ?');
    $existing->execute([$appointmentId]);
    $existingId = $existing->fetchColumn();

    if ($existingId) {
        $db->prepare('UPDATE fysio_sessions SET subjective = ?, objective = ?, evaluation = ?, plan = ?, measure_value = ? WHERE id = ?')
            ->execute([$subjective, $objective, $evaluation, $planText, $measureValue, $existingId]);
    } else {
        $db->prepare(
            'INSERT INTO fysio_sessions (appointment_id, treatment_plan_id, subjective, objective, evaluation, plan, measure_value, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$appointmentId, $appt['treatment_plan_id'], $subjective, $objective, $evaluation, $planText, $measureValue, $user['id']]);
    }
    header('Location: ' . BASE . '/behandelplan.php?id=' . (int) $appt['treatment_plan_id']);
    exit;
}

$stmt = $db->prepare('SELECT * FROM fysio_sessions WHERE appointment_id = ?');
$stmt->execute([$appointmentId]);
$session = $stmt->fetch() ?: [];

renderAdminStart('behandelplannen');
?>
<div style="margin-bottom:1.25rem;">
    <a href="behandelplan.php?id=<?= (int) $appt['treatment_plan_id'] ?>" class="fy-muted" style="text-decoration:none;font-size:.85rem;"><?= hz_icon('arrow-left') ?> Terug naar behandelplan</a>
</div>

<h1 style="margin:0 0 .3rem;font-size:1.4rem;">Sessieverslag — <?= e($appt['patient_name']) ?></h1>
<p class="fy-muted" style="margin:0 0 1.5rem;"><?= nl_datum($appt['appt_date']) ?>, <?= e($appt['start_time']) ?></p>

<div class="fy-panel">
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save">
        <input type="hidden" name="appointment_id" value="<?= (int) $appointmentId ?>">
        <div class="fy-field">
            <label>Subjectief <span class="fy-muted">(wat geeft de patiënt zelf aan?)</span></label>
            <textarea name="subjective" rows="2"><?= e($session['subjective'] ?? '') ?></textarea>
        </div>
        <div class="fy-field">
            <label>Objectief <span class="fy-muted">(wat observeer/meet je?)</span></label>
            <textarea name="objective" rows="2"><?= e($session['objective'] ?? '') ?></textarea>
        </div>
        <div class="fy-field">
            <label>Evaluatie <span class="fy-muted">(hoe verloopt de behandeling?)</span></label>
            <textarea name="evaluation" rows="2"><?= e($session['evaluation'] ?? '') ?></textarea>
        </div>
        <div class="fy-field">
            <label>Plan <span class="fy-muted">(vervolgstappen)</span></label>
            <textarea name="plan_text" rows="2"><?= e($session['plan'] ?? '') ?></textarea>
        </div>
        <div class="fy-field" style="max-width:260px;">
            <label><?= e($appt['measure_label'] ?: 'Meetwaarde (0-10)') ?></label>
            <input type="number" name="measure_value" min="0" max="10" step="0.5" value="<?= e((string) ($session['measure_value'] ?? '')) ?>">
        </div>
        <button type="submit" class="fy-btn fy-btn--primary">Sessieverslag opslaan</button>
    </form>
</div>

<?php renderAdminEnd(); ?>
