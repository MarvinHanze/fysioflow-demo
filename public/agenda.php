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

$therapists = $db->query("SELECT id, name FROM fysio_users WHERE role = 'fysiotherapeut' AND active = 1 ORDER BY name")->fetchAll();
$patients = $db->query('SELECT id, name FROM fysio_patients ORDER BY name')->fetchAll();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCSRF();
    $action = $_POST['action'] ?? '';

    // Een fysiotherapeut kan een afspraak alleen aan zichzelf toewijzen — nooit het door de
    // client meegestuurde therapist_id vertrouwen voor die rol.
    $therapistId = $isTherapist ? (int) $user['id'] : (int) ($_POST['therapist_id'] ?? 0);

    if ($action === 'create_appointment') {
        $patientId = (int) ($_POST['patient_id'] ?? 0);
        $date = (string) ($_POST['appt_date'] ?? '');
        $time = (string) ($_POST['start_time'] ?? '');
        $type = in_array($_POST['type'] ?? '', ['intake', 'vervolgsessie', 'evaluatie'], true) ? $_POST['type'] : 'vervolgsessie';
        $notes = trim((string) ($_POST['notes'] ?? ''));

        if (!$patientId || !$therapistId || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || !preg_match('/^\d{2}:\d{2}$/', $time)) {
            $message = 'Vul alle verplichte velden in.';
            $msgType = 'error';
        } else {
            $endTime = fy_add_minutes($time, 30);
            $check = $db->prepare("SELECT COUNT(*) FROM fysio_appointments WHERE therapist_id = ? AND appt_date = ? AND start_time = ? AND status != 'geannuleerd'");
            $check->execute([$therapistId, $date, $time]);
            if ((int) $check->fetchColumn() > 0) {
                $message = 'De behandelaar heeft op dit tijdstip al een afspraak staan.';
                $msgType = 'error';
            } else {
                $db->prepare(
                    'INSERT INTO fysio_appointments (patient_id, therapist_id, appt_date, start_time, end_time, type, status, notes) VALUES (?, ?, ?, ?, ?, ?, "bevestigd", ?)'
                )->execute([$patientId, $therapistId, $date, $time, $endTime, $type, $notes]);
                $message = 'Afspraak ingepland.';
            }
        }
    } elseif ($action === 'create_series') {
        $patientId = (int) ($_POST['patient_id'] ?? 0);
        $startDate = (string) ($_POST['start_date'] ?? '');
        $time = (string) ($_POST['time'] ?? '');
        $totalSessions = max(1, min(20, (int) ($_POST['total_sessions'] ?? 1)));
        $intervalWeeks = max(1, min(4, (int) ($_POST['interval_weeks'] ?? 1)));
        $notes = trim((string) ($_POST['series_notes'] ?? ''));

        if (!$patientId || !$therapistId || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $startDate) || !preg_match('/^\d{2}:\d{2}$/', $time)) {
            $message = 'Vul alle verplichte velden in.';
            $msgType = 'error';
        } else {
            $db->prepare(
                'INSERT INTO fysio_appointment_series (patient_id, therapist_id, start_date, time, total_sessions, interval_weeks, notes) VALUES (?, ?, ?, ?, ?, ?, ?)'
            )->execute([$patientId, $therapistId, $startDate, $time, $totalSessions, $intervalWeeks, $notes]);
            $seriesId = (int) $db->lastInsertId();

            $created = 0;
            $skipped = 0;
            $endTime = fy_add_minutes($time, 30);
            $apptIns = $db->prepare(
                'INSERT INTO fysio_appointments (patient_id, therapist_id, series_id, appt_date, start_time, end_time, type, status, notes) VALUES (?, ?, ?, ?, ?, ?, "vervolgsessie", "bevestigd", ?)'
            );
            $checkStmt = $db->prepare("SELECT COUNT(*) FROM fysio_appointments WHERE therapist_id = ? AND appt_date = ? AND start_time = ? AND status != 'geannuleerd'");
            for ($s = 0; $s < $totalSessions; $s++) {
                $apptDate = date('Y-m-d', strtotime($startDate . " + " . ($s * 7 * $intervalWeeks) . " days"));
                $checkStmt->execute([$therapistId, $apptDate, $time]);
                if ((int) $checkStmt->fetchColumn() > 0) {
                    $skipped++;
                    continue;
                }
                $apptIns->execute([$patientId, $therapistId, $seriesId, $apptDate, $time, $endTime, $notes]);
                $created++;
            }
            $message = "Serie aangemaakt: {$created} afspraken ingepland" . ($skipped > 0 ? ", {$skipped} overgeslagen wegens tijdconflict." : '.');
        }
    } elseif ($action === 'update_status') {
        $apptId = (int) ($_POST['appointment_id'] ?? 0);
        $newStatus = $_POST['status'] ?? '';
        if (!in_array($newStatus, ['bevestigd', 'afgerond', 'geannuleerd', 'no_show'], true)) {
            $message = 'Ongeldige status.';
            $msgType = 'error';
        } else {
            $sql = 'UPDATE fysio_appointments SET status = ? WHERE id = ?';
            $params = [$newStatus, $apptId];
            if ($isTherapist) {
                $sql .= ' AND therapist_id = ?';
                $params[] = $user['id'];
            }
            $db->prepare($sql)->execute($params);
            $message = 'Status bijgewerkt.';
        }
    }
}

