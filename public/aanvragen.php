<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/partials.php';
requireRole(['praktijkmanager', 'beheerder']);

$db = getDb();
$message = '';
$msgType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCSRF();
    $action = $_POST['action'] ?? '';
    $requestId = (int) ($_POST['request_id'] ?? 0);

    $stmt = $db->prepare('SELECT * FROM fysio_appointment_requests WHERE id = ?');
    $stmt->execute([$requestId]);
    $reqRow = $stmt->fetch();

    if (!$reqRow) {
        $message = 'Aanvraag niet gevonden.';
        $msgType = 'error';
    } elseif ($action === 'reject') {
        $notes = trim((string) ($_POST['staff_notes'] ?? ''));
        $db->prepare("UPDATE fysio_appointment_requests SET status = 'afgewezen', staff_notes = ? WHERE id = ?")->execute([$notes, $requestId]);
        $message = 'Aanvraag afgewezen.';
    } elseif ($action === 'schedule') {
        $therapistId = (int) ($_POST['therapist_id'] ?? 0);
        $date = (string) ($_POST['appt_date'] ?? '');
        $time = (string) ($_POST['start_time'] ?? '');

        if (!$therapistId || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) {
            $message = 'Kies een behandelaar, datum en tijd.';
            $msgType = 'error';
        } else {
            $check = $db->prepare("SELECT COUNT(*) FROM fysio_appointments WHERE therapist_id = ? AND appt_date = ? AND start_time = ? AND status != 'geannuleerd'");
            $check->execute([$therapistId, $date, $time]);
            if ((int) $check->fetchColumn() > 0) {
                $message = 'De behandelaar heeft op dit tijdstip al een afspraak staan.';
                $msgType = 'error';
            } else {
                // Bestaande patiënt op e-mailadres hergebruiken, anders een nieuwe aanmaken.
                $pStmt = $db->prepare('SELECT id FROM fysio_patients WHERE email = ? LIMIT 1');
                $pStmt->execute([$reqRow['email']]);
                $patientId = $pStmt->fetchColumn();
                if (!$patientId) {
                    $db->prepare(
                        'INSERT INTO fysio_patients (name, email, phone, referral_source, referral_reason, primary_therapist_id) VALUES (?, ?, ?, ?, ?, ?)'
                    )->execute([$reqRow['name'], $reqRow['email'], $reqRow['phone'], 'Publieke aanvraagpagina', $reqRow['complaint'], $therapistId]);
                    $patientId = (int) $db->lastInsertId();
                }

                $endTime = fy_add_minutes($time, 30);
                $db->prepare(
                    'INSERT INTO fysio_appointments (patient_id, therapist_id, appt_date, start_time, end_time, type, status, notes) VALUES (?, ?, ?, ?, ?, "intake", "bevestigd", ?)'
                )->execute([$patientId, $therapistId, $date, $time, $endTime, 'Ingepland vanuit publieke aanvraag: ' . $reqRow['complaint']]);
                $appointmentId = (int) $db->lastInsertId();

                $db->prepare(
                    "UPDATE fysio_appointment_requests SET status = 'ingepland', linked_patient_id = ?, linked_appointment_id = ?, staff_notes = ? WHERE id = ?"
                )->execute([$patientId, $appointmentId, 'Ingepland op ' . $date . ' om ' . $time . '.', $requestId]);
                $message = 'Aanvraag ingepland en afspraak aangemaakt.';
            }
        }
    }
}

$therapists = $db->query("SELECT id, name FROM fysio_users WHERE role = 'fysiotherapeut' AND active = 1 ORDER BY name")->fetchAll();
$statusFilter = in_array($_GET['status'] ?? '', ['nieuw', 'ingepland', 'afgewezen'], true) ? $_GET['status'] : 'nieuw';
$stmt = $db->prepare('SELECT * FROM fysio_appointment_requests WHERE status = ? ORDER BY created_at DESC');
$stmt->execute([$statusFilter]);
$requests = $stmt->fetchAll();

$counts = $db->query('SELECT status, COUNT(*) AS n FROM fysio_appointment_requests GROUP BY status')->fetchAll();
$countByStatus = ['nieuw' => 0, 'ingepland' => 0, 'afgewezen' => 0];
foreach ($counts as $c) {
    $countByStatus[$c['status']] = (int) $c['n'];
}
$scheduleId = (int) ($_GET['schedule'] ?? 0);

renderAdminStart('aanvragen');
?>
<?php if ($message): ?>
    <div class="fy-flash fy-flash--<?= $msgType === 'error' ? 'error' : 'success' ?>"><?= e($message) ?></div>
