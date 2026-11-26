<?php
/**
 * One-time seed script.
 *
 * Run this once from the command line AFTER importing sql/schema.sql:
 *   php database/seed.php
 *
 * It creates demo accounts and a few sample documents so every module has
 * something to show on first run. LOCAL DEMO USE ONLY — never run it
 * against a live database.
 *
 * Each new account gets a random password, printed once to the terminal
 * and never stored anywhere else. Accounts must change their password at
 * first sign-in. Existing accounts are left unchanged.
 */
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../config/database.php';
$pdo = get_db();

function role_id($pdo, $name) {
    $stmt = $pdo->prepare('SELECT id FROM roles WHERE name = ?');
    $stmt->execute([$name]);
    return $stmt->fetchColumn();
}
function committee_id($pdo, $name) {
    $stmt = $pdo->prepare('SELECT id FROM committees WHERE name = ?');
    $stmt->execute([$name]);
    return $stmt->fetchColumn();
}

// Verify the expected roles exist (schema.sql must be imported first)
$expectedRoles = ['Super Admin', 'Administrator', 'Records Officer', 'Legislative Staff', 'Committee Secretary'];
$missingRoles = [];
foreach ($expectedRoles as $roleName) {
    if (!role_id($pdo, $roleName)) {
        $missingRoles[] = $roleName;
    }
}
if ($missingRoles) {
    fwrite(STDERR, "Missing roles — import sql/schema.sql first: " . implode(', ', $missingRoles) . "\n");
    fwrite(STDERR, "If you just updated the codebase, re-import schema.sql or run the migrations.\n");
    exit(1);
}

/** Random demo password: 20 characters from an unambiguous alphabet (meets the 15+ policy). */
function seed_random_password(): string {
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZabcdefghijkmnpqrstuvwxyz23456789';
    $password = '';
    for ($i = 0; $i < 20; $i++) $password .= $alphabet[random_int(0, strlen($alphabet) - 1)];
    return $password;
}

// [username, full name, role name, committee name or null]
$demoUsers = [
    ['superadmin',         'Juan Dela Cruz (Super Admin)',       'Super Admin',         null],
    ['admin',              'Ana Dela Cruz (Administrator)',      'Administrator',       null],
    ['rofficer',           'Ramon Santos (Records Officer)',     'Records Officer',     null],
    ['staff',              'Liza Dizon (Legislative Staff)',     'Legislative Staff',   null],
    ['secretary',          'Mark Cruz (Committee Secretary)',    'Committee Secretary', 'Committee on Transportation'],
];

$createdIds = [];
$newCredentials = []; // [username, password, role] — printed once below, never stored
foreach ($demoUsers as [$username, $fullName, $roleName, $committeeName]) {
    $check = $pdo->prepare('SELECT id FROM users WHERE username = ?');
    $check->execute([$username]);
    $existingId = $check->fetchColumn();

    if ($existingId) {
        $createdIds[$username] = $existingId;
        continue;
    }

    $rid = role_id($pdo, $roleName);
    if (!$rid) {
        // Should not happen since we checked above, but just in case
        continue;
    }

    $password = seed_random_password();
    $stmt = $pdo->prepare(
        'INSERT INTO users (full_name, username, password_hash, role_id, committee_id, must_change_password) VALUES (?,?,?,?,?,1)'
    );
    $stmt->execute([
        $fullName,
        $username,
        password_hash($password, PASSWORD_DEFAULT),
        $rid,
        $committeeName ? committee_id($pdo, $committeeName) : null,
    ]);
    $createdIds[$username] = $pdo->lastInsertId();
    $newCredentials[] = [$username, $password, $roleName];
}

// ------------------------------------------------------------
// Reserved "system integration" account.
// Used only as the owner_id attribution for documents pushed in by an
// upstream system via api/upload_document.php — NOT a real login. Kept
// separate from the human demo accounts above so that documents filed
// by a person and documents auto-ingested from another system stay
// distinguishable in owner_id (dashboard "my documents", rbac ownership
// checks, and status-change notifications all key off this column).
// is_active = 0 so it can never be used to log in (see includes/auth.php,
// which already requires is_active = 1).
$sysCheck = $pdo->prepare('SELECT id FROM users WHERE username = ?');
$sysCheck->execute(['system.integration']);
$sysUserId = $sysCheck->fetchColumn();
if (!$sysUserId) {
    $sysRoleId = role_id($pdo, 'Records Officer'); // role is irrelevant since the account never logs in
    $stmt = $pdo->prepare(
        'INSERT INTO users (full_name, username, password_hash, role_id, committee_id, is_active) VALUES (?,?,?,?,?,0)'
    );
    $stmt->execute([
        'System Integration (reserved — no login)',
        'system.integration',
        password_hash(bin2hex(random_bytes(16)), PASSWORD_DEFAULT), // random, unused password
        $sysRoleId,
        null,
    ]);
    $sysUserId = $pdo->lastInsertId();
}
$createdIds['system.integration'] = $sysUserId;