$selectedDate = (string) ($_GET['date'] ?? date('Y-m-d'));
if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $selectedDate)) {
    $selectedDate = date('Y-m-d');
}
$filterTherapist = $isTherapist ? $user['id'] : (int) ($_GET['therapist_id'] ?? 0);

$sql = "SELECT a.*, p.name AS patient_name, u.name AS therapist_name
        FROM fysio_appointments a
        JOIN fysio_patients p ON p.id = a.patient_id
        JOIN fysio_users u ON u.id = a.therapist_id
        WHERE a.appt_date = ?";
$params = [$selectedDate];
if ($filterTherapist > 0) {
    $sql .= ' AND a.therapist_id = ?';
    $params[] = $filterTherapist;
}
$sql .= ' ORDER BY a.start_time';
$stmt = $db->prepare($sql);
$stmt->execute($params);
$dayAppts = $stmt->fetchAll();

$prevDate = date('Y-m-d', strtotime($selectedDate . ' -1 day'));
$nextDate = date('Y-m-d', strtotime($selectedDate . ' +1 day'));
$dagenLang = ['maandag', 'dinsdag', 'woensdag', 'donderdag', 'vrijdag', 'zaterdag', 'zondag'];
$dayLabel = ucfirst($dagenLang[(int) date('N', strtotime($selectedDate)) - 1]) . ' ' . date('j-n-Y', strtotime($selectedDate));

renderAdminStart('agenda');
?>
<?php if ($message): ?>
    <div class="fy-flash fy-flash--<?= $msgType === 'error' ? 'error' : 'success' ?>"><?= e($message) ?></div>
<?php endif; ?>

<div class="fy-flex-between" style="margin-bottom:1.5rem;">
    <div>
        <h1 style="margin:0;font-size:1.4rem;">Agenda</h1>
        <p class="fy-muted" style="margin:.2rem 0 0;"><?= e($dayLabel) ?></p>
    </div>
    <button type="button" class="fy-btn fy-btn--primary" onclick="document.getElementById('newApptForms').style.display='block';this.style.display='none';"><?= hz_icon('plus') ?> Afspraak inplannen</button>
</div>

<div class="fy-flex-between" style="margin-bottom:1.5rem;">
    <div style="display:flex;gap:.5rem;align-items:center;">
        <a href="agenda.php?date=<?= $prevDate ?><?= $filterTherapist ? '&therapist_id=' . $filterTherapist : '' ?>" class="fy-btn fy-btn--ghost fy-btn--sm"><?= hz_icon('arrow-left') ?> Vorige dag</a>
        <a href="agenda.php" class="fy-btn fy-btn--ghost fy-btn--sm">Vandaag</a>
        <a href="agenda.php?date=<?= $nextDate ?><?= $filterTherapist ? '&therapist_id=' . $filterTherapist : '' ?>" class="fy-btn fy-btn--ghost fy-btn--sm">Volgende dag <?= hz_icon('arrow-right') ?></a>
    </div>
    <?php if (!$isTherapist): ?>
    <form method="get" style="display:flex;gap:.5rem;align-items:center;">
        <input type="hidden" name="date" value="<?= e($selectedDate) ?>">
        <select name="therapist_id" onchange="this.form.submit()" style="padding:.5rem .8rem;border:2px solid var(--fy-border);border-radius:var(--fy-radius-sm);">
            <option value="0">Alle behandelaars</option>
            <?php foreach ($therapists as $t): ?>
                <option value="<?= (int) $t['id'] ?>" <?= $filterTherapist === (int) $t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option>
            <?php endforeach; ?>
        </select>
    </form>
    <?php endif; ?>
</div>

