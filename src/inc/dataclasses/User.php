<?PHP namespace user;

require_once(__DIR__ . '/JSONObject.php');
require_once(__DIR__ . '/../Crypto.php');
require_once(__DIR__ . '/../UserKeys.php');

use JSONObject;
use \stdClass as stdClass;

/**
 * User class.
 * @SuppressWarnings(PHPMD.ExcessiveClassComplexity)
 * @SuppressWarnings(PHPMD.TooManyPublicMethods)
 */
class User extends \JSONObject{

    /**
     * Creates a new User or initiate it from JSON.
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    public function __construct($json=null, bool $dontDecode=false){
        global $_SESSION;
        if($json){
            parent::__construct($json);
            if (!$dontDecode) {
                $this->decode();
                if (!isset($this->data->sex)) {
                    $this->guessSex();
                }
            }
            return;
        }

        $this->added = date(DT_FORMAT);
        $this->data = new stdClass();
        $this->data->email = $_SESSION['user_email'] ?? '';
        $this->data->name  = capitalizeName($_SESSION['user_name'] ?? '');
        $this->data->stopAgresji = true;
        $this->data->shareRecydywa = true;
        $this->data->sex = '?';
        $this->appsCount = 0;
    }

    public static function withJson($json, bool $dontDecode=false): User {
        return new User($json, $dontDecode);
    }

    public static function withFirebaseUser($firebaseUser) {
        $instance = new self();
        $instance->data->email = $firebaseUser['user_email'];
        $instance->data->name = $firebaseUser['user_name'] ?? '';
        return $instance;
    }

    /**
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    function encode(): string {
        // wczytany bez klucza (cudzy rekord, cron, dontDecode): zapisujemy dokładnie to, co było
        if ($this->encrypted ?? false) {
            return json_encode($this);
        }
        $email = $this->data->email ?? '';
        $dek = \userkey\Keyring::get($email);
        if ($dek) {
            $clone = new User(json_encode($this));
            $clone->encrypted = 'v2';
            $encode = fn(&$value, string $field) => $value && ($value = \crypto\encodeV2($value, $dek, "user:$email:$field"));
            foreach (self::ENCRYPTED_DATA as $field) {
                $encode($clone->data->$field, $field);
            }
            $encode($clone->lastLocation, 'lastLocation');
            return json_encode($clone);
        }
        if (\userkey\isMigrated($email)) {
            throw new \userkey\KeyRequiredException();
        }

        if ($_SESSION['user_id'] == null) {
            log_error("Can't encode user without user_id (" . logUserId($this->data->email ?? null) . ")");
            return json_encode($this);
        }
        $clone = new User(json_encode($this));
        $clone->encrypted = true;

        $encode = fn(&$value) => $value && ($value = \crypto\encode($value, $_SESSION['user_id'], $clone->number . $clone->data->email));

        $encode($clone->data->name);
        $encode($clone->data->msisdn);
        $encode($clone->data->address);
        $encode($clone->data->edelivery);
        $encode($clone->lastLocation);
        return json_encode($clone);
    }

    /** Pola `data` szyfrowane kluczem użytkownika (plus lastLocation). */
    private const ENCRYPTED_DATA = ['name', 'msisdn', 'address', 'edelivery'];

    /**
     * @SuppressWarnings(PHPMD.Superglobals)
     */
    function decode(): void {
        $encrypted = $this->encrypted ?? false;
        if (!$encrypted)
            return;

        if ($encrypted === 'v2') {
            $email = $this->data->email ?? '';
            $dek = \userkey\Keyring::get($email) ?? throw new \userkey\KeyRequiredException();
            $decode = fn($value, string $field) => $value ? \crypto\decodeV2($value, $dek, "user:$email:$field") : $value;
            $plain = [];
            foreach (self::ENCRYPTED_DATA as $field) {
                $plain[$field] = $decode($this->data->$field ?? null, $field);
            }
            $lastLocation = $decode($this->lastLocation ?? null, 'lastLocation');
            foreach ($plain as $field => $value) {
                if (isset($this->data->$field)) $this->data->$field = $value;
            }
            if (isset($this->lastLocation)) $this->lastLocation = $lastLocation;
            unset($this->encrypted);
            return;
        }

        if (is_null($_SESSION['user_id']))
            throw new \Exception("User data is encrypted, but no user_id is set");

        $decode = fn(&$value) => $value && ($value = \crypto\decode($value, $_SESSION['user_id'], $this->number . $this->data->email));

        $decode($this->data->name);
        $decode($this->data->msisdn);
        $decode($this->data->address);
        $decode($this->data->edelivery);
        $decode($this->lastLocation);
        unset($this->encrypted);
    }