// Sample documents — only inserted if the repository is currently empty,
// so re-running this script is safe and won't duplicate data.
$count = $pdo->query('SELECT COUNT(*) FROM documents')->fetchColumn();
if ($count == 0) {
    $officerId = $createdIds['rofficer'];
    $sysUserId = $createdIds['system.integration'];

    $samples = [
        ['2024-077', 'Ordinance No. 2024-077 — An Ordinance Establishing a Local Traffic Management Scheme', 'Ordinance', 'Councilor R. Santos', 'Amended', 1, '2024-11-08'],
        ['2026-014', 'Ordinance No. 2026-014 — An Ordinance Amending the Traffic Management Scheme', 'Ordinance', 'Councilor R. Santos', 'Enacted', 1, '2026-02-20'],
        ['2026-045', 'Ordinance No. 2026-045 — An Ordinance Regulating Fare Adjustments for Public Utility Vehicles', 'Ordinance', 'Councilor A. Reyes', 'Enacted', 1, '2026-05-04'],
        ['2026-021', "Resolution No. 2026-021 — A Resolution Expressing Support for the City's Urban Greening Program", 'Resolution', 'Councilor L. Dizon', 'Enacted', 1, '2026-04-02'],
    ];

    $stmt = $pdo->prepare(
        'INSERT INTO documents (doc_number, title, doc_type, sponsor, owner_id, status, is_public, verified_at, source_system, enactment_date)
         VALUES (?,?,?,?,?,?,?,NOW(),?,?)'
    );
    foreach ($samples as $s) {
        [$num, $title, $type, $sponsor, $status, $public, $date] = $s;
        $stmt->execute([$num, $title, $type, $sponsor, $officerId, $status, $public, 'Manual Encoding', $date]);
    }

    // One incoming, not-yet-verified sample — demonstrates the "Documents
    // Awaiting Verification" queue in encoding.php out of the box.
    // Was previously a Draft-status sample, but Draft/Submitted/Under Review
    // are no longer reachable through any real workflow in LRDMS — that
    // stage belongs to System 1 (see includes/workflow.php) — so a Draft
    // demo record no longer represents anything the system can actually
    // produce. verified_at is deliberately left NULL (this insert omits it,
    // and the column's default is NULL) so it lands in the queue — and
    // correctly stays OUT of Repository/Search until verified — exactly
    // like a real incoming push would.
    $pdo->prepare(
        'INSERT INTO documents (doc_number, title, doc_type, sponsor, owner_id, status, is_public, source_system, enactment_date)
         VALUES (?,?,?,?,?,?,?,?,?)'
    )->execute([
        '2026-090',
        'Resolution No. 2026-090 — A Resolution on Youth Development Programs',
        'Resolution', 'Councilor L. Dizon', $sysUserId, 'Enacted', 0,
        'System 1 – Ordinance & Resolution Lifecycle', '2026-06-30',
    ]);

    // Link the amendment chain: 2024-077 was amended into 2026-014.
    $oldId = $pdo->query("SELECT id FROM documents WHERE doc_number = '2024-077'")->fetchColumn();
    $newId = $pdo->query("SELECT id FROM documents WHERE doc_number = '2026-014'")->fetchColumn();
    $pdo->prepare('UPDATE documents SET next_version_id = ? WHERE id = ?')->execute([$newId, $oldId]);
    $pdo->prepare('UPDATE documents SET previous_version_id = ? WHERE id = ?')->execute([$oldId, $newId]);
}

echo "Seed complete.\n\n";
if ($newCredentials) {
    echo "New demo accounts — copy these passwords now, they are shown only once.\n";
    echo "Each account must change its password at first sign-in.\n\n";
    foreach ($newCredentials as [$username, $password, $roleName]) {
        printf("  %-12s %s  (%s)\n", $username, $password, $roleName);
    }
} else {
    echo "All demo accounts already existed; their passwords were not changed.\n";
}
echo "\nsystem.integration is a reserved account with login disabled (owner of API-ingested documents).\n";