<?php endif; ?>

<div style="margin-bottom:1.5rem;">
    <h1 style="margin:0;font-size:1.4rem;">Publieke aanvragen</h1>
    <p class="fy-muted" style="margin:.2rem 0 0;">Zelfbedieningsaanvragen van <a href="aanvraag.php" target="_blank" style="color:var(--fy-mint-dark);">de publieke aanvraagpagina</a>.</p>
</div>

<div style="display:flex;gap:.4rem;margin-bottom:1.5rem;">
    <a href="aanvragen.php?status=nieuw" class="fy-btn <?= $statusFilter === 'nieuw' ? 'fy-btn--primary' : 'fy-btn--ghost' ?> fy-btn--sm">Nieuw (<?= $countByStatus['nieuw'] ?>)</a>
    <a href="aanvragen.php?status=ingepland" class="fy-btn <?= $statusFilter === 'ingepland' ? 'fy-btn--primary' : 'fy-btn--ghost' ?> fy-btn--sm">Ingepland (<?= $countByStatus['ingepland'] ?>)</a>
    <a href="aanvragen.php?status=afgewezen" class="fy-btn <?= $statusFilter === 'afgewezen' ? 'fy-btn--primary' : 'fy-btn--ghost' ?> fy-btn--sm">Afgewezen (<?= $countByStatus['afgewezen'] ?>)</a>
</div>

<?php foreach ($requests as $r): ?>
    <div class="fy-panel" style="margin-bottom:1.25rem;">
        <div class="fy-flex-between" style="margin-bottom:.5rem;">
            <div>
                <h3 style="margin:0;font-size:1.05rem;"><?= e($r['name']) ?> <?= requestStatusBadge($r['status']) ?></h3>
                <p class="fy-muted" style="margin:.2rem 0 0;font-size:.85rem;"><?= e($r['email']) ?><?= $r['phone'] ? ' &middot; ' . e($r['phone']) : '' ?> &middot; aangevraagd <?= nl_datum($r['created_at']) ?></p>
            </div>
        </div>
        <p style="margin:.5rem 0;"><strong>Klacht:</strong> <?= e($r['complaint']) ?></p>
        <?php if ($r['preferred_period']): ?><p style="margin:.5rem 0;"><strong>Voorkeur:</strong> <?= e($r['preferred_period']) ?></p><?php endif; ?>
        <?php if ($r['staff_notes']): ?><p class="fy-muted" style="margin:.5rem 0;font-size:.85rem;"><?= e($r['staff_notes']) ?></p><?php endif; ?>

        <?php if ($r['status'] === 'nieuw'): ?>
            <div style="display:flex;gap:.5rem;margin-top:.75rem;">
                <a href="aanvragen.php?status=nieuw&schedule=<?= (int) $r['id'] ?>#schedule<?= (int) $r['id'] ?>" class="fy-btn fy-btn--primary fy-btn--sm">Inplannen</a>
                <form method="post" style="display:inline;">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="reject">
                    <input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
                    <button type="submit" class="fy-btn fy-btn--ghost fy-btn--sm" data-hz-confirm="Deze aanvraag afwijzen?">Afwijzen</button>
                </form>
            </div>
            <?php if ($scheduleId === (int) $r['id']): ?>
            <form method="post" id="schedule<?= (int) $r['id'] ?>" class="fy-form-grid" style="margin-top:1rem;padding-top:1rem;border-top:1px solid var(--fy-border);align-items:end;">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="schedule">
                <input type="hidden" name="request_id" value="<?= (int) $r['id'] ?>">
                <div class="fy-field">
                    <label>Behandelaar *</label>
                    <select name="therapist_id" required>
                        <option value="">Kies...</option>
                        <?php foreach ($therapists as $t): ?><option value="<?= (int) $t['id'] ?>"><?= e($t['name']) ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div class="fy-field"><label>Datum *</label><input type="date" name="appt_date" min="<?= date('Y-m-d') ?>" required></div>
                <div class="fy-field"><label>Tijd *</label><input type="time" name="start_time" required></div>
                <div class="fy-field"><button type="submit" class="fy-btn fy-btn--sky">Intake inplannen</button></div>
            </form>
            <?php endif; ?>
        <?php endif; ?>
    </div>
<?php endforeach; ?>
<?php if (!$requests): ?>
    <div class="fy-panel"><p class="fy-muted" style="text-align:center;">Geen aanvragen met deze status.</p></div>
<?php endif; ?>

<?php renderAdminEnd(); ?>
