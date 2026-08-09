<?php
declare(strict_types=1);

require_once __DIR__ . '/assets/icons.php';

ini_set('session.cookie_httponly', '1');
ini_set('session.cookie_samesite', 'Lax');
ini_set('session.use_strict_mode', '1');
$__https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || (($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https');
if ($__https) {
    ini_set('session.cookie_secure', '1');
}
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Nooit interne foutdetails (paden, SQL, stacktraces) tonen aan de bezoeker —
// wel loggen voor onszelf. display_errors staat hieronder ook al uit via php.ini
// in de Dockerfile; deze handler is de laatste vangnet-laag.
set_exception_handler(static function (Throwable $e): void {
    error_log('[fysioflow] Onafgehandelde fout: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    if (!headers_sent()) {
        http_response_code(500);
    }
    echo '<!DOCTYPE html><html lang="nl"><head><meta charset="UTF-8"><title>Er ging iets mis</title></head>'
        . '<body style="font-family:sans-serif;text-align:center;padding:4rem;">'
        . '<h1>Er ging iets mis</h1><p>Probeer het later opnieuw.</p></body></html>';
});

define('DB_HOST', 'y11ovnrne4yk4p9zbhe39tti');
define('DB_NAME', 'demos');
define('DB_USER', 'mysql');
define('DB_PASS', '23ns613Dyo1vgiAOQCt2ABFZzujOsxuyROvqNk4unUoZxWpwN9nIPrMNTt4QFkzG');
define('BASE', '/fysioflow');
define('DEMO_RESET_MINUTES', 30);
define('PRACTICE_NAME', 'Fysiopraktijk Vitaal');
define('AGENDA_OPEN_HOUR', 8);
define('AGENDA_CLOSE_HOUR', 18);

function getDb(): PDO
{
    static $pdo = null;
    if ($pdo === null) {
        $dsn = 'mysql:host=' . DB_HOST . ';dbname=' . DB_NAME . ';charset=utf8mb4';
        $pdo = new PDO($dsn, DB_USER, DB_PASS, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }
    return $pdo;
}

function e(string $v): string
{
    return htmlspecialchars($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function nl_euro(float $v): string
{
    return '€ ' . number_format($v, 2, ',', '.');
}

/** Telt minuten op bij een "HH:MM"-tijdstring, met correcte overloop naar het volgende uur. */
function fy_add_minutes(string $time, int $minutes): string
{
    $total = ((int) substr($time, 0, 2)) * 60 + (int) substr($time, 3, 2) + $minutes;
    $total = (($total % 1440) + 1440) % 1440;
    return sprintf('%02d:%02d', intdiv($total, 60), $total % 60);
}

function nl_datum(string $ymd): string
{
    $maanden = ['jan', 'feb', 'mrt', 'apr', 'mei', 'jun', 'jul', 'aug', 'sep', 'okt', 'nov', 'dec'];
    $ts = strtotime($ymd);
    return (int) date('j', $ts) . ' ' . $maanden[(int) date('n', $ts) - 1] . ' ' . date('Y', $ts);
}

function generateCSRFToken(): string
{
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

function csrfField(): string
{
    return '<input type="hidden" name="csrf_token" value="' . e(generateCSRFToken()) . '">';
}

function verifyCSRF(): void
{
    $token = $_POST['csrf_token'] ?? '';
    if (empty($token) || !hash_equals($_SESSION['csrf_token'] ?? '', $token)) {
        http_response_code(403);
        exit('Ongeldige aanvraag.');
    }
}

function clientIp(): string
{
    return (string) ($_SERVER['REMOTE_ADDR'] ?? '0.0.0.0');
}

/* ==================== Authenticatie & rollen (RBAC) ==================== */

function isLoggedIn(): bool
{
    return !empty($_SESSION['fysio_user']);
}

function currentUser(): ?array
{
    return $_SESSION['fysio_user'] ?? null;
}

function currentRole(): string
{
    return (string) ($_SESSION['fysio_user']['role'] ?? '');
}

function requireAuth(): void
{
    if (!isLoggedIn()) {
        header('Location: ' . BASE . '/login.php');
        exit;
    }
}

function requireRole(array $roles): void
{
    requireAuth();
    if (!in_array(currentRole(), $roles, true)) {
        http_response_code(403);
        exit('Geen toegang tot deze pagina met je huidige rol.');
    }
}

function roleLabel(string $role): string
{
    return match ($role) {
        'fysiotherapeut' => 'Fysiotherapeut',
        'praktijkmanager' => 'Praktijkmanager',
        'beheerder' => 'Beheerder',
        default => ucfirst($role),
    };
}

/** Praktijkmanager en beheerder zien/beheren de volledige praktijk (agenda, patiënten, facturatie). */
function canManagePractice(): bool
{
    return in_array(currentRole(), ['praktijkmanager', 'beheerder'], true);
}

/** Alleen de behandelend fysiotherapeut mag klinische inhoud schrijven (behandelplan/SOEP/huiswerk toewijzen). */
function canWriteClinical(): bool
{
    return currentRole() === 'fysiotherapeut';
}

/**
 * Mag de ingelogde gebruiker dit patiëntdossier zien/bewerken? Praktijkmanager/beheerder: altijd.
 * Fysiotherapeut: alleen als hij/zij hoofdbehandelaar is, of ooit een afspraak/behandelplan met
 * deze patiënt heeft gehad — voorkomt dat een therapeut in andermans dossiers kan struinen.
 */
function canAccessPatient(PDO $db, int $patientId, array $user): bool
{
    if (in_array($user['role'], ['praktijkmanager', 'beheerder'], true)) {
        return true;
    }
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM fysio_patients p
         LEFT JOIN fysio_appointments a ON a.patient_id = p.id AND a.therapist_id = ?
         LEFT JOIN fysio_treatment_plans t ON t.patient_id = p.id AND t.therapist_id = ?
         WHERE p.id = ? AND (p.primary_therapist_id = ? OR a.id IS NOT NULL OR t.id IS NOT NULL)'
    );
    $stmt->execute([$user['id'], $user['id'], $patientId, $user['id']]);
    return (int) $stmt->fetchColumn() > 0;
}

/* ==================== Rate limiting & brute-force-bescherming ==================== */

/** Anti-abuse rate limiting voor de publieke aanvraagpagina (anoniem bereikbaar, geen sessiebeperking). */
function checkAndLogRequestAttempt(PDO $db, string $ip, int $max = 8, int $windowMinutes = 60): bool
{
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM fysio_rate_limits WHERE ip = ? AND created_at >= NOW() - INTERVAL ? MINUTE'
    );
    $stmt->execute([$ip, $windowMinutes]);
    if ((int) $stmt->fetchColumn() >= $max) {
        return false;
    }
    $db->prepare('INSERT INTO fysio_rate_limits (ip) VALUES (?)')->execute([$ip]);
    return true;
}

/** Brute-force-bescherming voor de staff-login: telt recente mislukte pogingen per e-mailadres. */
function recentLoginFailures(PDO $db, string $email, int $windowMinutes = 15): int
{
    $stmt = $db->prepare(
        'SELECT COUNT(*) FROM fysio_login_attempts WHERE email = ? AND created_at >= NOW() - INTERVAL ? MINUTE'
    );
    $stmt->execute([$email, $windowMinutes]);
    return (int) $stmt->fetchColumn();
}

function logLoginFailure(PDO $db, string $email, string $ip): void
{
    $db->prepare('INSERT INTO fysio_login_attempts (email, ip) VALUES (?, ?)')->execute([$email, $ip]);
}

function clearLoginFailures(PDO $db, string $email): void
{
    $db->prepare('DELETE FROM fysio_login_attempts WHERE email = ?')->execute([$email]);
}

/* ==================== Schema + demo-data ==================== */

/** Reserveert een agenda-slot voor seedDemoData(); geeft false als het al bezet is voor deze therapeut. */
function fy_reserve_slot(array &$used, int $therapistId, string $date, string $time): bool
{
    $key = $therapistId . '|' . $date . '|' . $time;
    if (isset($used[$key])) {
        return false;
    }
    $used[$key] = true;
    return true;
}

function initDatabase(PDO $db): void
{
    $db->exec("CREATE TABLE IF NOT EXISTS fysio_users (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(150) NOT NULL,
        email VARCHAR(150) NOT NULL UNIQUE,
        password VARCHAR(255) NOT NULL,
        role ENUM('fysiotherapeut','praktijkmanager','beheerder') NOT NULL DEFAULT 'fysiotherapeut',
        specialization VARCHAR(150) DEFAULT '',
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS fysio_patients (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(150) NOT NULL,
        email VARCHAR(150) DEFAULT '',
        phone VARCHAR(30) DEFAULT '',
        date_of_birth DATE DEFAULT NULL,
        insurer VARCHAR(150) DEFAULT '',
        insurance_number VARCHAR(50) DEFAULT '',
        referral_source VARCHAR(150) DEFAULT '',
        referral_reason VARCHAR(255) DEFAULT '',
        primary_therapist_id INT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (primary_therapist_id) REFERENCES fysio_users(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS fysio_appointment_series (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id INT NOT NULL,
        therapist_id INT NOT NULL,
        start_date DATE NOT NULL,
        time VARCHAR(5) NOT NULL,
        total_sessions INT NOT NULL DEFAULT 1,
        interval_weeks INT NOT NULL DEFAULT 1,
        notes VARCHAR(255) DEFAULT '',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (patient_id) REFERENCES fysio_patients(id) ON DELETE CASCADE,
        FOREIGN KEY (therapist_id) REFERENCES fysio_users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS fysio_treatment_plans (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id INT NOT NULL,
        therapist_id INT NOT NULL,
        complaint VARCHAR(500) NOT NULL,
        goals VARCHAR(500) DEFAULT '',
        measure_label VARCHAR(80) NOT NULL DEFAULT 'Pijnscore (NPRS 0-10)',
        status ENUM('actief','afgerond','gestaakt') NOT NULL DEFAULT 'actief',
        started_at DATE NOT NULL,
        target_sessions INT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (patient_id) REFERENCES fysio_patients(id) ON DELETE CASCADE,
        FOREIGN KEY (therapist_id) REFERENCES fysio_users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS fysio_appointments (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id INT NOT NULL,
        therapist_id INT NOT NULL,
        treatment_plan_id INT DEFAULT NULL,
        series_id INT DEFAULT NULL,
        appt_date DATE NOT NULL,
        start_time VARCHAR(5) NOT NULL,
        end_time VARCHAR(5) NOT NULL,
        type ENUM('intake','vervolgsessie','evaluatie') NOT NULL DEFAULT 'vervolgsessie',
        status ENUM('bevestigd','afgerond','geannuleerd','no_show') NOT NULL DEFAULT 'bevestigd',
        notes VARCHAR(500) DEFAULT '',
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (patient_id) REFERENCES fysio_patients(id) ON DELETE CASCADE,
        FOREIGN KEY (therapist_id) REFERENCES fysio_users(id) ON DELETE CASCADE,
        FOREIGN KEY (treatment_plan_id) REFERENCES fysio_treatment_plans(id) ON DELETE SET NULL,
        FOREIGN KEY (series_id) REFERENCES fysio_appointment_series(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS fysio_sessions (
        id INT AUTO_INCREMENT PRIMARY KEY,
        appointment_id INT NOT NULL UNIQUE,
        treatment_plan_id INT DEFAULT NULL,
        subjective TEXT,
        objective TEXT,
        evaluation TEXT,
        plan TEXT,
        measure_value DECIMAL(4,1) DEFAULT NULL,
        created_by INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (appointment_id) REFERENCES fysio_appointments(id) ON DELETE CASCADE,
        FOREIGN KEY (treatment_plan_id) REFERENCES fysio_treatment_plans(id) ON DELETE SET NULL,
        FOREIGN KEY (created_by) REFERENCES fysio_users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS fysio_exercises (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(150) NOT NULL,
        description VARCHAR(500) DEFAULT '',
        category VARCHAR(80) NOT NULL DEFAULT 'Algemeen',
        icon_key VARCHAR(30) NOT NULL DEFAULT 'dumbbell',
        recommended_sets INT NOT NULL DEFAULT 3,
        recommended_reps INT NOT NULL DEFAULT 10,
        active TINYINT(1) NOT NULL DEFAULT 1,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS fysio_patient_exercises (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id INT NOT NULL,
        exercise_id INT NOT NULL,
        treatment_plan_id INT DEFAULT NULL,
        assigned_by INT NOT NULL,
        sets INT NOT NULL,
        reps INT NOT NULL,
        frequency_per_week INT NOT NULL DEFAULT 3,
        notes VARCHAR(255) DEFAULT '',
        active TINYINT(1) NOT NULL DEFAULT 1,
        assigned_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (patient_id) REFERENCES fysio_patients(id) ON DELETE CASCADE,
        FOREIGN KEY (exercise_id) REFERENCES fysio_exercises(id) ON DELETE CASCADE,
        FOREIGN KEY (treatment_plan_id) REFERENCES fysio_treatment_plans(id) ON DELETE SET NULL,
        FOREIGN KEY (assigned_by) REFERENCES fysio_users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS fysio_tariffs (
        id INT AUTO_INCREMENT PRIMARY KEY,
        code VARCHAR(20) NOT NULL,
        description VARCHAR(150) NOT NULL,
        amount DECIMAL(8,2) NOT NULL,
        active TINYINT(1) NOT NULL DEFAULT 1
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS fysio_invoices (
        id INT AUTO_INCREMENT PRIMARY KEY,
        patient_id INT NOT NULL,
        appointment_id INT DEFAULT NULL,
        tariff_id INT DEFAULT NULL,
        treatment_code VARCHAR(20) NOT NULL,
        description VARCHAR(255) NOT NULL,
        amount DECIMAL(8,2) NOT NULL,
        insurer VARCHAR(150) DEFAULT '',
        claim_status ENUM('open','ingediend','geaccepteerd','afgewezen') NOT NULL DEFAULT 'open',
        submitted_at DATETIME DEFAULT NULL,
        created_by INT NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (patient_id) REFERENCES fysio_patients(id) ON DELETE CASCADE,
        FOREIGN KEY (appointment_id) REFERENCES fysio_appointments(id) ON DELETE SET NULL,
        FOREIGN KEY (tariff_id) REFERENCES fysio_tariffs(id) ON DELETE SET NULL,
        FOREIGN KEY (created_by) REFERENCES fysio_users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS fysio_claim_log (
        id INT AUTO_INCREMENT PRIMARY KEY,
        invoice_id INT NOT NULL,
        message VARCHAR(255) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (invoice_id) REFERENCES fysio_invoices(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS fysio_appointment_requests (
        id INT AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(150) NOT NULL,
        email VARCHAR(150) NOT NULL,
        phone VARCHAR(30) DEFAULT '',
        complaint VARCHAR(500) NOT NULL,
        preferred_period VARCHAR(150) DEFAULT '',
        status ENUM('nieuw','ingepland','afgewezen') NOT NULL DEFAULT 'nieuw',
        staff_notes VARCHAR(500) DEFAULT '',
        linked_patient_id INT DEFAULT NULL,
        linked_appointment_id INT DEFAULT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (linked_patient_id) REFERENCES fysio_patients(id) ON DELETE SET NULL,
        FOREIGN KEY (linked_appointment_id) REFERENCES fysio_appointments(id) ON DELETE SET NULL
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS fysio_settings (
        id INT PRIMARY KEY DEFAULT 1,
        practice_name VARCHAR(150) DEFAULT 'Fysiopraktijk Vitaal',
        practice_address VARCHAR(255) DEFAULT '',
        practice_phone VARCHAR(30) DEFAULT '',
        last_reset DATETIME
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS fysio_login_attempts (
        id INT AUTO_INCREMENT PRIMARY KEY,
        email VARCHAR(150) NOT NULL,
        ip VARCHAR(45) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (email, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $db->exec("CREATE TABLE IF NOT EXISTS fysio_rate_limits (
        id INT AUTO_INCREMENT PRIMARY KEY,
        ip VARCHAR(45) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
        INDEX (ip, created_at)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");

    $row = $db->query('SELECT last_reset FROM fysio_settings WHERE id = 1')->fetch();
    if (!$row) {
        $db->exec("INSERT INTO fysio_settings (id, practice_name, last_reset) VALUES (1, " . $db->quote(PRACTICE_NAME) . ", NULL)");
    }
    // Vergelijking bewust volledig in MySQL (last_reset vs NOW()) i.p.v. PHP's time() tegen een via
    // strtotime() geparste MySQL-string: PHP en de MySQL-container kunnen een andere tijdzone
    // hebben, wat die tweede aanpak onbetrouwbaar maakt (kan resets stil laten mislukken).
    $needsReset = (bool) $db->query(
        'SELECT (last_reset IS NULL OR last_reset < NOW() - INTERVAL ' . DEMO_RESET_MINUTES . ' MINUTE) FROM fysio_settings WHERE id = 1'
    )->fetchColumn();

    if ($needsReset) {
        seedDemoData($db);
        $db->exec('UPDATE fysio_settings SET last_reset = NOW() WHERE id = 1');
    }
}

function seedDemoData(PDO $db): void
{
    $db->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ([
        'fysio_claim_log', 'fysio_invoices', 'fysio_tariffs', 'fysio_patient_exercises', 'fysio_exercises',
        'fysio_sessions', 'fysio_appointments', 'fysio_appointment_series', 'fysio_treatment_plans',
        'fysio_appointment_requests', 'fysio_patients', 'fysio_users',
        'fysio_login_attempts', 'fysio_rate_limits',
    ] as $t) {
        $db->exec("TRUNCATE TABLE $t");
    }
    $db->exec('SET FOREIGN_KEY_CHECKS=1');

    // ── Staff — 6 accounts, 1 per rol als demo-inlog + 4 fysiotherapeuten met eigen specialisatie ──
    $staff = [
        ['Marieke Hendriks', 'marieke@fysiovitaal.nl', 'beheerder', 'Praktijkhouder'],
        ['Tom de Boer', 'tom@fysiovitaal.nl', 'praktijkmanager', 'Receptie/planning'],
        ['Sanne Verhoeven', 'sanne@fysiovitaal.nl', 'fysiotherapeut', 'Manuele therapie'],
        ['Daan Willems', 'daan@fysiovitaal.nl', 'fysiotherapeut', 'Sportfysiotherapie'],
        ['Nora El Idrissi', 'nora@fysiovitaal.nl', 'fysiotherapeut', 'Bekkenfysiotherapie'],
        ['Bram Kuiper', 'bram@fysiovitaal.nl', 'fysiotherapeut', 'Geriatriefysiotherapie'],
    ];
    $stmt = $db->prepare('INSERT INTO fysio_users (name, email, password, role, specialization) VALUES (?, ?, ?, ?, ?)');
    foreach ($staff as $s) {
        $stmt->execute([$s[0], $s[1], password_hash('demo123', PASSWORD_DEFAULT), $s[2], $s[3]]);
    }
    $therapistIds = array_values($db->query(
        "SELECT id FROM fysio_users WHERE role = 'fysiotherapeut' ORDER BY id"
    )->fetchAll(PDO::FETCH_COLUMN));
    $staffIdByEmail = [];
    foreach ($db->query('SELECT id, email FROM fysio_users')->fetchAll() as $row) {
        $staffIdByEmail[$row['email']] = (int) $row['id'];
    }

    // ── Patiënten (16) — round-robin over de 4 therapeuten, elk met een klacht/doel voor het
    // bijbehorende behandelplan hieronder ──
    $insurers = ['Zilveren Kruis', 'VGZ', 'CZ', 'Menzis', 'ONVZ', 'DSW'];
    $patientsData = [
        ['Els Bakker', 'Huisarts J. de Vries', 'Lage rugklachten', 'Chronische lage rugpijn, uitstralend naar linkerbeen', 'Pijnvrij traplopen, weer kunnen hardlopen', 'Pijnscore (NPRS 0-10)'],
        ['Kevin Jansen', 'Orthopeed, ZGT', 'Knieblessure na sporten', 'Voorste kruisband-revalidatie na operatie', 'Volledige mobiliteit knie, hervatten voetbaltraining', 'Mobiliteitsscore (0-10)'],
        ['Fenna de Groot', 'Huisarts M. Bakker', 'Nekklachten na whiplash', 'Nekpijn en hoofdpijn na auto-ongeval', 'Pijnvrije nekrotatie, geen hoofdpijn meer', 'Pijnscore (NPRS 0-10)'],
        ['Youssef Amrani', 'Huisarts A. Jansen', 'Schouderklachten', 'Impingement rechterschouder, pijn bij heffen', 'Schouder pijnvrij boven 90 graden heffen', 'Mobiliteitsscore (0-10)'],
        ['Lotte Smit', 'Huisarts J. de Vries', 'Bekkeninstabiliteit', 'Bekkeninstabiliteit na zwangerschap', 'Stabiel lopen zonder bekkenband', 'Pijnscore (NPRS 0-10)'],
        ['Ruben Mulder', 'Orthopeed, Isala', 'Enkelblessure', 'Herhaaldelijke enkeldistorsies, instabiliteit', 'Stabiele enkel, hervatten hardlopen', 'Mobiliteitsscore (0-10)'],
        ['Anouk Peters', 'Huisarts M. Bakker', 'Lage rugklachten', 'Hernia L4-L5, uitstraling been', 'Pijnvrij zitten tijdens werkdag', 'Pijnscore (NPRS 0-10)'],
        ['Milan de Wit', 'Huisarts A. Jansen', 'Tennisarm', 'Laterale epicondylitis rechts', 'Pijnvrij tillen en typen', 'Pijnscore (NPRS 0-10)'],
        ['Sophie van Dijk', 'Reumatoloog, Isala', 'Gewrichtsklachten', 'Artrose knieën, stijfheid en pijn bij lopen', 'Langer kunnen lopen zonder pijn', 'Mobiliteitsscore (0-10)'],
        ['Thijs Bos', 'Huisarts J. de Vries', 'Rugklachten na tillen', 'Acute lage rugpijn na verkeerd tillen', 'Volledig pijnvrij bukken en tillen', 'Pijnscore (NPRS 0-10)'],
        ['Iris Hermans', 'Huisarts M. Bakker', 'Nekklachten', 'Nek- en schouderspanning door beeldschermwerk', 'Ontspannen nek, geen spanningshoofdpijn', 'Pijnscore (NPRS 0-10)'],
        ['Sem Vermeer', 'Orthopeed, ZGT', 'Knieoperatie-revalidatie', 'Meniscusoperatie, revalidatietraject', 'Volledige kniefunctie, hervatten hardlopen', 'Mobiliteitsscore (0-10)'],
        ['Naomi Scholten', 'Huisarts A. Jansen', 'Bekkenklachten', 'Bekkenpijn tijdens zwangerschap', 'Pijnvrij lopen en traplopen', 'Pijnscore (NPRS 0-10)'],
        ['Bas Kramer', 'Huisarts J. de Vries', 'Schouderklachten', 'Frozen shoulder links, sterk beperkte mobiliteit', 'Schouder weer volledig kunnen bewegen', 'Mobiliteitsscore (0-10)'],
        ['Julia Dekker', 'Huisarts M. Bakker', 'Lage rugklachten', 'Aspecifieke lage rugpijn door zittend werk', 'Pijnvrije werkdag, betere houding', 'Pijnscore (NPRS 0-10)'],
        ['Niels Postma', 'Geriater, Isala', 'Valpreventie/mobiliteit', 'Verminderde balans en spierkracht op leeftijd', 'Veilig en zelfstandig lopen', 'Mobiliteitsscore (0-10)'],
    ];
    $patientIns = $db->prepare(
        'INSERT INTO fysio_patients (name, email, phone, date_of_birth, insurer, insurance_number, referral_source, referral_reason, primary_therapist_id) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $patientIds = [];
    $patientsByTherapist = []; // therapistId => [patientId, ...] — gebruikt hieronder zodat losse
    // afspraken hoofdzakelijk bij de eigen patiënten van een therapeut horen (anders wordt de
    // canAccessPatient()-scope in de praktijk onzichtbaar: bij volledig willekeurige toewijzing
    // krijgt iedere therapeut al snel via een "losse afspraak" een band met bijna elke patiënt).
    foreach ($patientsData as $i => $p) {
        $slug = strtolower(str_replace(' ', '.', $p[0]));
        $dob = date('Y-m-d', strtotime('-' . random_int(22, 78) . ' years -' . random_int(0, 340) . ' days'));
        $therapistId = $therapistIds[$i % count($therapistIds)];
        $patientIns->execute([
            $p[0],
            $slug . '@voorbeeld.nl',
            '06-' . random_int(10000000, 99999999),
            $dob,
            $insurers[array_rand($insurers)],
            'INS' . random_int(100000, 999999),
            $p[1],
            $p[2],
            $therapistId,
        ]);
        $newPatientId = (int) $db->lastInsertId();
        $patientIds[] = $newPatientId;
        $patientsByTherapist[$therapistId][] = $newPatientId;
    }

    // ── Oefeningenbibliotheek (14) ──
    $exercises = [
        ['Pendelen (Codman)', 'Ontspannen slingerbeweging van de arm om de schouder los te maken.', 'Schouder', 'dumbbell', 3, 15],
        ['Scapula-retractie met band', 'Schouderbladen naar elkaar toe trekken met weerstandsband.', 'Schouder', 'dumbbell', 3, 12],
        ['Buitenwaartse rotatie met theraband', 'Onderarm naar buiten draaien tegen weerstand, elleboog tegen het lichaam.', 'Schouder', 'dumbbell', 3, 12],
        ['Cat-cow', 'Afwisselend bol en hol maken van de rug op handen en knieën.', 'Onderrug', 'activity', 2, 10],
        ['Bekkenkanteling', 'Bekken voorover en achterover kantelen in rugligging.', 'Onderrug', 'activity', 3, 12],
        ['Brug (bridging)', 'Bekken optillen vanuit rugligging, voeten plat op de grond.', 'Onderrug', 'dumbbell', 3, 12],
        ['Quadriceps aanspannen (isometrisch)', 'Bovenbeenspier aanspannen met been gestrekt, been niet bewegen.', 'Knie', 'activity', 3, 10],
        ['Step-ups', 'Op- en afstappen op een opstapje, gecontroleerd.', 'Knie', 'dumbbell', 3, 10],
        ['Halve squat tegen de muur', 'Rug tegen de muur, knieën buigen tot halverwege, vasthouden.', 'Knie', 'dumbbell', 3, 10],
        ['Chin tuck', 'Kin intrekken zonder hoofd te kantelen, nek verlengen.', 'Nek', 'activity', 3, 10],
        ['Nekrotatie rekoefening', 'Hoofd langzaam naar links en rechts draaien, rek vasthouden.', 'Nek', 'activity', 2, 8],
        ['Planking', 'Romp stabiel houden in plankpositie op onderarmen.', 'Core', 'dumbbell', 3, 1],
        ['Dead bug', 'Tegenoverliggende arm en been strekken in rugligging, romp stabiel.', 'Core', 'dumbbell', 3, 10],
        ['Eenbenig staan', 'Balans oefenen door op één been te staan, evt. met steun.', 'Balans', 'activity', 3, 1],
    ];
    $exIns = $db->prepare('INSERT INTO fysio_exercises (name, description, category, icon_key, recommended_sets, recommended_reps) VALUES (?, ?, ?, ?, ?, ?)');
    $exerciseIds = [];
    foreach ($exercises as $ex) {
        $exIns->execute($ex);
        $exerciseIds[$ex[2]][] = (int) $db->lastInsertId();
    }

    // ── Tarieven (6, fictieve demo-codes) ──
    $tariffs = [
        ['1000', 'Zitting fysiotherapie', 38.50],
        ['1001', 'Zitting manuele therapie', 52.00],
        ['1002', 'Screening + intake', 65.00],
        ['1004', 'Eenmalig fysiotherapeutisch onderzoek', 70.00],
        ['1200', 'Toeslag aan-huis-behandeling', 18.00],
        ['1300', 'Lange zitting complexe zorg', 58.00],
    ];
    $tariffIns = $db->prepare('INSERT INTO fysio_tariffs (code, description, amount) VALUES (?, ?, ?)');
    foreach ($tariffs as $t) {
        $tariffIns->execute($t);
    }
    $tariffIds = array_values($db->query('SELECT id FROM fysio_tariffs')->fetchAll(PDO::FETCH_COLUMN));

    // ── Behandelplannen (12) + hun sessiereeks (afspraak + sessieverslag per sessie) ──
    // Elk plan koppelt exact aan de klacht/doelen die bij de patiënt op dezelfde index staan.
    // De laatste 4 patiënten (index 12-15) krijgen bewust GEEN behandelplan — zij hebben alleen
    // losse afspraken, zodat niet elke patiënt "in traject" is (realistischer mix).
    $appointmentIns = $db->prepare(
        'INSERT INTO fysio_appointments (patient_id, therapist_id, treatment_plan_id, series_id, appt_date, start_time, end_time, type, status, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $sessionIns = $db->prepare(
        'INSERT INTO fysio_sessions (appointment_id, treatment_plan_id, subjective, objective, evaluation, plan, measure_value, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $planIns = $db->prepare(
        'INSERT INTO fysio_treatment_plans (patient_id, therapist_id, complaint, goals, measure_label, status, started_at, target_sessions) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );

    $subjectivePool = [
        'Patiënt geeft aan dat de klachten iets zijn afgenomen sinds vorige keer.',
        'Patiënt ervaart nog steeds pijn bij belasting, maar minder dan bij intake.',
        'Patiënt heeft de huisoefeningen trouw uitgevoerd, voelt zich sterker.',
        'Patiënt meldt een goede dag, weinig klachten vandaag.',
        'Patiënt geeft aan af en toe terugval te ervaren na langere belasting.',
    ];
    $objectivePool = [
        'Mobiliteit toegenomen t.o.v. vorige sessie, bewegingsuitslag verbeterd.',
        'Spierkracht en stabiliteit zichtbaar verbeterd bij functionele test.',
        'Nog lichte bewegingsbeperking, wel minder compensatiepatronen zichtbaar.',
        'Houding en belastbaarheid tijdens oefeningen duidelijk verbeterd.',
        'Palpatie toont verminderde spanning t.o.v. vorige behandeling.',
    ];
    $evaluationPool = [
        'Behandeling verloopt volgens plan, voortgang zichtbaar richting doel.',
        'Sneller herstel dan verwacht, oefenprogramma kan opgebouwd worden.',
        'Voortgang conform verwachting, doorgaan met huidige aanpak.',
        'Lichte stagnatie deze week, aanpak licht bijgesteld.',
    ];
    $planTextPool = [
        'Volgende sessie opbouwen in intensiteit, huisoefeningen uitbreiden.',
        'Doorgaan met huidig oefenprogramma, extra aandacht voor houding.',
        'Belasting geleidelijk opvoeren richting functioneel niveau.',
        'Evaluatie inplannen bij volgende sessie, doelen herzien indien nodig.',
    ];

    $today = new DateTimeImmutable('today');
    $usedApptSlots = []; // "therapistId|date|time" => true, voorkomt dubbele boekingen bij eenzelfde therapeut

    $planCount = 0;
    foreach ($patientsData as $i => $p) {
        if ($i >= 12) {
            continue; // laatste 4 patiënten bewust zonder behandelplan (zie comment hierboven)
        }
        $patientId = $patientIds[$i];
        $therapistId = $therapistIds[$i % count($therapistIds)];
        $complaint = $p[3];
        $goals = $p[4];
        $measureLabel = $p[5];
        $isPain = str_starts_with($measureLabel, 'Pijnscore');
        $targetSessions = random_int(6, 9);
        $startedDaysAgo = random_int(35, 60);
        $startedAt = $today->modify("-{$startedDaysAgo} days");
        $status = $i < 2 ? 'afgerond' : 'actief'; // 2 afgeronde trajecten voor variatie

        $planIns->execute([$patientId, $therapistId, $complaint, $goals, $measureLabel, $status, $startedAt->format('Y-m-d'), $targetSessions]);
        $planId = (int) $db->lastInsertId();
        $planCount++;

        // Startwaarde: pijnscore hoog (6-9, moet dalen), mobiliteitsscore laag (1-3, moet stijgen).
        $value = $isPain ? (float) random_int(6, 9) : (float) random_int(1, 3);
        $sessionsToLog = $status === 'afgerond' ? $targetSessions : random_int(3, $targetSessions - 1);
        $intervalDays = intdiv($startedDaysAgo, max(1, $targetSessions));

        for ($s = 0; $s < $sessionsToLog; $s++) {
            $daysAgo = $startedDaysAgo - ($s * $intervalDays);
            if ($daysAgo < 0) {
                $daysAgo = 0;
            }
            $apptDate = $today->modify("-{$daysAgo} days");
            // Sla weekend over, schuif naar vrijdag.
            $dow = (int) $apptDate->format('N');
            if ($dow >= 6) {
                $apptDate = $apptDate->modify('-' . ($dow - 5) . ' days');
            }
            $hour = random_int(AGENDA_OPEN_HOUR, AGENDA_CLOSE_HOUR - 1);
            $minute = [0, 30][array_rand([0, 30])];
            $time = sprintf('%02d:%02d', $hour, $minute);
            $dateStr = $apptDate->format('Y-m-d');
            $tries = 0;
            while (!fy_reserve_slot($usedApptSlots, $therapistId, $dateStr, $time) && $tries < 10) {
                $minute = ($minute + 30) % 60;
                if ($minute === 0) {
                    $hour++;
                }
                $time = sprintf('%02d:%02d', min($hour, AGENDA_CLOSE_HOUR - 1), $minute);
                $tries++;
            }
            $endTime = fy_add_minutes($time, 30);
            $type = $s === 0 ? 'intake' : 'vervolgsessie';

            $appointmentIns->execute([$patientId, $therapistId, $planId, null, $dateStr, $time, $endTime, $type, 'afgerond', '']);
            $apptId = (int) $db->lastInsertId();

            // Meetwaarde: dalend voor pijn, stijgend voor mobiliteit, met een bodem/plafond.
            if ($isPain) {
                $value = max(0.5, $value - (random_int(3, 8) / 10));
            } else {
                $value = min(9.5, $value + (random_int(4, 9) / 10));
            }
            $sessionIns->execute([
                $apptId,
                $planId,
                $subjectivePool[array_rand($subjectivePool)],
                $objectivePool[array_rand($objectivePool)],
                $evaluationPool[array_rand($evaluationPool)],
                $planTextPool[array_rand($planTextPool)],
                round($value, 1),
                $therapistId,
            ]);
        }

        // Actief plan: nog 1-2 toekomstige vervolgsessies inplannen (bevestigd, nog geen verslag).
        if ($status === 'actief') {
            for ($f = 1; $f <= random_int(1, 2); $f++) {
                $apptDate = $today->modify('+' . ($f * 7) . ' days');
                $dow = (int) $apptDate->format('N');
                if ($dow >= 6) {
                    $apptDate = $apptDate->modify('+' . (8 - $dow) . ' days');
                }
                $hour = random_int(AGENDA_OPEN_HOUR, AGENDA_CLOSE_HOUR - 1);
                $time = sprintf('%02d:%02d', $hour, [0, 30][array_rand([0, 30])]);
                $dateStr = $apptDate->format('Y-m-d');
                if (!fy_reserve_slot($usedApptSlots, $therapistId, $dateStr, $time)) {
                    continue;
                }
                $endTime = fy_add_minutes($time, 30);
                $appointmentIns->execute([$patientId, $therapistId, $planId, null, $dateStr, $time, $endTime, 'vervolgsessie', 'bevestigd', '']);
            }
        }
    }

    // ── Afspraakseries (3) — "elke [dag] om [tijd], N sessies", los van de behandelplan-sessies
    // hierboven, om de serie-functionaliteit in de agenda expliciet te tonen ──
    $seriesIns = $db->prepare(
        'INSERT INTO fysio_appointment_series (patient_id, therapist_id, start_date, time, total_sessions, interval_weeks, notes) VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $seriesPlan = [
        [12, 0, 'dinsdag', '10:00', 8, 1, 'Wekelijkse controle na afronding traject'],
        [13, 1, 'donderdag', '14:30', 6, 1, 'Opbouwtraject sportrevalidatie'],
        [14, 2, 'maandag', '09:00', 4, 2, 'Tweewekelijkse nazorg'],
    ];
    $weekdayNums = ['maandag' => 1, 'dinsdag' => 2, 'woensdag' => 3, 'donderdag' => 4, 'vrijdag' => 5];
    foreach ($seriesPlan as [$patientIdx, $therapistIdx, $dayName, $time, $total, $intervalWeeks, $notes]) {
        $patientId = $patientIds[$patientIdx];
        $therapistId = $therapistIds[$therapistIdx];
        $targetDow = $weekdayNums[$dayName];
        $startDate = $today;
        $curDow = (int) $startDate->format('N');
        $diff = ($targetDow - $curDow + 7) % 7;
        $startDate = $startDate->modify("+{$diff} days");

        $seriesIns->execute([$patientId, $therapistId, $startDate->format('Y-m-d'), $time, $total, $intervalWeeks, $notes]);
        $seriesId = (int) $db->lastInsertId();

        for ($s = 0; $s < $total; $s++) {
            $apptDate = $startDate->modify('+' . ($s * 7 * $intervalWeeks) . ' days');
            $dateStr = $apptDate->format('Y-m-d');
            if (!fy_reserve_slot($usedApptSlots, $therapistId, $dateStr, $time)) {
                continue;
            }
            $endTime = fy_add_minutes($time, 30);
            $status = $apptDate < $today ? 'afgerond' : 'bevestigd';
            $appointmentIns->execute([$patientId, $therapistId, null, $seriesId, $dateStr, $time, $endTime, 'vervolgsessie', $status, '']);
        }
    }

    // ── Losse afspraken zonder behandelplan — vult de agenda over -14/+14 dagen verder aan met
    // een realistische dichtheid (2-5 per therapeut per werkdag) ──
    $statusPoolPast = ['afgerond', 'afgerond', 'afgerond', 'no_show', 'geannuleerd'];
    for ($dayOffset = -14; $dayOffset <= 14; $dayOffset++) {
        $date = $today->modify("{$dayOffset} days");
        $dow = (int) $date->format('N');
        if ($dow >= 6) {
            continue;
        }
        $dateStr = $date->format('Y-m-d');
        foreach ($therapistIds as $therapistId) {
            $count = random_int(2, 5);
            for ($n = 0; $n < $count; $n++) {
                $hour = random_int(AGENDA_OPEN_HOUR, AGENDA_CLOSE_HOUR - 1);
                $time = sprintf('%02d:%02d', $hour, [0, 30][array_rand([0, 30])]);
                if (!fy_reserve_slot($usedApptSlots, $therapistId, $dateStr, $time)) {
                    continue;
                }
                $endTime = fy_add_minutes($time, 30);
                // 90% van de tijd een eigen patiënt van deze therapeut, 10% bewust een patiënt van
                // een collega (bv. invalbeurt) — zodat canAccessPatient()'s "ooit een afspraak
                // gehad"-uitzondering ook daadwerkelijk voorkomt, maar niet de overhand krijgt.
                $ownPool = $patientsByTherapist[$therapistId] ?? $patientIds;
                $patientId = random_int(1, 10) <= 9 && $ownPool ? $ownPool[array_rand($ownPool)] : $patientIds[array_rand($patientIds)];
                $status = $dayOffset < 0 ? $statusPoolPast[array_rand($statusPoolPast)] : 'bevestigd';
                $typePool = ['vervolgsessie', 'vervolgsessie', 'evaluatie'];
                $type = $typePool[array_rand($typePool)];
                $appointmentIns->execute([$patientId, $therapistId, null, null, $dateStr, $time, $endTime, $type, $status, '']);
            }
        }
    }

    // ── Toegewezen "huiswerk"-oefeningen (per patiënt met een actief behandelplan) ──
    $planRows = $db->query("SELECT id, patient_id, therapist_id, measure_label FROM fysio_treatment_plans WHERE status = 'actief'")->fetchAll();
    $assignIns = $db->prepare(
        'INSERT INTO fysio_patient_exercises (patient_id, exercise_id, treatment_plan_id, assigned_by, sets, reps, frequency_per_week, notes) VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $categoryByMeasure = [
        'Pijnscore (NPRS 0-10)' => ['Onderrug', 'Nek', 'Core'],
        'Mobiliteitsscore (0-10)' => ['Schouder', 'Knie', 'Balans'],
    ];
    foreach ($planRows as $plan) {
        $cats = $categoryByMeasure[$plan['measure_label']] ?? array_keys($exerciseIds);
        $numExercises = random_int(1, 3);
        for ($k = 0; $k < $numExercises; $k++) {
            $cat = $cats[array_rand($cats)];
            if (empty($exerciseIds[$cat])) {
                continue;
            }
            $exerciseId = $exerciseIds[$cat][array_rand($exerciseIds[$cat])];
            $assignIns->execute([
                $plan['patient_id'],
                $exerciseId,
                $plan['id'],
                $plan['therapist_id'],
                random_int(2, 4),
                random_int(8, 15),
                random_int(2, 5),
                '',
            ]);
        }
    }

    // ── Declaraties + gesimuleerd verzendlog, voor een deel van de afgeronde afspraken ──
    $invoiceIns = $db->prepare(
        'INSERT INTO fysio_invoices (patient_id, appointment_id, tariff_id, treatment_code, description, amount, insurer, claim_status, submitted_at, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
    );
    $claimLogIns = $db->prepare('INSERT INTO fysio_claim_log (invoice_id, message) VALUES (?, ?)');
    $tariffRows = $db->query('SELECT * FROM fysio_tariffs')->fetchAll();
    $doneAppts = $db->query(
        "SELECT a.id, a.patient_id, a.type, p.insurer FROM fysio_appointments a JOIN fysio_patients p ON p.id = a.patient_id WHERE a.status = 'afgerond' ORDER BY RAND() LIMIT 20"
    )->fetchAll();
    $managerId = $staffIdByEmail['tom@fysiovitaal.nl'] ?? $therapistIds[0];
    $claimStatusPool = ['ingediend', 'ingediend', 'geaccepteerd', 'geaccepteerd', 'open', 'afgewezen'];
    foreach ($doneAppts as $appt) {
        $tariff = $appt['type'] === 'intake'
            ? current(array_filter($tariffRows, static fn ($t) => $t['code'] === '1002')) ?: $tariffRows[array_rand($tariffRows)]
            : $tariffRows[array_rand($tariffRows)];
        $claimStatus = $claimStatusPool[array_rand($claimStatusPool)];
        $submittedAt = in_array($claimStatus, ['ingediend', 'geaccepteerd', 'afgewezen'], true)
            ? date('Y-m-d H:i:s', strtotime('-' . random_int(1, 20) . ' days'))
            : null;
        $invoiceIns->execute([
            $appt['patient_id'],
            $appt['id'],
            $tariff['id'],
            $tariff['code'],
            $tariff['description'],
            $tariff['amount'],
            $appt['insurer'],
            $claimStatus,
            $submittedAt,
            $managerId,
        ]);
        $invoiceId = (int) $db->lastInsertId();
        if ($submittedAt !== null) {
            $msg = match ($claimStatus) {
                'geaccepteerd' => "Declaratie {$tariff['code']} elektronisch ingediend en geaccepteerd door {$appt['insurer']} (DEMO — gesimuleerd, geen echte koppeling).",
                'afgewezen' => "Declaratie {$tariff['code']} afgewezen door {$appt['insurer']}, reden: ontbrekende verwijzing (DEMO — gesimuleerd).",
                default => "Declaratie {$tariff['code']} elektronisch ingediend bij {$appt['insurer']} (DEMO — gesimuleerd, geen echte koppeling).",
            };
            $claimLogIns->execute([$invoiceId, $msg]);
        }
    }

    // ── Publieke afspraak-aanvragen (self-service, 7 stuks, gemengde status) ──
    $requestIns = $db->prepare(
        'INSERT INTO fysio_appointment_requests (name, email, phone, complaint, preferred_period, status, staff_notes) VALUES (?, ?, ?, ?, ?, ?, ?)'
    );
    $requests = [
        ['Marloes Tijssen', 'marloes.tijssen@voorbeeld.nl', '06-11223344', 'Pijn in linkerknie na hardlopen, sinds 3 weken.', 'Het liefst doordeweeks in de ochtend', 'nieuw', ''],
        ['Hugo van Beek', 'hugo.vanbeek@voorbeeld.nl', '06-22334455', 'Stijve nek en schouders door thuiswerken.', 'Flexibel, ook \'s avonds', 'nieuw', ''],
        ['Wendy Koster', 'wendy.koster@voorbeeld.nl', '06-33445566', 'Terugkerende lage rugpijn, wil preventief starten.', 'Volgende week, geen voorkeur', 'ingepland', 'Ingepland bij Sanne, dinsdag 11:00.'],
        ['Peter Aarts', 'peter.aarts@voorbeeld.nl', '06-44556677', 'Duizeligheid en nekklachten na val.', 'Zo snel mogelijk', 'ingepland', 'Spoedintake ingepland.'],
        ['Chantal Rijks', 'chantal.rijks@voorbeeld.nl', '06-55667788', 'Pols- en onderarmklachten, mogelijk RSI.', 'Woensdagmiddag', 'nieuw', ''],
        ['Erik Vos', 'erik.vos@voorbeeld.nl', '06-66778899', 'Heupklachten bij traplopen.', 'Ochtend, voor 10 uur', 'afgewezen', 'Buiten ons behandelgebied, doorverwezen naar collega-praktijk.'],
        ['Femke Wouters', 'femke.wouters@voorbeeld.nl', '06-77889900', 'Hamstringblessure tijdens hardlooptraining.', 'Deze week nog graag', 'nieuw', ''],
    ];
    foreach ($requests as $r) {
        $requestIns->execute($r);
    }
}

$__pdo = getDb();
initDatabase($__pdo);
