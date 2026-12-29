<?php
/**
 * Connexion GitHub du CMS du comité (/admin, Sveltia).
 *
 * Quatrième point d'entrée de l'API : le CMS ne peut pas échanger un code OAuth
 * contre un jeton dans le navigateur (il faut le secret client). Logique et
 * protocole dans lib/CmsAuth.php ; décision dans docs/cms-comite.md, section 4.
 *
 * Secrets (variables Dokploy) : PDC_CMS_GITHUB_CLIENT_ID,
 * PDC_CMS_GITHUB_CLIENT_SECRET. Absents : 503.
 *
 * @package PDC_API
 */

require_once __DIR__ . '/lib/config.php';

$auth = new CmsAuth(
    pdc_secret('CMS_GITHUB_CLIENT_ID'),
    pdc_secret('CMS_GITHUB_CLIENT_SECRET'),
    pdc_secret('CMS_ALLOWED_ORIGIN') ?: PDC_CMS_DEFAULT_ORIGIN
);

$limit = RateLimiter::consume('cms-' . RateLimiter::client_id(), PDC_CMS_RATE_LIMIT, PDC_CMS_RATE_WINDOW);
if (!$limit['allowed']) {
    $res = array(
        'status'  => 429,
        'headers' => array('Content-Type: application/json; charset=utf-8', 'Cache-Control: no-store',
            'X-Frame-Options: DENY', "Content-Security-Policy: default-src 'none'; frame-ancestors 'none'",
            'Retry-After: ' . $limit['retry_after']),
        'body'    => '{"error":"rate_limited"}',
    );
} else {
    $res = $auth->handle(
        $_SERVER['REQUEST_METHOD'],
        $_GET,
        $_COOKIE,
        isset($_SERVER['HTTP_ORIGIN']) ? $_SERVER['HTTP_ORIGIN'] : null,
        $_SERVER['REQUEST_METHOD'] === 'POST' ? file_get_contents('php://input', false, null, 0, 10000) : ''
    );
}

http_response_code($res['status']);
foreach ($res['headers'] as $h) {
    header($h, false);
}
echo $res['body'];
