<?PHP namespace assistant;

require_once(__DIR__ . '/Tools.php');
require_once(__DIR__ . '/Attachments.php');

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\Autolink\AutolinkExtension;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\MarkdownConverter;

/**
 * Asystent AI na stronie: pamięta rozmowę (\chat\ — store.sqlite), odpowiada na podstawie bazy wiedzy, aktów prawnych
 * i zgłoszeń użytkownika (narzędzia z Tools.php) i — gdy nie potrafi pomóc — kieruje na stronę kontaktową.
 * Decyzje i rozszerzanie: docs/adr/0008-chat-assistant.md.
 */

/** Błąd do pokazania użytkownikowi; kod = status HTTP (400 zła wiadomość, 429 limit). */
final class ChatException extends \RuntimeException {}

/** Test seam: podstaw \OpenAI\Testing\ClientFake (jak \vision\VisionClient). */
final class ChatClient {
    private static ?object $override = null;

    public static function set(?object $client): void {
        self::$override = $client;
    }

    public static function get(): object {
        if (self::$override !== null) return self::$override;
        return \OpenAI::factory()
            ->withApiKey(OPENAI_API_KEY)
            ->withProject(OPENAI_PROJECT)
            ->withHttpClient(new \GuzzleHttp\Client(['timeout' => OPENAI_CHAT_TIMEOUT]))
            ->make();
    }
}

/**
 * Kto widzi asystenta (widżet i /api/chat): każdy zalogowany użytkownik z adresem e-mail (rozmowa jest per e-mail).
 * Tylko załączniki to osobny, węższy warunek: aktywni patroni (attachments\isAllowed).
 */
function isAvailable(\user\User $user): bool {
    return (string)$user->getEmail() !== '';
}

const CONTACT_FALLBACK = "Przepraszam, nie mogę teraz odpowiedzieć na to pytanie. "
    . "Napisz do nas przez [stronę kontaktową](" . tools\CONTACT_URL . ") — odpowiemy.";

/** Linia „Rozmówca: …” — imię i płeć z konta (płeć jawna albo zgadnięta z imienia; bez imienia/płci: forma neutralna). */
function interlocutor(\user\User $user): string {
    $name = trim((string)$user->getFirstName());
    $sex = $name === '' ? '?' : $user->getSexIdentifier();
    $gender = ['m' => 'mężczyzna (formy męskie: „zgłosiłeś”)', 'f' => 'kobieta (formy żeńskie: „zgłosiłaś”)'][$sex] ?? 'nieznana (formy bezosobowe)';
    return 'Rozmówca: ' . ($name !== '' ? "$name, " : 'imię nieznane, ') . "płeć: $gender.";
}

function buildSystemPrompt(\user\User $user): string {
    $skills = '';
    foreach (corpus\skills() as $s) $skills .= "- {$s['name']}: {$s['description']}\n";
    $acts = '';
    foreach (corpus\acts() as $a) $acts .= "- {$a['id']}: {$a['title']}" . ($a['ref'] ? " ({$a['ref']})" : '') . "\n";
    // Rola i zasady: prompt.md (zwykły tekst, {{data}} i {{kontakt}} podstawiane tutaj); reszta doklejana z korpusu.
    $base = strtr(trim(file_get_contents(__DIR__ . '/prompt.md')), ['{{data}}' => date('Y-m-d'), '{{kontakt}}' => tools\CONTACT_URL, '{{rozmowca}}' => interlocutor($user)]);

    return trim("$base\n\n" . ($acts !== '' ? "AKTY PRAWNE dostępne w narzędziach (parametr act):\n$acts\n" : '')
. ($skills !== '' ? "SKILLE (instrukcje do zadań złożonych; załaduj narzędziem load_skill, gdy pasują do prośby):\n$skills\n" : '')
. (($b = corpus\basics()) !== '' ? "PODSTAWY O SERWISIE:\n$b\n" : ''));
}

/**
 * Wiadomości do modelu: prompt systemowy + ostatnie CHAT_CONTEXT_MESSAGES z zapisanej rozmowy.
 * Powiadomienia systemowe wchodzą jako wiadomości asystenta z prefiksem — użytkownik może o nie dopytać.
 */
