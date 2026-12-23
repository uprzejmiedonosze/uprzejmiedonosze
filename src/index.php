<?php

date_default_timezone_set('Europe/Warsaw');

require_once(__DIR__ . '/../inc/Logger.php');
require_once(__DIR__ . '/../inc/config.php');

/**
 * @SuppressWarnings(PHPMD.Superglobals)
 */
function resetSession() {
    // session_regenerate_id() warns "no active session" if session_start()
    // silently failed to actually establish one — plausible now that
    // sessions are memcached-backed (a networked dependency, unlike the
    // old local-file store) rather than a hard failure: confirmed in
    // Sentry (UD-PHP-PR, 2026-09-28) landing in the exact few-minute
    // window of a webapp-srv container recreate. Guard it so a missed
    // session just gets (re)started instead of throwing.
    if (session_status() !== PHP_SESSION_ACTIVE) {
        session_start();
    }
    session_unset();
    session_regenerate_id(true);
    $_SESSION['user_agent'] = $_SERVER['HTTP_USER_AGENT'] ?? '(user agent missing)';
}

define('SESSION_TTL_LOGGED_IN', 60 * 60 * 24 * 180);
define('SESSION_TTL_ANONYMOUS', 60 * 60 * 24);

if (session_status() == PHP_SESSION_NONE && !isset($_GET["sessionless"])) {
    // The memcached session handler stores a session for gc_maxlifetime as
    // of the write at the end of the request, and PHP refuses to change
    // session ini settings once the session is active (UD-PHP-QB) — so the
    // TTL has to be chosen before session_start(). A request without a
    // session cookie is a new visitor (crawlers included) and gets a short
    // one: such sessions filled 60% of memcached (616k, 2026-11-24). A
    // request that carries a cookie keeps the long TTL, which is what a
    // logged-in user needs; a first-ever request that logs in gets the long
    // TTL back on its next request. The cookie itself stays long-lived.
    $hasSessionCookie = isset($_COOKIE[session_name()]);
    ini_set("session.gc_maxlifetime", $hasSessionCookie ? SESSION_TTL_LOGGED_IN : SESSION_TTL_ANONYMOUS);
    ini_set("session.cookie_lifetime", SESSION_TTL_LOGGED_IN);

    ini_set("session.cookie_httponly", "1");
    ini_set("session.cookie_secure", isProd() ? "1" : "0");
    ini_set("session.cookie_samesite", "Lax");

    set_error_handler(fn($errno, $errstr) => log_info($errstr), E_WARNING);
    session_start();
    $_SESSION['user_agent'] = $_SERVER['HTTP_USER_AGENT'] ?? '(user agent missing)';
    restore_error_handler();
}

require(__DIR__ . '/../inc/include.php');
require(__DIR__ . '/../inc/Twig.php');
require(__DIR__ . '/../inc/handlers/index.php');
require(__DIR__ . '/../inc/middleware/index.php');


use Slim\Factory\AppFactory;
use Slim\Exception\HttpNotFoundException;
use Slim\Views\TwigMiddleware;
use Slim\Routing\RouteCollectorProxy;


$app = AppFactory::create();
$app->addRoutingMiddleware();
$twig = initSlimTwig();

$app->add(TwigMiddleware::create($app, $twig));
// klucz danych użytkownika z ciasteczka (W1) – przed handlerami, wewnątrz obsługi błędów
$app->add(new UserKeyMiddleware());

$errorMiddleware = $app->addErrorMiddleware(true, true, !isProd());
$errorHandler = $errorMiddleware->getDefaultErrorHandler();
$customErrorHandler = getCustomErrorHandler($app);
$errorHandler->registerErrorRenderer('text/html', HtmlErrorRenderer::class);
$errorHandler->registerErrorRenderer('application/json', JsonErrorRenderer::class);
$errorMiddleware->setDefaultErrorHandler($customErrorHandler);

$app->group('', function (RouteCollectorProxy $group) { // PDFs
    $group->get('/{appId}.pdf', ApplicationHandler::class . ':applicationPdf');
})  ->add(new RegisteredMiddleware())
    ->add(new PdfMiddleware());

