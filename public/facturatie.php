<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/partials.php';
requireRole(['praktijkmanager', 'beheerder']);

$db = getDb();
$user = currentUser();
$message = '';
$msgType = 'success';

/** Beschermt tegen CSV-formule-injectie: waarden die met =/+/-/@ beginnen krijgen een voorloop-apostrof. */
function fy_csv_safe(string $value): string
{
    return preg_match('/^[=+\-@]/', $value) ? "'" . $value : $value;
}

if (($_GET['export'] ?? '') === 'csv') {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="facturen_' . date('Ymd_His') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['patient', 'omschrijving', 'bedrag', 'verzekeraar', 'status', 'datum'], ',', '"', '');
    $rows = $db->query(
        'SELECT i.*, p.name AS patient_name FROM fysio_invoices i JOIN fysio_patients p ON p.id = i.patient_id ORDER BY i.created_at DESC'
    )->fetchAll();
    foreach ($rows as $r) {
        fputcsv($out, [
            fy_csv_safe($r['patient_name']), fy_csv_safe($r['description']), $r['amount'],
            fy_csv_safe($r['insurer']), $r['claim_status'], $r['created_at'],
        ], ',', '"', '');
    }
    fclose($out);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCSRF();
    $action = $_POST['action'] ?? '';

    if ($action === 'create_invoice') {
        $patientId = (int) ($_POST['patient_id'] ?? 0);
        $tariffId = (int) ($_POST['tariff_id'] ?? 0);
        $appointmentId = (int) ($_POST['appointment_id'] ?? 0) ?: null;

        $tStmt = $db->prepare('SELECT * FROM fysio_tariffs WHERE id = ?');
        $tStmt->execute([$tariffId]);
        $tariff = $tStmt->fetch();
        $pStmt = $db->prepare('SELECT insurer FROM fysio_patients WHERE id = ?');
        $pStmt->execute([$patientId]);
        $insurer = (string) $pStmt->fetchColumn();

        if (!$patientId || !$tariff) {
            $message = 'Kies een patiënt en een tarief.';
            $msgType = 'error';
        } else {
            $db->prepare(
                'INSERT INTO fysio_invoices (patient_id, appointment_id, tariff_id, treatment_code, description, amount, insurer, claim_status, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, "open", ?)'
            )->execute([$patientId, $appointmentId, $tariffId, $tariff['code'], $tariff['description'], $tariff['amount'], $insurer, $user['id']]);
            $message = 'Declaratie aangemaakt.';
        }
    } elseif ($action === 'submit_claim') {
        $invoiceId = (int) ($_POST['invoice_id'] ?? 0);
        $stmt = $db->prepare('SELECT i.*, p.name AS patient_name FROM fysio_invoices i JOIN fysio_patients p ON p.id = i.patient_id WHERE i.id = ?');
        $stmt->execute([$invoiceId]);
        $inv = $stmt->fetch();
        if ($inv && $inv['claim_status'] === 'open') {
            $db->prepare("UPDATE fysio_invoices SET claim_status = 'ingediend', submitted_at = NOW() WHERE id = ?")->execute([$invoiceId]);
            $db->prepare('INSERT INTO fysio_claim_log (invoice_id, message) VALUES (?, ?)')->execute([
                $invoiceId, "Declaratie {$inv['treatment_code']} elektronisch ingediend bij " . ($inv['insurer'] ?: 'de verzekeraar') . ' (DEMO — gesimuleerd, geen echte koppeling).',
            ]);
            $message = 'Declaratie ingediend (gesimuleerd).';
        }
    } elseif ($action === 'simulate_response') {
        $invoiceId = (int) ($_POST['invoice_id'] ?? 0);
        $outcome = $_POST['outcome'] === 'afgewezen' ? 'afgewezen' : 'geaccepteerd';
        $stmt = $db->prepare('SELECT i.*, p.name AS patient_name FROM fysio_invoices i JOIN fysio_patients p ON p.id = i.patient_id WHERE i.id = ?');
        $stmt->execute([$invoiceId]);
        $inv = $stmt->fetch();
        if ($inv && $inv['claim_status'] === 'ingediend') {
            $db->prepare('UPDATE fysio_invoices SET claim_status = ? WHERE id = ?')->execute([$outcome, $invoiceId]);
            $logMsg = $outcome === 'geaccepteerd'
                ? "Declaratie {$inv['treatment_code']} geaccepteerd door " . ($inv['insurer'] ?: 'de verzekeraar') . ' (DEMO — gesimuleerd).'
                : "Declaratie {$inv['treatment_code']} afgewezen door " . ($inv['insurer'] ?: 'de verzekeraar') . ', reden: ontbrekende verwijzing (DEMO — gesimuleerd).';
            $db->prepare('INSERT INTO fysio_claim_log (invoice_id, message) VALUES (?, ?)')->execute([$invoiceId, $logMsg]);
            $message = 'Reactie verzekeraar gesimuleerd.';
        }
    }
}

