<?PHP
require(__DIR__ . '/../../vendor/autoload.php');
require_once(__DIR__ . '/config.php');
require_once(__DIR__ . '/utils.php');
require_once(__DIR__ . '/store/index.php');
require_once(__DIR__ . '/Logger.php');
require_once(__DIR__ . '/Storage.php');
require_once(__DIR__ . '/FaceBlur.php');
require_once(__DIR__ . '/WipPhotos.php');


if (isProd()) {
  Sentry\init([
    'dsn' => 'https://fb9d61b89dc24608b00a4e02353e5f7f@o929176.ingest.sentry.io/5878025',
    // klucz użytkownika (W1) nie może trafić do Sentry: nagłówek appki i ciasteczko web
    'before_send' => fn(\Sentry\Event $event) => scrubUserKey($event),
  ]);
}

if (!isProd()) {
  error_reporting(E_ALL & ~E_DEPRECATED);
}

?>
