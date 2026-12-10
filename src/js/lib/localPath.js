/**
 * Cel przekierowania z parametru `next`: ścieżka w serwisie albo `fallback`. Odrzuca inne originy i schematy
 * (`javascript:`), a zbędne ukośniki na początku skraca, bo `//host` to już obcy adres. Serwerowy odpowiednik:
 * AbstractHandler::localPath().
 */
export function localPath(next, fallback = '/app/start') {
    if (!next) return fallback
    try {
        const url = new URL(next, location.origin)
        if (url.origin !== location.origin || url.protocol !== location.protocol) return fallback
        return url.pathname.replace(/^\/+/, '/') + url.search + url.hash
    } catch {
        return fallback
    }
}
