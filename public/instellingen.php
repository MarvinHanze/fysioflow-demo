<?php
declare(strict_types=1);
require_once __DIR__ . '/config.php';
require_once __DIR__ . '/partials.php';
requireRole(['beheerder']);

$db = getDb();
$message = '';
$msgType = 'success';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCSRF();
    $action = $_POST['action'] ?? '';

    if ($action === 'save_practice') {
        $name = trim((string) ($_POST['practice_name'] ?? ''));
        $address = trim((string) ($_POST['practice_address'] ?? ''));
        $phone = trim((string) ($_POST['practice_phone'] ?? ''));
        if ($name === '') {
            $message = 'Praktijknaam is verplicht.';
            $msgType = 'error';
        } else {
            $db->prepare('UPDATE fysio_settings SET practice_name=?, practice_address=?, practice_phone=? WHERE id=1')
                ->execute([$name, $address, $phone]);
            $message = 'Praktijkgegevens opgeslagen.';
        }
    } elseif ($action === 'save_tariff') {
        $id = (int) ($_POST['id'] ?? 0);
        $code = trim((string) ($_POST['code'] ?? ''));
        $description = trim((string) ($_POST['description'] ?? ''));
        $amount = max(0, (float) str_replace(',', '.', (string) ($_POST['amount'] ?? '0')));
        if ($code === '' || $description === '') {
            $message = 'Code en omschrijving zijn verplicht.';
            $msgType = 'error';
        } elseif ($id > 0) {
            $db->prepare('UPDATE fysio_tariffs SET code=?, description=?, amount=? WHERE id=?')->execute([$code, $description, $amount, $id]);
            $message = 'Tarief bijgewerkt.';
        } else {
            $db->prepare('INSERT INTO fysio_tariffs (code, description, amount) VALUES (?, ?, ?)')->execute([$code, $description, $amount]);
            $message = 'Tarief toegevoegd.';
        }
    } elseif ($action === 'toggle_tariff') {
        $id = (int) ($_POST['id'] ?? 0);
        $db->prepare('UPDATE fysio_tariffs SET active = NOT active WHERE id = ?')->execute([$id]);
        $message = 'Tariefstatus bijgewerkt.';
    }
}

$settings = $db->query('SELECT * FROM fysio_settings WHERE id = 1')->fetch();
$tariffs = $db->query('SELECT * FROM fysio_tariffs ORDER BY code')->fetchAll();

renderAdminStart('instellingen');
?>
<?php if ($message): ?>
    <div class="fy-flash fy-flash--<?= $msgType === 'error' ? 'error' : 'success' ?>"><?= e($message) ?></div>
<?php endif; ?>

<div style="margin-bottom:1.5rem;">
    <h1 style="margin:0;font-size:1.4rem;">Instellingen</h1>
    <p class="fy-muted" style="margin:.2rem 0 0;">Praktijkgegevens en tarieven. Alleen zichtbaar voor de rol Beheerder.</p>
</div>

<div class="fy-panel" style="margin-bottom:1.5rem;">
    <h3 style="margin-top:0;font-size:1rem;">Praktijkgegevens</h3>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_practice">
        <div class="fy-form-grid">
            <div class="fy-field fy-field--full"><label>Praktijknaam *</label><input type="text" name="practice_name" required value="<?= e($settings['practice_name'] ?? '') ?>"></div>
            <div class="fy-field"><label>Adres</label><input type="text" name="practice_address" value="<?= e($settings['practice_address'] ?? '') ?>"></div>
            <div class="fy-field"><label>Telefoonnummer</label><input type="text" name="practice_phone" value="<?= e($settings['practice_phone'] ?? '') ?>"></div>
        </div>
        <button type="submit" class="fy-btn fy-btn--primary">Opslaan</button>
    </form>
</div>

<div class="fy-panel">
    <div class="fy-flex-between" style="margin-bottom:1rem;">
        <h3 style="margin:0;font-size:1rem;">Tarieven (verrichtingcodes)</h3>
    </div>
    <form method="post" class="fy-form-grid" style="margin-bottom:1.5rem;align-items:end;">
        <?= csrfField() ?>
        <input type="hidden" name="action" value="save_tariff">
        <div class="fy-field"><label>Code *</label><input type="text" name="code" required placeholder="1000"></div>
        <div class="fy-field"><label>Omschrijving *</label><input type="text" name="description" required placeholder="Zitting fysiotherapie"></div>
        <div class="fy-field"><label>Bedrag (€) *</label><input type="number" name="amount" min="0" step="0.01" required></div>
        <div class="fy-field"><button type="submit" class="fy-btn fy-btn--primary">Tarief toevoegen</button></div>
    </form>
    <div style="overflow-x:auto;">
        <table class="fy-table">
            <thead><tr><th>Code</th><th>Omschrijving</th><th>Bedrag</th><th>Status</th><th>Actie</th></tr></thead>
            <tbody>
            <?php foreach ($tariffs as $t): ?>
                <tr>
                    <td style="font-family:monospace;"><?= e($t['code']) ?></td>
                    <td><?= e($t['description']) ?></td>
                    <td><?= nl_euro((float) $t['amount']) ?></td>
                    <td><?= (int) $t['active'] === 1 ? '<span class="fy-badge fy-badge--mint">Actief</span>' : '<span class="fy-badge fy-badge--muted">Inactief</span>' ?></td>
                    <td>
                        <form method="post" style="display:inline;">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="toggle_tariff">
                            <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
                            <button type="submit" class="fy-btn fy-btn--ghost fy-btn--sm"><?= (int) $t['active'] === 1 ? 'Deactiveren' : 'Activeren' ?></button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>

<?php renderAdminEnd(); ?>
