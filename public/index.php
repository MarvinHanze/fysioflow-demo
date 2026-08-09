<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/partials.php';
requireAuth();

$db = getDb();
$user = currentUser();
$isTherapist = $user['role'] === 'fysiotherapeut';
$scopeSql = $isTherapist ? ' AND a.therapist_id = :uid' : '';
$scopeParams = $isTherapist ? ['uid' => $user['id']] : [];

// ── Stat-cards ───────────────────────────────────────────────────────────
if ($isTherapist) {
    $stmt = $db->prepare('SELECT COUNT(*) FROM fysio_patients WHERE primary_therapist_id = ?');
    $stmt->execute([$user['id']]);
    $patientCount = (int) $stmt->fetchColumn();
} else {
    $patientCount = (int) $db->query('SELECT COUNT(*) FROM fysio_patients')->fetchColumn();
}

$stmt = $db->prepare("SELECT COUNT(*) FROM fysio_appointments a WHERE a.appt_date = CURDATE() AND a.status IN ('bevestigd','afgerond')" . $scopeSql);
$stmt->execute($scopeParams);
$apptsToday = (int) $stmt->fetchColumn();

$stmt = $db->prepare("SELECT COUNT(*) FROM fysio_treatment_plans t WHERE t.status = 'actief'" . ($isTherapist ? ' AND t.therapist_id = :uid' : ''));
$stmt->execute($scopeParams);
$activePlans = (int) $stmt->fetchColumn();

$stmt = $db->prepare(
    "SELECT
        SUM(CASE WHEN a.status = 'no_show' THEN 1 ELSE 0 END) AS no_shows,
        COUNT(*) AS total
     FROM fysio_appointments a
     WHERE a.appt_date BETWEEN CURDATE() - INTERVAL 30 DAY AND CURDATE() AND a.status IN ('afgerond','no_show','geannuleerd')" . $scopeSql
);
$stmt->execute($scopeParams);
$noShowRow = $stmt->fetch();
$noShowPct = $noShowRow && (int) $noShowRow['total'] > 0
    ? round(((int) $noShowRow['no_shows'] / (int) $noShowRow['total']) * 100, 1)
    : 0.0;

$monthlyRevenue = 0.0;
if (canManagePractice()) {
    $monthlyRevenue = (float) $db->query(
        "SELECT COALESCE(SUM(amount), 0) FROM fysio_invoices WHERE created_at >= DATE_FORMAT(CURDATE(), '%Y-%m-01')"
    )->fetchColumn();
}

// ── Grafiek 1: afspraken komende 7 dagen ────────────────────────────────
$stmt = $db->prepare(
    "SELECT a.appt_date, COUNT(*) AS n
     FROM fysio_appointments a
     WHERE a.appt_date BETWEEN CURDATE() AND CURDATE() + INTERVAL 6 DAY AND a.status != 'geannuleerd'" . $scopeSql . "
     GROUP BY a.appt_date"
);
$stmt->execute($scopeParams);
$byDate = [];
foreach ($stmt->fetchAll() as $row) {
    $byDate[$row['appt_date']] = (int) $row['n'];
}
$weekLabels = [];
$weekData = [];
$dagen = ['ma', 'di', 'wo', 'do', 'vr', 'za', 'zo'];
for ($i = 0; $i < 7; $i++) {
    $d = date('Y-m-d', strtotime("+$i days"));
    $weekLabels[] = $dagen[(int) date('N', strtotime($d)) - 1] . ' ' . date('j/n', strtotime($d));
    $weekData[] = $byDate[$d] ?? 0;
}

// ── Grafiek 2: statusverdeling laatste 30 dagen ─────────────────────────
$stmt = $db->prepare(
    "SELECT a.status, COUNT(*) AS n
     FROM fysio_appointments a
     WHERE a.appt_date BETWEEN CURDATE() - INTERVAL 30 DAY AND CURDATE()" . $scopeSql . "
     GROUP BY a.status"
);
$stmt->execute($scopeParams);
$statusCounts = ['bevestigd' => 0, 'afgerond' => 0, 'geannuleerd' => 0, 'no_show' => 0];
foreach ($stmt->fetchAll() as $row) {
    $statusCounts[$row['status']] = (int) $row['n'];
}

// ── Afspraken vandaag (tabel) ────────────────────────────────────────────
$stmt = $db->prepare(
    "SELECT a.*, p.name AS patient_name, u.name AS therapist_name
     FROM fysio_appointments a
     JOIN fysio_patients p ON p.id = a.patient_id
     JOIN fysio_users u ON u.id = a.therapist_id
     WHERE a.appt_date = CURDATE()" . $scopeSql . "
     ORDER BY a.start_time"
);
$stmt->execute($scopeParams);
$todayAppts = $stmt->fetchAll();

renderAdminStart('dashboard');

$hourNow = (int) date('G');
$greeting = $hourNow < 12 ? 'Goedemorgen' : ($hourNow < 18 ? 'Goedemiddag' : 'Goedenavond');
$dagenLang = ['maandag', 'dinsdag', 'woensdag', 'donderdag', 'vrijdag', 'zaterdag', 'zondag'];
?>

