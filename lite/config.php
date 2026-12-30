<?php
/**
 * RE_LOCATE Lite — Configuration, Environment, Session & Database Helpers
 * Shares the live `attendance_app` database via `../db.php` without modifying the main app.
 */

declare(strict_types=1);

date_default_timezone_set('Africa/Kigali');

const LITE_ALLOWED_GEMINI_MODELS = [
    'gemini-helium' => [
        'id' => 'gemini-helium',
        'label' => 'Gemini Helium (Fast Default)',
        'desc' => 'Fast, token-efficient default for everyday operations & analytics',
    ],
    'gemini-4-neon' => [
        'id' => 'gemini-4-neon',
        'label' => 'Gemini 4 Neon (Frontier)',
        'desc' => 'Frontier intelligence for deeper operational audits & reports',
    ],
    'gemini-3.5-flash-lite' => [
        'id' => 'gemini-3.5-flash-lite',
        'label' => 'Gemini 3.5 Flash-Lite (Ultra-Fast)',
        'desc' => 'Lowest-cost, fastest model for quick lookups & summaries',
    ],
];

function liteParseEnvFile(string $path): array
{
    if (!is_file($path) || !is_readable($path)) {
        return [];
    }
    $lines = @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
    if (!is_array($lines)) {
        return [];
    }
    $out = [];
    foreach ($lines as $rawLine) {
        $line = trim((string) $rawLine);
        if ($line === '' || $line[0] === '#') {
            continue;
        }
        $eqPos = strpos($line, '=');
        if ($eqPos === false) {
            continue;
        }
        $k = trim(substr($line, 0, $eqPos));
        $v = trim(substr($line, $eqPos + 1));
        if ($k === '') {
            continue;
        }
        if (strlen($v) >= 2 && (($v[0] === '"' && substr($v, -1) === '"') || ($v[0] === "'" && substr($v, -1) === "'"))) {
            $v = substr($v, 1, -1);
        }
        $out[$k] = $v;
    }
    return $out;
}

function liteEnv(string $key, string $default = ''): string
{
    static $merged = null;
    if ($merged === null) {
        $rootEnv = liteParseEnvFile(dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env');
        $localEnv = liteParseEnvFile(__DIR__ . DIRECTORY_SEPARATOR . '.env');
        // Local lite/.env takes precedence over root ../.env
        $merged = array_merge($rootEnv, $localEnv);
    }

    if (array_key_exists($key, $merged) && $merged[$key] !== '') {
        return (string) $merged[$key];
    }
    $sysVal = getenv($key);
    if ($sysVal !== false && $sysVal !== '') {
        return (string) $sysVal;
    }
    if (isset($_ENV[$key]) && $_ENV[$key] !== '') {
        return (string) $_ENV[$key];
    }
    return $default;
}

function getLiteGeminiApiKey(): string
{
    return trim(liteEnv('GEMINI_API_KEY', ''));
}

function getLiteGeminiModel(?string $requested = null): string
{
    $candidate = trim((string) ($requested ?? ''));
    if ($candidate !== '' && isset(LITE_ALLOWED_GEMINI_MODELS[$candidate])) {
        return $candidate;
    }
    $configured = trim(liteEnv('GEMINI_MODEL', 'gemini-helium'));
    if (isset(LITE_ALLOWED_GEMINI_MODELS[$configured])) {
        return $configured;
    }
    return 'gemini-helium';
}

function liteEnsureSession(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    if (empty($_SESSION['csrf_token']) || !is_string($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
}

function liteCsrfToken(): string
{
    liteEnsureSession();
    return (string) $_SESSION['csrf_token'];
}

function liteVerifyCsrf(): bool
{
    liteEnsureSession();
    $sessionToken = (string) ($_SESSION['csrf_token'] ?? '');
    if ($sessionToken === '') {
        return false;
    }
    $headerToken = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
    if ($headerToken !== '' && hash_equals($sessionToken, $headerToken)) {
        return true;
    }
    return false;
}

/**
 * Safely opens a PDO connection via the existing app's db.php without crashing on offline MySQL.
 * Returns ['pdo' => ?PDO, 'db_name' => string, 'error' => ?string]
 */
function liteConnectDb(): array
{
    $dbPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'db.php';
    if (!is_file($dbPath)) {
        return ['pdo' => null, 'db_name' => '', 'error' => 'Parent db.php not found.'];
    }
    require_once $dbPath;
    $activeDb = '';
    try {
        $pdo = getDbConnection($activeDb);
        return ['pdo' => $pdo, 'db_name' => $activeDb ?: 'attendance_app', 'error' => null];
    } catch (Throwable $e) {
        return [
            'pdo' => null,
            'db_name' => liteEnv('DB_NAME', 'attendance_app'),
            'error' => 'Database connection unavailable (' . $e->getMessage() . '). Start XAMPP MySQL to load live telemetry.',
        ];
    }
}

function liteFetchCurrentUser(?PDO $pdo): ?array
{
    liteEnsureSession();
    $uid = (int) ($_SESSION['auth_user_id'] ?? 0);
    if ($uid <= 0 || !$pdo) {
        return null;
    }
    try {
        $stmt = $pdo->prepare("
            SELECT u.`id`, u.`username`, u.`full_name`, u.`email`, u.`department`,
                   u.`role`, u.`is_active`, ub.`badge_code`, ub.`clearance_level`
            FROM `users` u
            LEFT JOIN `user_badges` ub ON ub.`user_id` = u.`id`
            WHERE u.`id` = ?
            LIMIT 1
        ");
        $stmt->execute([$uid]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int) ($row['is_active'] ?? 1) === 0) {
            return null;
        }
        $displayName = trim((string) ($row['full_name'] ?: $row['username'] ?: 'Operator'));
        $role = strtolower(trim((string) ($row['role'] ?? 'user')));
        $clrRaw = strtoupper(trim((string) ($row['clearance_level'] ?? '')));
        $clrCode = strpos($clrRaw, 'L4') === 0 ? 'L4'
            : (strpos($clrRaw, 'L3') === 0 ? 'L3'
            : (strpos($clrRaw, 'L2') === 0 ? 'L2' : 'L1'));
        return [
            'id' => (int) $row['id'],
            'username' => (string) ($row['username'] ?? ''),
            'full_name' => $displayName,
            'email' => (string) ($row['email'] ?? ''),
            'department' => (string) ($row['department'] ?? 'Operations'),
            'role' => $role,
            'clearance_code' => $clrCode,
            'badge_code' => trim((string) ($row['badge_code'] ?? '')) ?: ('REW-BADGE-' . str_pad((string) $uid, 4, '0', STR_PAD_LEFT)),
        ];
    } catch (Throwable $e) {
        return null;
    }
}
