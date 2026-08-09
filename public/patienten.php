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

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save') {
    verifyCSRF();
    $name = trim((string) ($_POST['name'] ?? ''));
    $email = trim((string) ($_POST['email'] ?? ''));
    $phone = trim((string) ($_POST['phone'] ?? ''));
    $dob = trim((string) ($_POST['date_of_birth'] ?? '')) ?: null;
    $insurer = trim((string) ($_POST['insurer'] ?? ''));
    $insuranceNumber = trim((string) ($_POST['insurance_number'] ?? ''));
    $referralSource = trim((string) ($_POST['referral_source'] ?? ''));
    $referralReason = trim((string) ($_POST['referral_reason'] ?? ''));
    // Een fysiotherapeut kan een nieuwe patiënt alleen aan zichzelf toewijzen (voorkomt dat de
    // rolscope omzeild wordt); praktijkmanager/beheerder kiezen vrij uit de behandelaarslijst.
    $primaryTherapistId = $isTherapist ? $user['id'] : (int) ($_POST['primary_therapist_id'] ?? 0);

    if ($name === '') {
        $message = 'Naam is verplicht.';
        $msgType = 'error';
    } else {
        $db->prepare(
            'INSERT INTO fysio_patients (name, email, phone, date_of_birth, insurer, insurance_number, referral_source, referral_reason, primary_therapist_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        )->execute([$name, $email, $phone, $dob, $insurer, $insuranceNumber, $referralSource, $referralReason, $primaryTherapistId ?: null]);
        $message = 'Patiënt "' . $name . '" toegevoegd.';
    }
}

$therapists = $db->query("SELECT id, name FROM fysio_users WHERE role = 'fysiotherapeut' AND active = 1 ORDER BY name")->fetchAll();

if ($isTherapist) {
    $stmt = $db->prepare(
        'SELECT p.*, u.name AS therapist_name FROM fysio_patients p LEFT JOIN fysio_users u ON u.id = p.primary_therapist_id
         WHERE p.primary_therapist_id = ? ORDER BY p.name'
    );
    $stmt->execute([$user['id']]);
    $patients = $stmt->fetchAll();
} else {
    $patients = $db->query(
        'SELECT p.*, u.name AS therapist_name FROM fysio_patients p LEFT JOIN fysio_users u ON u.id = p.primary_therapist_id ORDER BY p.name'
    )->fetchAll();
}

renderAdminStart('patienten');
?>
<?php if ($message): ?>
    <div class="fy-flash fy-flash--<?= $msgType === 'error' ? 'error' : 'success' ?>"><?= e($message) ?></div>
<?php endif; ?>

<div class="fy-flex-between" style="margin-bottom:1.5rem;">
    <div>
        <h1 style="margin:0;font-size:1.4rem;">Patiënten</h1>
        <p class="fy-muted" style="margin:.2rem 0 0;"><?= count($patients) ?> patiënt<?= count($patients) === 1 ? '' : 'en' ?><?= $isTherapist ? ' onder jouw behandeling' : '' ?></p>
    </div>
    <button type="button" class="fy-btn fy-btn--primary" onclick="document.getElementById('newPatientForm').style.display='block';this.style.display='none';"><?= hz_icon('plus') ?> Patiënt toevoegen</button>
</div>

<div class="fy-panel" id="newPatientForm" style="display:none;margin-bottom:1.5rem;">
    <h3 style="margin-top:0;">Nieuwe patiënt — intake</h3>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save">
        <div class="fy-form-grid">
            <div class="fy-field fy-field--full">
                <label for="name">Naam *</label>
                <input type="text" id="name" name="name" required>
            </div>
            <div class="fy-field">
                <label for="email">E-mailadres</label>
                <input type="email" id="email" name="email">
            </div>
            <div class="fy-field">
                <label for="phone">Telefoonnummer</label>
                <input type="tel" id="phone" name="phone">
            </div>
            <div class="fy-field">
                <label for="date_of_birth">Geboortedatum</label>
                <input type="date" id="date_of_birth" name="date_of_birth">
            </div>
            <div class="fy-field">
                <label for="insurer">Zorgverzekeraar</label>
                <input type="text" id="insurer" name="insurer">
            </div>
            <div class="fy-field">
                <label for="insurance_number">Polisnummer</label>
                <input type="text" id="insurance_number" name="insurance_number">
            </div>
            <?php if (!$isTherapist): ?>
            <div class="fy-field">
                <label for="primary_therapist_id">Hoofdbehandelaar</label>
                <select id="primary_therapist_id" name="primary_therapist_id">
                    <option value="">Nog niet toegewezen</option>
                    <?php foreach ($therapists as $t): ?>
                        <option value="<?= (int) $t['id'] ?>"><?= e($t['name']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <?php endif; ?>
            <div class="fy-field">
                <label for="referral_source">Verwezen door</label>
                <input type="text" id="referral_source" name="referral_source" placeholder="bijv. Huisarts J. de Vries">
            </div>
            <div class="fy-field fy-field--full">
                <label for="referral_reason">Reden verwijzing</label>
                <input type="text" id="referral_reason" name="referral_reason">
            </div>
        </div>
        <div style="display:flex;gap:.6rem;">
            <button type="submit" class="fy-btn fy-btn--primary">Patiënt opslaan</button>
            <button type="button" class="fy-btn fy-btn--ghost" onclick="document.getElementById('newPatientForm').style.display='none';">Annuleren</button>
        </div>
    </form>
</div>

<div class="fy-panel">
    <div style="overflow-x:auto;">
        <table class="fy-table">
            <thead>
                <tr>
                    <th>Naam</th>
                    <th>Contact</th>
                    <th>Verzekeraar</th>
                    <?php if (!$isTherapist): ?><th>Behandelaar</th><?php endif; ?>
                    <th>Verwijzing</th>
                </tr>
            </thead>
            <tbody>
            <?php foreach ($patients as $p): ?>
                <tr>
                    <td><a href="patient.php?id=<?= (int) $p['id'] ?>" style="color:var(--fy-mint-dark);font-weight:600;text-decoration:none;"><?= e($p['name']) ?></a></td>
                    <td class="fy-muted"><?= e($p['email'] ?: '-') ?><?= $p['phone'] ? '<br>' . e($p['phone']) : '' ?></td>
                    <td><?= e($p['insurer'] ?: '-') ?></td>
                    <?php if (!$isTherapist): ?><td><?= e($p['therapist_name'] ?? '-') ?></td><?php endif; ?>
                    <td class="fy-muted"><?= e($p['referral_reason'] ?: '-') ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if (!$patients): ?>
                <tr><td colspan="<?= $isTherapist ? 4 : 5 ?>" class="fy-muted" style="text-align:center;">Nog geen patiënten.</td></tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
</div>

<?php renderAdminEnd(); ?>