$patients = $db->query('SELECT id, name, insurer FROM fysio_patients ORDER BY name')->fetchAll();
$tariffs = $db->query('SELECT * FROM fysio_tariffs WHERE active = 1 ORDER BY code')->fetchAll();

$statusFilter = $_GET['status'] ?? '';
$sql = 'SELECT i.*, p.name AS patient_name FROM fysio_invoices i JOIN fysio_patients p ON p.id = i.patient_id';
$params = [];
if (in_array($statusFilter, ['open', 'ingediend', 'geaccepteerd', 'afgewezen'], true)) {
    $sql .= ' WHERE i.claim_status = ?';
    $params[] = $statusFilter;
}
$sql .= ' ORDER BY i.created_at DESC LIMIT 100';
$stmt = $db->prepare($sql);
$stmt->execute($params);
$invoices = $stmt->fetchAll();

$totals = $db->query(
    "SELECT claim_status, COUNT(*) AS n, COALESCE(SUM(amount),0) AS total FROM fysio_invoices GROUP BY claim_status"
)->fetchAll();
$totalsByStatus = ['open' => 0, 'ingediend' => 0, 'geaccepteerd' => 0, 'afgewezen' => 0];
$amountByStatus = ['open' => 0.0, 'ingediend' => 0.0, 'geaccepteerd' => 0.0, 'afgewezen' => 0.0];
foreach ($totals as $t) {
    $totalsByStatus[$t['claim_status']] = (int) $t['n'];
    $amountByStatus[$t['claim_status']] = (float) $t['total'];
}

renderAdminStart('facturatie');
?>
<?php if ($message): ?>
    <div class="fy-flash fy-flash--<?= $msgType === 'error' ? 'error' : 'success' ?>"><?= e($message) ?></div>
<?php endif; ?>

<div class="fy-flex-between" style="margin-bottom:1.5rem;">
    <div>
        <h1 style="margin:0;font-size:1.4rem;">Facturatie &amp; declaraties</h1>
        <p class="fy-muted" style="margin:.2rem 0 0;">
            <span class="fy-badge fy-badge--demo">DEMO/SIMULATIE</span> — declaraties worden nooit echt naar een zorgverzekeraar verzonden, alleen gesimuleerd en gelogd.
        </p>
    </div>
    <div style="display:flex;gap:.6rem;">
        <a href="facturatie.php?export=csv" class="fy-btn fy-btn--ghost"><?= hz_icon('download') ?> CSV exporteren</a>
        <button type="button" class="fy-btn fy-btn--primary" onclick="document.getElementById('newInvoiceForm').style.display='block';this.style.display='none';"><?= hz_icon('plus') ?> Declaratie aanmaken</button>
    </div>
</div>

<div class="fy-grid-4" style="margin-bottom:1.5rem;">
    <div class="fy-stat-card"><p class="fy-stat-label">Open</p><p class="fy-stat-value"><?= $totalsByStatus['open'] ?></p><p class="fy-muted" style="font-size:.8rem;"><?= nl_euro($amountByStatus['open']) ?></p></div>
    <div class="fy-stat-card"><p class="fy-stat-label">Ingediend</p><p class="fy-stat-value"><?= $totalsByStatus['ingediend'] ?></p><p class="fy-muted" style="font-size:.8rem;"><?= nl_euro($amountByStatus['ingediend']) ?></p></div>
    <div class="fy-stat-card"><p class="fy-stat-label">Geaccepteerd</p><p class="fy-stat-value"><?= $totalsByStatus['geaccepteerd'] ?></p><p class="fy-muted" style="font-size:.8rem;"><?= nl_euro($amountByStatus['geaccepteerd']) ?></p></div>
    <div class="fy-stat-card"><p class="fy-stat-label">Afgewezen</p><p class="fy-stat-value"><?= $totalsByStatus['afgewezen'] ?></p><p class="fy-muted" style="font-size:.8rem;"><?= nl_euro($amountByStatus['afgewezen']) ?></p></div>
</div>

