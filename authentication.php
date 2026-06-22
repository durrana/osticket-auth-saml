<?php
/**
 * authentication.php — SAML 2.0 Authentication Plugin for osTicket
 *
 * Registers StaffSamlAuthBackend (agents) and/or ClientSamlAuthBackend (users)
 * depending on the configured 'auth-target' setting.
 *
 * SAML flow:
 *   1. User clicks "Sign in with SSO" → redirected to IdP via AuthnRequest
 *   2. IdP authenticates user, POSTs SAMLResponse to our ACS endpoint
 *      (<osticket>/api/auth/saml)  — handled by SamlAcsController below
 *   3. ACS validates assertion, extracts attributes, logs user in
 */

require_once INCLUDE_DIR . 'class.plugin.php';
require_once INCLUDE_DIR . 'class.auth.php';
require_once INCLUDE_DIR . 'class.osticket.php';
require_once __DIR__ . '/config.php';

// ── Autoload onelogin/php-saml ────────────────────────────────────────────────
// Support both Composer (vendor/) and manual lib/ placement
$_autoload_candidates = array(
    __DIR__ . '/vendor/autoload.php',
    __DIR__ . '/lib/onelogin/php-saml/_toolkit_loader.php',
);
$_saml_loaded = false;
foreach ($_autoload_candidates as $_f) {
    if (file_exists($_f)) {
        require_once $_f;
        $_saml_loaded = true;
        break;
    }
}
if (!$_saml_loaded) {
    // Soft-fail: admin will see error when trying to use the plugin
    error_log('[auth-saml] ERROR: onelogin/php-saml library not found. '
        . 'Run: composer require onelogin/php-saml  inside the auth-saml plugin directory.');
}


// ─────────────────────────────────────────────────────────────────────────────
// Helper: build php-saml settings array from plugin config
// ─────────────────────────────────────────────────────────────────────────────
function _saml_build_settings(SamlConfig $config, $baseUrl) {

    // SP Entity ID defaults to osTicket base URL
    $spEntityId = $config->get('sp-entity-id') ?: $baseUrl;

    $settings = array(
        'strict'  => false, // set to true once working end-to-end
        'debug'   => (bool) $config->get('debug-mode'),

        'sp' => array(
            'entityId'                 => $spEntityId,
            'assertionConsumerService' => array(
                'url'     => $baseUrl . 'api/auth/saml',
                'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-POST',
            ),
            'singleLogoutService'      => array(
                'url'     => $baseUrl . 'api/auth/saml?action=slo',
                'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
            ),
            'NameIDFormat' => 'urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress',
            'x509cert'     => _saml_strip_cert($config->get('sp-cert')),
            'privateKey'   => _saml_strip_cert($config->get('sp-key')),
        ),

        'idp' => array(
            'entityId'            => $config->get('idp-entity-id'),
            'singleSignOnService' => array(
                'url'     => $config->get('idp-sso-url'),
                'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
            ),
            'singleLogoutService' => array(
                'url'     => $config->get('idp-slo-url') ?: '',
                'binding' => 'urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect',
            ),
            'x509cert'            => _saml_strip_cert($config->get('idp-cert')),
        ),

        'security' => array(
            'nameIdEncrypted'         => false,
            'authnRequestsSigned'     => false,
            'logoutRequestSigned'     => false,
            'logoutResponseSigned'    => false,
            'signMetadata'            => false,
            'wantMessagesSigned'      => false,
            'wantAssertionsSigned'    => false,
            'wantNameId'              => true,
            'wantNameIdEncrypted'     => false,
            'requestedAuthnContext'   => false,
            'wantXMLValidation'       => true,
            'relaxDestinationValidation' => false,
            'destinationStrictlyMatches' => true,
        ),
    );

    // If a metadata URL is provided, load IdP settings from it
    $metaUrl = trim($config->get('idp-metadata-url'));
    if ($metaUrl) {
        try {
            $idpData = OneLogin\Saml2\IdPMetadataParser::parseRemoteXML($metaUrl);
            $settings = OneLogin\Saml2\IdPMetadataParser::injectIntoSettings($settings, $idpData);
        } catch (Exception $e) {
            error_log('[auth-saml] Failed to fetch IdP metadata from ' . $metaUrl . ': ' . $e->getMessage());
        }
    }

    return $settings;
}

