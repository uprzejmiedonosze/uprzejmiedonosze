<?PHP namespace app;

require_once(__DIR__ . '/JSONObject.php');
require_once(__DIR__ . '/../integrations/CityAPI.php');
require_once(__DIR__ . '/../Crypto.php');
require_once(__DIR__ . '/../UserKeys.php');
use \Datetime as Datetime;
use \Exception as Exception;
use \JSONObject as JSONObject;
use recydywa\Recydywa;
use user\User;

/**
 * Application class.
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.StaticAccess)
 */
class Application extends JSONObject implements \JsonSerializable {
    public string $externalId = '';
    public string $privateComment  = '';

    private function __construct() {
    }

    /**
     * Creates new Application of initiates it from JSON.
     * @SuppressWarnings(PHPMD.ErrorControlOperator)
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    public static function withJson($json, string $email): Application {
        $instance = new self();
        $instance->__fromJson($json);
        $instance->email = $email;
        $instance->decode();
        @$instance->statusHistory = (array)$instance->statusHistory;
        @$instance->comments = (array)$instance->comments;
        @$instance->extensions = (array)$instance->extensions;
        if(!isset($instance->seq) && $instance->hasNumber()) {
            $instance->seq = extractAppNumer($instance->getNumber());
        }
        if (!isset($instance->user->sex) && !$instance->isEncrypted()) {
            $instance->user->sex = User::_guessSex($instance->user->name);
        }
        return $instance;
    }

    /**
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    function encode(): string {
        // wczytane bez klucza właściciela (cudze zgłoszenie, webhook, cron): zapisujemy dokładnie to, co było
        if ($this->encrypted ?? false)
            return json_encode($this);

        $dek = \userkey\Keyring::get($this->email ?? null);
        if ($dek)
            return $this->encodeV2($dek);
        if (\userkey\isMigrated($this->email ?? null))
            throw new \userkey\KeyRequiredException();

        if (!isset($_SESSION['user_id']))
            return json_encode($this);

        $clone = Application::withJson(json_encode($this), $this->email);
        // @TODO can this be replaced with:
        // $clone = clone $this;
        // ?
        $clone->encrypted = \crypto\passphrase($_SESSION['user_id'] . $clone->id . $clone->added);

        $encode = fn($value) => \crypto\encode($value, $_SESSION['user_id'], $clone->id . $clone->added);
        $clone->user = $encode(json_encode($clone->user));
        $clone->privateComment = $encode($clone->privateComment);
        if (isset($clone->sent))
            $clone->sent = $encode(json_encode($clone->sent));
        if (isset($clone->address))
            $clone->address = $encode(json_encode($clone->address));
        if (isset($clone->userComment))
            $clone->userComment = $encode($clone->userComment);
        return json_encode($clone);
    }

    /** v2: pola osobowe kluczem danych właściciela (DEK), AAD wiąże szyfrogram ze zgłoszeniem i polem. */
    private function encodeV2(string $dek): string {
        $clone = Application::withJson(json_encode($this), $this->email);
        $clone->encrypted = 'v2';
        $encode = fn(string $value, string $field) => \crypto\encodeV2($value, $dek, "app:{$clone->id}:$field");
        $clone->user = $encode(json_encode($clone->user), 'user');
        $clone->privateComment = $encode($clone->privateComment, 'privateComment');
        if (isset($clone->sent))
            $clone->sent = $encode(json_encode($clone->sent), 'sent');
        if (isset($clone->address))
            $clone->address = $encode(json_encode($clone->address), 'address');
        if (isset($clone->userComment))
            $clone->userComment = $encode($clone->userComment, 'userComment');
        return json_encode($clone);
    }

    /**
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    function decode(): void {
        // not encrypted
        if (!($this->encrypted ?? false))
            return;

        if ($this->encrypted === 'v2') {
            $this->decodeV2();
            return;
        }

        // public access, no session
        if (!($_SESSION['user_id'] ?? false)) {
            return;
        }

        // other user opened
        $encrypted = \crypto\passphrase($_SESSION['user_id'] . $this->id . $this->added);
        if ($encrypted != $this->encrypted) {
            log_info("Can't decode application ({$this->id}) with wrong passphrase");
            return;
        }

        $decode = fn($value) => \crypto\decode($value, $_SESSION['user_id'], $this->id . $this->added);
        $this->user = new JSONObject($decode($this->user));
        $this->privateComment = $decode($this->privateComment);
        if (isset($this->sent) && is_string($this->sent))
            $this->sent = new JSONObject($decode($this->sent));
        if (isset($this->address))
            $this->address = new JSONObject($decode($this->address));
        if (isset($this->userComment))
            $this->userComment = $decode($this->userComment);
        
        unset($this->encrypted);
    }

    /** Bez klucza właściciela zgłoszenie zostaje zaszyfrowane (jak cudze w v1). */
    private function decodeV2(): void {
        $dek = \userkey\Keyring::get($this->email ?? null);
        if (!$dek)
            return;
        $decode = fn(string $value, string $field) => \crypto\decodeV2($value, $dek, "app:{$this->id}:$field");
        try {
            $user = $decode($this->user, 'user');
            $privateComment = $decode($this->privateComment, 'privateComment');
            $sent = (isset($this->sent) && is_string($this->sent)) ? $decode($this->sent, 'sent') : null;
            $address = (isset($this->address) && is_string($this->address)) ? $decode($this->address, 'address') : null;
            $userComment = isset($this->userComment) ? $decode($this->userComment, 'userComment') : null;
        } catch (\crypto\DecodingException) {
            log_info("Can't decode application ({$this->id}) with this key");
            return;
        }
        $this->user = new JSONObject($user);
        $this->privateComment = $privateComment;
        if ($sent !== null)
            $this->sent = new JSONObject($sent);
        if ($address !== null)
            $this->address = new JSONObject($address);
        if ($userComment !== null)
            $this->userComment = $userComment;
        unset($this->encrypted);
    }

