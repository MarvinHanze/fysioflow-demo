<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/partials.php';
requireRole(['beheerder']);

$db = getDb();
$user = currentUser();
$message = '';
$msgType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCSRF();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_user') {
        $id = (int) ($_POST['id'] ?? 0);
        $name = trim((string) ($_POST['name'] ?? ''));
        $email = trim((string) ($_POST['email'] ?? ''));
        $role = in_array($_POST['role'] ?? '', ['fysiotherapeut', 'praktijkmanager', 'beheerder'], true) ? $_POST['role'] : 'fysiotherapeut';
        $specialization = trim((string) ($_POST['specialization'] ?? ''));
        $active = isset($_POST['active']) ? 1 : 0;

        if ($name === '' || $email === '') {
            $message = 'Naam en e-mailadres zijn verplicht.';
            $msgType = 'error';
        } else {
            try {
                if ($id > 0) {
                    // Bescherm tegen het degraderen/deactiveren van de laatst overgebleven beheerder.
                    if ($role !== 'beheerder' || !$active) {
                        $adminCount = (int) $db->query("SELECT COUNT(*) FROM fysio_users WHERE role = 'beheerder' AND active = 1")->fetchColumn();
                        $stmt = $db->prepare('SELECT role, active FROM fysio_users WHERE id = ?');
                        $stmt->execute([$id]);
                        $target = $stmt->fetch();
                        if ($target && $target['role'] === 'beheerder' && (int) $target['active'] === 1 && $adminCount <= 1) {
                            $message = 'Kan dit niet wijzigen: er moet minimaal één actieve beheerder overblijven.';
                            $msgType = 'error';
                        }
                    }
                    if ($message === '') {
                        $db->prepare('UPDATE fysio_users SET name=?, email=?, role=?, specialization=?, active=? WHERE id=?')
                            ->execute([$name, $email, $role, $specialization, $active, $id]);
                        $message = 'Gebruiker "' . $name . '" bijgewerkt.';
                    }
                } else {
                    $db->prepare('INSERT INTO fysio_users (name, email, password, role, specialization) VALUES (?, ?, ?, ?, ?)')
                        ->execute([$name, $email, password_hash('demo123', PASSWORD_DEFAULT), $role, $specialization]);
                    $message = 'Gebruiker "' . $name . '" toegevoegd (demo-wachtwoord: demo123).';
                }
            } catch (PDOException $e) {
                $message = $e->getCode() === '23000' ? 'Dit e-mailadres is al in gebruik.' : 'Databasefout bij opslaan.';
                $msgType = 'error';
            }
        }
    } elseif ($action === 'delete_user') {
        $id = (int) ($_POST['id'] ?? 0);
        if ($id === (int) $user['id']) {
            $message = 'Je kunt je eigen account niet verwijderen.';
            $msgType = 'error';
        } else {
            $stmt = $db->prepare('SELECT role FROM fysio_users WHERE id = ?');
            $stmt->execute([$id]);
            $targetRole = $stmt->fetchColumn();
            $adminCount = (int) $db->query("SELECT COUNT(*) FROM fysio_users WHERE role = 'beheerder' AND active = 1")->fetchColumn();
            if ($targetRole === 'beheerder' && $adminCount <= 1) {
                $message = 'Kan de laatste beheerder niet verwijderen.';
                $msgType = 'error';
            } else {
                $db->prepare('DELETE FROM fysio_users WHERE id = ?')->execute([$id]);
                $message = 'Gebruiker verwijderd.';
            }
        }
    }
}

$editId = (int) ($_GET['edit'] ?? 0);
$editUser = null;
if ($editId) {
    $stmt = $db->prepare('SELECT * FROM fysio_users WHERE id = ?');
    $stmt->execute([$editId]);
    $editUser = $stmt->fetch() ?: null;
}

$users = $db->query('SELECT * FROM fysio_users ORDER BY FIELD(role, "beheerder", "praktijkmanager", "fysiotherapeut"), name')->fetchAll();

renderAdminStart('gebruikers');
?>
<?php if ($message): ?>
    <div class="fy-flash fy-flash--<?= $msgType === 'error' ? 'error' : 'success' ?>"><?= e($message) ?></div>
<?php endif; ?>

