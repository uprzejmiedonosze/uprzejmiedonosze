---
description: Opublikuj nowości z Uprzejmie Donoszę na fanpage'u facebook.com/uprzejmiedonosze.net (z podglądem i potwierdzeniem).
allowed-tools: Read, Edit, Write, Bash(git log:*), Bash(grep:*), Bash(head:*), Bash(jq:*), Bash(curl:*), Bash(source:*), Bash(set:*), Bash(adb:*), Bash(xcrun simctl:*), Bash(magick:*), Bash(bash mask.sh), Bash(sips:*), mcp__play-store-mcp__get_releases
---

Argument (`$ARGUMENTS`) jest opcjonalny: data `RRRR-MM-DD` (zbierz zmiany od tego dnia) albo wskazówka, o czym ma być post (np. „film w zgłoszeniu”).

**1. Od kiedy zbierać zmiany**

Dziennik publikacji: `marketing/facebook-posts.md` – jeden wiersz na post: `data publikacji | zmiany do (data) | wersja appki | link`.
Bierz zmiany **po** dacie „zmiany do” z ostatniego wiersza. Brak pliku i argumentu → zapytaj, od kiedy (nie publikuj całej historii).

**2. Źródła**

- Serwis: `src/templates/changelog.html.twig` (sekcje `<h4>data</h4>`, najnowsze na górze).
- Aplikacja mobilna: `../uprzejmiedonosze-pro/CHANGELOG.md` (sekcje `## vX.Y.Z — data`). Sekcję `RELEASE-CANDIDATE` pomiń – jeszcze nie wydana.

Wybierz tylko to, co **zauważy i doceni użytkownik**: nowe funkcje, nowe kategorie, zmiany w treści zgłoszeń, zmiany
w straży miejskiej / Policji, istotne naprawy. Pomiń: porządki w repo, wydajność, logi, bezpieczeństwo (nie opisuj
dziur ani naprawionych podatności), drobne poprawki. Ta sama funkcja z obu dzienników to jedna pozycja.
Jeśli nie ma nic wartego posta – powiedz to i zakończ.

**3. Sprawdź, czy to już jest dostępne**

Nie ogłaszaj wersji, której użytkownicy nie mogą zainstalować:

- Android: wersja z dziennika appki jest wydana, gdy `android.latestVersion` w `src/api/config/app.json` jest jej równa
  lub wyższa, a `get_releases` (`net.uprzejmiedonosze.pro`) pokazuje track `production` jako `completed` (narzędzie
  podaje tylko `versionCode`, nie numer wersji).
- iPhone: `curl -s 'https://itunes.apple.com/lookup?bundleId=net.uprzejmiedonosze.pro&country=pl' | jq '.results[0].version'`.
  `null` → appki nie ma w polskim App Store: nie pisz, że jest, i nie linkuj TestFlight bez zgody użytkownika.
- Serwis WWW: wpis liczy się tylko, gdy jego sekcja z datą jest na **produkcyjnej** stronie
  `https://uprzejmiedonosze.net/changelog.html` (commit na `main` to jeszcze nie wdrożenie).

Pozycje jeszcze niedostępne pomiń albo oznacz w treści („na iPhone wkrótce”).

**4. Napisz post**

Po polsku, do kierowców–sąsiadów, nie do programistów: pierwsze zdanie mówi, co nowego zyskuje użytkownik, potem
2–5 punktów (mogą być z emoji), bez nazw technicznych i bez przesady. Do ok. 800 znaków. Bez zmyślania: każde zdanie
ma pokrycie w dzienniku. Tablic rejestracyjnych, zdjęć i danych użytkowników nie dodawaj.

Na końcu treści dodaj link (post jest zdjęciem, więc link musi być w tekście):
`https://uprzejmiedonosze.net/changelog.html`, a gdy post jest tylko o aplikacji na Androida –
`https://play.google.com/store/apps/details?id=net.uprzejmiedonosze.pro`.

**5. Obrazek: dwa zrzuty w ramkach telefonów**

Wybierz dwa ekrany, które pokazują to, o czym jest post (nie ogólny pulpit, jeśli post jest o filmie). Zapisz je jako
`marketing/l.png` (lewy) i `marketing/r.png` (prawy), 1080×2400.
Ścieżki `marketing/…` są względem tego repo – po `cd` do repo appki używaj pełnych.

