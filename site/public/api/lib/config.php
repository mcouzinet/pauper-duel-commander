<?php
/**
 * PDC API Configuration
 *
 * Constants, autoloading, and shared helpers for the standalone PDC validator API.
 * Replaces WordPress-specific functions (transients, sanitize_key, etc.) with
 * pure PHP equivalents.
 *
 * @package PDC_API
 * @since 2.0.0
 */

// Prevent direct access (must be included, not loaded directly)
if (basename($_SERVER['SCRIPT_FILENAME']) === basename(__FILE__)) {
    http_response_code(403);
    exit('Forbidden');
}

// Constants are guarded so tests can point them at fixtures before including
// this file.

// ---------------------------------------------------------------------------
// Cache
// ---------------------------------------------------------------------------

/** Scryfall cache directory (api/cache/scryfall) */
if (!defined('PDC_CACHE_DIR')) {
    define('PDC_CACHE_DIR', __DIR__ . '/../cache/scryfall');
}

/** Cache TTL in seconds (30 days) */
if (!defined('PDC_CACHE_TTL')) {
    define('PDC_CACHE_TTL', 30 * 24 * 60 * 60);
}

// ---------------------------------------------------------------------------
// Scryfall
// ---------------------------------------------------------------------------

define('SCRYFALL_API_BASE', 'https://api.scryfall.com');
define('SCRYFALL_USER_AGENT', 'PDC-API/2.0; https://pauperdualcommander.com');
if (!defined('SCRYFALL_RATE_LIMIT_MS')) {
    define('SCRYFALL_RATE_LIMIT_MS', 100);
}

// ---------------------------------------------------------------------------
// Ban list
// ---------------------------------------------------------------------------

/**
 * Resolve the ban list path.
 *
 * `api/data/banlist.json` is the canonical, deployable location: it sits inside
 * the directory that gets deployed, so it resolves identically in the repo, in
 * `dist/`, and in production. It is produced by `npm run build` / `npm test`
 * (scripts/copy-banlist.mjs), which computes `cards` from the two display lists
 * of `site/content/banlist.json`.
 *
 * Plus de repli sur `content/banlist.json` : la source n'a plus de clé `cards`,
 * un checkout jamais construit répond donc 503 (ban list introuvable) plutôt que
 * de valider sans ban list.
 *
 * @return string
 */
function pdc_resolve_banlist_path() {
    return __DIR__ . '/../data/banlist.json';
}

if (!defined('PDC_BANLIST_PATH')) {
    define('PDC_BANLIST_PATH', pdc_resolve_banlist_path());
}

// ---------------------------------------------------------------------------
// Abuse limits
// ---------------------------------------------------------------------------

/** Rate limit state directory */
if (!defined('PDC_RATELIMIT_DIR')) {
    define('PDC_RATELIMIT_DIR', __DIR__ . '/../cache/ratelimit');
}

/** Max validation requests per IP per window */
if (!defined('PDC_RATE_LIMIT')) {
    define('PDC_RATE_LIMIT', 20);
}

/** Rate limit window in seconds */
if (!defined('PDC_RATE_WINDOW')) {
    define('PDC_RATE_WINDOW', 60);
}

/**
 * Servers that validate on behalf of many players, with their own, higher limit.
 * 152.228.240.245: PDC Practice (pdcpractice.tolarianstudio.com), which plays PDC in the
 * browser and validates every deck before a game. All its players share this one address.
 */
if (!defined('PDC_RATE_TRUSTED_IPS')) {
    define('PDC_RATE_TRUSTED_IPS', array('152.228.240.245'));
}

/** Max validation requests per window for a trusted server */
if (!defined('PDC_RATE_LIMIT_TRUSTED')) {
    define('PDC_RATE_LIMIT_TRUSTED', 300);
}

/**
 * Max distinct card names accepted in one decklist.
 *
 * A legal PDC deck has at most 100 distinct cards. The cap matters because every
 * name Scryfall does not return in the bulk call triggers an individual fallback
 * search, each gated by a 100 ms sleep — so an unbounded list of junk names is a
 * way to hold a PHP worker open and hammer Scryfall from a single request.
 */
if (!defined('PDC_MAX_UNIQUE_CARDS')) {
    define('PDC_MAX_UNIQUE_CARDS', 120);
}

/** Max individual Scryfall fallback lookups per request (see above) */
if (!defined('PDC_MAX_FALLBACK_LOOKUPS')) {
    define('PDC_MAX_FALLBACK_LOOKUPS', 20);
}

// ---------------------------------------------------------------------------
// Submissions (decklist / tournament forms -> GitHub PR)
// ---------------------------------------------------------------------------

/** Target repository, "owner/name", where submission PRs are opened. */
if (!defined('PDC_GITHUB_REPO')) {
    define('PDC_GITHUB_REPO', 'mcouzinet/pauper-duel-commander');
}

/**
 * Labels applied to submission pull requests, so the two kinds are tellable
 * apart in the PR list without opening them. They must match labels that exist
 * in the repository: GitHub rejects the whole call for an unknown name.
 */
if (!defined('PDC_LABEL_DECKLIST')) {
    define('PDC_LABEL_DECKLIST', 'Decklist');
}
if (!defined('PDC_LABEL_TOURNAMENT')) {
    define('PDC_LABEL_TOURNAMENT', 'Tournament');
}

