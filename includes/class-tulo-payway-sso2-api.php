<?php

use \Firebase\JWT\JWT;
use \Firebase\JWT\Key;

/**
 * The Tulo Payway SSO2 API
 * 
 * TODO:
 *  - Add production url
 * 
 */
class Tulo_Payway_API_SSO2 {

    private $common;
    private $api;

    /**
     * Request-scoped staging area for user data fetched from Payway during this request.
     * It is serialised into the tpw_sso cookie by write_session_data(). Nothing is kept
     * between requests except through cookies; PHP sessions are not used.
     */
    private $pending = array(
        "account_id" => "",
        "username" => "",
        "email" => "",
        "customer_number" => "",
        "active_products" => "",
        "active_article_ids" => ""
    );

    /**
     * Browsers silently drop a cookie whose name+value exceeds 4096 bytes. Warn well
     * before that so growth in session data shows up in the debug log instead of as a
     * redirect loop.
     */
    const COOKIE_SIZE_WARN_BYTES = 4000;

    const SESSION_ESTABLISHED_STATUS_COLD = "cold";
    const SESSION_ESTABLISHED_STATUS_WARM = "warm";
    const SESSION_ESTABLISHED_STATUS_NOEXIST = "nosession";
    const SESSION_COOKIE_NAME = "tpw_sso";
    const SESSION_TIME_COOKIE_NAME = "tpw_sso_session_time";

    /**
     * Initialize the class and set its properties.
     */
    public function __construct() {
        $this->common = new Tulo_Payway_Server_Common();
        $this->api = new Tulo_Payway_API();
    }  

    protected function process_paywall_checkout_login($payload) {
        $this->common->write_log("---> process paywall checkout login");
        if (isset($payload)) {
            $delegated_ticket = $payload->dtid;
            $account_id = $payload->aid;
            $this->common->write_log("Authentication ticket: ".$delegated_ticket);
            $this->common->write_log("Account id: ".$account_id);

            $url = $this->get_sso2_url("authenticatewithticket");
            $client_id = get_option('tulo_server_client_id');
            $client_secret = get_option('tulo_server_secret');
    
            $token = $this->get_delegated_ticket_token($client_id, $client_secret, $delegated_ticket);
            $payload = json_encode(array("t" => $token));
    
            $this->common->write_log("posting payload to: ".$url);
            $response = $this->common->post_json_jwt($url, $payload);
            if ($response["status"] == 200) {
                $data = json_decode($response["data"]);
                $decoded = $this->decode_token($data->t, $client_secret);
                if ($decoded == null) {
                    $this->common->write_log("[ERROR] error processing response from sso request, token could not be decoded");
                } else {
                    $sts = $decoded->sts; 
                    $err = $decoded->err;
                    $at = $decoded->at;
                    $this->common->write_log(" sts.......: ".$sts);
                    $this->common->write_log(" at........: ".$at);
                    if ($sts == "loggedin" && $at != "") {
                        $this->fetch_user_and_login($at);
                        $this->common->write_log("<--- process paywall completed successfully, user is logged in, ready for reload.");
                    } else {
                        $this->common->write_log(" !! Error fetching access token => ".$err);
                    }
                }                
    
            } else {
                $this->common->write_log("[ERROR] error posting authenticate with ticket request");
                $this->common->write_log($response);
            }

    
        }
    }

    private function get_delegated_ticket_token($client_id, $client_secret, $ticket) {
        $organisation_id = get_option('tulo_organisation_id');
        $ip_address = $_SERVER ['REMOTE_ADDR'];
        $user_agent = $_SERVER['HTTP_USER_AGENT'];
        
        $time = time();
        $payload = array(
            "cid" => $client_id,
            "iss" => $organisation_id,
            "sid" => $this->sso_session_id(),
            "ipa" => $ip_address,
            "uas" => $user_agent,
            "at" =>  $ticket, 
            "aud" => "pw-sso",
            "nbf" => $time,
            "exp" => $time + 10,
            "iat" => $time
        );
        $this->common->write_log("ticket token payload:");
        $this->common->write_log($payload);
        
        $token = JWT::encode($payload, $client_secret, 'HS256');
        return $token;
    }
    /**
     * Called from the landing page, checks session status and sets user in session if logged in
     */
    protected function register_basic_session($sso_payload) {
        $this->common->write_log("[register basic session]");            
        if (isset($sso_payload)) {
            $this->set_sso_session_cookie($sso_payload->sid, $sso_payload->sts);
            $this->set_sso_session_established_cookie();

            if ($sso_payload->sts == "loggedin" && $sso_payload->at != "") {
                $this->fetch_user_and_login($sso_payload->at);
            }
        } else {
            $this->common->write_log("no sso payload to register");
        }
    }
    
    protected function session_needs_refresh() {
        $data = $this->get_sso_session_time();
        if ($data != null) {
            $established = $data->established;
            $now = time();
            $diff = (time()-$established);
            $session_timeout = get_option('tulo_session_refresh_timeout');
            $this->common->write_log("established: ".$established." now: ".$now." diff: ".$diff." timeout: ".$session_timeout);
            if ($diff > $session_timeout)
                return true;
            
            return false;
        }
        return true;
    }