/** Strip PEM headers and whitespace from a cert/key string */
function _saml_strip_cert($pem) {
    if (!$pem) return '';
    $pem = preg_replace('/-----BEGIN[^-]+-----/', '', $pem);
    $pem = preg_replace('/-----END[^-]+-----/', '', $pem);
    return trim(preg_replace('/\s+/', '', $pem));
}

/** Get the clean osTicket base URL (always trailing slash) */
function _saml_base_url() {
    global $ost;
    if ($ost && method_exists($ost, 'getConfig')) {
        $cfg = $ost->getConfig();
        if ($cfg && method_exists($cfg, 'getUrl')) {
            return rtrim($cfg->getUrl(), '/') . '/';
        }
    }
    // Fallback: build from server vars
    $scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443))
        ? 'https' : 'http';
    $host = $_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost';
    $script = dirname($_SERVER['SCRIPT_NAME'] ?? '/');
    return $scheme . '://' . $host . rtrim($script, '/') . '/';
}


// ─────────────────────────────────────────────────────────────────────────────
// Staff / Agent SAML backend
// ─────────────────────────────────────────────────────────────────────────────
class StaffSamlAuthBackend extends ExternalStaffAuthenticationBackend {

    static $id           = 'saml.staff';
    static $name         = 'Sign in with SafeNet';
    static $service_name = 'SafeNet';

    // "Sign in with SSO" button type — renders a redirect button
    static $btype = 'redirect';

    protected $config;

    function __construct(SamlConfig $config) {
        $this->config = $config;
        // Update static $name from config so the button label is correct
        $label = $config->get('login-label');
        if ($label) self::$name = $label;
    }

    function getName() {
        return $this->config->get('login-label') ?: 'Sign in with SafeNet';
    }

    /**
     * Called by osTicket when the user clicks the SSO button.
     * Redirects to the IdP with a SAMLRequest.
     */
    function triggerAuth() {
        try {
            $auth = new OneLogin\Saml2\Auth(
                _saml_build_settings($this->config, _saml_base_url())
            );
            // Pass target via RelayState so it survives the IdP redirect
            $auth->login(_saml_base_url() . 'scp/');
            exit;
        } catch (Exception $e) {
            error_log('[auth-saml] Staff triggerAuth error: ' . $e->getMessage());
        }
    }

    /**
     * Not used for redirect-based backends, but required by the interface.
     */
    function authenticate($username, $password = false) {
        return false;
    }

    /**
     * Resolve a SAML NameID / email to a Staff record.
     * Called from the ACS handler after a successful assertion.
     */
    function lookup($email, $attrs = array()) {
        // Try to find existing staff by email
        $staff = Staff::lookup(array('email' => $email));

        if (!$staff && $this->config->get('auto-provision')) {
            // Auto-create agent account (disabled by default — agents
            // should normally be pre-created with correct roles/teams)
            // Uncomment and extend if auto-provisioning agents is desired:
            // $staff = $this->_createStaff($email, $attrs);
        }

        return $staff;
    }

    private function _createStaff($email, $attrs) {
        $firstname = $attrs['firstname'] ?? '';
        $lastname  = $attrs['lastname'] ?? $email;
        $username  = $attrs['username'] ?? strtolower(explode('@', $email)[0]);

        $info = array(
            'email'     => $email,
            'firstname' => $firstname,
            'lastname'  => $lastname,
            'username'  => $username,
            'passwd'    => '*', // prevents password login
            'isadmin'   => 0,
            'isactive'  => 1,
        );

        $errors = array();
        return Staff::create($info, $errors);
    }
}


// ─────────────────────────────────────────────────────────────────────────────
// Client / User SAML backend
// ─────────────────────────────────────────────────────────────────────────────
class ClientSamlAuthBackend extends ExternalUserAuthenticationBackend {