function buildMessages(\user\User $user, array $attachments = []): array {
    $messages = [['role' => 'system', 'content' => buildSystemPrompt($user)]];
    $history = \chat\history($user->getEmail(), CHAT_CONTEXT_MESSAGES);
    $last = array_key_last($history);
    foreach ($history as $i => $m) {
        $files = array_column($m['meta']['attachments'] ?? [], 'name');
        $messages[] = match (true) {
            // Bieżąca wiadomość z plikami: model dostaje same pliki (bajtów nie przechowujemy).
            $m['role'] === 'user' && $i === $last && $attachments => ['role' => 'user', 'content' => attachments\contentParts($m['content'], $attachments)],
            $m['role'] === 'user' => ['role' => 'user', 'content' => $m['content'] . ($files ? "\n[Załączone pliki: " . implode(', ', $files) . ' — niedostępne w tej wiadomości]' : '')],
            $m['role'] === 'notification' => ['role' => 'assistant', 'content' => '[Powiadomienie systemowe] ' . $m['content']],
            default => ['role' => 'assistant', 'content' => $m['content']],
        };
    }
    return $messages;
}

/**
 * Parametry wywołania Responses API (gpt-6.1-terra nie obsługuje narzędzi przez Chat Completions).
 * `store: false` — rozmowy nie zostają po stronie OpenAI; dlatego rozumowanie wraca do nas zaszyfrowane
 * i w pętli narzędzi trzeba je odesłać (replayItems()).
 * @param list<array<string,mixed>> $input
 * @return array<string,mixed>
 */
function responseParams(string $instructions, array $input, bool $withTools): array {
    $params = [
        'model' => OPENAI_CHAT_MODEL,
        'instructions' => $instructions,
        'input' => $input,
        'max_output_tokens' => OPENAI_CHAT_MAX_TOKENS,
        'store' => false,
    ];
    // Rodzina „reasoning” nie przyjmuje temperature, klasyczne modele nie przyjmują reasoning.
    if (preg_match('/^(gpt-[56]|o1|o3|o4)/', OPENAI_CHAT_MODEL)) {
        $params['reasoning'] = ['effort' => 'low'];
        $params['include'] = ['reasoning.encrypted_content'];
    } else {
        $params['temperature'] = 0.3;
    }
    if ($withTools) {
        // Responses API ma płaską definicję funkcji; strict=false, bo część parametrów narzędzi jest opcjonalna.
        $params['tools'] = array_map(fn($t) => ['type' => 'function', 'strict' => false] + $t['function'], tools\definitions());
        $params['tool_choice'] = 'auto';
    }
    return $params;
}

/**
 * Elementy odpowiedzi modelu, które trzeba odesłać w następnej rundzie razem z wynikami narzędzi.
 * @return list<array<string,mixed>>
 */
function replayItems(array $output): array {
    $items = [];
    foreach ($output as $o) {
        if ($o->type === 'reasoning') {
            $items[] = ['type' => 'reasoning', 'id' => $o->id, 'summary' => array_map(fn($s) => $s->toArray(), $o->summary),
                'encrypted_content' => $o->encryptedContent];
        } elseif ($o->type === 'function_call') {
            $items[] = ['type' => 'function_call', 'call_id' => $o->callId, 'name' => $o->name, 'arguments' => $o->arguments];
        }
    }
    return $items;
}

/**
 * Koszt wywołań LLM w USD wg cennika $MODEL_PRICING (USD za 1 mln tokenów); nieznany model = 0.
 * @param array{prompt:int,completion:int} $usage
 */
function costUsd(array $usage, string $model = OPENAI_CHAT_MODEL): float {
    // data.php bywa załadowane w zasięgu lokalnym (require_once z funkcji/loadera), więc $MODEL_PRICING nie zawsze jest globalne.
    if (!isset($GLOBALS['MODEL_PRICING'])) {
        include(__DIR__ . '/../data.php');
        $GLOBALS['MODEL_PRICING'] = $MODEL_PRICING ?? [];
    }
    $p = $GLOBALS['MODEL_PRICING'][$model] ?? null;
    if (!$p) return 0.0;
    return round(($usage['prompt'] * ($p['prompt'] ?? 0) + $usage['completion'] * ($p['completion'] ?? 0)) / 1_000_000, 8);
}

