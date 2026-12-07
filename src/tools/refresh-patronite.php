<?PHP namespace patronite;

require_once(__DIR__ . '/../../vendor/autoload.php');
require_once(__DIR__ . '/../inc/include.php');
require_once(__DIR__ . '/../inc/integrations/curl.php');

try {
    \patronite\refresh();
} catch (\Throwable $e) {
    // zostaje poprzednia lista; trwałą awarię łapie alarm ud_patronite_error_rate w netdata
    \log_info('refresh-patronite: ' . $e->getMessage());
}