    static $id   = 'saml.client';
    static $name = 'Sign in with SafeNet';
    static $btype = 'redirect';

    protected $config;

    function __construct(SamlConfig $config) {
        $this->config = $config;
        $label = $config->get('login-label');
        if ($label) self::$name = $label;
    }

    function getName() {
        return $this->config->get('login-label') ?: 'Sign in with SafeNet';
    }

    function triggerAuth() {
        try {
            $auth = new OneLogin\Saml2\Auth(
                _saml_build_settings($this->config, _saml_base_url())
            );
            $_SESSION['saml_return_to'] = 'client';
            $auth->login();
            exit;
        } catch (Exception $e) {
            error_log('[auth-saml] Client triggerAuth error: ' . $e->getMessage());
        }
    }

    function authenticate($username, $password = false) {
        return false;
    }

    function lookup($email, $attrs = array()) {
        // Find existing user by email
        $user = User::lookupByEmail($email);

        if (!$user && $this->config->get('auto-provision')) {
            $user = $this->_createUser($email, $attrs);
        }

        return $user;
    }

    private function _createUser($email, $attrs) {
        $firstname = $attrs['firstname'] ?? '';
        $lastname  = $attrs['lastname'] ?? '';
        $name      = trim("$firstname $lastname") ?: $email;

        $info = array(
            'email' => $email,
            'name'  => $name,
        );

        $errors = array();
        return User::fromVars($info);
    }
}


// ─────────────────────────────────────────────────────────────────────────────
// ACS (Assertion Consumer Service) endpoint handler
//
// osTicket doesn't have a built-in SAML ACS route, so we hook into the
// Signal system to intercept requests to /api/auth/saml
// ─────────────────────────────────────────────────────────────────────────────
class SamlAcsHandler {

    private $config;

    function __construct(SamlConfig $config) {
        $this->config = $config;
    }

    /**
     * Process an incoming HTTP-POST SAMLResponse.
     * Returns an array with 'email' and attribute values on success,
     * or throws an Exception on failure.
     */
    function processResponse() {
        $settings = _saml_build_settings($this->config, _saml_base_url());

        $auth = new OneLogin\Saml2\Auth($settings);
        $auth->processResponse();

        $errors = $auth->getErrors();
        if (!empty($errors)) {
            $reason = $auth->getLastErrorReason();
            throw new Exception('SAML assertion error: ' . implode(', ', $errors)
                . ($reason ? " — $reason" : ''));
        }

        if (!$auth->isAuthenticated()) {
            throw new Exception('SAML authentication failed: user not authenticated.');
        }

        $debug = (bool) $this->config->get('debug-mode');

        // Extract attributes
        $samlAttrs = $auth->getAttributes();
        $nameId    = $auth->getNameId();

        if ($debug) {
            error_log('[auth-saml] NameID: ' . $nameId);
            error_log('[auth-saml] Attributes: ' . print_r($samlAttrs, true));
        }

        // Resolve email
        $emailAttr = $this->config->get('attr-email')
            ?: 'email';
        $email = $this->_extractAttr($samlAttrs, $emailAttr) ?: $nameId;

        if (!$email || !Validator::is_email($email)) {
            throw new Exception('SAML: could not determine a valid email address for user.');
        }

        // Resolve username
        $usernameAttr = $this->config->get('attr-username');
        $username = ($usernameAttr ? $this->_extractAttr($samlAttrs, $usernameAttr) : null)
            ?: $nameId;

        // Name fields
        $fnAttr = $this->config->get('attr-firstname') ?: 'firstName';
        $lnAttr = $this->config->get('attr-lastname')  ?: 'lastName';

        return array(
            'email'     => strtolower(trim($email)),
            'username'  => $username,
            'firstname' => $this->_extractAttr($samlAttrs, $fnAttr),
            'lastname'  => $this->_extractAttr($samlAttrs, $lnAttr),
        );
    }

