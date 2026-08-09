<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/partials.php';
requireAuth();

$db = getDb();
$user = currentUser();
$isTherapist = $user['role'] === 'fysiotherapeut';
$message = '';
$msgType = 'success';
$preselectPatientId = (int) ($_GET['patient_id'] ?? 0);

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save') {
    verifyCSRF();
    if (!canWriteClinical()) {
        $message = 'Alleen een fysiotherapeut mag een behandelplan aanmaken.';
        $msgType = 'error';
    } else {
        $patientId = (int) ($_POST['patient_id'] ?? 0);
        $complaint = trim((string) ($_POST['complaint'] ?? ''));
        $goals = trim((string) ($_POST['goals'] ?? ''));
        $measureLabel = in_array($_POST['measure_label'] ?? '', ['Pijnscore (NPRS 0-10)', 'Mobiliteitsscore (0-10)'], true)
            ? $_POST['measure_label'] : 'Pijnscore (NPRS 0-10)';
        $startedAt = (string) ($_POST['started_at'] ?? date('Y-m-d'));
        $targetSessions = max(1, min(30, (int) ($_POST['target_sessions'] ?? 8)));

        if (!$patientId || $complaint === '' || !canAccessPatient($db, $patientId, $user)) {
            $message = 'Kies een patiënt en vul de klacht in.';
            $msgType = 'error';
        } else {
            $db->prepare(
                'INSERT INTO fysio_treatment_plans (patient_id, therapist_id, complaint, goals, measure_label, status, started_at, target_sessions) VALUES (?, ?, ?, ?, ?, "actief", ?, ?)'
            )->execute([$patientId, $user['id'], $complaint, $goals, $measureLabel, $startedAt, $targetSessions]);
            $message = 'Behandelplan aangemaakt.';
        }
    }
}

$patients = $db->query('SELECT id, name FROM fysio_patients ORDER BY name')->fetchAll();

if ($isTherapist) {
    $stmt = $db->prepare(
        'SELECT t.*, p.name AS patient_name FROM fysio_treatment_plans t JOIN fysio_patients p ON p.id = t.patient_id
         WHERE t.therapist_id = ? ORDER BY FIELD(t.status, "actief", "afgerond", "gestaakt"), t.started_at DESC'
    );
    $stmt->execute([$user['id']]);
    $plans = $stmt->fetchAll();
} else {
    $plans = $db->query(
        'SELECT t.*, p.name AS patient_name, u.name AS therapist_name FROM fysio_treatment_plans t
         JOIN fysio_patients p ON p.id = t.patient_id JOIN fysio_users u ON u.id = t.therapist_id
         ORDER BY FIELD(t.status, "actief", "afgerond", "gestaakt"), t.started_at DESC'
    )->fetchAll();
}

renderAdminStart('behandelplannen');
?>
<?php if ($message): ?>
    <div class="fy-flash fy-flash--<?= $msgType === 'error' ? 'error' : 'success' ?>"><?= e($message) ?></div>
<?php endif; ?>

<div class="fy-flex-between" style="margin-bottom:1.5rem;">
    <div>
        <h1 style="margin:0;font-size:1.4rem;">Behandelplannen</h1>
        <p class="fy-muted" style="margin:.2rem 0 0;"><?= count($plans) ?> plan<?= count($plans) === 1 ? '' : 'nen' ?></p>
    </div>
    <?php if (canWriteClinical()): ?>
    <button type="button" class="fy-btn fy-btn--primary" onclick="document.getElementById('newPlanForm').style.display='block';this.style.display='none';"><?= hz_icon('plus') ?> Nieuw behandelplan</button>
    <?php endif; ?>
</div>

<?php if (canWriteClinical()): ?>
<div class="fy-panel" id="newPlanForm" style="display:<?= $preselectPatientId ? 'block' : 'none' ?>;margin-bottom:1.5rem;">
    <h3 style="margin-top:0;">Nieuw behandelplan</h3>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save">
        <div class="fy-form-grid">
            <div class="fy-field fy-field--full">
                <label>Patiënt *</label>
                <select name="patient_id" required>
                    <option value="">Kies patiënt...</option>
                    <?php foreach ($patients as $p): ?>
                        <option value="<?= (int) $p['id'] ?>" <?= $preselectPatientId === (int) $p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="fy-field fy-field--full">
                <label>Klacht *</label>
                <input type="text" name="complaint" required placeholder="bijv. Chronische lage rugpijn, uitstralend naar linkerbeen">
            </div>
            <div class="fy-field fy-field--full">
                <label>Doelen</label>
                <input type="text" name="goals" placeholder="bijv. Pijnvrij traplopen, weer kunnen hardlopen">
            </div>
            <div class="fy-field">
                <label>Meetwaarde</label>
                <select name="measure_label">
                    <option value="Pijnscore (NPRS 0-10)">Pijnscore (NPRS 0-10)</option>
                    <option value="Mobiliteitsscore (0-10)">Mobiliteitsscore (0-10)</option>
                </select>
            </div>
            <div class="fy-field">
                <label>Streefaantal sessies</label>
                <input type="number" name="target_sessions" min="1" max="30" value="8">
            </div>
            <div class="fy-field">
                <label>Startdatum</label>
                <input type="date" name="started_at" value="<?= date('Y-m-d') ?>">
            </div>
        </div>
        <div style="display:flex;gap:.6rem;">
            <button type="submit" class="fy-btn fy-btn--primary">Plan opslaan</button>
            <button type="button" class="fy-btn fy-btn--ghost" onclick="document.getElementById('newPlanForm').style.display='none';">Annuleren</button>
        </div>
    </form>
</div>
<?php endif; ?>

<div class="fy-panel">
    <div style="overflow-x:auto;">
        <table class="fy-table">
            <thead>
                <tr>
                    <th>Patiënt</th>
                    <th>Klacht</th>
                    <?php if (!$isTherapist): ?><th>Behandelaar</th><?php endif; ?>
                    <th>Gestart</th>
                    <th>Status</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($plans as $pl): ?>
                <tr>
                    <td><a href="patient.php?id=<?= (int) $pl['patient_id'] ?>" style="color:var(--fy-mint-dark);text-decoration:none;font-weight:600;"><?= e($pl['patient_name']) ?></a></td>
                    <td class="fy-muted"><?= e($pl['complaint']) ?></td>
                    <?php if (!$isTherapist): ?><td class="fy-muted"><?= e($pl['therapist_name']) ?></td><?php endif; ?>
                    <td class="fy-muted"><?= nl_datum($pl['started_at']) ?></td>
                    <td><?= treatmentPlanStatusBadge($pl['status']) ?></td>
                    <td><a href="behandelplan.php?id=<?= (int) $pl['id'] ?>" class="fy-btn fy-btn--ghost fy-btn--sm">Bekijken</a></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$plans): ?>
                <tr><td colspan="<?= $isTherapist ? 5 : 6 ?>" class="fy-muted" style="text-align:center;">Nog geen behandelplannen.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php renderAdminEnd(); ?>