    public function isEncrypted(): bool {
        return $this->encrypted ?? false;
    }

    /**
     * @SuppressWarnings(PHPMD.ShortVariable)
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    private static function genSafeId(User $user): string {
        $id = substr(str_replace(['+', '/', '='], '', base64_encode(random_bytes(12))), 0, 12);
        if (\app\checkId($id))
            throw new Exception("Identyfikator zgłoszenia '$id' już istnieje!");
        return $id;
    }

    /**
     * @param string $source where the report was created: web, mcp, ios, android
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    public static function withUser(User $user, string $source = 'web'): Application {
        $instance = new self();
        $instance->date = null;
        $instance->id = Application::genSafeId($user);
        $instance->added = date(DT_FORMAT);
        $instance->updateUserData($user);

        $instance->status = 'draft';
        $instance->category = 0;
        $instance->initStatements();
        $instance->address = new JSONObject();
        /*
        2.5.5 (2026-10-13)
          - added $source (web, mcp, ios, android)
        2.5.4 (2025-01-15)
          - "Jestem świadoma odpowiedzialności karnej za złożenie fałszywego oświadczenia, wynikającej z art. 233 kk."
        2.5.3 (2025-01-11)
          - post-migration apps
        2.5.2 (2025-01-11)
          - full migration of historical apps
        2.5.1 (2025-01-09)
          - added root $email field
        2.5.0 (2024-12-28)
          - removed absolute myAppsSize, autoSend, exposeData
        2.4.0 (2024-12-09)
          - encryption support
        2.3.0
        2.2.1 (2023-01-12)
          - separate lat & lng
        2.2.0 (2024-01-11):
          - browser property reduced to minimum
          - extended address property
        2.1.0
        */
        $instance->version = '2.5.5';
        $instance->browser = $_SERVER['HTTP_USER_AGENT'];
        $instance->source = $source;
        return $instance;
    }

    public function updateUserData(User $user): void {
        $this->user = clone $user->data;
        $this->user->number = $user->getNumber();
        $this->stopAgresji = $user->stopAgresji();
        $this->email = $user->getEmail();
        unset($this->user->stopAgresji);
    }

    public function wasSent(): bool {
        return isset($this->sent) && !in_array($this->status, ['draft', 'ready', 'confirmed']);
    }

    public function setLatLng(string|null $latLng): void {
        if ($latLng && preg_match("/\d+.\d+,\d+.\d+/", $latLng)) {
            [$lat, $lng] = explode(',', $latLng);
            $this->address->lat = (float)$lat;
            $this->address->lng = (float)$lng;
            unset($this->address->latlng);
            return;
        }
        $this->address->lat = null;
        $this->address->lng = null;
    }

    public function initStatements() {
        if(isset($this->statements)){
            return;
        }
        $this->statements = new JSONObject();
        $this->statements->witness = false;
        $this->statements->gallery = false;
    }

    /**
     * Returns application date in Y-m-d format; empty for a draft that has no date yet.
     */
    public function getDate($pattern='d.MM.y'){
        if (!isset($this->date)) return '';
        return formatDateTime($this->date, $pattern);
    }

    /**
     * Text the "Moje zgłoszenia" search matches against. Built from decoded
     * fields in PHP (not SQL), because address and comments are stored
     * encrypted. Recidivism is left out on purpose: it needs a lookup per report.
     */
    public function searchText(): string {
        $sm = isset($this->smCity) ? $this->guessSMData()->getName() : '';
        return implode(' ', [
            $this->address->address ?? '',
            $this->number ?? '',
            $this->getDate(), // empty for drafts without a date
            $this->carInfo->plateId ?? '',
            $this->userComment ?? '',
            $this->getCategory()?->getFormal() ?? '',
            $sm,
            $this->externalId ?? '',
            $this->privateComment ?? '',
        ]);
    }

    public function getSentDate($pattern="d.MM.y") {
        if (isset($this->sent->date))
            return formatDateTime($this->sent->date, $pattern);
        return $this->getDate($pattern);
    }

    /**
     * Returns application time in H:i format.
     */
    public function getTime(): string{
        if (!isset($this->date)) return '';
        $format = 'H:i'; // 24-hour format of an hour with leading zeros : Minutes with leading zeros
        if (($this->inexactHour ?? false) && !($this->dtFromPicture ?? true)) {
            $format = 'G:00'; // 24-hour format of an hour without leading zeros
        }
        return (new DateTime($this->date))->format($format);
    }

    /**
     * Returns application number (UD/X/Y)
     */
    public function getNumber(){
        return $this->number ?? null;
    }

    /**
     * Returns (lazy initialized) User number.
     */
    public function getUserNumber(){
        if(isset($this->user->number)){
            return $this->user->number;
        }
        $user = \user\get($this->email);
        $this->user->number = $user->number;
        return $this->user->number;
    }

    /**
     * Returns 'około godziny' or 'o godzinie'.
     */
    public function getDateTimeDivider(): string{
        if (($this->inexactHour ?? false) && !($this->dtFromPicture ?? true))
            return "około godziny";
        return "o godzinie";
    }

    /**
     * Set status (and store statuses history changes)
     * @SuppressWarnings(PHPMD.CamelCaseVariableName)
     */
    public function setStatus(string $status, bool $force=false): void{
        global $STATUSES;

        if(!array_key_exists($status, $STATUSES)){
            throw new Exception("Nieznany status '$status'");
        }
        if($status == $this->status){
            log_info("Zmiana statusu na ten sam ($status) dla zgłoszenia {$this->id}");
            return;
        }elseif(!in_array($status, $this->getStatus()->allowed)){
            if (!$force)
                throw new Exception("Niedozwolona zmiana statusu z '{$this->status}' na '$status' dla zgłoszenia '{$this->id}'");
        }
        if(!isset($this->statusHistory))
            $this->statusHistory = [];
        
        $now = (new DateTime())->format(DT_FORMAT_LONG);
        $this->statusHistory[$now] = new JSONObject();
        $this->statusHistory[$now]->old = $this->status;
        $this->statusHistory[$now]->new = $status;

        $this->status = $status;

        if (isset($this->carInfo->plateId))
            \recydywa\delete($this->carInfo->plateId);
    }

    public function getAppFilename(string $suffix, string $prefix='Zgloszenie_'): string {
        return $prefix . str_replace('/', '-', $this->number) . "$suffix";
    }

    /**
     * Defines if a plate image should be included in the application.
     * True if plate image is present, and user didn't change plateId
     * value in the application.
     */
    public function shouldIncludePlateImage(): bool {
        return ($this->carInfo->plateIdFromImage ?? false )
            == ($this->carInfo->plateId ?? true);
    }

    public function stopAgresji() {
        return $this->stopAgresji ?? false;
    }

    /**
     * Zwraca najlepiej pasująca dla adresu zgłoszenia SM/SA.
     * @SuppressWarnings(PHPMD.BooleanArgumentFlag)
     * @SuppressWarnings(CamelCaseVariableName)
     */
    public function guessSMData(bool $update=false): \SM {
        $smCity = $this->smCity ?? null;

        // don't update, smCity is set
        if (!$update && $smCity) {
            return \SM::resolve($this->smCity, $this->stopAgresji());
        }

        // smCity is set, should update but it is not possible as the app is encrypted
        if ($this->isEncrypted() && $smCity) {
            return \SM::resolve($this->smCity, $this->stopAgresji());
        }

        // can't update
        if (!$this->address) {
            return \SM::resolve($smCity ?? ($this->stopAgresji() ? 'default' : '_nieznane'), $this->stopAgresji());
        }

        // can update
        if ($this->stopAgresji()) {
            $this->smCity = $this->guessPoliceKey();
            return \SM::resolve($this->smCity, true);
        }
        $this->smCity = \SM::guess($this->address);
        return \SM::resolve($this->smCity, false);
    }

    /**
     * Klucz jednostki Policji dla adresu zgłoszenia: z nagraniem (każda kategoria) oraz dla hałasu i driftu
     * wojewódzka skrzynka SAD, w pozostałych przypadkach komisariat (a gdy go nie ma, też skrzynka wojewódzka).
     */
    public function guessPoliceKey(): string {
        return $this->hasVideo() || $this->recipientPolicy() === \Category::POLICY_VOIVODESHIP
            ? \StopAgresji::guessVoivodeship($this->address)
            : \StopAgresji::guess($this->address);
    }

    public function hasAPI(): bool{
        return $this->guessSMData()->hasAPI();
    }

    public function automatedSM(){
        return (bool)$this->guessSMData()->automated();
    }

    public function unknownSM(){
        return $this->guessSMData()->unknown();
    }

    /**
     * Returns application city in a filename-friendly format.
     */
    public function getSanitizedCity(): string{
        return mb_ereg_replace("([^\w\d])", '-', $this->guessSMData()->city);
    }

    public function guessUserSex(){
        return SEXSTRINGS[$this->user->sex ?? '?'];
    }

    /**
     * @SuppressWarnings(PHPMD.CamelCaseVariableName)
     */
    public function getCategory(){
        global $CATEGORIES;
        return $CATEGORIES[$this->category];
    }

    /**
     * Category wording used in the report text, depending on whether
     * the reporter witnessed the violation.
     */
    public function getCategoryFormal(){
        if ($this->statements->witness ?? false) {
            return $this->getCategory()->getFormal();
        }
        return $this->getCategory()->getFormalNotWitness();
    }

    /**
     * @SuppressWarnings(PHPMD.CamelCaseVariableName)
     */
    public function getStatus(){
        global $STATUSES;
        $status = $STATUSES[$this->status];

        if ($this->isEncrypted())
            return $status;
        if (!$this->guessSMData()->isPolice())
            return $status;
        if (str_ends_with($status->action ?? '', 'w SM')) {
            $status->comment = str_replace('w SM', 'na Policji', $status->comment);
            $status->action = str_replace('w SM', 'na Policji', $status->action);
        }
        return $status;
    }

    public function isCurrentUserOwner(){
        try {
            return \user\currentEmail() == $this->email;
        } catch(Exception $e) {
            return false;
        }
    }

    public function getRecydywa(): Recydywa {
        if(isset($this->carInfo->plateId) && $this->status != 'archived'){
            return \recydywa\get($this->carInfo->plateId);
        }
        return new Recydywa(); // fake it
    }

    private static function getLatexSafe($input){
        // Remove HTML entities
        $string = preg_replace('/&[a-zA-Z]+;/iu', '', $input);

        // Remaining special characters (cannot be placed with the others,
        // as then the html entity replace would fail).
        $string = str_replace("\\", " ", $string);
        $string = str_replace("#", "\\#", $string);
        $string = str_replace("$", "\\$", $string);
        $string = str_replace("&", "\\&", $string);
        $string = str_replace("%", "\\%", $string);
        $string = str_replace("{", "\\{", $string);
        $string = str_replace("}", "\\}", $string);
        $string = str_replace("_", "\\_", $string);
        $string = str_replace('"', "''", $string);
        $string = str_replace("^", "\\^{}", $string);
        $string = str_replace("°", "\$^{\\circ}\$", $string);
        $string = str_replace(">", "\\textgreater ", $string);
        $string = str_replace("<", "\\textless ", $string);
        $string = str_replace("~", "\\textasciitilde ", $string);

        return $string;
    }

    public function getLatexSafeComment(){
        return $this->getLatexSafe($this->userComment);
    }

    public function getLatexSafeAddress() {
        return $this->getLatexSafe($this->address->address);
    }

    public function getLatexSafeUserName() {
        return $this->getLatexSafe($this->user->name);
    }

    public function getLatexSafePlateId() {
        return $this->getLatexSafe($this->carInfo->plateId);
    }

    /**
     * "(pojazd marki Volvo XC60)" from parkowanie.info (carInfo.vehicle, see
     * \vehicle_info\refresh), or "" when unknown or stale for the current plate.
     */
    public function getVehicleSuffix(): string {
        $vehicle = $this->carInfo->vehicle ?? null;
        if (empty($vehicle->brand)) {
            return '';
        }
        $plate = strtoupper(preg_replace('/\s+/u', '', (string) ($this->carInfo->plateId ?? '')));
        if (($vehicle->plateId ?? null) !== $plate) {
            return '';
        }
        return '(pojazd marki ' . trim($vehicle->brand . ' ' . ($vehicle->model ?? '')) . ')';
    }

    /** Plate number followed by the vehicle make/model, e.g. "ZS12331 (pojazd marki Volvo XC60)". */
    public function getPlateDescription(): string {
        return trim(($this->carInfo->plateId ?? '') . ' ' . $this->getVehicleSuffix());
    }

    public function getLatexSafeVehicleSuffix() {
        return $this->getLatexSafe($this->getVehicleSuffix());
    }

    public function getLatexSafeUserAddress() {
        return $this->getLatexSafe($this->user->address);
    }

    public function getJSONSafeComment(){
        // Remove HTML entities
        $string = preg_replace('/&[a-zA-Z]+;/iu', '', $this->userComment);
        $string = str_replace("\\", " ", $string);
        $string = str_replace("'", " ", $string);
        return $string;
    }

    public function getAHrefedComment(){
        $comment = htmlspecialchars($this->userComment);
        $comment = preg_replace('/(https?:\/\/[a-zA-Z0-9.-]+\.[a-zA-Z]{2,3}(?:\/\S*(?<!\.))?)/ims',
            '<a href="$1" target="_blank">$1</a> ', $comment);
        return str_replace("Http", "http", $comment);
    }


    /**
     * Zwraca adres do pliku z mapą lokalizacji zgłoszenia. W razie potrzeby
     * najpierw pobiera ten obrazek z API Google.
     * @SuppressWarnings(PHPMD.ErrorControlOperator)
     * @SuppressWarnings(PHPMD.CyclomaticComplexity)
     * @SuppressWarnings(PHPMD.NPathComplexity)
     */
    public function getMapImage(){
        if(!isset($this->address) || !isset($this->address->lat)){
            return null;
        }

        if($this->hasNumber() && isset($this->address->mapImage) && file_exists(ROOT . $this->address->mapImage)){
            return $this->address->mapImage;
        }
        // Plik nie istnieje lokalnie (np. po syncToS3 bez uploadu mapy) — regeneruj.

        return $this->regenerateMapImage();
    }

    /**
     * Pobiera nową mapę statyczną z Mapboksa i wgrywa ją do B2, nadpisując
     * $this->address->mapImage. Zwraca nowy klucz albo null, gdy pobranie/upload
     * się nie powiodło (np. Mapbox niedostępny) — w takim wypadku wywołujący
     * powinien potraktować mapę jako niedostępną, nie jako błąd krytyczny.
     * Public: wywoływana też z src/tools/backfill-map-images.php.
     * @SuppressWarnings(PHPMD.ErrorControlOperator)
     */
    public function regenerateMapImage(): ?string {
        $iconEncodedUrl = urlencode('https://uprzejmiedonosze.net/img/map-circle.png');
        $lngLat = $this->getLngLat();
        $mapsUrl = "https://api.mapbox.com/styles/v1/mapbox/outdoors-v12/static/url-$iconEncodedUrl($lngLat)/$lngLat,16,0/380x200?access_token=pk.eyJ1IjoidXByemVqbWllZG9ub3N6ZXQiLCJhIjoiY2xxc2VkbWU3NGthZzJrcnExOWxocGx3bSJ9.r1y7A6C--2S2psvKDJcpZw&_=1";

        // Shares syncToS3()'s lock key: without it, syncToS3() can glob-upload
        // and delete this same local file (or read it mid-(re)write) while
        // this method is concurrently checking/regenerating it.
        return \semaphore\withLock("syncToS3:{$this->id}", "Application::regenerateMapImage", function() use ($mapsUrl) {
            $baseDir = \storage\cdnPrefix() . '/' . $this->getUserNumber();
            if(!file_exists(ROOT . $baseDir)){
                mkdir(ROOT . $baseDir, 0755, true);
            }
            $baseFileName = $baseDir . '/' . $this->id;

            $fileName     = ROOT . "$baseFileName,ma.png";

            $ifp = @fopen($fileName, 'wb');
            if($ifp === false){
                return null;
            }

            $image = @file_get_contents($mapsUrl);
            if($image === false || fputs($ifp, $image) === false){
                fclose($ifp);
                @unlink($fileName); // nosemgrep: php.lang.security.unlink-use.unlink-use
                return null;
            }
            fclose($ifp);

            if(!\storage\upload($fileName, "$baseFileName,ma.png")){
                return null;
            }

            $this->address->mapImage = "$baseFileName,ma.png";
            \app\save($this);
            return "$baseFileName,ma.png";
        });
    }

    /**
     * Cache-buster for the map image URL. The image key (",ma.png") doesn't
     * change when the location does and /cdn2/ is served with `expires max`,
     * so the revision alone isn't enough: a draft moved on the map before
     * re-confirming keeps its status (and revision), and the browser would
     * keep showing the old map in the preview.
     */
    public function getMapImageVersion(): string {
        return $this->getRevision() . '-' . ($this->getLatLng() ?? '');
    }

    public function isMapImageInCDN() {
        return $this->hasNumber() && isset($this->address->mapImage);
    }

    public function hasNumber() {
        return isset($this->number);
    }

    /**
     * Każde zgłoszenie ma zdjęcie kontekstu i auta – także to z nagraniem (aplikacja robi je z klatki filmu z tablicą).
     */
    public function hasRequiredImages(): bool {
        return isset($this->contextImage->url) && isset($this->carImage->url);
    }

    /**
     * Kategoria wymagająca nagrania (hałas, drift – Category::requiresVideo()).
     * @SuppressWarnings(PHPMD.CamelCaseVariableName)
     */
    public function isVideoCategory(): bool {
        global $CATEGORIES;
        return isset($this->category) && isset($CATEGORIES[$this->category]) && $CATEGORIES[$this->category]->requiresVideo();
    }

    /**
     * Adresat narzucony przez kategorię (Category::recipientPolicy()); `sm` także wtedy, gdy kategorii jeszcze nie wybrano.
     * @SuppressWarnings(PHPMD.CamelCaseVariableName)
     */
    public function recipientPolicy(): string {
        global $CATEGORIES;
        return isset($this->category) && isset($CATEGORIES[$this->category])
            ? $CATEGORIES[$this->category]->recipientPolicy()
            : \Category::POLICY_SM;
    }

    /** Czy zgłoszenie dotyczy parkowania (wtedy treść wspomina o świadku momentu parkowania i zdjęciach). */
    public function isParkingCategory(): bool {
        return !isset($this->category) || $this->getCategory()->isParking();
    }

    public function hasVideo(): bool {
        return isset($this->video->url);
    }

    /**
     * Publiczny link do nagrania zgłoszenia – wysyłany w treści maila zamiast załącznika. Ten sam mechanizm co
     * zdjęcia: nginx (/cdn2/) serwuje plik z dysku, a po syncToS3() przez proxy z B2, więc adres się nie zmienia.
     */
    public function getVideoUrl(): ?string {
        return $this->hasVideo() ? BASE_URL . $this->video->url : null;
    }

    public function hasAnyImage(): bool {
        return isset($this->contextImage->url) || isset($this->carImage->url) || isset($this->thirdImage->url);
    }

    public function getFirstName(){
        return preg_split('/\s/', $this->user->name)[0];
    }

    public function getLastName(){
        return preg_split('/^[^\s]+\s/', $this->user->name)[1] ?? '';
    }

    private function getLngLat(): string|null {
        if (isset($this->address->lng))
            return sprintf('%.4F,%.4F', $this->address->lng, $this->address->lat);
        return null;
    }

    public function getLatLng(): string|null {
        if (isset($this->address->lng))
            return sprintf('%.4F,%.4F', $this->address->lat, $this->address->lng);
        return null;
    }

    public function getMapUrl(): string {
        return "https://www.google.com/maps/search/?api=1&query={$this->getLatLng()}";
    }


    public function getTitle(){
        return "[{$this->number}] " . (($this->category == 0)? substr($this->userComment, 0, 150):
            $this->getCategory()->getInformal() )
            . " ({$this->address->address})";
    }

    public function getEmailSubject(){
        $title = preg_replace('/\s\(.*\)/', '', $this->getCategory()->getInformal());
        return "[{$this->number}] " . (($this->category == 0)? "Wykroczenie": $title)
            . " ({$this->address->address})";
    }

    public function getShortAddress(): string {
        $shortStreetAddress = $this->getAddress();
        if (str_ends_with($this->user->address, $this->address->city ?? 'none')) {
            $re = '/,\s' . ($this->address->city ?? 'none') . '$/';
            return preg_replace($re, '', $shortStreetAddress);
        }
        return $shortStreetAddress;
    }

    public function getAddress(): string {
        return preg_replace('/\D.*\s(\w{3,}\s(\w{1,3}\s)?\w{3,}\s(\w{1,3}\s)?[\/\w\d]+,\s.+)/iu', '$1', $this->address->address);
    }

    public function addComment(string $source, string $comment, ?string $status=null){
        if(!isset($this->comments))
            $this->comments = [];

        $date = (new DateTime())->format(DT_FORMAT_LONG);
        $this->comments[$date] = new JSONObject();
        $this->comments[$date]->source = $source;
        $this->comments[$date]->comment = $comment;
        $this->comments[$date]->status = $status;
    }

    /**
     * @SuppressWarnings(PHPMD.CamelCaseVariableName)
     */
    public function isEditable(): bool {
        global $STATUSES;
        return $STATUSES[$this->status]->editable;
    }

    public function getRevision() {
        return count($this->statusHistory ?? []);
    }

    public function isAppOwner(User|null $user): bool {
        if (!$user) return false;
        return $user->getEmail() == $this->email;
    }

    /**
     * @SuppressWarnings(PHPMD.CamelCaseVariableName)
     */
    public function getExtensionsText() {
        global $EXTENSIONS;
        if(!isset($this->extensions) || count($this->extensions) == 0) {
            return '';
        }
        if ($this->category == 0)
            $text = 'Pojazd';
        else
            $text = 'Dodatkowo pojazd';

        $extCount = count($this->extensions);
        foreach($this->extensions as $extension){
            $text .= ' ';
            $text .= $EXTENSIONS[$extension]->title;
            if (--$extCount > 0) {
                $text .= ' oraz';
            }
        }
        return "$text.";
    }

    public function getExternalId(): string
    {
        return $this->externalId;
    }

    public function getPrivateComment(): string
    {
        return $this->privateComment;
    }

    public function jsonSerialize(): array
    {
        $data = (array)$this;
        $hasDefaults = ['externalId', 'privateComment'];

        foreach ($hasDefaults as $key) {
            if ($data[$key] === '') {
                unset($data[$key]);
            }
        }

        return $data;
    }

    public function getSafeImageUrl(): string {
        $thumb = $this->contextImage->thumb ?? null;

        if ($thumb && \storage\isEnabled()) {
            if (!($this->contextImage->galleryReady ?? false)) {
                $this->generateGalleryImages();
                if ($this->contextImage->galleryReady ?? false)
                    \app\markGalleryReady($this->id, $this->carInfo->plateId ?? null);
            }
            $path = ($this->showImage ?? false) ? $thumb : "{$thumb}?pixelate";
            return \storage\cdnPrefix() . '/gallery/' . \crypto\encode($path, CRYPTO_KEY, CRYPTO_IV) . '.jpg';
        }

        // Fallback: /img-*.php (dev/staging lub przed migracją)
        $imageFileName = $thumb ?? 'img/fff-1.png';
        if (!($this->showImage ?? false)) $imageFileName .= '?pixelate';
        return 'img-' . \crypto\encode($imageFileName, CRYPTO_KEY, CRYPTO_IV) . '.php?sessionless';
    }

    /**
     * Caption for getSafeImageUrl()'s image; expects the same $isAppOwner and
     * $showImage the caller set for that URL.
     */
    public function getSafeImageHint(): ?string {
        if (($this->faces->count ?? 0) > 0) {
            return ($this->isAppOwner ?? false)
                ? 'Zostanie nałożony blur: widoczna twarz'
                : 'Nałożony blur: widoczna twarz';
        }
        return ($this->showImage ?? false) ? null : 'Nałożony blur: brak zgody na publikację';
    }

    /**
     * Generates clear and pixelated gallery thumbnails and uploads them to S3.
     * The gallery key is crypto\encode of the thumb path (with or without ?pixelate),
     * so it is identical to the hash already embedded in published /img-*.php URLs.
     * Sets contextImage->galleryReady = true when done.
     *
     * @SuppressWarnings(PHPMD.ErrorControlOperator)
     */
    public function generateGalleryImages(): void {
        if (!isset($this->contextImage->thumb) || !\storage\isEnabled()) return;

        $thumb = $this->contextImage->thumb;
        $thumbPath = ROOT . $thumb;

        $needsRelease = !file_exists($thumbPath);
        if ($needsRelease) {
            \storage\ensure_local($thumb);
        }

        $cdnPrefix  = \storage\cdnPrefix();
        $galleryDir = ROOT . $cdnPrefix . '/gallery/';
        if (!is_dir($galleryDir)) mkdir($galleryDir, 0755, true);

        // Clear version — copy of the thumbnail, with faces blurred if any were located
        $clearKey  = \crypto\encode($thumb, CRYPTO_KEY, CRYPTO_IV);
        $clearPath = "{$galleryDir}{$clearKey}.jpg";
        if (\faces\hasBoxes($this->faces ?? null)) {
            file_put_contents($clearPath, \faces\blur(file_get_contents($thumbPath), $this->faces->boxes));
        } else {
            copy($thumbPath, $clearPath);
        }

        // Pixelated version
        $pxKey  = \crypto\encode("{$thumb}?pixelate", CRYPTO_KEY, CRYPTO_IV);
        $pxPath = "{$galleryDir}{$pxKey}.jpg";
        // A corrupt thumbnail makes imagecreatefromjpeg() emit a warning (reported to Sentry
        // as ErrorException); it is an expected, handled case, so silence it and log instead.
        $src = @imagecreatefromjpeg($thumbPath);
        if ($src === false) {
            log_info("generateGalleryImages: invalid JPEG {$thumb}");
            return;
        }
        imagefilter($src, IMG_FILTER_PIXELATE, 10, true);
        imagejpeg($src, $pxPath, 85);
        imagedestroy($src);

        $this->contextImage->galleryReady = true;
    }

    public function canImageBeShown(User|null $whoIsWathing, bool|null $canShareRecydywa=null): bool {
        // display image if app owner allowed sharing 
        $showImage = $canShareRecydywa ?? \user\canShareRecydywa($this->email);
        
        // or added it to gallery
        $showImage = $showImage || $this->statements->gallery;
        
        // hide photos with faces, unless the faces were located and blurred
        $showImage = $showImage && (($this->faces->count ?? 0) == 0 || \faces\hasBoxes($this->faces ?? null));

        // app owner can always see his photos
        $showImage = $showImage || $this->isAppOwner($whoIsWathing);

        return $showImage;
    }

    public function areAllImagesVertical(): bool {
        $isVertical = fn($image) => ($image->height ?? false) > ($image->width ?? false);

        return $isVertical($this->contextImage ?? null)
            && $isVertical($this->carImage ?? null)
            && $isVertical($this->thirdImage ?? null);
    }

    public function sentViaAPI(): bool {
        return ($this->sent->method ?? false) == 'Poznan';
    }

    /**
     * Returns all S3/CDN keys (relative paths) that belong to this application.
     * Excludes the map image — see getMapImageKey(); a missing map is not
     * fatal and is handled separately in ensureLocal().
     */
    public function getImageKeys(): array {
        $keys = [];
        foreach (['carImage', 'contextImage', 'thirdImage'] as $imgType) {
            if (isset($this->$imgType->url))   $keys[] = $this->$imgType->url;
            if (isset($this->$imgType->thumb)) $keys[] = $this->$imgType->thumb;
        }

        if (isset($this->carInfo->plateImage)) $keys[] = $this->carInfo->plateImage;
        return $keys;
    }

    /**
     * Derived S3/CDN key for the map screenshot, or null when there's no
     * carImage/address.lat to derive it from (encrypted addresses have no map).
     */
    public function getMapImageKey(): ?string {
        if (isset($this->carImage->url) && isset($this->address->lat)) {
            return strtok($this->carImage->url, ',') . ',ma.png';
        }
        return null;
    }

    /**
     * Downloads any missing image files from S3 to their canonical local paths (ROOT.$key).
     * Validates magic bytes after download; retries once if the file is corrupt.
     * No-op when S3 storage is not enabled.
     *
     * The map image is best-effort: if its B2 object is missing, it's
     * regenerated from Mapbox; if that also fails, address->mapImage is
     * cleared and generation continues without it. Unlike the required
     * images above, a missing map never blocks the caller (PDF/ZIP/email).
     */
    public function ensureLocal(): void {
        foreach ($this->getImageKeys() as $key) {
            \storage\ensure_local($key);
            $localPath = ROOT . $key;
            if (!file_exists($localPath)) continue;
            if (!self::isValidImageHeader($localPath, $key)) {
                @unlink($localPath);
                \storage\download($key, $localPath);
                if (!self::isValidImageHeader($localPath, $key)) {
                    throw new \RuntimeException("Uszkodzony plik obrazu po ponownym pobraniu: $key");
                }
            }
        }

        $mapKey = $this->getMapImageKey();
        if ($mapKey === null) return;
        try {
            \storage\ensure_local($mapKey);
        } catch (\Throwable $e) {
            log_info("Mapa niedostępna w B2 dla {$this->id} ('$mapKey'), próba regeneracji: " . $e->getMessage(), true);
            if ($this->regenerateMapImage() === null) {
                log_error("Nie udało się zregenerować mapy dla {$this->id} — kontynuuję bez mapy.");
                unset($this->address->mapImage);
                \app\save($this);
            }
        }
    }

    private static function isValidImageHeader(string $localPath, string $key): bool {
        $fh = fopen($localPath, 'rb');
        if ($fh === false) return false;
        $magic = fread($fh, 4);
        fclose($fh);
        return match(strtolower(pathinfo($key, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => str_starts_with($magic, "\xFF\xD8\xFF"),
            'png'         => str_starts_with($magic, "\x89PNG"),
            default       => true,
        };
    }


    /**
     * Uploads all locally present image files to S3 and removes the local copies.
     * Searches for files via filesystem (APP_ID,*) to ensure that even encrypted 
     * metadata (like mapImage in address) is correctly handled.
     * No-op when S3 storage is not enabled.
     */
    public function syncToS3(): void {
        // nagranie leży pod tym samym prefiksem co zdjęcia (fallback, gdyby zgłoszenie miało samo nagranie)
        $baseKey = $this->carImage->url ?? $this->video->url ?? null;
        if (!\storage\isEnabled() || $baseKey === null) return;

        // Prevent parallel sync for the same app using a non-blocking semaphore.
        $semKey = "syncToS3:{$this->id}";
        if (!\semaphore\tryAcquire($semKey)) return;

        try {
            // carImage->url is like "cdn2/123/abc,ca.jpg".
            // strtok gives us "cdn2/123/abc", which is the perfect base for glob.
            $basePath = strtok($baseKey, ',');
            if (strpbrk($basePath, '*?[') !== false) return;
            $pattern  = ROOT . $basePath . '*';
            $files    = glob($pattern);

            if ($files === false) return;

            foreach ($files as $localPath) {
                if (!is_file($localPath)) continue;
                
                // Reconstruct S3 key from local path (e.g. "cdn2/123/abc,ma.png")
                $key = ltrim(substr($localPath, strlen(ROOT)), '/');
                
                if (\storage\upload($localPath, $key)) {
                    @unlink($localPath);
                }
            }
        } finally {
            \semaphore\release($semKey, "Application::syncToS3");
        }
    }
}