    /**
     * Check if user having is already registered
     * (has name and address provided).
     */
    public function isRegistered(){
    	return isset($this->data) && !empty($this->data->name) && !empty($this->data->address);
    }

    public function setLastLocation($latlng){
        $this->lastLocation = $latlng;
    }

    public function getLastLocation(){
        if(isset($this->lastLocation) && $this->lastLocation != 'NaN,NaN'){
            return $this->lastLocation;
        }
        $lastLocation = $this->guessLatLng();
        if(!$lastLocation){
            return "52.069321,19.480311";
        }
        $this->lastLocation = $lastLocation;
        \user\save($this);
        return $this->lastLocation;
    }

    /**
     * @SuppressWarnings(PHPMD.ErrorControlOperator)
     * @SuppressWarnings(PHPMD.ShortVariable)
     */
    private function guessLatLng(){
        if(!isset($this->data->address)){
            return null;
        }
        $address = urlencode($this->data->address);
        $ch = curl_init("https://api.mapbox.com/geocoding/v5/mapbox.places/$address.json?limit=1&fuzzyMatch=true&types=place&access_token=pk.eyJ1IjoidXByemVqbWllZG9ub3N6ZXQiLCJhIjoiY2xxc2VkbWU3NGthZzJrcnExOWxocGx3bSJ9.r1y7A6C--2S2psvKDJcpZw");
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        $output = curl_exec($ch);
        if(curl_errno($ch)){
            log_info("Nie udało się pobrać danych latlng: " . curl_error($ch));
            curl_close($ch);
            return null;
        }
        curl_close($ch);
    
        $json = @json_decode($output, true);
        if(json_last_error() !== JSON_ERROR_NONE){
            log_info("Parsowanie JSON z MapBox API " . $output . " " . json_last_error_msg());
            return null;
        }
        @$latlng = $json['features'][0]['center'];
        if(isset($latlng)){
            return $latlng[1] . ',' . $latlng[0];
        }
        return null;
    }

    /**
     * Returns user number.
     */
    public function getNumber(){
        return $this->number ?? null;
    }

    /**
    * Super ugly function returning true for admins.
    */
    function isAdmin(){
        return in_array(sha1($this->data->email), Array(
            '27fd28af098bc2eeb4cefe036d9c83664288bf42',
            'cff111b5bc29fca91506d7d9de12c77b42c74431'
        ));
    }

    function isModerator() {
        return $this->isAdmin() || in_array(sha1($this->data->email), Array(
            '63fcdf67bfd73b32bf10a8db5d2ad504027b1e8e'
        ));
    }

    /**
     * $sex: 'm'/'f' explicitly chosen in the account edit form. null (registration
     * form, REST API) keeps the stored value, re-guessing it from the name only
     * when there is none yet or the name has changed.
     */
    function updateUserData(string $name, string $msisdn, string $address, string $edelivery, ?bool $stopAgresji, bool $shareRecydywa, ?string $sex = null){
        if(isset($this->added))
            $this->updated = date(DT_FORMAT);

        $previousName = $this->data->name ?? null;
        $this->data->name = capitalizeName($name);
        if (!preg_match("/^(\S{2,5}\s)?\S{2,20}\s[\S -]{3,40}$/i", $this->data->name))
            throw new \MissingParamException('name', "Podaj pełne imię i nazwisko, bez znaków specjalnych");
        if (in_array($sex, ['m', 'f'], true))
            $this->data->sex = $sex;
        elseif (($this->data->sex ?? '?') == '?' || $previousName !== $this->data->name)
            $this->guessSex();

        $this->data->address = str_replace(', Polska', '', cleanWhiteChars($address));
        if (!preg_match("/^.{3,50}\d.{3,40}$/i", $this->data->address))
            throw new \MissingParamException('address', "Podaj adres z ulicą, numerem mieszkania i miejscowością");
    
        if(isset($msisdn)) $this->data->msisdn = $msisdn;
        if(isset($edelivery)) $this->data->edelivery = trimstr2upper($edelivery);
        if(isset($stopAgresji)) $this->data->stopAgresji = $stopAgresji;
        if(isset($shareRecydywa)) $this->data->shareRecydywa = $shareRecydywa;
        $this->data->address = $address;
        return true;
    }

    function confirmTerms() {
        $this->data->termsConfirmation = date(DT_FORMAT);
        $this->updated = date(DT_FORMAT);
        if (isset($this->removalWarningSent))
            unset($this->removalWarningSent);
        if (isset($this->removal2ndWarningSent))
            unset($this->removal2ndWarningSent);
    }