$app->get('/zgloszenia.xlsx', XlsHandler::class . ':xls')
    ->add(new RegisteredMiddleware())
    ->add(new XlsMiddleware());

$app->get('/stats/{file}.csv', CsvHandler::class . ':csv')
    ->add(new CsvMiddleware());

$app->get('/img-{hash}.php', JpegHandler::class . ':jpeg')
    ->add(new JpegMiddleware());

$app->post('/webhooks/mailgun', WebhooksHandler::class . ':mailgun')
    ->add(new JsonMiddleware())
    ->add(new JsonBodyParser());

$app->post('/webhooks/revenuecat', WebhooksHandler::class . ':revenuecat')
    ->add(new JsonMiddleware())
    ->add(new JsonBodyParser());

$app->post('/api/verify-token', SessionApiHandler::class . ':verifyToken')
    ->add(new AuthMiddleware())
    ->add(new JsonMiddleware())
    ->add(new JsonBodyParser());

$app->post('/user/validate', SessionApiHandler::class . ':validateUser')
    ->add(new SecureApiMiddleware())
    ->add(new JsonBodyParser());

// Passkey login: anonymous. Verifies a WebAuthn assertion and returns a
// short-lived Firebase custom token; the browser exchanges it for an ID
// token and posts that to /api/verify-token, which stays the only
// session-creating endpoint (see AuthMiddleware/SessionApiHandler above).
$app->group('/api/passkey', function (RouteCollectorProxy $group) {
    $group->post('/login-options', PasskeyHandler::class . ':loginOptions');
    $group->post('/login-verify', PasskeyHandler::class . ':loginVerify');
})  ->add(new JsonMiddleware())
    ->add(new JsonBodyParser());

// Passkey management: session required. Passkeys are only an additional
// method for existing accounts — there is no account creation here.
$app->group('/api/passkey', function (RouteCollectorProxy $group) {
    $group->post('/register-options', PasskeyHandler::class . ':registerOptions');
    $group->post('/register-verify', PasskeyHandler::class . ':registerVerify');
    $group->get('/list', PasskeyHandler::class . ':listPasskeys');
    $group->delete('/{credentialId}', PasskeyHandler::class . ':remove');
})  ->add(new LoggedInMiddleware())
    ->add(new JsonMiddleware())
    ->add(new JsonBodyParser());

$app->group('/api', function (RouteCollectorProxy $group) { // JSON API
    $group->post('/app/{appId}/image', SessionApiHandler::class . ':image');
    $group->delete('/app/{appId}/image/{image}', SessionApiHandler::class . ':deleteImage');
    $group->patch('/app/{appId}/status/{status}', SessionApiHandler::class . ':setStatus');
    $group->patch('/app/{appId}/fields', SessionApiHandler::class . ':setFields');
    $group->patch('/app/{appId}/send', SessionApiHandler::class . ':sendApplication');
    $group->get('/app/{appId}/recydywa', SessionApiHandler::class . ':recydywa');
    $group->get('/vehicle/{plateId}', SessionApiHandler::class . ':vehicleInfo');
    $group->get('/geo/{lat},{lng}/n', SessionApiHandler::class . ':Nominatim');
    $group->get('/geo/{lat},{lng}/m', SessionApiHandler::class . ':MapBox');
})  ->add(new RegisteredMiddleware())
    ->add(new JsonMiddleware())
    ->add(new JsonBodyParser());

// Rozszerzenie Gmaila (tools/gmail-extension): sesja admina; POST, żeby adresy nie trafiały do logów nginx.
$app->post('/api/admin/contacts', SessionApiHandler::class . ':contacts')
    ->add(new AdminMiddleware())
    ->add(new JsonMiddleware())
    ->add(new JsonBodyParser());

$app->group('/api/chat', function (RouteCollectorProxy $group) { // asystent AI (src/inc/assistant/)
    $group->get('', ChatHandler::class . ':history');
    $group->get('/unread', ChatHandler::class . ':unread');
    $group->post('', ChatHandler::class . ':send');
    $group->delete('', ChatHandler::class . ':clear');
})  ->add(new RegisteredMiddleware())
    ->add(new JsonMiddleware())
    ->add(new JsonBodyParser());