<div class="fy-panel" id="newInvoiceForm" style="display:none;margin-bottom:1.5rem;">
    <h3 style="margin-top:0;">Nieuwe declaratie</h3>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="create_invoice">
        <div class="fy-form-grid">
            <div class="fy-field">
                <label>Patiënt *</label>
                <select name="patient_id" required>
                    <option value="">Kies patiënt...</option>
                    <?php foreach ($patients as $p): ?><option value="<?= (int) $p['id'] ?>"><?= e($p['name']) ?> <?= $p['insurer'] ? '(' . e($p['insurer']) . ')' : '' ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="fy-field">
                <label>Verrichting/tarief *</label>
                <select name="tariff_id" required>
                    <option value="">Kies tarief...</option>
                    <?php foreach ($tariffs as $t): ?><option value="<?= (int) $t['id'] ?>"><?= e($t['code']) ?> — <?= e($t['description']) ?> (<?= nl_euro((float) $t['amount']) ?>)</option><?php endforeach; ?>
                </select>
            </div>
        </div>
        <button type="submit" class="fy-btn fy-btn--primary">Declaratie aanmaken</button>
        <button type="button" class="fy-btn fy-btn--ghost" onclick="document.getElementById('newInvoiceForm').style.display='none';">Annuleren</button>
    </form>
</div>

<div class="fy-flex-between" style="margin-bottom:1rem;">
    <div style="display:flex;gap:.4rem;">
        <a href="facturatie.php" class="fy-btn <?= $statusFilter === '' ? 'fy-btn--primary' : 'fy-btn--ghost' ?> fy-btn--sm">Alle</a>
        <a href="facturatie.php?status=open" class="fy-btn <?= $statusFilter === 'open' ? 'fy-btn--primary' : 'fy-btn--ghost' ?> fy-btn--sm">Open</a>
        <a href="facturatie.php?status=ingediend" class="fy-btn <?= $statusFilter === 'ingediend' ? 'fy-btn--primary' : 'fy-btn--ghost' ?> fy-btn--sm">Ingediend</a>
        <a href="facturatie.php?status=geaccepteerd" class="fy-btn <?= $statusFilter === 'geaccepteerd' ? 'fy-btn--primary' : 'fy-btn--ghost' ?> fy-btn--sm">Geaccepteerd</a>
        <a href="facturatie.php?status=afgewezen" class="fy-btn <?= $statusFilter === 'afgewezen' ? 'fy-btn--primary' : 'fy-btn--ghost' ?> fy-btn--sm">Afgewezen</a>
    </div>
</div>

<div class="fy-panel">
    <div style="overflow-x:auto;">
        <table class="fy-table">
            <thead><tr><th>Patiënt</th><th>Omschrijving</th><th>Bedrag</th><th>Verzekeraar</th><th>Status</th><th>Actie</th></tr></thead>
            <tbody>
            <?php foreach ($invoices as $inv): ?>
                <tr>
                    <td><a href="patient.php?id=<?= (int) $inv['patient_id'] ?>" style="color:var(--fy-mint-dark);text-decoration:none;font-weight:600;"><?= e($inv['patient_name']) ?></a></td>
                    <td class="fy-muted"><?= e($inv['description']) ?> <span style="font-family:monospace;font-size:.78rem;">(<?= e($inv['treatment_code']) ?>)</span></td>
                    <td><?= nl_euro((float) $inv['amount']) ?></td>
                    <td class="fy-muted"><?= e($inv['insurer'] ?: '-') ?></td>
                    <td><?= claimStatusBadge($inv['claim_status']) ?></td>
                    <td>
                        <?php if ($inv['claim_status'] === 'open'): ?>
                        <form method="post" style="display:inline;">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="submit_claim">
                            <input type="hidden" name="invoice_id" value="<?= (int) $inv['id'] ?>">
                            <button type="submit" class="fy-btn fy-btn--sky fy-btn--sm">Indienen</button>
                        </form>
                        <?php elseif ($inv['claim_status'] === 'ingediend'): ?>
                        <form method="post" style="display:inline-flex;gap:.3rem;">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="simulate_response">
                            <input type="hidden" name="invoice_id" value="<?= (int) $inv['id'] ?>">
                            <button type="submit" name="outcome" value="geaccepteerd" class="fy-btn fy-btn--ghost fy-btn--sm">Simuleer: geaccepteerd</button>
                            <button type="submit" name="outcome" value="afgewezen" class="fy-btn fy-btn--ghost fy-btn--sm">Simuleer: afgewezen</button>
                        </form>
                        <?php else: ?>
                            <span class="fy-muted" style="font-size:.8rem;">—</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$invoices): ?>
                <tr><td colspan="6" class="fy-muted" style="text-align:center;">Geen declaraties gevonden.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php renderAdminEnd(); ?>