/**
 * Pętla tool-calling. Zwraca [tekst odpowiedzi, użyte narzędzia, flaga kontaktu, tokeny, źródła, liczba rund].
 * Każde wywołanie narzędzia trafia do logu (trace()) ze streszczeniem wyniku; źródła (pliki wiedzy, przepisy,
 * skille) zbierane są do meta wiadomości.
 * @return array{0:string,1:list<string>,2:bool,3:array{prompt:int,completion:int},4:array<string,list<string>>,5:int}
 */
function runModel(\user\User $user, array $messages, string $traceId = '', array &$reportIds = []): array {
    $client = ChatClient::get();
    $used = [];
    $contact = false;
    $usage = ['prompt' => 0, 'completion' => 0];
    $sources = ['knowledge' => [], 'legal' => [], 'skills' => []];
    $instructions = (string)array_shift($messages)['content']; // prompt systemowy z buildMessages()

    for ($round = 0; ; $round++) {
        $final = $round >= CHAT_MAX_TOOL_ROUNDS; // limit rund: ostatnie wywołanie bez narzędzi wymusza odpowiedź tekstową
        $params = responseParams($instructions, $messages, !$final);
        if ($final) $params['input'][] = ['role' => 'developer', 'content' => 'Osiągnięto limit wywołań narzędzi. Odpowiedz teraz na podstawie zebranych danych.'];

        $resp = $client->responses()->create($params);
        $usage['prompt'] += $resp->usage->inputTokens ?? 0;
        $usage['completion'] += $resp->usage->outputTokens ?? 0;
        $calls = array_values(array_filter($resp->output, fn($o) => $o->type === 'function_call'));

        if (!$calls || $final) {
            $text = trim((string)$resp->outputText);
            if ($text === '') throw new \RuntimeException('pusta odpowiedź modelu (status=' . ($resp->incompleteDetails?->reason ?? $resp->status) . ')');
            return [$text, $used, $contact, $usage, array_map(fn($l) => array_values(array_unique($l)), array_filter($sources)), $round + 1];
        }

        array_push($messages, ...replayItems($resp->output));
        foreach ($calls as $call) {
            $name = $call->name;
            $args = json_decode($call->arguments ?: '{}', true);
            $result = tools\execute($name, is_array($args) ? $args : [], $user);
            $used[] = $name;
            $reportIds += tools\reportIds($result);
            [$summary, $found] = toolSummary($name, is_array($args) ? $args : [], $result);
            foreach ($found as $kind => $items) array_push($sources[$kind], ...$items);
            trace($traceId, 'runda ' . ($round + 1) . " → $name " . json_encode($args ?: new \stdClass, JSON_UNESCAPED_UNICODE) . " → $summary");
            if ($name === 'escalate_to_contact') $contact = true;
            $messages[] = ['type' => 'function_call_output', 'call_id' => $call->callId,
                'output' => tools\clip(json_encode($result, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), tools\RESULT_MAX_CHARS)];
        }
    }
}

/**
 * Obsługuje wiadomość użytkownika: waliduje, limituje, zapisuje, pyta model, zapisuje odpowiedź.
 * Awaria modelu NIE rzuca — użytkownik dostaje odpowiedź kierującą na kontakt (zapisaną w rozmowie z meta.error),
 * a kredyty zdjęć zarezerwowane na załączniki wracają.
 * $attachments: [{name, data: "data:<mime>;base64,…"}] — tylko dla aktywnych patronów; każdy plik (obraz i PDF) zużywa kredyt zdjęć (\quota).
 * @return array{id:int,role:string,content:string,html:string,meta:array<string,mixed>,createdAt:int}
 * @throws ChatException pusta/za długa wiadomość lub zły załącznik (400/415), załączniki bez patronatu (403), limit (429)
 * @throws \quota\QuotaExceededException wyczerpane kredyty zdjęć (402)
 */