/** Submissions are far more expensive than a validation (they open a PR): tighter cap. */
if (!defined('PDC_SUBMIT_RATE_LIMIT')) {
    define('PDC_SUBMIT_RATE_LIMIT', 5);
}
if (!defined('PDC_SUBMIT_RATE_WINDOW')) {
    define('PDC_SUBMIT_RATE_WINDOW', 3600); // 1 hour
}

/**
 * Wall-clock seconds a tournament submission may spend validating decklists.
 *
 * A tournament carries up to eight decks. Each validation is a Scryfall round
 * trip plus up to PDC_MAX_FALLBACK_LOOKUPS individual lookups, every one gated by
 * a 100 ms sleep — so the worst case comfortably outlives a shared host's
 * max_execution_time. Past this budget the remaining decks are reported as
 * unchecked instead of the whole request dying on a timeout.
 */
if (!defined('PDC_SUBMIT_VALIDATION_BUDGET')) {
    define('PDC_SUBMIT_VALIDATION_BUDGET', 20);
}

// ---------------------------------------------------------------------------
// CMS du comité (api/cms-auth.php)
// ---------------------------------------------------------------------------

/**
 * Seule origine à qui la page de rappel remet le jeton, et seul Origin accepté
 * au rafraîchissement. Surchargée par la variable PDC_CMS_ALLOWED_ORIGIN
 * (prévisualisation, essai local).
 */
if (!defined('PDC_CMS_DEFAULT_ORIGIN')) {
    define('PDC_CMS_DEFAULT_ORIGIN', 'https://pauperduelcommander.fr');
}

/** Quota propre à la connexion : une session en fait quelques-unes par heure. */
if (!defined('PDC_CMS_RATE_LIMIT')) {
    define('PDC_CMS_RATE_LIMIT', 30);
}
if (!defined('PDC_CMS_RATE_WINDOW')) {
    define('PDC_CMS_RATE_WINDOW', 60);
}

/**
 * Read a secret by name.
 *
 * Secrets never live in the deployed tree. In production they sit in a PHP file
 * OUTSIDE the web root, whose absolute path is given by the PDC_SECRETS_FILE env
 * var; that file returns an associative array. Falls back to a PDC_<NAME> env var
 * (handy for local dev / CI). Returns null if absent.
 *
 * @return string|null
 */
function pdc_secret($name) {
    static $store = null;
    if ($store === null) {
        $store = array();
        $file = getenv('PDC_SECRETS_FILE');
        // Default OVH location: pdc-secrets.php in the account home, i.e. the
        // directory that CONTAINS www/ (three levels above this file once
        // deployed: www/api/lib -> home). Outside the web root, never deployed.
        if (!$file || !is_readable($file)) {
            $fallback = __DIR__ . '/../../../pdc-secrets.php';
            if (is_readable($fallback)) {
                $file = $fallback;
            }
        }
        if ($file && is_readable($file)) {
            $loaded = include $file;
            if (is_array($loaded)) {
                $store = $loaded;
            }
        }
    }
    if (array_key_exists($name, $store)) {
        return $store[$name];
    }
    $env = getenv('PDC_' . $name);
    return $env === false ? null : $env;
}

// ---------------------------------------------------------------------------
// CORS
// ---------------------------------------------------------------------------

/**
 * Set CORS headers.
 *
 * In production (PDC_DEV not set), restricts to same-origin.
 * In dev mode (PDC_DEV=1 env var), allows any origin.
 */
function pdc_set_cors_headers() {
    $dev = getenv('PDC_DEV') === '1';
    if ($dev) {
        header('Access-Control-Allow-Origin: *');
    }
    // Same-origin requests don't need an explicit Allow-Origin header;
    // the browser enforces same-origin by default.
    header('Access-Control-Allow-Methods: POST, OPTIONS');
    header('Access-Control-Allow-Headers: Content-Type');
}

// ---------------------------------------------------------------------------
// Helpers (WordPress replacements)
// ---------------------------------------------------------------------------

/**
 * Sanitize a string for use as a cache key / filename.
 * Replaces WordPress sanitize_key().
 *
 * @param string $key Raw key
 * @return string Lowercase alphanumeric + dashes
 */
function pdc_sanitize_key($key) {
    $key = strtolower($key);
    $key = preg_replace('/[^a-z0-9_\-]/', '-', $key);
    $key = preg_replace('/-+/', '-', $key);
    return trim($key, '-');
}

// ---------------------------------------------------------------------------
// Autoload classes
// ---------------------------------------------------------------------------

require_once __DIR__ . '/RateLimiter.php';
require_once __DIR__ . '/ScryfallService.php';
require_once __DIR__ . '/DecklistParser.php';
require_once __DIR__ . '/DeckValidator.php';
require_once __DIR__ . '/GitHubClient.php';
require_once __DIR__ . '/TurnstileVerifier.php';
require_once __DIR__ . '/DecklistSubmission.php';
require_once __DIR__ . '/DecklistSubmissionController.php';
require_once __DIR__ . '/TournamentSubmission.php';
require_once __DIR__ . '/TournamentSubmissionController.php';
require_once __DIR__ . '/CmsAuth.php';
