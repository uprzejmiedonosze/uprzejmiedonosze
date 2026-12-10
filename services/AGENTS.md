# services/ — Docker, build, środowiska, logowanie

## Usługi (`services/compose.yml`)

| Service | dev | staging | prod | Role |
|---------|:---:|:-------:|:----:|------|
| `firebase-emulator` | ✓ | | | Firebase Auth emulator |
| `mailpit`, `firebase-mail-bridge` | ✓ | | | Lokalne przechwytywanie maili |
| `builder` | ✓ | | | Watches src/, runs parcel + poll loop (`webapp/watch.sh`) |
| `builder-test` | test | | | Jednorazowy kontener dla `make test` (bez `container_name`, działa obok `make dev`) |
| `webapp` | ✓ | | | nginx + PHP-FPM (code from builder volume) |
| `webapp-srv` | | ✓ | ✓ | nginx + PHP-FPM (code baked in image) |
| `memcached` | ✓ | ✓ | ✓ | Cache + jedyny magazyn sesji PHP (warm restart, patrz niżej) |
| `face-detect-consumer` | | ✓ | ✓ | PHP daemon — kolejka detekcji twarzy (ADR 0003) |
| `worker-cron` | | ✓ | ✓ | supercronic — cleanup, stats, s3-sync (`webapp/crontab`) |