$app->get('/api/chat/photos', ChatHandler::class . ':photos')->add(new RegisteredMiddleware()); // plik ZIP — bez JsonMiddleware

$app->group('/generator', function (RouteCollectorProxy $group) {        
    $group->get('/stream', \generator\ApiAiHandler::class . ':stream');
    $group->get('/topics', \generator\ApiAiHandler::class . ':getTopics');
    $group->get('/form_types', \generator\ApiAiHandler::class . ':getForms');
    $group->get('/targets', \generator\ApiAiHandler::class . ':getTargets');
    $group->get('/parlamentary', \generator\ApiAiHandler::class . ':getParlamentary');
    $group->get('/suggested_parlamentary', \generator\ApiAiHandler::class . ':getSuggestedParlamentary');
    $group->get('/all_parlamentary', \generator\ApiAiHandler::class . ':getAllParlamentaryForSelector');
})  ->add(new RegisteredMiddleware())
    ->add(new JsonMiddleware())
    ->add(new JsonBodyParser());

$app->get('/petition/{petitionId}.docx', DocHandler::class . ':doc')
    ->add(new RegisteredMiddleware())
    ->add(new DocMiddleware());



$app->group('', function (RouteCollectorProxy $group) { // Application
    //$group->any('/start.html', function () { return AbstractHandler::redirect('/maintenance.html'); });
    //$group->any('/nowe-zgloszenie.html', function () { return AbstractHandler::redirect('/maintenance.html'); });

    $group->get('/app', StaticPagesHandler::class . ':app');
    $group->get('/app/', function () { return AbstractHandler::redirect('/app'); });
    $group->get('/app/start', ApplicationHandler::class . ':start');
    $group->get('/start.html', function () { return AbstractHandler::redirect('/app/start'); });
    $group->get('/app/new', ApplicationHandler::class . ':newApplication');
    $group->get('/nowe-zgloszenie.html', function ($request) { return AbstractHandler::redirect('/app/new' . (($qs = $request->getUri()->getQuery()) ? "?$qs" : '')); });

    // POST target kept at both URLs (a redirect can't carry a POST body/method
    // reliably) so old cached form actions keep working; GET is just the
    // refresh/back-button safety net, same as before the rename.
    $group->post('/app/confirm', ApplicationHandler::class . ':confirm');
    $group->post('/potwierdz.html', ApplicationHandler::class . ':confirm');
    $group->get('/app/confirm', function () { return AbstractHandler::redirect('/app/list'); });
    $group->get('/potwierdz.html', function () { return AbstractHandler::redirect('/app/list'); });

    $group->post('/app/done', ApplicationHandler::class . ':finish');
    $group->post('/dziekujemy.html', ApplicationHandler::class . ':finish');
    $group->get('/app/done', function () { return AbstractHandler::redirect('/app/list'); });
    $group->get('/dziekujemy.html', function () { return AbstractHandler::redirect('/app/list'); });

    $group->get('/app/list', ApplicationHandler::class . ':myApps');
    $group->get('/moje-zgloszenia.html', function () { return AbstractHandler::redirect('/app/list'); });
    $group->get('/app/partial', ApplicationHandler::class . ':myAppsPartial');
    $group->get('/my-apps-partial.html', function ($request) { return AbstractHandler::redirect('/app/partial' . (($qs = $request->getUri()->getQuery()) ? "?$qs" : '')); });
    $group->get('/app/partial/{appId}', ApplicationHandler::class . ':applicationShortHtml');
    $group->get('/short-{appId}-partial.html', function ($request, $response, $args) { return AbstractHandler::redirect('/app/partial/' . $args['appId']); });
    $group->get('/app/send', ApplicationHandler::class . ':shipment');
    $group->get('/wysylka.html', function ($request) { return AbstractHandler::redirect('/app/send' . (($qs = $request->getUri()->getQuery()) ? "?$qs" : '')); });

    $group->get('/app/ask-for-status', ApplicationHandler::class . ':askForStatus');
    $group->get('/zapytaj-o-status.html', function ($request) { return AbstractHandler::redirect('/app/ask-for-status' . (($qs = $request->getUri()->getQuery()) ? "?$qs" : '')); });

    $group->get('/tablica-rejestracyjna-{plateId}.html', StaticPagesHandler::class . ':carStatsFull');
    $group->get('/app/recydywa/partial/{plateId}', StaticPagesHandler::class . ':carStatsPartial');
    $group->get('/recydywa-{plateId}-partial.html', function ($request, $response, $args) { return AbstractHandler::redirect('/app/recydywa/partial/' . $args['plateId']); });
    //$group->get('/top100.html', StaticPagesHandler::class . ':top100');
})  ->add(new HtmlMiddleware())
    ->add(new RegisteredMiddleware());

