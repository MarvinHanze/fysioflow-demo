<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/partials.php';
requireAuth();

$db = getDb();
$user = currentUser();
$message = '';
$msgType = 'success';
$categories = ['Schouder', 'Onderrug', 'Knie', 'Nek', 'Core', 'Balans', 'Algemeen'];
$iconChoices = ['dumbbell', 'activity'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCSRF();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_exercise') {
        $id = (int) ($_POST['id'] ?? 0);
        $name = trim((string) ($_POST['name'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $category = in_array($_POST['category'] ?? '', $categories, true) ? $_POST['category'] : 'Algemeen';
        $iconKey = in_array($_POST['icon_key'] ?? '', $iconChoices, true) ? $_POST['icon_key'] : 'dumbbell';
        $sets = max(1, min(10, (int) ($_POST['recommended_sets'] ?? 3)));
        $reps = max(1, min(50, (int) ($_POST['recommended_reps'] ?? 10)));

        if ($name === '') {
            $message = 'Naam is verplicht.';
            $msgType = 'error';
        } elseif ($id > 0) {
            $db->prepare('UPDATE fysio_exercises SET name=?, description=?, category=?, icon_key=?, recommended_sets=?, recommended_reps=? WHERE id=?')
                ->execute([$name, $description, $category, $iconKey, $sets, $reps, $id]);
            $message = 'Oefening "' . $name . '" bijgewerkt.';
        } else {
            $db->prepare('INSERT INTO fysio_exercises (name, description, category, icon_key, recommended_sets, recommended_reps) VALUES (?, ?, ?, ?, ?, ?)')
                ->execute([$name, $description, $category, $iconKey, $sets, $reps]);
            $message = 'Oefening "' . $name . '" toegevoegd.';
        }
    } elseif ($action === 'delete_exercise') {
        $id = (int) ($_POST['id'] ?? 0);
        $db->prepare('DELETE FROM fysio_exercises WHERE id = ?')->execute([$id]);
        $message = 'Oefening verwijderd.';
    } elseif ($action === 'assign') {
        if (!canWriteClinical()) {
            $message = 'Alleen een fysiotherapeut mag oefeningen toewijzen.';
            $msgType = 'error';
        } else {
            $patientId = (int) ($_POST['patient_id'] ?? 0);
            $exerciseId = (int) ($_POST['exercise_id'] ?? 0);
            if (!$patientId || !canAccessPatient($db, $patientId, $user)) {
                $message = 'Kies een geldige patiënt.';
                $msgType = 'error';
            } else {
                $db->prepare(
                    'INSERT INTO fysio_patient_exercises (patient_id, exercise_id, assigned_by, sets, reps, frequency_per_week, notes) VALUES (?, ?, ?, ?, ?, ?, ?)'
                )->execute([
                    $patientId, $exerciseId, $user['id'],
                    max(1, (int) ($_POST['sets'] ?? 3)), max(1, (int) ($_POST['reps'] ?? 10)),
                    max(1, (int) ($_POST['frequency_per_week'] ?? 3)), trim((string) ($_POST['notes'] ?? '')),
                ]);
                $message = 'Oefening toegewezen.';
            }
        }
    }
}

$editId = (int) ($_GET['edit'] ?? 0);
$editExercise = null;
if ($editId) {
    $stmt = $db->prepare('SELECT * FROM fysio_exercises WHERE id = ?');
    $stmt->execute([$editId]);
    $editExercise = $stmt->fetch() ?: null;
}

$assignId = (int) ($_GET['assign'] ?? 0);
$patients = [];
if (canWriteClinical()) {
    $isTherapist = true;
    $stmt = $db->prepare('SELECT id, name FROM fysio_patients WHERE primary_therapist_id = ? ORDER BY name');
    $stmt->execute([$user['id']]);
    $patients = $stmt->fetchAll();
}

$exercises = $db->query('SELECT * FROM fysio_exercises WHERE active = 1 ORDER BY category, name')->fetchAll();
$byCategory = [];
foreach ($exercises as $ex) {
    $byCategory[$ex['category']][] = $ex;
}

renderAdminStart('oefeningen');
?>
<?php if ($message): ?>
    <div class="fy-flash fy-flash--<?= $msgType === 'error' ? 'error' : 'success' ?>"><?= e($message) ?></div>
<?php endif; ?>

<div class="fy-flex-between" style="margin-bottom:1.5rem;">
    <div>
        <h1 style="margin:0;font-size:1.4rem;">Oefeningenbibliotheek</h1>
        <p class="fy-muted" style="margin:.2rem 0 0;"><?= count($exercises) ?> oefeningen</p>
    </div>
    <a href="oefeningen.php?edit=0#exerciseForm" class="fy-btn fy-btn--primary"><?= hz_icon('plus') ?> Oefening toevoegen</a>
</div>

<div class="fy-panel" id="exerciseForm" style="display:<?= ($editId || isset($_GET['edit'])) ? 'block' : 'none' ?>;margin-bottom:1.5rem;">
    <h3 style="margin-top:0;"><?= $editExercise ? 'Oefening bewerken' : 'Nieuwe oefening' ?></h3>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_exercise">
        <input type="hidden" name="id" value="<?= (int) ($editExercise['id'] ?? 0) ?>">
        <div class="fy-form-grid">
            <div class="fy-field fy-field--full">
                <label>Naam *</label>
                <input type="text" name="name" required value="<?= e($editExercise['name'] ?? '') ?>">
            </div>
            <div class="fy-field fy-field--full">
                <label>Beschrijving</label>
                <input type="text" name="description" value="<?= e($editExercise['description'] ?? '') ?>">
            </div>
            <div class="fy-field">
                <label>Categorie</label>
                <select name="category">
                    <?php foreach ($categories as $cat): ?>
                        <option value="<?= e($cat) ?>" <?= ($editExercise['category'] ?? '') === $cat ? 'selected' : '' ?>><?= e($cat) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="fy-field">
                <label>Icoon</label>
                <select name="icon_key">
                    <option value="dumbbell" <?= ($editExercise['icon_key'] ?? '') === 'dumbbell' ? 'selected' : '' ?>>Halter</option>
                    <option value="activity" <?= ($editExercise['icon_key'] ?? '') === 'activity' ? 'selected' : '' ?>>Beweging</option>
                </select>
            </div>
            <div class="fy-field">
                <label>Aanbevolen sets</label>
                <input type="number" name="recommended_sets" min="1" max="10" value="<?= (int) ($editExercise['recommended_sets'] ?? 3) ?>">
            </div>
            <div class="fy-field">
                <label>Aanbevolen herhalingen</label>
                <input type="number" name="recommended_reps" min="1" max="50" value="<?= (int) ($editExercise['recommended_reps'] ?? 10) ?>">
            </div>
        </div>
        <div style="display:flex;gap:.6rem;">
            <button type="submit" class="fy-btn fy-btn--primary">Opslaan</button>
            <?php if ($editExercise): ?>
            <button type="submit" name="action" value="delete_exercise" class="fy-btn fy-btn--danger" formnovalidate data-hz-confirm="Deze oefening verwijderen?">Verwijderen</button>
            <?php endif; ?>
            <a href="oefeningen.php" class="fy-btn fy-btn--ghost">Sluiten</a>
        </div>
    </form>
</div>

<?php if (canWriteClinical() && $assignId): ?>
<?php
$stmt = $db->prepare('SELECT name FROM fysio_exercises WHERE id = ?');
$stmt->execute([$assignId]);
$assignExerciseName = $stmt->fetchColumn();
?>
<div class="fy-panel" style="margin-bottom:1.5rem;border-left:3px solid var(--fy-sky);">
    <h3 style="margin-top:0;">Toewijzen: <?= e((string) $assignExerciseName) ?></h3>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="assign">
        <input type="hidden" name="exercise_id" value="<?= (int) $assignId ?>">
        <div class="fy-form-grid">
            <div class="fy-field fy-field--full">
                <label>Patiënt *</label>
                <select name="patient_id" required>
                    <option value="">Kies patiënt...</option>
                    <?php foreach ($patients as $p): ?><option value="<?= (int) $p['id'] ?>"><?= e($p['name']) ?></option><?php endforeach; ?>
                </select>
            </div>
            <div class="fy-field"><label>Sets</label><input type="number" name="sets" min="1" max="10" value="3"></div>
            <div class="fy-field"><label>Herhalingen</label><input type="number" name="reps" min="1" max="50" value="10"></div>
            <div class="fy-field"><label>Keer per week</label><input type="number" name="frequency_per_week" min="1" max="7" value="3"></div>
            <div class="fy-field fy-field--full"><label>Notitie</label><input type="text" name="notes"></div>
        </div>
        <button type="submit" class="fy-btn fy-btn--sky">Toewijzen</button>
        <a href="oefeningen.php" class="fy-btn fy-btn--ghost">Annuleren</a>
    </form>
</div>
<?php endif; ?>

<?php foreach ($byCategory as $category => $items): ?>
    <div style="margin-bottom:1.75rem;">
        <h3 style="font-size:1rem;margin-bottom:.75rem;"><?= e($category) ?></h3>
        <div class="fy-grid-3">
            <?php foreach ($items as $ex): ?>
                <div class="fy-exercise-card">
                    <div class="fy-exercise-card__icon"><?= hz_icon($ex['icon_key']) ?></div>
                    <h4><?= e($ex['name']) ?></h4>
                    <p><?= e($ex['description'] ?: '-') ?></p>
                    <p class="fy-exercise-card__meta"><?= (int) $ex['recommended_sets'] ?> x <?= (int) $ex['recommended_reps'] ?></p>
                    <div style="display:flex;gap:.4rem;margin-top:.75rem;">
                        <a href="oefeningen.php?edit=<?= (int) $ex['id'] ?>#exerciseForm" class="fy-btn fy-btn--ghost fy-btn--sm">Bewerken</a>
                        <?php if (canWriteClinical()): ?>
                        <a href="oefeningen.php?assign=<?= (int) $ex['id'] ?>" class="fy-btn fy-btn--sky fy-btn--sm">Toewijzen</a>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </div>
<?php endforeach; ?>
<?php if (!$exercises): ?>
    <div class="fy-panel"><p class="fy-muted" style="text-align:center;">Nog geen oefeningen in de bibliotheek.</p></div>
<?php endif; ?>

<?php renderAdminEnd(); ?>