    /** Extract the first value of a SAML attribute (case-insensitive key match) */
    private function _extractAttr($attrs, $key) {
        if (!$key) return null;
        // Exact match
        if (isset($attrs[$key]) && !empty($attrs[$key])) {
            return is_array($attrs[$key]) ? $attrs[$key][0] : $attrs[$key];
        }
        // Case-insensitive fallback
        foreach ($attrs as $k => $v) {
            if (strcasecmp($k, $key) === 0) {
                return is_array($v) ? $v[0] : $v;
            }
        }
        return null;
    }

    /**
     * Process a Single Logout Request/Response.
     */
    function processSlo() {
        $settings = _saml_build_settings($this->config, _saml_base_url());
        $auth = new OneLogin\Saml2\Auth($settings);
        $auth->processSLO();
        $errors = $auth->getErrors();
        if (!empty($errors)) {
            error_log('[auth-saml] SLO errors: ' . implode(', ', $errors));
        }
    }
}


// ─────────────────────────────────────────────────────────────────────────────
// Plugin bootstrap class
// ─────────────────────────────────────────────────────────────────────────────
class SamlAuthPlugin extends Plugin {

    var $config_class = 'SamlConfig';

    // Store config at bootstrap time so the ACS handler can access it
    private static $_instance_config = null;

    function bootstrap() {
        $config = $this->getConfig();
        // Store for later use by the ACS signal handler
        self::$_instance_config = $config;
        $target = $config->get('auth-target') ?: 'staff';

        // Register the ACS endpoint via Signal hook
        Signal::connect('api', array($this, 'handleApiRequest'));

        // Register authentication backends
        if (in_array($target, array('staff', 'all'))) {
            StaffAuthenticationBackend::register(
                new StaffSamlAuthBackend($config)
            );
        }

        if (in_array($target, array('client', 'all'))) {
            UserAuthenticationBackend::register(
                new ClientSamlAuthBackend($config)
            );
        }
    }