function reply(\user\User $user, string $text, array $attachments = []): array {
    $email = $user->getEmail();
    $text = trim($text);
    if (mb_strlen($text) > CHAT_MAX_MESSAGE_CHARS)
        throw new ChatException('Wiadomość jest za długa (max ' . CHAT_MAX_MESSAGE_CHARS . ' znaków).', 400);
    if ($attachments && !attachments\isAllowed($user))
        throw new ChatException('Załączniki są dostępne dla patronów: https://patronite.pl/uprzejmiedonosze', 403);
    $items = attachments\decode($attachments);
    if ($text === '' && !$items) throw new ChatException('Napisz wiadomość.', 400);
    if ($text === '') $text = 'Zobacz załączone pliki.';
    if (\chat\userMessagesSince($email, time() - CHAT_RATE_WINDOW) >= CHAT_RATE_MAX)
        throw new ChatException('Zadałeś/aś dużo pytań w krótkim czasie. Spróbuj za chwilę lub napisz przez stronę kontaktową.', 429);

    $charged = attachments\charge($user, $items); // QuotaExceededException → nic nie zapisano
    \chat\add($email, 'user', $text, $items ? ['attachments' => attachments\describe($items)] : []);

    $meta = [];
    $traceId = substr(bin2hex(random_bytes(4)), 0, 6);
    $started = microtime(true);
    trace($traceId, 'pytanie (' . mb_strlen($text) . ' zn.' . ($items ? ', załączniki: ' . implode(', ', array_column(attachments\describe($items), 'name')) : '')
        . '): ' . oneLine($text, 500));
    try {
        $messages = buildMessages($user, $items);
        $promptId = promptId($messages[0]['content']);
        trace($traceId, "prompt $promptId (" . mb_strlen($messages[0]['content']) . ' zn.; akty: ' . implode(',', array_column(corpus\acts(), 'id'))
            . '; skille: ' . (implode(',', array_keys(corpus\skills())) ?: '—') . '; historia: ' . (count($messages) - 1) . ' wiad.; model ' . OPENAI_CHAT_MODEL . ')');
        $reportIds = [];
        [$answer, $used, $contact, $usage, $sources, $rounds] = runModel($user, $messages, $traceId, $reportIds);
        $answer = linkReports($answer, $reportIds);
        $meta = ['model' => OPENAI_CHAT_MODEL, 'tools' => $used, 'tokens' => $usage, 'costUsd' => costUsd($usage),
            'prompt' => $promptId, 'trace' => $traceId] + $sources + ($contact ? ['contact' => true] : []);
        trace($traceId, "odpowiedź ($rounds rund, " . count($used) . ' narzędzi, ' . $usage['prompt'] . '+' . $usage['completion'] . ' tok., $'
            . sprintf('%.4f', $meta['costUsd']) . ', ' . round(microtime(true) - $started, 1) . ' s, ' . mb_strlen($answer) . ' zn.'
            . ($contact ? ', kontakt' : '') . '): ' . oneLine($answer, 300));
        \telemetry\log('chat_reply', null, ['vendor' => 'openai-chat']);
    } catch (\Throwable $e) {
        trace($traceId, 'błąd: ' . $e->getMessage());
        log_error('assistant: ' . $e->getMessage(), $e);
        attachments\release($user, $charged); // awaria po naszej stronie nie zjada kredytów
        $answer = CONTACT_FALLBACK;
        $meta = ['error' => true, 'contact' => true];
    }

    $id = \chat\add($email, 'assistant', $answer, $meta);
    return present(['id' => $id, 'role' => 'assistant', 'content' => $answer, 'meta' => $meta, 'createdAt' => time(), 'unread' => false]);
}

/**
 * Linia śladu generowania odpowiedzi: `assistant <trace>: …` (filtr w Papertrail: „assistant <trace>”).
 * log_info: dev/staging tak, prod nie (treść pytań to dane użytkownika; na prod zostaje podsumowanie w meta wiadomości).
 */
function trace(string $traceId, string $line): void {
    log_info("assistant $traceId: $line");
}

/** Tekst w jednej linii logu (Logger dzieli wpisy po \n), przycięty. */
function oneLine(string $text, int $max): string {
    $text = str_replace(["\r\n", "\n", "\r"], ' ⏎ ', trim($text));
    return mb_strlen($text) > $max ? mb_substr($text, 0, $max) . '…' : $text;
}

/**
 * Numery zgłoszeń (UD/x/y) znane z wyników narzędzi w tej turze → linki do szczegółów /app/{id}. Siatka bezpieczeństwa
 * obok promptu: numer bez linku dostaje link, a link z błędnym adresem (np. /app/list) — poprawny. Nieznane numery zostają.
 * @param array<string,string> $ids numer → id zgłoszenia
 */