    protected function is_session_logged_in() {
        //$this->common->write_log("[is_session_logged_in]");
        if ($this->session_established()) {
            //$this->common->write_log("[is_session_logged_in] session established");
            //$this->common->write_log("[is_session_logged_in] user name: ".$this->get_user_name());
            //$this->common->write_log("[is_session_logged_in] email: ". $this->get_user_email());
            if ($this->get_user_name() !="" || $this->get_user_email() != "") {
                return true;
            }
        }
        return false;
    }

    protected function get_session_status() {
        $session_data = $this->get_session_data();
        if ($session_data != null) {
            return $session_data->sts;
        }
        return "anon";
    }

    protected function get_session_user_id() {
        $session_data = $this->get_session_data();
        if ($session_data != null && isset($session_data->account_id)) {
            return $session_data->account_id;
        }
    }

    protected function get_session_user_name() {
        $session_data = $this->get_session_data();
        if ($session_data != null && isset($session_data->username)) {
            return $session_data->username;
        }
    }

    protected function get_session_user_email() {
        $session_data = $this->get_session_data();
        if ($session_data != null && isset($session_data->email)) {
            return $session_data->email;
        }
    }

    protected function get_session_user_customer_number() {
        $session_data = $this->get_session_data();
        if ($session_data != null) {
            return $session_data->customer_number;
        }
    }

    protected function get_session_user_active_products() {
        $session_data = $this->get_session_data();
        if ($session_data != null) {
            return $session_data->active_products;
        }
        return null;
    }
    
    /**
     * Returns the ids of articles the user has purchased, as strings. Only the ids are
     * kept in the cookie; the full article objects returned by Payway made the tpw_sso
     * cookie exceed the browser limit for users with many purchases.
     */
    protected function get_session_user_active_articles() {
        $session_data = $this->get_session_data();
        if ($session_data == null) {
            return null;
        }
        if (isset($session_data->active_article_ids) && is_array($session_data->active_article_ids)) {
            return $session_data->active_article_ids;
        }
        // Cookie written by a version that stored the full article objects
        if (isset($session_data->active_articles) && is_array($session_data->active_articles)) {
            return self::article_ids($session_data->active_articles);
        }
        return array();
    }

    private static function article_ids($articles) {
        $ids = array();
        if (is_array($articles)) {
            foreach ($articles as $article) {
                $id = is_object($article) ? ($article->article_id ?? null) : (is_array($article) ? ($article["article_id"] ?? null) : $article);
                if ($id !== null && $id !== "") {
                    $ids[] = (string)$id;
                }
            }
        }
        return array_values(array_unique($ids));
    }

    /**
     * Determines whether SSO identification should be skipped for the current request.
     *
     * Identification is skipped for favicon requests, browser prefetch requests
     * (header "Purpose: prefetch"), bots and access exceptions. This only controls
     * the redirect to Payway. Access to restricted content is decided by
     * is_access_exception() and the visitor's session.
     *
     * @return bool True if identification should be skipped.
     */
    public function should_skip_identification() {
        if ($this->is_favicon_request()) {
            return true;
        }

        if (isset($_SERVER["HTTP_PURPOSE"]) && $_SERVER["HTTP_PURPOSE"] == "prefetch") {
            return true;
        }

        if ($this->isBot()) {
            $this->common->write_log("bot detected, skipping identification.");
            return true;
        }

        return $this->is_access_exception();
    }

    /**
     * Determines whether the current request is an access exception.
     *
     * Kept for themes and plugins that call it. Same result as is_access_exception().
     *
     * @deprecated 1.3.2 Use is_access_exception() to decide access, or
     *                   should_skip_identification() to decide whether to run
     *                   SSO identification.
     *
     * @return bool True if the request is an access exception.
     */
    public function should_request_be_excepted() {
        _deprecated_function(__METHOD__, '1.3.2', 'is_access_exception() or should_skip_identification()');
        return $this->is_access_exception();
    }

    /**
     * Determines whether the current request gets access to restricted content
     * regardless of login and subscription status.
     *
     * A request is an access exception if one of its client IP addresses (see
     * get_client_ips()) is on the IP whitelist, or if it sends the configured
     * bypass header with the configured value.
     *
     * @return bool True if the request is an access exception.
     */
    public function is_access_exception() {
        if ($this->is_whitelisted_ip()) {
            $this->common->write_log("IP match, excepting this request from SSO.");
            return true;
        }

        if ($this->has_bypass_header()) {
            $this->common->write_log("Header value match, excepting this request from SSO.");
            return true;
        }

        return false;
    }

    /**
     * Determines whether the current request is for a favicon file.
     *
     * Matches request paths ending in /favicon.ico, /favicon.png or /favicon.svg.
     * The query string is ignored.
     *
     * @return bool True if the request path is a favicon file.
     */
    private function is_favicon_request() {
        $uri = isset($_SERVER["REQUEST_URI"]) ? (string) $_SERVER["REQUEST_URI"] : "";
        $path = parse_url($uri, PHP_URL_PATH);
        return is_string($path) && preg_match('#/favicon\.(ico|png|svg)$#i', $path) === 1;
    }