<div class="fy-flex-between" style="margin-bottom:1.5rem;">
    <div>
        <h1 style="margin:0;font-size:1.4rem;">Gebruikers &amp; rollen</h1>
        <p class="fy-muted" style="margin:.2rem 0 0;"><?= count($users) ?> accounts</p>
    </div>
    <a href="gebruikers.php?edit=0#userForm" class="fy-btn fy-btn--primary"><?= hz_icon('plus') ?> Gebruiker toevoegen</a>
</div>

<div class="fy-panel" id="userForm" style="display:<?= isset($_GET['edit']) ? 'block' : 'none' ?>;margin-bottom:1.5rem;">
    <h3 style="margin-top:0;"><?= $editUser ? 'Gebruiker bewerken' : 'Nieuwe gebruiker' ?></h3>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_user">
        <input type="hidden" name="id" value="<?= (int) ($editUser['id'] ?? 0) ?>">
        <div class="fy-form-grid">
            <div class="fy-field"><label>Naam *</label><input type="text" name="name" required value="<?= e($editUser['name'] ?? '') ?>"></div>
            <div class="fy-field"><label>E-mailadres *</label><input type="email" name="email" required value="<?= e($editUser['email'] ?? '') ?>"></div>
            <div class="fy-field">
                <label>Rol *</label>
                <select name="role">
                    <?php foreach (['fysiotherapeut' => 'Fysiotherapeut', 'praktijkmanager' => 'Praktijkmanager', 'beheerder' => 'Beheerder'] as $val => $label): ?>
                        <option value="<?= $val ?>" <?= ($editUser['role'] ?? 'fysiotherapeut') === $val ? 'selected' : '' ?>><?= $label ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="fy-field"><label>Specialisatie</label><input type="text" name="specialization" value="<?= e($editUser['specialization'] ?? '') ?>"></div>
            <?php if ($editUser): ?>
            <div class="fy-field">
                <label style="display:flex;align-items:center;gap:.5rem;">
                    <input type="checkbox" name="active" <?= (int) ($editUser['active'] ?? 1) === 1 ? 'checked' : '' ?> style="width:auto;">
                    Actief account
                </label>
            </div>
            <?php endif; ?>
        </div>
        <?php if (!$editUser): ?><p class="fy-field-hint" style="margin-top:-.5rem;">Nieuwe gebruikers krijgen het demo-wachtwoord <code>demo123</code>.</p><?php endif; ?>
        <div style="display:flex;gap:.6rem;margin-top:.5rem;">
            <button type="submit" class="fy-btn fy-btn--primary">Opslaan</button>
            <?php if ($editUser && (int) $editUser['id'] !== (int) $user['id']): ?>
            <button type="submit" name="action" value="delete_user" class="fy-btn fy-btn--danger" formnovalidate data-hz-confirm="Deze gebruiker verwijderen?">Verwijderen</button>
            <?php endif; ?>
            <a href="gebruikers.php" class="fy-btn fy-btn--ghost">Sluiten</a>
        </div>
    </form>
</div>

<div class="fy-panel">
    <div style="overflow-x:auto;">
        <table class="fy-table">
            <thead><tr><th>Naam</th><th>E-mail</th><th>Rol</th><th>Specialisatie</th><th>Status</th><th></th></tr></thead>
            <tbody>
            <?php foreach ($users as $u): ?>
                <tr>
                    <td><?= e($u['name']) ?><?= (int) $u['id'] === (int) $user['id'] ? ' <span class="fy-muted">(jij)</span>' : '' ?></td>
                    <td class="fy-muted"><?= e($u['email']) ?></td>
                    <td><span class="fy-badge fy-badge--<?= roleBadgeClass($u['role']) ?>"><?= e(roleLabel($u['role'])) ?></span></td>
                    <td class="fy-muted"><?= e($u['specialization'] ?: '-') ?></td>
                    <td><?= (int) $u['active'] === 1 ? '<span class="fy-badge fy-badge--mint">Actief</span>' : '<span class="fy-badge fy-badge--muted">Inactief</span>' ?></td>
                    <td><a href="gebruikers.php?edit=<?= (int) $u['id'] ?>#userForm" class="fy-btn fy-btn--ghost fy-btn--sm">Bewerken</a></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php renderAdminEnd(); ?>