*Aplikacja* (gdy post dotyczy appki) – domyślnie **iOS Simulator** z dev clientem (`net.uprzejmiedonosze.pro.dev`),
zalogowanym na stagingu. Metro w tle, z repo appki (port 8082, bo 8081 bywa zajęty), po pracy je zatrzymaj:

```bash
cd ../uprzejmiedonosze-pro && APP_VARIANT=development EXPO_PUBLIC_UD_ENV=staging npx expo start --dev-client --port 8082
```

```bash
D=<udid z `xcrun simctl list devices booted`>
xcrun simctl openurl $D 'udpro-dev://expo-development-client/?url=http%3A%2F%2Flocalhost%3A8082'   # poczekaj ok. 60 s
xcrun simctl openurl $D 'udpro-dev:///app/list'                                                   # poczekaj ok. 5 s
xcrun simctl io $D screenshot marketing/l.png
```

**Zrzuty muszą być aktualne.** Przy każdym uruchomieniu odczytaj numer z ostatniego wpisu `## vX.Y.Z` w CHANGELOG-u
appki (nigdy z pamięci ani z tego pliku; `RELEASE-CANDIDATE` to jeszcze nie wydanie) i porównaj z nagłówkiem appki. Dev client
pokazuje w nagłówku wersję z natywnego builda, więc po wydaniu trzeba go przebudować:
`eas build --profile development --platform android|ios` i zainstalować. Starsza wersja w nagłówku → zatrzymaj się.

Przed zrzutami wyłącz pływający przycisk narzędzi (menu deweloperskie → „Tools button”). Symulator nie ma kamery
(podgląd aparatu jest czarny). Dev build ma w nagłówku „UD Test X.Y.Z” – wskaż to w podglądzie.

*Telefon z Androidem po USB* (gdy jest podłączony – `adb devices`), ten sam dev client i Metro co wyżej:

```bash
adb reverse tcp:8082 tcp:8082
adb shell am start -a android.intent.action.VIEW -d 'udpro-dev://expo-development-client/?url=http%3A%2F%2Flocalhost%3A8082'
sleep 60; adb shell am start -a android.intent.action.VIEW -d udpro-dev:///app/list net.uprzejmiedonosze.pro.dev
sleep 5; adb exec-out screencap -p > marketing/l.png
```

Wydanie produkcyjne (bez „Test” w nagłówku): pakiet `net.uprzejmiedonosze.pro`, linki `udpro:///…`, bez Metro.

Deep linki: `udpro:///app`, `/app/new`, `/app/list`, `/app/waiting`, `/app/account`, `/app/camera` (symulator:
`udpro-dev`). Ekranu, do którego nie ma linku, użytkownik otwiera sam – poproś i poczekaj.

*WWW* (publiczne strony, bez logowania) – `$PAGE` to adres, `$OUT` to `l` albo `r`:

```bash
"/Applications/Google Chrome.app/Contents/MacOS/Google Chrome" --headless=new --disable-gpu --hide-scrollbars \
  --window-size=500,1112 --force-device-scale-factor=2.16 --user-data-dir="$SCRATCHPAD/chrome-$OUT" \
  --virtual-time-budget=8000 --screenshot="$PWD/marketing/$OUT.png" "$PAGE"
```

(Węższe okno niż 500 px headless Chrome obcina z prawej.)

Dopasuj oba zrzuty do rozmiaru i złóż obrazek (`mask.sh` czyta pliki z bieżącego katalogu i zapisuje
`marketing/RRRR-MM-DD.png`, nadpisując plik z tego samego dnia – jeśli już jest i nie powstał w tej sesji, zapytaj):

```bash
cd marketing
for f in l.png r.png; do magick $f -resize 1080x2400^ -gravity north -extent 1080x2400 $f; done
bash mask.sh
```

**Obejrzyj wynik narzędziem Read.** Fanpage jest publiczny: jeśli widać e-mail, imię i nazwisko, adres użytkownika,
komentarze prywatne albo ekran Konta – wymień zrzut. Tablice rejestracyjne i adresy cudzych zgłoszeń wskaż
użytkownikowi i zapytaj, czy mają zostać, czy je rozmyć (`magick l.png -region WxH+X+Y -blur 0x18 l.png`).