$app->group('', function (RouteCollectorProxy $group) { // Generator
    $group->get('/napisz-pismo-do-polityka.html', GeneratorHandler::class . ':landing');
})  ->add(new HtmlMiddleware());

$app->group('', function (RouteCollectorProxy $group) { // Generator
    $group->get('/generator.html', GeneratorHandler::class . ':generator');
})  ->add(new HtmlMiddleware())
    ->add(new RegisteredMiddleware());    

$app->group('', function (RouteCollectorProxy $group) { // user register
    $group->get('/app/account', UserHandler::class . ':register');
    $group->get('/register.html', function ($request) { return AbstractHandler::redirect('/app/account' . (($qs = $request->getUri()->getQuery()) ? "?$qs" : '')); });
    $group->post('/app/register-ok', UserHandler::class . ':finish');
    $group->post('/register-ok.html', UserHandler::class . ':finish');
    $group->get('/app/register-ok', function () { return AbstractHandler::redirect('/app/account'); });
    $group->get('/register-ok.html', function () { return AbstractHandler::redirect('/app/account'); });
    $group->post('/app/delete-account', UserHandler::class . ':deleteAccount');
})  ->add(new HtmlMiddleware())
    ->add(new LoggedInMiddleware());

$app->group('/.well-known', function (RouteCollectorProxy $group) { // user register
    $group->get('/traffic-advice', StaticPagesHandler::class . ':trafficAdvice');
    $group->get('/assetlinks.json', StaticPagesHandler::class . ':assetlinks');
})   ->add(new JsonMiddleware());

$app->group('/oauth', function (RouteCollectorProxy $group) { // OAuth consent (browser)
    $group->get('/authorize', OAuthHandler::class . ':authorize');
    $group->post('/authorize', OAuthHandler::class . ':consent');
})  ->add(new HtmlMiddleware())
    ->add(new OptionalUserMiddleware());

$app->group('', function (RouteCollectorProxy $group) { // MCP info page (browser, optional login)
    $group->get('/mcp', OAuthHandler::class . ':mcpInfo');
    // Old URL: redirect for everyone, logged in or not — must not require login itself.
    $group->get('/polaczone-aplikacje.html', function () { return AbstractHandler::redirect('/mcp', 301); });
})  ->add(new HtmlMiddleware())
    ->add(new OptionalUserMiddleware());

$app->group('', function (RouteCollectorProxy $group) { // Revoke action (browser)
    $group->post('/mcp/revoke', OAuthHandler::class . ':revokeConnection');
})  ->add(new HtmlMiddleware())
    ->add(new LoggedInMiddleware());

// Wiki (src/inc/Wiki.php, docs/plans/2026-10-28-wiki-w-ud.md). Na prod /wiki obsługuje jeszcze DokuWiki
// (router Traefika) — te trasy zaczną odpowiadać po przełączeniu priorytetu routera.
// Trasy systemowe (/wiki/_…) przed /wiki/{path} — FastRoute dopasowuje w kolejności rejestracji.
$app->group('/wiki', function (RouteCollectorProxy $group) { // edycja
    $group->get('/_edit', WikiHandler::class . ':edit');
    $group->get('/_edit/{path:.+}', WikiHandler::class . ':edit');
    $group->post('/_edit', WikiHandler::class . ':save');
    $group->post('/_edit/{path:.+}', WikiHandler::class . ':save');
    $group->post('/_revert/{revId:[0-9]+}', WikiHandler::class . ':revert');
})  ->add(new HtmlMiddleware())
    ->add(new LoggedInMiddleware());