    /**
     * Hook into osTicket's API signal to handle /api/auth/saml requests.
     *
     * This is the Assertion Consumer Service (ACS) endpoint.
     * The IdP POSTs the SAMLResponse here after authenticating the user.
     */
    function handleApiRequest($dispatcher) {
        // Match our ACS path
        $path = $_SERVER['PATH_INFO'] ?? parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
        $path = preg_replace('#^.*/api#', '', $path);

        if (!preg_match('#^/auth/saml#', $path)) {
            return; // not our request
        }

        $config  = $this->_getInstanceConfig();
        if (!$config) {
            $this->_showError('SAML plugin has no active instance configured.');
            exit;
        }
        $handler = new SamlAcsHandler($config);
        $target  = $config->get('auth-target') ?: 'staff';

        // Handle Single Logout
        if (isset($_GET['action']) && $_GET['action'] === 'slo') {
            $handler->processSlo();
            $this->_redirectAfterLogout();
            exit;
        }

        // Handle ACS POST (SAMLResponse)
        if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['SAMLResponse'])) {
            try {
                $attrs      = $handler->processResponse();
                $email      = $attrs['email'];
                // Read RelayState first, fall back to session
                $relayState = $_POST['RelayState'] ?? '';
                $returnTo = (strpos($relayState, 'scp') !== false) ? 'scp' : ($_SESSION['saml_return_to'] ?? 'client');
                unset($_SESSION['saml_return_to']);
                error_log('[auth-saml] ACS returnTo=' . $returnTo . ' relayState=' . $relayState);

                // Route based on auth target setting
                if (in_array($target, array('staff', 'all'))) {
                    $this->_loginStaff($email, $attrs);
                } else {
                    $this->_loginClient($email, $attrs);
                }
            } catch (Exception $e) {
                error_log('[auth-saml] ACS error: ' . $e->getMessage());
                $this->_showError('Authentication failed: ' . htmlspecialchars($e->getMessage()));
            }
            exit;
        }

        // Metadata endpoint — useful for IdP registration
        if (isset($_GET['action']) && $_GET['action'] === 'metadata') {
            $this->_outputMetadata($config);
            exit;
        }

        http_response_code(400);
        exit('Invalid SAML request');
    }

    // ── Login helpers ─────────────────────────────────────────────────────────

    /**
     * Load config from the first active plugin instance.
     * osTicket stores instance configs separately from the plugin-level config,
     * so $this->getConfig() returns empty values unless an instance is loaded.
     */
    private function _getInstanceConfig() {
        // Use config stored at bootstrap time (has correct instance ID context)
        if (self::$_instance_config !== null) {
            return self::$_instance_config;
        }
        // Fallback to current object's config
        return $this->getConfig();
    }

    private function _loginStaff($email, $attrs) {
        $config  = $this->_getInstanceConfig();
        $backend = new StaffSamlAuthBackend($config);

        error_log('[auth-saml] _loginStaff: looking up email=' . $email);

        $staff = $backend->lookup($email, $attrs);

        if (!$staff) {
            // Also try lookup by username in case NameID is username not email
            error_log('[auth-saml] _loginStaff: email lookup failed, trying username');
            $staff = Staff::lookup(array('username' => $email));
        }

        if (!$staff) {
            error_log('[auth-saml] _loginStaff: no staff found for: ' . $email);
            $this->_showError(
                'No staff account found for ' . htmlspecialchars($email) . '. '
                . 'Please ask an administrator to create your agent account.'
            );
            return;
        }

        error_log('[auth-saml] _loginStaff: found staff id=' . $staff->getId() . ' name=' . $staff->getName());

        error_log('[auth-saml] _loginStaff: establishing session for staff id=' . $staff->getId());

        // Manually set the session exactly as osTicket's login() does
        // We bypass isBackendAllowed() since SAML already authenticated the user
        $bk = new StaffSamlAuthBackend(self::$_instance_config);
        $authkey = $bk->getBkId() . ':' . $staff->getUsername();

        $authsession = &$_SESSION['_auth']['staff'];
        $authsession = array();
        $authsession['id']  = $staff->getId();
        $authsession['key'] = $authkey;
        $authsession['2fa'] = null;

        $_SESSION['TIME_BOMB'] = time() + 10;

        if (method_exists($staff, 'setSessionToken'))
            $staff->setSessionToken();
        if (method_exists($staff, 'setAuthKey'))
            $staff->setAuthKey($authkey);
        if (method_exists($staff, 'onLogin'))
            $staff->onLogin($bk);

        error_log('[auth-saml] _loginStaff: session set _auth.staff.id=' . $authsession['id'] . ' key=' . $authkey);

        $base = _saml_base_url();
        error_log('[auth-saml] _loginStaff: redirecting to ' . $base . 'scp/');
        header('Location: ' . $base . 'scp/');
        exit;
    }

    private function _loginClient($email, $attrs) {
        $config  = $this->getConfig();
        $backend = new ClientSamlAuthBackend($config);
        $user    = $backend->lookup($email, $attrs);

        if (!$user) {
            $this->_showError(
                'No user account found for ' . htmlspecialchars($email) . '.'
            );
            return;
        }

        // Establish client session
        $enduser = new EndUser($user);
        $enduser->setBackend(ClientSamlAuthBackend::$id . '|' . $email);
        $enduser->refresh();

        $base = _saml_base_url();
        header('Location: ' . $base);
        exit;
    }

    // ── Utility ───────────────────────────────────────────────────────────────

    private function _outputMetadata(SamlConfig $config) {
        try {
            $settings = new OneLogin\Saml2\Settings(
                _saml_build_settings($config, _saml_base_url()),
                true
            );
            $metadata = $settings->getSPMetadata();
            header('Content-Type: text/xml');
            echo $metadata;
        } catch (Exception $e) {
            http_response_code(500);
            echo 'Error generating metadata: ' . htmlspecialchars($e->getMessage());
        }
    }

    private function _showError($message) {
        http_response_code(403);
        echo '<!DOCTYPE html><html><head><title>SSO Error</title></head><body>'
            . '<h2>Single Sign-On Error</h2><p>' . $message . '</p>'
            . '<p><a href="' . htmlspecialchars(_saml_base_url()) . '">Return to helpdesk</a></p>'
            . '</body></html>';
    }

    private function _redirectAfterLogout() {
        header('Location: ' . _saml_base_url());
    }
}