**6. Podgląd i potwierdzenie**

Pokaż obrazek (Read, a przy zdalnej sesji też SendUserFile), pełny tekst z linkiem, zakres zmian (od–do), listę pominiętych pozycji (jednym zdaniem) i zapytaj, czy publikować.
Publikacja jest publiczna i praktycznie nieodwracalna: **bez wyraźnego „tak” nic nie wysyłaj**. Po poprawkach pokaż
podgląd jeszcze raz.

**7. Sekrety i kontrola**

`.env.social` w katalogu głównym repo (nieśledzony przez git):

```
FACEBOOK_PAGE_ID=...            # strona uprzejmiedonosze.net
FACEBOOK_PAGE_ACCESS_TOKEN=...  # długożyjący token TEJ strony: pages_manage_posts + pages_read_engagement
```

Brak pliku → zatrzymaj się i poproś, żeby użytkownik go utworzył:
1. developers.facebook.com/tools/explorer: wybierz aplikację `dev.zenfeed.eu` (ta sama publikuje na ZenFeed), „User Token”, uprawnienia `pages_show_list`,
   `pages_read_engagement`, `pages_manage_posts`, „Generate Access Token” i zaznacz stronę uprzejmiedonosze.net
   (jeśli aplikacja była już autoryzowana dla innej strony, wybierz „Edytuj ustawienia” i dopiero tam ją dopisz).
2. developers.facebook.com/tools/debug/accesstoken: wklej token, „Debug”, „Extend Access Token” (długożyjący).
3. Z powrotem w Explorerze wstaw długożyjący token i wywołaj `me/accounts?fields=id,name,access_token`:
   `id` i `access_token` przy uprzejmiedonosze.net to dwie wartości do pliku.

Przed pierwszą publikacją niech sprawdzi w panelu aplikacji Meta, czy jest w trybie Live (w trybie Development
posty mogą być widoczne tylko dla osób z rolą w aplikacji). Token strony ZenFeed z drugiego repo tu nie zadziała.
Nigdy nie wypisuj tokenu ani zawartości pliku.

Przed publikacją (tylko odczyt) sprawdź, że token należy do właściwej strony i że tego jeszcze nie ma:

```bash
set -a; source .env.social; set +a
curl -s -H "Authorization: Bearer ${FACEBOOK_PAGE_ACCESS_TOKEN}" "https://graph.facebook.com/app?fields=name"
curl -s -H "Authorization: Bearer ${FACEBOOK_PAGE_ACCESS_TOKEN}" "https://graph.facebook.com/me?fields=id,name"
curl -s -H "Authorization: Bearer ${FACEBOOK_PAGE_ACCESS_TOKEN}" "https://graph.facebook.com/${FACEBOOK_PAGE_ID}/posts?fields=message,created_time,permalink_url&limit=10"
```

Wywołania celowo nie mają numeru wersji Graph API (używana jest domyślna wersja aplikacji).

`id` musi być równe `FACEBOOK_PAGE_ID`. Podobny post już na stronie → powiedz o tym i zapytaj jeszcze raz.

**8. Publikacja**

Zatwierdzony tekst zapisz do pliku w scratchpadzie (`post.txt`), potem opublikuj zdjęcie z podpisem
(`$IMAGE` to `marketing/RRRR-MM-DD.png`):

```bash
set -a; source .env.social; set +a
curl -s -X POST "https://graph.facebook.com/${FACEBOOK_PAGE_ID}/photos" \
  -H "Authorization: Bearer ${FACEBOOK_PAGE_ACCESS_TOKEN}" \
  -F "source=@${IMAGE}" \
  -F "caption=<${SCRATCHPAD}/post.txt"
```

(`SCRATCHPAD` i `IMAGE` ustaw w tym samym poleceniu.) Sukces → `{"id":"…","post_id":"<page_id>_<post_id>"}`. Błąd →
pokaż treść odpowiedzi Graph API; nie ponawiaj w ciemno, najpierw sprawdź, czy post nie powstał.

**9. Zapisz w dzienniku**

Dopisz wiersz do `marketing/facebook-posts.md` (utwórz z nagłówkiem tabeli, jeśli go nie ma) i podaj link do posta
`https://facebook.com/<post_id>`. Commit tylko, gdy użytkownik o to poprosi.