$app->post('/wiki/_preview', WikiHandler::class . ':preview')
    ->add(new LoggedInMiddleware())
    ->add(new JsonMiddleware())
    ->add(new JsonBodyParser());

$app->group('/wiki', function (RouteCollectorProxy $group) { // odczyt
    $group->get('', WikiHandler::class . ':page');
    $group->get('/', function () { return AbstractHandler::redirect('/wiki', 301); });
    $group->get('/_recent', WikiHandler::class . ':recent');
    $group->get('/_search', WikiHandler::class . ':search');
    $group->get('/_history/{path:.+}', WikiHandler::class . ':history');
    $group->get('/_rev/{revId:[0-9]+}', WikiHandler::class . ':revision');
    $group->get('/{path:.+}', WikiHandler::class . ':page'); // też stare formy DokuWiki (WikiHandler::legacyRedirect)
})  ->add(new HtmlMiddleware())
    ->add(new OptionalUserMiddleware());

$app->group('', function (RouteCollectorProxy $group) { // session-less pages
    $group->get('/', StaticPagesHandler::class . ':root');

    // Kanoniczny adres zgłoszenia: /app/{appId} (widok „app" dla właściciela,
    // „focus" dla osoby postronnej — patrz zgloszenie.html.twig). Dostępny
    // publicznie (OptionalUserMiddleware tej grupy), bo to też link do
    // udostępniania. appId to losowy 12-znakowy ciąg base64url, więc nie koliduje
    // ze statycznymi trasami /app/* (te i tak mają w FastRoute pierwszeństwo).
    $group->get('/app/{appId}', StaticPagesHandler::class . ':applicationHtml');
    // Stare, publiczne adresy → trwałe przekierowanie na kanoniczny /app/{appId}.
    $group->get('/zgloszenie.html', StaticPagesHandler::class . ':applicationRedirect');
    $group->get('/ud-{appId}.html', function ($request, $response, $args) { return AbstractHandler::redirect('/app/' . $args['appId'], 301); });

    $group->get('/login.html', StaticPagesHandler::class . ':login');
    $group->get('/login-ok.html', StaticPagesHandler::class . ':loginOK');
    $group->get('/logout.html', StaticPagesHandler::class . ':logout');
    $group->get('/konto-usuniete.html', StaticPagesHandler::class . ':accountDeleted');

    $group->get('/dostep-do-informacji-publicznej.html', StaticPagesHandler::class . ':publicInfo');

    $group->get('/regulamin.html', StaticPagesHandler::class . ':rules');
    $group->get('/faq.html', StaticPagesHandler::class . ':faq');
    $group->get('/przesluchanie.html', StaticPagesHandler::class . ':hearing');
    $group->get('/galeria.html', StaticPagesHandler::class . ':gallery');

    $group->get('/misja.html', StaticPagesHandler::class . ':misja');

    // Strony przeniesione do wiki — trwałe przekierowanie (301). Statyczne trasy
    // mają w FastRoute pierwszeństwo przed wzorcem /{route}.html poniżej.
    $wikiRedirects = [
        '/przepisy.html' => '/wiki/prawo/przepisy-i-kategorie',
        '/e-doreczenia.html' => '/wiki/wysylka-e-doreczenia',
        '/epuap.html' => '/wiki/wysylka-epuap',
        '/zwrot-za-przesluchanie.html' => '/wiki/zwrot-za-przesluchanie',
        '/zazalenie-na-brak-mandatu.html' => '/wiki/zazalenie-na-decyzje-sm',
    ];
    foreach ($wikiRedirects as $from => $to) {
        $group->get($from, function () use ($to) { return AbstractHandler::redirect($to, 301); });
    }

    $group->get('/{route}.html', StaticPagesHandler::class . ':default');

    $group->map(['GET', 'POST', 'PATCH'], '/{routes:.+}', function ($request) {
        $path = $request->getUri()->getPath();
        log_debug("not-found $path");
        throw new HttpNotFoundException($request);
    });
})  ->add(new HtmlMiddleware())
    ->add(new OptionalUserMiddleware());

$app->run();
