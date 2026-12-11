<?php
use Slim\Exception\HttpException;
use Slim\Interfaces\ErrorRendererInterface;

require_once(__DIR__ . '/../PublicError.php');

class JsonErrorRenderer implements ErrorRendererInterface {
    /**
     * @SuppressWarnings(PHPMD.UnusedFormalParameter)
     */
    public function __invoke(Throwable $exception, bool $displayErrorDetails): string {
        return exceptionToErrorJson($exception);
    }
}

function exceptionToErrorJson($exception): string {
    $code = $exception->getCode();
    if ($exception instanceof HttpException) {
        $code = $exception->getCode();
    }
    if (!is_int($code) || $code < 100 || $code > 599) {
        $code = 500;
    }

    $response = Array(
        "error" => publicErrorMessage($exception),
        "status" => $code
    );

    if ($exception instanceof HttpException)
        $response["description"] = $exception->getDescription();
    if ($exception->getPrevious() instanceof MissingParamException)
        $response["param"] = $exception->getPrevious()->getParam();
    if ($exception instanceof ValidationException)
        $response["field"] = $exception->getField();
    elseif ($exception->getPrevious() instanceof ValidationException)
        $response["field"] = $exception->getPrevious()->getField();
    if ($exception instanceof \quota\QuotaExceededException)
        $response["quota"] = $exception->status;
    if (!isProd()) {
        $response["location"] = $exception->getFile() . ":" . $exception->getLine();
    }
    $previous = $exception->getPrevious();
    if ($previous) {
        if ($previous->getMessage() === $exception->getMessage())
            $response["reason"] = $response["error"];
        elseif (isPublicException($previous))
            $response["reason"] = $previous->getMessage();
    }
    return json_encode($response, JSON_UNESCAPED_UNICODE);
}