    /**
     * Determines whether one of the request's client IP addresses is on the IP
     * whitelist, either as a single address or inside a CIDR range.
     *
     * @return bool True if a client IP address is whitelisted.
     */
    private function is_whitelisted_ip() {
        $whitelisted_ips = Tulo_Payway_Server_Public::get_whitelisted_ips();
        if (empty($whitelisted_ips)) {
            return false;
        }
        foreach (self::get_client_ips() as $ip) {
            if (self::ip_matches_list($ip, $whitelisted_ips)) {
                return true;
            }
        }
        return false;
    }

    /**
     * Determines whether the request sends the configured bypass header with the
     * configured value.
     *
     * The header name setting is a $_SERVER key, for example HTTP_TULO_BYPASS. The
     * check is disabled while the header name or the header value setting is empty.
     * The value is compared with hash_equals(), which requires an exact match and
     * takes the same time regardless of how much of the value matches.
     *
     * @return bool True if the header is present with the configured value.
     */
    private function has_bypass_header() {
        $header = trim((string) get_option('tulo_except_header_name'));
        $expected = (string) get_option('tulo_except_header_value');
        if ($header === "" || $expected === "") {
            return false;
        }
        if (!isset($_SERVER[$header]) || !is_string($_SERVER[$header])) {
            return false;
        }
        return hash_equals($expected, $_SERVER[$header]);
    }

