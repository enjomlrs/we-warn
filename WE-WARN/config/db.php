<?php
/**
 * Database connection (PDO + InnoDB) and shared application utilities
 * for WE-WARN (Water Elevation Web Alert for Road Notices).
 */

declare(strict_types=1);

date_default_timezone_set('Asia/Manila');

const WEWARN_DB_HOST = 'localhost';
const WEWARN_DB_NAME = 'we_warn_db';
const WEWARN_DB_USER = 'root';
const WEWARN_DB_PASS = '';
const WEWARN_DB_CHARSET = 'utf8mb4';

/**
 * Returns a shared PDO instance configured for MariaDB 10.4+ with UTF-8mb4,
 * native prepared statements, and exception error mode.
 */
function getDbConnection(): PDO
{
    static $pdo = null;

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    $dsn = sprintf(
        'mysql:host=%s;dbname=%s;charset=%s',
        WEWARN_DB_HOST,
        WEWARN_DB_NAME,
        WEWARN_DB_CHARSET
    );

    $options = [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ];

    try {
        $pdo = new PDO($dsn, WEWARN_DB_USER, WEWARN_DB_PASS, $options);
    } catch (PDOException $e) {
        http_response_code(500);
        exit('Database connection unavailable. Please ensure XAMPP MySQL/MariaDB is running and we_warn_db exists.');
    }

    return $pdo;
}

$pdo = getDbConnection();

/**
 * Escapes text safely for HTML output.
 */
function h(?string $value): string
{
    return htmlspecialchars((string)$value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Starts the PHP session securely if not already started.
 */
function ensureSession(): void
{
    if (session_status() === PHP_SESSION_NONE) {
        session_set_cookie_params([
            'lifetime' => 0,
            'path'     => '/',
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_start();
    }
}

/**
 * Returns the active CSRF token for authenticated forms.
 */
function getCsrfToken(): string
{
    ensureSession();
    if (empty($_SESSION['csrf_token'])) {
        $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['csrf_token'];
}

/**
 * Verifies a submitted CSRF token against the session token.
 */
function verifyCsrfToken(?string $token): bool
{
    ensureSession();
    if (!is_string($token) || empty($_SESSION['csrf_token'])) {
        return false;
    }
    return hash_equals($_SESSION['csrf_token'], $token);
}

/**
 * Formats a database timestamp cleanly for Manila local time display.
 */
function formatTimestamp(?string $timestamp): string
{
    if ($timestamp === null || trim($timestamp) === '') {
        return 'N/A';
    }
    try {
        $dt = new DateTimeImmutable($timestamp);
        return $dt->format('M j, Y · g:i:s A');
    } catch (Exception $e) {
        return $timestamp;
    }
}

/**
 * Returns display metadata for a warning color tier.
 */
function getWarningMeta(string $color): array
{
    $tiers = [
        'Green' => [
            'color'       => 'Green',
            'class'       => 'tier-green',
            'label'       => 'GREEN · NORMAL / PASSABLE',
            'short_label' => 'Green',
            'depth_guide' => 'Ankle to Knee level (< 25 cm)',
            'passability' => 'Passable to All Vehicles',
            'advisory'    => 'Roadway along Dr. A. Santos Ave. is clear for all vehicle classes.',
        ],
        'Yellow' => [
            'color'       => 'Yellow',
            'class'       => 'tier-yellow',
            'label'       => 'YELLOW · MODERATE FLOOD',
            'short_label' => 'Yellow',
            'depth_guide' => 'Waist level (25.00 – 44.99 cm)',
            'passability' => 'Not Passable to Light Vehicles',
            'advisory'    => 'Light vehicles (sedans, tricycles, motorcycles) are advised to take alternate routes.',
        ],
        'Red' => [
            'color'       => 'Red',
            'class'       => 'tier-red',
            'label'       => 'RED · SEVERE FLOOD',
            'short_label' => 'Red',
            'depth_guide' => 'Chest level or higher (>= 45 cm)',
            'passability' => 'Not Passable to All Vehicles',
            'advisory'    => 'Road closed to all vehicles. Deploy barricades and reroute traffic away from Olivarez College.',
        ],
    ];

    return $tiers[$color] ?? $tiers['Green'];
}

/**
 * Maps database staff role enums to readable titles.
 */
function formatRoleLabel(string $role): string
{
    $labels = [
        'system_admin'      => 'System Administrator',
        'barangay_official' => 'Barangay Official (DRRMO)',
        'traffic_enforcer'  => 'Traffic Enforcer',
    ];

    return $labels[$role] ?? $role;
}