Poza tym compose: Matomo (`matomo.nieradka.com`, zewnętrzny) oraz `/wiki` na prod — osobny projekt
`../wiki.uprzejmiedonosze` (DokuWiki) na wspólnej sieci Traefik `edge`, z routerem `PathPrefix(/wiki)`
o wyższym priorytecie niż `Host(uprzejmiedonosze.net)` z `webapp-srv`. Zobacz jego własny `CLAUDE.md`.
Na staging/dev/**shadow** (router DokuWiki pasuje tylko do `Host(uprzejmiedonosze.net)`) `/wiki` obsługuje już wiki
wbudowane w UD (`WikiHandler`, nginx `location ^~ /wiki`). **Shadow współdzieli `db/` z prod** — pierwsze wejście na
shadow `/wiki/sluzby` zamraża slugi jednostek w prodowym `wiki.sqlite`, a edycje na shadow lądują w prod.
Nie deployuj wiki na shadow przed wgraniem prodowej `wiki.sqlite`;
przełączenie prod = `docker compose stop wiki` w projekcie DokuWiki (Traefik usuwa jego router, `/wiki` przejmuje UD;
rollback = `start`). Plan: `docs/plans/2026-10-29-wiki-wdrozenie.md`.

`memcached` to jedyny magazyn sesji PHP (`session.save_handler=memcached`). Działa z warm restartem
(`-e /data/memory_file` na wolumenie `memcached-data`, `stop_signal: SIGUSR1`), więc łagodny stop/recreate/restart
dockerd nie wylogowuje użytkowników; sesje traci tylko twardy kill (SIGKILL, OOM, crash hosta). Uszkodzony lub pusty
`memory_file.meta` (np. zapis przy pełnym dysku) powoduje segfault przy każdym starcie — komenda startowa w compose
go wtedy usuwa (marker `.loading`), więc memcached startuje pusty zamiast wpaść w pętlę restartów (każdy request = 500). Nie włączaj
`live-restore` w dockerd — kontenery nie byłyby wtedy łagodnie zatrzymywane przy wyłączaniu hosta. Strojenie locka sesji
(`memcached.sess_lock_wait_min/max`, w **milisekundach**) jest w `services/webapp/Dockerfile`.

Pamięć memcached (`-m 256`) zjadały sesje anonimowe (roboty; 616 tys. sesji = ok. 60% danych, 2026-11-24) oraz cache geo/ALPR
bez TTL. Dlatego TTL sesji jest dwustopniowy (`src/index.php`: `SESSION_TTL_ANONYMOUS` 1 dzień dla żądań **bez** cookie sesji,
`SESSION_TTL_LOGGED_IN` 180 dni dla żądań z cookie), a `\cache\geo\set`/`\cache\alpr\set`/Recydywa mają TTL 30/90/30 dni.
`session.*` w `ini_set` da się zmienić tylko **przed** `session_start()` (aktywna sesja = warning, UD-PHP-QB) — nie próbuj
ustawiać TTL w shutdown function. Kod, który zapisuje **cudzą** sesję (`SessionApiHandler::validateUser`), ustawia długi TTL
przy zamkniętej sesji.
Diagnoza pamięci: `echo stats` oraz `lru_crawler metadump all` (`exp`/`la` to bezwzględne timestampy) przez `nc` w kontenerze
`prod-memcached-1`; `stats cachedump` zwraca tylko najświeższe wpisy i zaniża proporcje.

Statystyki globalne (`src/inc/store/GlobalStats.php`: liczniki strony głównej, wykresy `/statystyki.html`) liczy
**wyłącznie** `worker-cron` (`tools/refresh-stats.php`: pełny przebieg 5:00 i 23:40, `--missing-only` co godzinę).
Request tylko czyta memcached — przy braku danych strona główna chowa liczby (+ ostrzeżenie w Sentry), a wykresy są
puste. staging i shadow nie mają `worker-cron`, więc nie mają tych statystyk.

Listę patronów `worker-cron` pobiera co 5 minut (`tools/refresh-patronite.php`). Bez crona (dev, staging, shadow) odświeża ją
dopiero request po wygaśnięciu cache'u (24 h).

## Środowiska

| | dev | staging | prod | shadow |
|---|---|---|---|---|
| Host | `localhost` | `staging.uprzejmiedonosze.net` | `uprzejmiedonosze.net` | `shadow.uprzejmiedonosze.net` |
| APP_ENV | `dev` | `staging` | `prod` | `prod` |
| webapp port | 80 | brak (Traefik) | brak (Traefik) | brak (Traefik) |
| Firebase | Emulator | Real | Real | Real |
| Sentry | off | off | on | jak prod |
| S3 | off | on | on | jak prod |
| CDN prefix | `cdn2` | `cdn2stg` | `cdn2` | `cdn2` |

**shadow** (od 2026-10-06): `/opt/uprzejmiedonosze-shadow` na hoście, pełny mirror prod (`APP_ENV=prod`,
**prawdziwa wysyłka maili**). Dane prod przez symlinki (`/var/www/shadow.uprzejmiedonosze.net/{db,cdn2,cdn}` →
`../uprzejmiedonosze.net/`) — `store.sqlite` (5.6 GB, WAL) jest produkcyjny, więc **wszystko na shadow
mutuje dane prod**. Tylko `webapp-srv` + `memcached` (worker dublowałby crony prod). Router Traefik
`ud-shadow` przez `TRAEFIK_ENV` w `.env.shadow`; `LOG_IDENT=shadow-webapp-srv`. Deploy: `make deploy-shadow`.

**Deploy bez przestoju** ([ADR 0009](../docs/adr/0009-rolling-deploy.md)): `scripts/deploy.sh` robi rolling update
`webapp-srv` (nowy kontener obok starego, stary zatrzymany dopiero po healthchecku `/healthz`; błąd = stary zostaje).
`webapp-srv` nie ma `ports:` ani `container_name` — nie dodawaj. Po wdrożeniu `make deploy-*` sprawdza
`/version.txt` == `git rev-parse HEAD`. Rollback: `bash scripts/deploy.sh <env> <tag starszego obrazu>` na hoście.

Obrazy/CDN: dev zapisuje do `/var/www/uprzejmiedonosze.net/cdn2/` w kontenerze (ginie przy restarcie — OK);
staging `cdn2stg/`, prod `cdn2/` na serwerze, synchronizowane do Backblaze B2. Prefiks: `\storage\cdnPrefix()`.

## Build (`webapp/Dockerfile`, `webapp/build.sh`, `webapp/watch.sh`)

- Etapy `builder`/`webapp`/`worker` dziedziczą ze wspólnego `php-base` (`debian:bookworm-slim` + Sury PHP
  + wspólne rozszerzenia) — dzięki temu BuildKit współdzieli cache. Nie wracaj do osobnych obrazów `node:*`/`nginx:*`.
- **`sharp` trzymaj na `^0.33.5`** — Parcel 2.16 (`@parcel/transformer-image/lib/loadSharp.js`) ma zaszyte
  `SHARP_RANGE = '^0.33.5'`; nowszy sharp wywala transformacje obrazów (`?width=`/`?as=`)
  („Could not find module sharp satisfying ^0.33.5”). Dlatego audyt npm w CI gate'uje tylko zależności runtime
  (`npm audit --omit=dev`); nie podnoś sharp, dopóki Parcel nie poszerzy zakresu.
- `webapp` instaluje `nginx` z repo nginx.org przypiętego `Pin-Priority` (Debianowe `nginx`/`nginx-light` = 1.22.1
  i konfliktują; klucz jako `.asc`, bez gnupg). `builder` instaluje Node przez NodeSource. Rozszerzenia per etap
  (`-cli`, `-fpm`, `-opcache`, `-memcached`). TeX to jawna lista pakietów (nie meta `texlive`); `python3`
  w obrazie `webapp` pochodzi z `texlive-latex-extra` (twarda zależność), nie z naszych pakietów. Bez `vim`/`locales`.
- **Build release (staging/prod/shadow) jest podzielony na etapy wg tego, co czytają** (`build.sh <krok>`):
  `js` (tylko `src/js`), `images` (`src/img` + szablony), `php` (kopiowanie PHP/Twig/SQL/JSON, lint, PHPUnit,
  `composer --no-dev` — testy lecą na `HOST=localhost` jak `make test`), `release` (jedyny etap z `ARG APP_HOST`/`APP_HTTPS`:
  `config.env.php`, CSS, sitemap, fail2ban). Zmiana w samym PHP nie przebudowuje parcela, a przełączenie
  staging→prod→shadow powtarza tylko `release`. **Nie przenoś `ARG APP_HOST` wyżej** — unieważni cache wszystkich
  etapów za nim. Nowe wejście dla JS/obrazów/PHP → dopisz je do `COPY` właściwego etapu w Dockerfile.
  W obrazach runtime kod idzie zawsze na końcu (po konfigu nginx/php.ini), żeby zmiana kodu nie powtarzała warstw konfiguracyjnych.
- `EXPORT_STAGE` (ARG, domyślnie `release`): skąd `webapp`/`worker` kopiują kod. Dev ustawia `builder` w `compose.yml`
  (pusty `export/`, kod z bind mounta) — dzięki temu `make dev` nie robi release builda. `scripts/sentry-release.sh`
  wyciąga zbundlowany JS z etapu `js` (ten sam, z którego idzie obraz).
- `build.sh` nie jest używany w dev: tam `watch.sh`.
- `watch.sh` (dev): pierwszy pełny build, potem `parcel watch` (CSS/JS) + pętla `find -newer` (PHP/Twig/SQL/JSON).

## Pułapki środowiska dev

- **Zmiany w `src/js/` często nie trafiają do bundla** — inotify nie przechodzi niezawodnie przez bind mount
  macOS→Linux. Wymuś przebudowę:
  `docker exec builder sh -c 'cd /build && node_modules/.bin/parcel build --dist-dir export/public/js/ src/js/<entry>.js'`
  i sprawdź `grep`-em w zbudowanym bundlu. PHP/Twig/JSON łapią się niezawodnie.
- `builder` bywa zatrzymany: `docker ps`, w razie potrzeby `docker start builder webapp`.
- `rm -rf export/` przy działającym `webapp` może zepsuć namespace montowania (404 wszędzie, „possible container
  breakout detected”). Restart nie pomaga, trzeba:
  `docker compose -f services/compose.yml -p uprzejmiedonosze-dev --profile dev up -d --force-recreate webapp builder`.
- Zalogowany użytkownik dev: `docker exec webapp sqlite3 /var/www/uprzejmiedonosze.net/db/store.sqlite -init /var/www/uprzejmiedonosze.net/webapp/sql/init_registered.sql`,
  potem `curl -H "Cookie: UDSESSIONID=<wartość z cypress/support/commands.js>" http://localhost/app`.
- Weryfikacja zmian UI: `curl` na lokalny docker; wizualną weryfikację robi użytkownik.

- **Webhooki Mailguna:** przy pustym `MAILER_WEBHOOK_SECRET` (domyślnie w dev) aplikacja odrzuca wszystkie – ustaw
  sekret, jeśli chcesz je testować.

## Logowanie

Szczegóły i uzasadnienie: [ADR 0002](../docs/adr/0002-logging-via-journald.md). W skrócie: `webapp-srv`,
`face-detect-consumer`, `worker-cron` montują `/run/systemd/journal`; `Logger.php` wysyła tam datagramy syslog
z poprawną severity i `LOG_IDENT`. nginx `error_log` tak samo (generowane przez `init.sh`), `access_log` na stdout.
Nie przełączaj logów z powrotem na stdout/stderr — `catch_workers_output` w `www.conf` scala oba strumienie.

**Bez e-maili w logach.** Logger dopisuje do linii pseudonim użytkownika `u:xxxxxxxx` (HMAC z `LOG_PSEUDONYM_KEY`, ten sam klucz na prod i shadow),
nie e-mail. Nie wstawiaj e-maili do komunikatów `log_*` ani wyjątków – użyj `logUserId($email)`. `appId` i IP mogą być w logach.

**Limity miejsca (host).** Logi aplikacji idą do journald — bez `SystemMaxUse` w `/etc/systemd/journald.conf`
journal rośnie do 10% dysku (na prod było 4G). Kontenery na `json-file`, których nie obejmuje ten compose
(`/opt/edge`: traefik/crowdsec/tailscale, `memcached`, `/opt/westival-static`, `/opt/parkowanie.szczecin.pl`),
nie mają rotacji w swoich plikach — limit jest globalny w `/etc/docker/daemon.json`
(`log-opts: max-size=100m, max-file=3`) i obowiązuje **tylko kontenery utworzone po** `systemctl restart docker`
(stare zachowują `LogConfig: {}` — trzeba `--force-recreate`). Traefik loguje cały access log jako JSON na stdout.
Cache Twiga (`/var/cache/uprzejmiedonosze.net/twig-*`) tworzy katalog na każdy deploy i nigdy się nie czyści —
prune przez `find … -maxdepth 1 -type d -name 'twig-*' -mtime +7`.

## Serwery

- **Nigdy `sudo`** (także `sudo -n` przez SSH). Komendy wymagające roota albo dotykające prod storage
  (np. `rclone` na B2) — podaj komendę użytkownikowi, nie uruchamiaj sam.
- `make init-db-staging` kasuje dane staging.