    function checkTermsConfirmation() {
        if (!property_exists($this->data, 'termsConfirmation')) return false;
        return $this->data->termsConfirmation > LATEST_TERMS_UPDATE;
    }

     /**
     * Returns information of this user has any apps registered.
     */
    function hasApps(){
        return $this->appsCount > 0;
    }
    
    /**
     * @SuppressWarnings(PHPMD.StaticAccess)
     */
    function guessSex(){
        $this->data->sex = User::_guessSex($this->data->name);
        return SEXSTRINGS[$this->data->sex];
    }

    /**
     * Returns (lazy-loaded) sex-strings for this user.
     */
    function getSex() {
        if(($this->data->sex ?? '?') == '?')
            return $this->guessSex();
        return SEXSTRINGS[$this->data->sex];
    }

    /**
     * @SuppressWarnings(PHPMD.CamelCaseMethodName)
     */
    public static function _guessSex(?string $name): string {
        $names = preg_split('/\s+/', trimstr2lower((string)$name), -1, PREG_SPLIT_NO_EMPTY);
        if(count($names) < 1){
            return '?';
        }
        $maleExceptions = ['kuba', 'kosma', 'barnaba', 'olsza', 'gianluca'];
        $femaleExceptions = ['noemi', 'nel', 'karmen'];
        if (in_array($names[0], $femaleExceptions, true)) {
            return 'f';
        }
        if (in_array($names[0], $maleExceptions, true) || substr($names[0], -1) != 'a') {
            return 'm';
        }
        return 'f';
    }

    /**
     * @SuppressWarnings(PHPMD.StaticAccess)
     */
    public function getSexIdentifier() {
        if (in_array($this->data->sex ?? null, ['m', 'f'], true))
            return $this->data->sex;
        return User::_guessSex($this->data->name);
    }

    /**
     * Returns user name in a 'filename' safe format.
     */
    public function getSanitizedName(){
        return mb_ereg_replace("([^\w\d])", '-', $this->data->name);
    }

    public function getFirstName(){
        return mb_ereg_replace("\s.*", '', $this->data->name);
    }

    public function getEmail() {
        return $this->data->email;
    }

    public function canExposeData(){
        return false;
    }

    public function stopAgresji() {
        return $this->data->stopAgresji ?? false;
    }

    /**
     * Trwale zapisuje preferencję SM/Policja na koncie (np. po świadomym
     * wyborze ad hoc na ekranie nowego zgłoszenia).
     */
    public function setStopAgresjiPreference(bool $stopAgresji): void {
        $this->data->stopAgresji = $stopAgresji;
    }

    public function autoSend() {
        return true;
    }

    public function shareRecydywa() {
        return $this->data->shareRecydywa ?? false;
    }

    /**
     * @SuppressWarnings(PHPMD.CamelCaseVariableName)
     */
    public static function pointsToUserLevel($points) {
        global $LEVELS;
        $levelsReversed = array_reverse($LEVELS, true);
        foreach($levelsReversed as $id => $level)
            if ($points >= $level->points)
                return $id;
        return 0;
    }

    /**
     * @SuppressWarnings(PHPMD.CamelCaseVariableName)
     * @SuppressWarnings(PHPMD.DevelopmentCodeFragment)
     */
    public function getUserBadges($ret) {
        global $BADGES;
        $badges = [];

        foreach ($BADGES as $badgeName => $badgeDef) {
            $matchingCategories = array_values($badgeDef['categories']);
            $_filter = function($category) use ($matchingCategories) {
                return in_array($category, $matchingCategories);
            };
            $badgeMandates = array_sum(array_filter($ret, $_filter, ARRAY_FILTER_USE_KEY));
            if ($badgeMandates >= 5) {
                array_push($badges, $badgeName);
            }
        }

        if ($this->isPatron()) {
            array_push($badges, 'patron');
        }
        if ($this->isFormerPatron()) {
            array_push($badges, 'former_patron');
        }

        $petitions = \generator\getByUser($this);
        if ($petitions) {
            array_push($badges, 'writer');
        }
        return $badges;
    }

    /** Korzyści cyfrowe patrona: aktywny patronat Patronite albo subskrypcja z aplikacji iOS. */
    public function isPatron() {
        return \patronite\is($this->getEmail()) || \subscription\amount($this->getEmail()) > 0;
    }

    public function isFormerPatron() {
        return !$this->isPatron() && \patronite\isFormer($this->getEmail());
    }
}

?>