<div class="fy-panel" id="newApptForms" style="display:none;margin-bottom:1.5rem;">
    <div style="display:flex;gap:2rem;flex-wrap:wrap;">
        <form method="post" style="flex:1;min-width:280px;">
            <h3 style="margin-top:0;font-size:1rem;">Losse afspraak</h3>
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_appointment">
            <div class="fy-field">
                <label>Patiënt *</label>
                <select name="patient_id" required>
                    <option value="">Kies patiënt...</option>
                    <?php foreach ($patients as $p): ?><option value="<?= (int) $p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <?php if (!$isTherapist): ?>
            <div class="fy-field">
                <label>Behandelaar *</label>
                <select name="therapist_id" required>
                    <option value="">Kies behandelaar...</option>
                    <?php foreach ($therapists as $t): ?><option value="<?= (int) $t['id'] ?>"><?= e($t['name']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="fy-form-grid">
                <div class="fy-field"><label>Datum *</label><input type="date" name="appt_date" value="<?= e($selectedDate) ?>" required></div>
                <div class="fy-field"><label>Tijd *</label><input type="time" name="start_time" required></div>
            </div>
            <div class="fy-field">
                <label>Type</label>
                <select name="type">
                    <option value="intake">Intake</option>
                    <option value="vervolgsessie" selected>Vervolgsessie</option>
                    <option value="evaluatie">Evaluatie</option>
                </select>
            </div>
            <div class="fy-field"><label>Notitie</label><textarea name="notes" rows="2"></textarea></div>
            <button type="submit" class="fy-btn fy-btn--primary">Afspraak inplannen</button>
        </form>

        <form method="post" style="flex:1;min-width:280px;border-left:1px solid var(--fy-border);padding-left:2rem;">
            <h3 style="margin-top:0;font-size:1rem;">Hele serie inplannen</h3>
            <?= csrfField() ?>
            <input type="hidden" name="action" value="create_series">
            <div class="fy-field">
                <label>Patiënt *</label>
                <select name="patient_id" required>
                    <option value="">Kies patiënt...</option>
                    <?php foreach ($patients as $p): ?><option value="<?= (int) $p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <?php if (!$isTherapist): ?>
            <div class="fy-field">
                <label>Behandelaar *</label>
                <select name="therapist_id" required>
                    <option value="">Kies behandelaar...</option>
                    <?php foreach ($therapists as $t): ?><option value="<?= (int) $t['id'] ?>"><?= e($t['name']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="fy-form-grid">
                <div class="fy-field"><label>Startdatum *</label><input type="date" name="start_date" value="<?= e($selectedDate) ?>" required></div>
                <div class="fy-field"><label>Tijd *</label><input type="time" name="time" required></div>
                <div class="fy-field"><label>Aantal sessies *</label><input type="number" name="total_sessions" min="1" max="20" value="6" required></div>
                <div class="fy-field"><label>Interval (weken)</label><input type="number" name="interval_weeks" min="1" max="4" value="1"></div>
            </div>
            <div class="fy-field"><label>Notitie</label><input type="text" name="series_notes" placeholder="bijv. wekelijkse controle"></div>
            <button type="submit" class="fy-btn fy-btn--sky">Serie inplannen</button>
        </form>
    </div>
</div>

<div class="fy-panel">
    <?php if (!$dayAppts): ?>
        <p class="fy-muted" style="text-align:center;padding:2rem 0;">Geen afspraken op deze dag.</p>
    <?php else: ?>
    <div style="overflow-x:auto;">
        <table class="fy-table">
            <thead>
                <tr>
                    <th>Tijd</th>
                    <th>Patiënt</th>
                    <?php if (!$isTherapist): ?><th>Behandelaar</th><?php endif; ?>
                    <th>Type</th>
                    <th>Status</th>
                    <th>Actie</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($dayAppts as $a): ?>
                <tr>
                    <td><?= e($a['start_time']) ?> - <?= e($a['end_time']) ?></td>
                    <td><a href="patient.php?id=<?= (int) $a['patient_id'] ?>" style="color:var(--fy-mint-dark);text-decoration:none;font-weight:600;"><?= e($a['patient_name']) ?></a></td>
                    <?php if (!$isTherapist): ?><td class="fy-muted"><?= e($a['therapist_name']) ?></td><?php endif; ?>
                    <td class="fy-muted"><?= e(ucfirst($a['type'])) ?></td>
                    <td><?= appointmentStatusBadge($a['status']) ?></td>
                    <td>
                        <?php if ($a['status'] === 'bevestigd'): ?>
                        <form method="post" style="display:inline-flex;gap:.3rem;">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="update_status">
                            <input type="hidden" name="appointment_id" value="<?= (int) $a['id'] ?>">
                            <button type="submit" name="status" value="afgerond" class="fy-btn fy-btn--ghost fy-btn--sm">Afronden</button>
                            <button type="submit" name="status" value="no_show" class="fy-btn fy-btn--ghost fy-btn--sm">No-show</button>
                            <button type="submit" name="status" value="geannuleerd" class="fy-btn fy-btn--ghost fy-btn--sm" data-hz-confirm="Deze afspraak annuleren?">Annuleren</button>
                        </form>
                        <?php elseif ($a['status'] === 'afgerond' && canWriteClinical()): ?>
                            <a href="sessieverslag.php?appointment_id=<?= (int) $a['id'] ?>" class="fy-btn fy-btn--sky fy-btn--sm">Sessieverslag</a>
                        <?php else: ?>
                            <span class="fy-muted" style="font-size:.8rem;">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?php endif; ?>
</div>

<?php renderAdminEnd(); ?>