    /**
     * Returns the IP addresses that identify the client of the current request.
     *
     * The list always starts with REMOTE_ADDR. If REMOTE_ADDR is a trusted proxy,
     * the client address from the X-Forwarded-For header is added.
     *
     * Each proxy appends the address it received the request from to
     * X-Forwarded-For, so the header is read from right to left. Trusted proxies
     * (single addresses or CIDR ranges) are skipped, and the first address that is
     * not a trusted proxy is the client.
     * Entries to the left of it are not used, because the client can set them.
     * Reading stops at an entry that is not a valid IP address.
     *
     * @return string[] Normalized IP addresses. Empty if REMOTE_ADDR is missing or
     *                  not a valid IP address.
     */
    public static function get_client_ips() {
        $remote = self::normalize_ip(isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : "");
        if ($remote === "") {
            return array();
        }
        $ips = array($remote);

        $trusted_proxies = Tulo_Payway_Server_Public::get_trusted_proxies();
        if (!self::ip_matches_list($remote, $trusted_proxies) || empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            return $ips;
        }

        $chain = array_reverse(explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']));
        foreach ($chain as $entry) {
            $ip = self::normalize_ip($entry);
            if ($ip === "") {
                break;
            }
            if (!self::ip_matches_list($ip, $trusted_proxies)) {
                $ips[] = $ip;
                break;
            }
        }
        return array_values(array_unique($ips));
    }

    /**
     * Normalizes an IP address.
     *
     * Removes surrounding whitespace and returns valid IPv4 and IPv6 addresses in
     * canonical form, so that different notations of the same address compare
     * equal (for example 2001:DB8:0::1 and 2001:db8::1).
     *
     * @param string $ip The IP address.
     * @return string The address in canonical form, or an empty string if it is not
     *                a valid IP address.
     */
    public static function normalize_ip($ip) {
        $ip = trim((string) $ip);
        if ($ip === "" || filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return "";
        }
        return inet_ntop(inet_pton($ip));
    }

    /**
     * Normalizes an IP address or a CIDR range.
     *
     * A single address is returned as by normalize_ip(). A range such as
     * 10.0.0.0/24 or 2001:db8::/32 is returned as "<network>/<prefix>", with the
     * network address in canonical form and its host bits cleared, so
     * 10.0.0.7/24 becomes 10.0.0.0/24. The prefix must be a whole number from 0 to
     * 32 for IPv4 and from 0 to 128 for IPv6.
     *
     * @param string $entry The address or range.
     * @return string The address or range in canonical form, or an empty string if
     *                it is not valid.
     */
    public static function normalize_ip_entry($entry) {
        $entry = trim((string) $entry);
        if (strpos($entry, '/') === false) {
            return self::normalize_ip($entry);
        }
        list($address, $prefix) = explode('/', $entry, 2);
        $address = self::normalize_ip($address);
        if ($address === "" || !preg_match('/^\d{1,3}$/', trim($prefix))) {
            return "";
        }
        $prefix = (int) trim($prefix);
        $network = inet_pton($address);
        if ($prefix > strlen($network) * 8) {
            return "";
        }
        return inet_ntop(self::apply_prefix($network, $prefix)) . "/" . $prefix;
    }

    /**
     * Determines whether an IP address matches an entry in a list from
     * parse_ip_list(). An entry matches if it is the same address, or a CIDR
     * range that contains the address. IPv4 addresses never match IPv6 entries
     * and the other way round.
     *
     * @param string   $ip   A normalized IP address (see normalize_ip()).
     * @param string[] $list Normalized addresses and ranges.
     * @return bool True if the address matches an entry.
     */
    public static function ip_matches_list($ip, $list) {
        if ($ip === "" || empty($list)) {
            return false;
        }
        $binary = inet_pton($ip);
        foreach ($list as $entry) {
            if (strpos($entry, '/') === false) {
                if ($entry === $ip) {
                    return true;
                }
                continue;
            }
            list($network, $prefix) = explode('/', $entry, 2);
            $network = inet_pton($network);
            if (strlen($network) === strlen($binary)
                && self::apply_prefix($binary, (int) $prefix) === $network) {
                return true;
            }
        }
        return false;
    }

    /**
     * Clears all bits after the first $prefix bits of a binary address from
     * inet_pton().
     *
     * @param string $binary The address in binary form.
     * @param int    $prefix The number of bits to keep.
     * @return string The masked address in binary form.
     */
    private static function apply_prefix($binary, $prefix) {
        $result = "";
        for ($i = 0; $i < strlen($binary); $i++) {
            $bits = max(0, min(8, $prefix - $i * 8));
            $mask = $bits === 0 ? 0 : (0xFF << (8 - $bits)) & 0xFF;
            $result .= chr(ord($binary[$i]) & $mask);
        }
        return $result;
    }

    /**
     * Parses a list of IP addresses and CIDR ranges with one entry per line.
     *
     * Each line is normalized with normalize_ip_entry(). Empty lines, invalid
     * entries and duplicates are left out.
     *
     * @param string $text The list, for example the value of a settings textarea.
     * @return string[] Normalized addresses and ranges.
     */
    public static function parse_ip_list($text) {
        $entries = array();
        foreach (preg_split('/\r\n|\r|\n/', (string) $text) as $line) {
            $entry = self::normalize_ip_entry($line);
            if ($entry !== "") {
                $entries[] = $entry;
            }
        }
        return array_values(array_unique($entries));
    }

    protected function session_established() {

        $session_data = $this->get_session_data();
        if ($session_data != null) {            
            return Tulo_Payway_API_SSO2::SESSION_ESTABLISHED_STATUS_WARM;
        }

        $cookieSessionId = $this->get_session_id_from_cookie();   
        if ($cookieSessionId != "") {
            return Tulo_Payway_API_SSO2::SESSION_ESTABLISHED_STATUS_COLD;
        }
        return Tulo_Payway_API_SSO2::SESSION_ESTABLISHED_STATUS_NOEXIST;
    }        

    protected function identify_session() {
        $this->common->write_log("[identify_session]");

        if ($this->isBot()) {
            $this->common->write_log("bot detected, skipping identify!");
            return;
        }

        $url = $this->get_sso2_url("identify");
        $client_id = get_option('tulo_server_client_id');
        $client_secret = get_option('tulo_server_secret');
        $organisation_id = get_option('tulo_organisation_id');

        $time = time();
        $payload = array(
             "cid" => $client_id,
             "iss" => $organisation_id,
             "aud" => "pw-sso",
             "nbf" => $time,
             "exp" => $time + 60,
             "iat" => $time
        );

        $this->common->write_log("identify payload:");
        $this->common->write_log($payload);

        $token = JWT::encode($payload, $client_secret, 'HS256');
        $this->common->write_log("identify token: ".$token);
        
        $protocol = isset($_SERVER['HTTPS']) && !empty($_SERVER['HTTPS']) ? 'https' : 'http';
        $host = apply_filters("tulo_sso_redirect_host", $_SERVER["HTTP_HOST"]);
        $continueUrl = sprintf("%s://%s%s", $protocol, $host, $_SERVER["REQUEST_URI"]);
        
        $filteredUrl = $this->rewriteContinueUrl($continueUrl);
        $this->common->write_log(("Redirect url: ".$filteredUrl));

        $url = sprintf("%s?t=%s&r=%s", $url, $token, rawurlencode($filteredUrl));
        header("Location: ".$url);
        die();
    }

    private function rewriteContinueUrl($url) {
        if (strpos($url, "tpw_session_refresh") !== false) {
            $this->common->write_log("Continue url contains tpw_session_refresh, removing it");
            $url = $this->removeParamFromUrl($url, "tpw_session_refresh");
            if (strpos($url, "?") === false) {
                $url .= "?tpw=".time();
            } else {
                $url .= "&tpw=".time();
            }

        }
        return $url;
    }

    private function removeParamFromUrl($url, $param) {
        $url = preg_replace('/(&|\?)'.preg_quote($param).'=[^&]*$/', '', $url);
        $url = preg_replace('/(&|\?)'.preg_quote($param).'=[^&]*&/', '$1', $url);
        return $url;
    }

    /**
     * Default bot user agent names, used when the tulo_bot_user_agents option is not set.
     * Each name is matched as a case-insensitive substring of the User-Agent header.
     */
    const DEFAULT_BOT_USER_AGENTS = array(
        "alexa",
        "bot",
        "crawler",
        "crawling",
        "facebookexternalhit",
        "feedburner",
        "google web preview",
        "nagios",
        "postrank",
        "pingdom",
        "slurp",
        "spider",
        "yahoo!",
        "yandex",
        "ias-or",
        "integralads",
        "verity"
    );

    /**
     * Returns the bot user agent names from the tulo_bot_user_agents option, without
     * applying the filter.
     *
     * @return string[] The saved names, DEFAULT_BOT_USER_AGENTS if the option is not set,
     *                  or an empty array if bot detection is disabled.
     */
    public static function get_saved_bot_user_agents() {
        $saved = get_option('tulo_bot_user_agents', false);
        if ($saved === false) {
            return self::DEFAULT_BOT_USER_AGENTS;
        }
        return self::split_lines(implode("\n", (array) $saved));
    }

    /**
     * Returns the bot user agent names after applying the tulo_bot_user_agents filter.
     *
     * @return string[] Trimmed, non-empty names. An empty array disables bot detection.
     */
    public static function get_bot_user_agents() {
        $agents = apply_filters('tulo_bot_user_agents', self::get_saved_bot_user_agents());
        return self::split_lines(implode("\n", (array) $agents));
    }

    /**
     * Splits text into lines, trims each line and removes empty lines.
     *
     * @param string $text
     * @return string[]
     */
    public static function split_lines($text) {
        $lines = array_map('trim', preg_split('/\r\n|\r|\n/', (string) $text));
        return array_values(array_filter($lines, 'strlen'));
    }

    private function isBot() {
        $agent = (string) ($_SERVER['HTTP_USER_AGENT'] ?? "");
        if ($agent === "") {
            return false;
        }
        foreach (self::get_bot_user_agents() as $name) {
            if (stripos($agent, $name) !== false) {
                return true;
            }
        }
        return false;
    }

    protected function refresh_session($triggerNewTicket = false) {
        $this->common->write_log("[refresh_session] triggerNewTicket: ".$triggerNewTicket);            


        $url = $this->get_sso2_url("sessionstatus");
        $client_id = get_option('tulo_server_client_id');
        $client_secret = get_option('tulo_server_secret');
        $organisation_id = get_option('tulo_organisation_id');
        $ip_address = $_SERVER ['REMOTE_ADDR'];
        $user_agent = $_SERVER['HTTP_USER_AGENT'];
        $lks = $triggerNewTicket ? "anon" :$this->get_session_status();


        $time = time();
        $payload = array(
            "cid" => $client_id,
            "iss" => $organisation_id,
            "sid" => $this->sso_session_id(),
            "ipa" => $ip_address,
            "uas" => $user_agent,
            "lks" => $lks,
            "aud" => "pw-sso",
            "nbf" => $time,
            "exp" => $time + 10,
            "iat" => $time
        );
                
        $this->common->write_log("sessionstatus payload:");
        $this->common->write_log($payload);

        $token = JWT::encode($payload, $client_secret, 'HS256');
        $payload = json_encode(array("t" => $token));

        $response = $this->common->post_json_jwt($url, $payload);
        if ($response["status"] == 200) {
            $this->common->write_log("successful sessionstatus request, token:");
            $data = json_decode($response["data"]);
            $this->common->write_log($data->t);
            
            $decoded = $this->decode_token($data->t, $client_secret);
            if ($decoded == null) {
                return;
            }

            // Update session time
            $this->set_sso_session_time();
            $this->common->write_log("session status: <".$decoded->sts. "> at: ".$decoded->at);
            if ($decoded->sts == "terminated" || $decoded->err == "session_not_found") {
                $this->common->write_log("session terminated in other window or expired, logging out user locally also and establishing new session");
                $this->logout_user(false);
                $this->identify_session();  // Re-establish session after logout

            } else if ($decoded->sts == "loggedin") {
                $this->register_basic_session($decoded); 
                $this->update_session_cookie();   
                if ($lks == "anon" || $lks == "terminated") {
                    if ($decoded->at == "") {
                        // No "at" available at this time, let's do another "identify" session call
                        $this->identify_session();
                    }                    
                } else if ($lks == "loggedin" && !$this->is_logged_in()) {
                    $this->identify_session();
                }
            }
        } else {
            $this->common->write_log("[ERROR] error posting session status!");
            $this->common->write_log($response);
        }
    }

    protected function authenticate_user($email, $password) {
        $this->common->write_log("[authenticate_user]");
        $this->common->write_log("email: ".$email);
        $url = $this->get_sso2_url("authenticate");
        $client_id = get_option('tulo_server_client_id');
        $client_secret = get_option('tulo_server_secret');
        $organisation_id = get_option('tulo_organisation_id');
        $ip_address = $_SERVER ['REMOTE_ADDR'];
        $user_agent = $_SERVER['HTTP_USER_AGENT'];

        $time = time();
        $payload = array(
             "cid" => $client_id,
             "sid" => $this->sso_session_id(),
             "ipa" => $ip_address,
             "uas" => $user_agent,
             "usr" => $email,
             "pwd" => $password,
             "iss" => $organisation_id,
             "aud" => "pw-sso",
             "nbf" => $time,
             "exp" => $time + 10,
             "iat" => $time
        );

        $token = JWT::encode($payload, $client_secret, 'HS256');
        $payload = json_encode(array("t" => $token));

        $response = $this->common->post_json_jwt($url, $payload);
        $status = array();
        if ($response["status"] == 200) {
            $data = json_decode($response["data"]);
            $decoded = $this->decode_token($data->t, $client_secret);
            if ($decoded == null) {
                $status["success"] = false;
                $status["error_code"] = "jwt_decode_failed";                
            } else {
                $status["success"] = $decoded->sts=="loggedin";
                if ($decoded->sts == "loggedin") {
                    $this->common->write_log("User successfully authenticated!");
                    $this->register_basic_session($decoded);
                    $status["name"] = $this->get_user_name();
                    $status["email"] = $this->get_user_email();
                    $status["customer_number"] = $this->get_user_customer_number();
                    $status["products"] = $this->get_user_active_products();
                } else {
                    $status["error_code"] = $decoded->err;
                    if ($decoded->err == "account_frozen") {
                        $status["error"] = __('Account locked until', 'tulo');
                        $frozenTo = new DateTime();
                        $this->common->write_log("Frozen for: ".$decoded->frf);
                        $frozenTo->setTimestamp(time() + $decoded->frf);
                        $status["frozen_until"] = $frozenTo->format('c');
                    }
                    if ($decoded->err == "invalid_credentials") {
                        $msg = __('Wrong username or password. (%s attempts left)', 'tulo');
                        $msg = sprintf($msg, $decoded->raa);
                        $status["error"] = $msg;
                        $status["remaining_attempts"] = $decoded->raa;
                    } 
                    if ($decoded->err == "account_not_active") {
                        $msg = __('Wrong username or password. (%s attempts left)', 'tulo');
                        $msg = sprintf($msg, 5);
                        $status["error"] = $msg;
                        $status["remaining_attempts"] = 5;
                    }
                }    
            }
        }
        else {
            $data = json_decode($response["data"]);
            $decoded = $this->decode_token($data->t, $client_secret);
            $this->common->write_log("!! Error authenticating: ".$response["status"]);
            $this->common->write_log($decoded);
            if ($decoded == null) {
                $status["success"] = false;
                $status["error_code"] = "jwt_decode_error";    
            } else {
                $status["success"] = false;
                $status["error_code"] = "unknown_error";    
            }
        }
        $this->common->write_log("Response authentication:");
        $this->common->write_log($status);
        return $status;

    }
    
    protected function logout_user($locallyInitiated=true) {
        $this->common->write_log("[logout_user]");
        $this->common->write_log("locallyInitiated: ".$locallyInitiated);

        if ($locallyInitiated && $this->sso_session_id() != "") {
            // Terminate session in Payway
            $this->sso_logout();
        }
        // Terminate locally
        $this->reset_pending();
        $this->delete_cookie('tpw_id', $httponly=false);
        $this->delete_cookie(Tulo_Payway_API_SSO2::SESSION_COOKIE_NAME);
        $this->delete_cookie('tpw_session_established');
        $this->delete_cookie('tpw_session_error');
        $this->delete_cookie('tpw_sso_session_time');
        setcookie('tpw_id', "", -1, '/');
        setcookie(Tulo_Payway_API_SSO2::SESSION_COOKIE_NAME, "", -1, '/');
        setcookie('tpw_session_established', "", -1, '/');
        setcookie('tpw_session_error', "", -1, '/');
        setcookie('tpw_sso_session_time', "", -1, '/');
        return true;
    }

    protected function decode_token($token, $client_secret) {
        try {
            JWT::$leeway = 120;
            $decoded = JWT::decode($token, new Key($client_secret, "HS256"));
            return $decoded;
        } catch(Firebase\JWT\BeforeValidException $e) {
            $this->common->write_log("[ERROR] could not decode JWT from Payway! Message: ".$e->getMessage());
            return null;
        }                
    }

    /** Private functions */


    private function sso_session_id() {

        $session_data = $this->get_session_data();
        if ($session_data != null) {
            $this->common->write_log("[SESSIONID] sso session id found in cookie session data: ".$session_data->sid);
            return $session_data->sid;
        }

        $sessionId = $this->get_session_id_from_cookie();
        if ($sessionId != "") {
            $this->common->write_log("[SESSIONID] sso session id not found in session cookie but found in tpw_id: ".$sessionId);
        }
        return $sessionId;
    }

    private function sso_logout() {
        $this->common->write_log("[sso_logout");

        $url = $this->get_sso2_url("logout");
        $client_id = get_option('tulo_server_client_id');
        $client_secret = get_option('tulo_server_secret');
        $organisation_id = get_option('tulo_organisation_id');
        $ip_address = $_SERVER ['REMOTE_ADDR'];
        $user_agent = $_SERVER['HTTP_USER_AGENT'];

        $time = time();
        $payload = array(
             "cid" => $client_id,
             "sid" => $this->sso_session_id(),
             "ipa" => $ip_address,
             "uas" => $user_agent,
             "iss" => $organisation_id,
             "aud" => "pw-sso",
             "nbf" => $time,
             "exp" => $time + 10,
             "iat" => $time
        );

        $token = JWT::encode($payload, $client_secret, 'HS256');
        $payload = json_encode(array("t" => $token));
        $response = $this->common->post_json_jwt($url, $payload);
        if ($response["status"] == 200) {
            $this->common->write_log("Logout successful");
        } else {
            $this->common->write_log("Logout failed. (".$response["status"].") '".$response["error"]."'");
        }
    }

    /**
     * New function for refreshing user info.
     * Place holder code, not yet completed and usable.
     */
    private function refresh_user() {
        $this->common->write_log("Refreshing user and product info");
        $data = $this->api->get_user_and_products();
        if ($data != null) {
            $this->set_user_id($data["user"]->id);
            $this->set_user_name($data["user"]->first_name." ".$data["user"]->last_name);
            $this->set_user_email($data["user"]->email);
            $this->set_user_customer_number($data["user"]->customer_number);
            $this->set_user_active_products($data["active_products"]);
            $this->set_session_loggedin();
            $this->write_session_data();
        } else {
            $this->common->write_log("!! Could not get user and product info from Payway!");
        }
    }

    private function fetch_user_and_login($auth_ticket) {
        $data = $this->api->get_user_and_products_by_ticket($auth_ticket);
        if ($data != null) {
            $this->set_user_id($data["user"]->id);
            $this->set_user_name($data["user"]->first_name." ".$data["user"]->last_name);
            $this->set_user_email($data["user"]->email);
            $this->set_user_customer_number($data["user"]->customer_number);
            $this->set_user_active_products($data["active_products"]);
            $this->set_user_active_articles($data["active_articles"]);

            $this->set_session_loggedin();
            $this->write_session_data();
            
        } else {
            $this->common->write_log("!! Could not get user and product info from Payway!");
        }
    }

    private function set_user_id($accountId) {
        $this->pending["account_id"] = $accountId;
    }

    private function set_user_name($name) {
        $this->pending["username"] = $name;
    }

    private function set_user_email($email) {
        $this->pending["email"] = $email;
    }

    private function set_user_customer_number($customer_number) {
        $this->pending["customer_number"] = $customer_number;
    }

    private function set_user_active_products($products) {
        $this->pending["active_products"] = $products;
    }

    private function set_user_active_articles($articles) {
        $this->pending["active_article_ids"] = self::article_ids($articles);
    }

    private function reset_pending() {
        foreach ($this->pending as $key => $value) {
            $this->pending[$key] = "";
        }
    }

    private function set_sso_session_established_cookie() {
        $cookie_data = $this->get_cookie("tpw_session_established");
        if ($cookie_data != null) {
            $this->common->write_log("Session established cookie already set, not setting again");
            return;
        }
        $this->set_cookie('tpw_session_established', 1, time() + 60*60*24*30, $encode=false);
        setcookie('tpw_session_error', "", -1, '/');
    }

    private function set_sso_session_cookie($sid, $sts) {
        $cookie_data = $this->get_session_data();
        if ($cookie_data != null && isset($cookie_data->sid) && $cookie_data->sid == $sid) {
            return;
        }
        $data = json_encode(["sid" => $sid, "sts" => $sts]);
        $this->common->write_log("Setting initial sso cookie: ".$data);
        $this->set_signed_cookie(Tulo_Payway_API_SSO2::SESSION_COOKIE_NAME, $data);
        $this->set_sso_session_time();
    }

    private function set_session_loggedin() {
        $unique_id = $this->sso_session_id() .'^'. (string)microtime();
        $this->set_cookie("tpw_id", $unique_id, strtotime('+30 days'), $encode=true, $httponly=false);
    }

    /*
    * Update tpw_id cookie with new timestamp
    */
    private function update_session_cookie() {
        $data = $this->get_cookie("tpw_id");
        if ($data != null) {
            $vals = explode("^", $data);
            if (count($vals) == 2) {
                // set_cookie() base64-encodes; do not pre-encode here or the value is double-encoded
                // and get_session_id_from_cookie() can no longer read it.
                $new_data = $vals[0] .'^'. (string)microtime();
                $new_expiration = strtotime('+30 days');
                $this->set_cookie("tpw_id", $new_data, $new_expiration, $encode=true, $httponly=false);
            }
        }
    }

    /**
     * Returns the SSO session id stored in the tpw_id cookie, or "" when absent.
     * A cookie that does not decode to "<sid>^<time>" (for example one written by
     * a different plugin version, or tampered with) is deleted so the visitor falls
     * back to the normal "nosession" flow instead of looping on a broken value.
     */
    private function get_session_id_from_cookie() {
        if (!isset($_COOKIE["tpw_id"])) {
            return "";
        }
        $cookie_data = $this->get_cookie("tpw_id");
        if ($cookie_data != null && strpos($cookie_data, "^") !== false) {
            $vals = explode("^", $cookie_data);
            if (count($vals) == 2 && $vals[0] != "") {
                return $vals[0];
            }
        }
        $this->common->write_log("tpw_id cookie is not in the expected format, deleting it");
        $this->delete_cookie("tpw_id", $httponly=false);
        return "";
    }

    private function write_session_data() {
        $this->common->write_log("[write_session_data]");
        $session_data = $this->get_session_data();
        if ($session_data != null) {
            foreach ($this->pending as $key => $value) {
                $session_data->$key = isset($value) ? $value : "";
            }
            // Drop the pre-1.3.0 full article list; ids are kept in active_article_ids
            unset($session_data->active_articles);
            if ($session_data->account_id != "") {
                $session_data->sts = "loggedin";
            } else {
                $session_data->sts = "anon";
            }

            $current_data = $this->get_session_data();
            $this->common->write_log("Current session data: ".json_encode($current_data));
            $this->common->write_log("New session data: ".json_encode($session_data));
            if ($current_data == $session_data) {
                $this->common->write_log("Session data unchanged, not writing to cookie");
                return;
            }

            $this->common->write_log("!! Writing session data: ".json_encode($session_data));
            $this->set_signed_cookie(Tulo_Payway_API_SSO2::SESSION_COOKIE_NAME, json_encode($session_data));
        }
    }

    private function get_session_data() {
        $data = $this->get_signed_cookie(Tulo_Payway_API_SSO2::SESSION_COOKIE_NAME);
        if ($data != null)  {
            $data = json_decode($data);
            if (isset($data->sts))
                return $data;
            else {
                $this->common->write_log("Session data corrupted, resetting session data");
                $this->delete_cookie(Tulo_Payway_API_SSO2::SESSION_COOKIE_NAME);
                return null;
            }
        }
        return null;
    }

    private function set_sso_session_time() {
        $data = ["established" => time()];
        $this->set_signed_cookie(Tulo_Payway_API_SSO2::SESSION_TIME_COOKIE_NAME, json_encode($data));
    }

    protected function set_session_error($error) {
        $data = ["error" => $error];
        $this->common->write_log("!! Got token error establishing session: ".$error);
        $this->set_cookie("tpw_session_error", json_encode($data), time() + 60);
        // also remove other cookies that might have been previously set.
        $this->delete_cookie("tpw_session_established");
        $this->delete_cookie("tpw_sso");
        $this->delete_cookie("tpw_id");
        $this->delete_cookie("tpw_sso_session_time");
    }

    public function has_session_error() {
        $data = $this->get_cookie("tpw_session_error");
        if ($data != null) {
            return true;
        }
        return false;
    }

    private function get_sso_session_time() {
        $data = $this->get_signed_cookie(Tulo_Payway_API_SSO2::SESSION_TIME_COOKIE_NAME);
        return $data == null ? null : json_decode($data);
    }

    /**
     * Key for the session cookie signatures. Defaults to a value derived from the site's
     * own auth salt. Installs that share cookies via tulo_cookie_domain must define the
     * same TULO_SESSION_COOKIE_KEY in wp-config.php, or they reject each other's cookies.
     */
    private function cookie_key() {
        if (defined('TULO_SESSION_COOKIE_KEY') && TULO_SESSION_COOKIE_KEY !== '') {
            return (string) TULO_SESSION_COOKIE_KEY;
        }
        return hash_hmac('sha256', 'tulo-payway-session', wp_salt('auth'));
    }

    private function cookie_mac($cookie_name, $json) {
        $mac = hash_hmac('sha256', $cookie_name.'|'.$json, $this->cookie_key(), true);
        return rtrim(strtr(base64_encode($mac), '+/', '-_'), '=');
    }

    /**
     * The session cookies decide login state and entitlements, so they carry an HMAC:
     * "<base64 json>.<base64url hmac>". The cookie name is part of the MAC so one signed
     * value cannot be replayed under another cookie name.
     */
    private function set_signed_cookie($cookie_name, $json) {
        $value = base64_encode($json).'.'.$this->cookie_mac($cookie_name, $json);
        $this->set_cookie($cookie_name, $value, "", $encode=false);
    }

    /**
     * Returns the JSON of a signed cookie, or null. A cookie with a missing or wrong
     * signature (tampered, or written by a version before 1.3.4) is deleted, so the
     * visitor falls back to a cold session or identify and gets fresh data from Payway.
     */
    private function get_signed_cookie($cookie_name) {
        if (!isset($_COOKIE[$cookie_name])) {
            return null;
        }
        $parts = explode('.', $_COOKIE[$cookie_name]);
        if (count($parts) == 2) {
            $json = base64_decode($parts[0], true);
            if ($json !== false && hash_equals($this->cookie_mac($cookie_name, $json), $parts[1])) {
                return $json;
            }
        }
        $this->common->write_log("!! ".$cookie_name." cookie has no valid signature, discarding it");
        $this->delete_cookie($cookie_name);
        return null;
    }


    public function get_cookie($cookie) {
        if (isset($_COOKIE[$cookie]))  {
            $data = base64_decode($_COOKIE[$cookie]);
            return $data;
        }
        return null;
    }

    public function set_cookie($cookie_name, $data, $expire = "", $encode = true, $httponly = true) {
        if ($expire == "") {
            $expire = time() + 60*60*24*30;
        }

        if ($encode) {
            $cookie_data = base64_encode($data);
        } else {
            $cookie_data = $data;
        }

        $domain = get_option('tulo_cookie_domain');
        if (!isset($domain)) {
            $domain = "";
        }

        $secure = false;
        if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] == 'on') {
            $secure = true;
        }                

        $size = strlen($cookie_name) + strlen($cookie_data);
        if ($size > self::COOKIE_SIZE_WARN_BYTES) {
            $this->common->write_log("[WARN] cookie ".$cookie_name." is ".$size." bytes; browsers drop cookies over 4096 bytes");
        }

        $_COOKIE[$cookie_name] = $cookie_data;
        setcookie($cookie_name, $cookie_data, $expire, '/', $domain, $secure, $httponly);        
    }

    public function delete_cookie($cookie_name, $httponly=true) {
        $domain = get_option('tulo_cookie_domain');
        if (!isset($domain)) {
            $domain = "";
        }

        $secure = false;
        if (isset($_SERVER['HTTPS']) && $_SERVER['HTTPS'] == 'on') {
            $secure = true;
        }                
        unset($_COOKIE[$cookie_name]);
        setcookie($cookie_name, "", -1, '/', $domain, $secure, $httponly);
    }

    private static function get_sso2_url($path) {       
        $url = "";
        if (get_option('tulo_environment') == 'prod') {
            $url = "https://sso.worldoftulo.com";
        }
        else {
            $url = "https://payway-sso-stage.azurewebsites.net";
        }
        return sprintf("%s/%s", $url, $path);    
    }

}

?>