<div class="fy-welcome-banner">
    <div class="fy-flex-between fy-welcome-banner__content">
        <div>
            <h1><?= e($greeting) ?>, <?= e(explode(' ', $user['name'])[0]) ?></h1>
            <p><?= e(ucfirst($dagenLang[(int) date('N') - 1])) ?> <?= date('j-n-Y') ?> &middot; <?= $patientCount ?> patiënt<?= $patientCount === 1 ? '' : 'en' ?> <?= $isTherapist ? 'onder jouw behandeling' : 'in de praktijk' ?></p>
        </div>
        <?php if (canManagePractice()): ?>
        <div class="fy-welcome-banner__stat">
            <p>Omzet deze maand</p>
            <p><?= nl_euro($monthlyRevenue) ?></p>
        </div>
        <?php endif; ?>
    </div>
</div>

<div class="fy-grid-4" style="margin-bottom:2rem;">
    <div class="fy-stat-card">
        <div class="fy-stat-icon fy-stat-icon--mint"><?= hz_icon('users') ?></div>
        <p class="fy-stat-label"><?= $isTherapist ? 'Eigen patiënten' : 'Totaal patiënten' ?></p>
        <p class="fy-stat-value"><?= $patientCount ?></p>
    </div>
    <div class="fy-stat-card">
        <div class="fy-stat-icon fy-stat-icon--sky"><?= hz_icon('calendar') ?></div>
        <p class="fy-stat-label">Afspraken vandaag</p>
        <p class="fy-stat-value"><?= $apptsToday ?></p>
    </div>
    <div class="fy-stat-card">
        <div class="fy-stat-icon fy-stat-icon--mint"><?= hz_icon('clipboard-list') ?></div>
        <p class="fy-stat-label">Actieve behandelplannen</p>
        <p class="fy-stat-value"><?= $activePlans ?></p>
    </div>
    <div class="fy-stat-card">
        <div class="fy-stat-icon fy-stat-icon--amber"><?= hz_icon('alert-triangle') ?></div>
        <p class="fy-stat-label">No-show (laatste 30 dagen)</p>
        <p class="fy-stat-value"><?= number_format($noShowPct, 1, ',', '.') ?>%</p>
    </div>
</div>

<div class="fy-grid-3" style="grid-template-columns: 1.4fr 1fr; margin-bottom: 2rem;">
    <div class="fy-panel fy-chart-card">
        <h3 style="margin-top:0;font-size:1.05rem;">Afspraken komende 7 dagen</h3>
        <canvas id="chartWeek" role="img" aria-label="Staafgrafiek van geplande afspraken per dag"></canvas>
    </div>
    <div class="fy-panel fy-chart-card">
        <h3 style="margin-top:0;font-size:1.05rem;">Status (laatste 30 dagen)</h3>
        <canvas id="chartStatus" role="img" aria-label="Donutgrafiek van afspraakstatussen"></canvas>
    </div>
</div>

<div class="fy-panel">
    <div class="fy-flex-between" style="margin-bottom:1rem;">
        <h3 style="margin:0;font-size:1.05rem;">Afspraken vandaag</h3>
        <a href="agenda.php" class="fy-btn fy-btn--ghost fy-btn--sm">Naar agenda <?= hz_icon('arrow-right') ?></a>
    </div>
    <div style="overflow-x:auto;">
        <table class="fy-table">
            <thead>
                <tr>
                    <th>Tijd</th>
                    <th>Patiënt</th>
                    <?php if (!$isTherapist): ?><th>Behandelaar</th><?php endif; ?>
                    <th>Type</th>
                    <th>Status</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($todayAppts as $a): ?>
                <tr>
                    <td><?= e($a['start_time']) ?></td>
                    <td><?= e($a['patient_name']) ?></td>
                    <?php if (!$isTherapist): ?><td><?= e($a['therapist_name']) ?></td><?php endif; ?>
                    <td class="fy-muted"><?= e(ucfirst($a['type'])) ?></td>
                    <td><?= appointmentStatusBadge($a['status']) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$todayAppts): ?>
                <tr><td colspan="<?= $isTherapist ? 4 : 5 ?>" class="fy-muted" style="text-align:center;">Geen afspraken vandaag.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php
$jsonFlags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
?>
<script>
(function () {
    if (typeof Chart === 'undefined') return;
    var weekCtx = document.getElementById('chartWeek');
    if (weekCtx) {
        new Chart(weekCtx, {
            type: 'bar',
            data: {
                labels: <?= json_encode($weekLabels, $jsonFlags) ?>,
                datasets: [{ label: 'Afspraken', data: <?= json_encode($weekData, $jsonFlags) ?>, backgroundColor: '#0d9488', borderRadius: 6, maxBarThickness: 34 }]
            },
            options: { plugins: { legend: { display: false } }, scales: { y: { beginAtZero: true, ticks: { stepSize: 1 } } } }
        });
    }
    var statusCtx = document.getElementById('chartStatus');
    if (statusCtx) {
        new Chart(statusCtx, {
            type: 'doughnut',
            data: {
                labels: ['Bevestigd', 'Afgerond', 'Geannuleerd', 'No-show'],
                datasets: [{
                    data: [<?= (int) $statusCounts['bevestigd'] ?>, <?= (int) $statusCounts['afgerond'] ?>, <?= (int) $statusCounts['geannuleerd'] ?>, <?= (int) $statusCounts['no_show'] ?>],
                    backgroundColor: ['#0ea5e9', '#0d9488', '#ef4444', '#f59e0b'],
                    borderColor: '#ffffff',
                    borderWidth: 2,
                }]
            },
            options: { plugins: { legend: { position: 'bottom', labels: { boxWidth: 12, font: { size: 11 } } } } }
        });
    }
})();
</script>

<?php renderAdminEnd(); ?>