function linkReports(string $text, array $ids): string {
    if (!$ids) return $text;
    $number = '/UD\/\d+\/\d+/u';
    // Istniejące linki Markdown [tekst](adres) przetwarzamy osobno od reszty tekstu.
    $parts = preg_split('/(\[[^\]]*\]\([^)]*\))/u', $text, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [$text];
    foreach ($parts as $i => $part) {
        if (preg_match('/^\[([^\]]*)\]\(([^)]*)\)$/u', $part, $m)) {
            if (preg_match($number, $m[1], $n) && isset($ids[$n[0]])) $parts[$i] = "[{$m[1]}](/app/{$ids[$n[0]]})";
            continue;
        }
        $parts[$i] = preg_replace_callback($number, fn($n) => isset($ids[$n[0]]) ? "[{$n[0]}](/app/{$ids[$n[0]]})" : $n[0], $part);
    }
    return implode('', $parts);
}

/** Wersja promptu systemowego: skrót treści bez daty (data zmienia się codziennie, reszta — przy zmianie kodu/wiedzy). */
function promptId(string $prompt): string {
    return substr(sha1(preg_replace('/^(Dzisiejsza data|Rozmówca): .*$/mu', '', $prompt)), 0, 8);
}

/**
 * Streszczenie wyniku narzędzia do logu + źródła do meta. Ze zgłoszeń tylko id/numery (bez adresów i tablic).
 * @return array{0:string,1:array<string,list<string>>}
 */
function toolSummary(string $name, array $args, array $result): array {
    if (isset($result['error'])) return ['błąd: ' . $result['error'], []];
    switch ($name) {
        case 'search_knowledge':
            $hits = array_map(fn($r) => "{$r['source']}: {$r['title']}", $result['results'] ?? []);
            return [$hits ? implode(' | ', $hits) : 'brak wyników', ['knowledge' => $hits]];
        case 'search_legal':
            $hits = array_map(fn($r) => "{$r['act']} {$r['article']}", $result['results'] ?? []);
            return [$hits ? implode(' | ', $hits) : 'brak wyników', ['legal' => $hits]];
        case 'get_legal_provision':
            $ref = "{$result['act']} {$result['article']}";
            return [$ref . (isset($result['parts']) ? ' (spis ' . count($result['parts']) . ' części)' : ''), ['legal' => [$ref]]];
        case 'load_skill':
            return ["skill {$result['skill']}", ['skills' => [$result['skill']]]];
        case 'list_my_reports':
            return [($result['count'] ?? 0) . ' zgłoszeń: ' . implode(', ', array_map(fn($r) => $r['number'] ?? $r['id'], $result['reports'] ?? [])), []];
        case 'get_my_report':
            return ['zgłoszenie ' . ($result['number'] ?? $result['id'] ?? '?') . ' (' . ($result['status'] ?? '?') . ')', []];
        case 'escalate_to_contact':
            return ['kontakt: ' . ($args['reason'] ?? ''), []];
        default:
            return ['ok', []];
    }
}

/** Dodaje do wiadomości pole `html` (bezpieczny Markdown) i adres kontaktu, gdy asystent go zasugerował. */
function present(array $message): array {
    $message['html'] = $message['role'] === 'user' ? '' : renderMarkdown($message['content']);
    if (!empty($message['meta']['contact'])) $message['meta']['contactUrl'] = tools\CONTACT_URL;
    // szczegóły kosztowe i ślad (prompt, źródła) zostają w bazie
    unset($message['meta']['tokens'], $message['meta']['model'], $message['meta']['costUsd'], $message['meta']['prompt'],
        $message['meta']['trace'], $message['meta']['knowledge'], $message['meta']['legal'], $message['meta']['skills']);
    return $message;
}

/** Markdown → HTML bez surowego HTML-a i niebezpiecznych linków (odpowiedź modelu to niezaufane dane). */
function renderMarkdown(string $markdown): string {
    static $converter = null;
    if (!$converter) {
        $env = new Environment(['html_input' => 'strip', 'allow_unsafe_links' => false]);
        $env->addExtension(new CommonMarkCoreExtension());
        $env->addExtension(new AutolinkExtension());
        $converter = new MarkdownConverter($env);
    }
    return trim((string)$converter->convert($markdown));
}
