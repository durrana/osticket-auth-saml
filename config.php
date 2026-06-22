<?php
/**
 * config.php — SAML plugin configuration form
 *
 * Defines all settings shown in the osTicket Admin Panel for this plugin.
 */

require_once INCLUDE_DIR . 'class.plugin.php';
require_once INCLUDE_DIR . 'class.forms.php';

class SamlConfig extends PluginConfig {

    function translate() {
        if (!method_exists('Plugin', 'translate')) {
            return array(
                function ($x) { return $x; },
                function ($x, $y, $n) { return $n != 1 ? $y : $x; },
            );
        }
        return Plugin::translate('auth-saml');
    }

    function getOptions() {
        list($__, $_N) = self::translate();

        return array(

            // ── General ────────────────────────────────────────────────────
            'saml-section' => new SectionBreakField(array(
                'label' => $__('SAML 2.0 Identity Provider Settings'),
                'hint'  => $__('Configure your Identity Provider (IdP) details below.
                    Obtain these values from your IdP admin console (Azure, Okta, ADFS, etc.).'),
            )),

            'auth-target' => new ChoiceField(array(
                'label'   => $__('Authentication Target'),
                'hint'    => $__('Who should be allowed to authenticate via SAML?'),
                'choices' => array(
                    'staff'  => $__('Staff / Agents only'),
                    'client' => $__('Clients / Users only'),
                    'all'    => $__('Both Staff and Clients'),
                ),
                'default'      => 'staff',
                'configuration' => array('multiselect' => false),
            )),

            'auto-provision' => new BooleanField(array(
                'label'         => $__('Auto-provision new accounts'),
                'hint'          => $__('Automatically create an account if the authenticated user
                    does not yet exist in osTicket. If disabled, users must be pre-created.'),
                'default'       => true,
                'configuration' => array(),
            )),

            'login-label' => new TextboxField(array(
                'label'         => $__('Login Button Label'),
                'hint'          => $__('Text displayed on the SSO login button (e.g. "Sign in with Microsoft").'),
                'default'       => 'Sign in with SafeNet',
                'configuration' => array('size' => 40, 'length' => 80),
            )),

            // ── IdP Metadata ───────────────────────────────────────────────
            'idp-section' => new SectionBreakField(array(
                'label' => $__('Identity Provider (IdP) Details'),
            )),

            'idp-metadata-url' => new TextboxField(array(
                'label'         => $__('IdP Metadata URL'),
                'hint'          => $__('Preferred: URL to your IdP federation metadata XML.
                    If provided, the fields below will be ignored and metadata fetched dynamically.
                    Example (Azure): https://login.microsoftonline.com/{tenant-id}/federationmetadata/2007-06/federationmetadata.xml'),
                'configuration' => array('size' => 90, 'length' => 512),
                'required'      => false,
            )),

            'idp-entity-id' => new TextboxField(array(
                'label'         => $__('IdP Entity ID (Issuer)'),
                'hint'          => $__('The unique identifier of your IdP. Leave blank if using Metadata URL above.'),
                'configuration' => array('size' => 90, 'length' => 512),
            )),

            'idp-sso-url' => new TextboxField(array(
                'label'         => $__('IdP SSO URL (Redirect Binding)'),
                'hint'          => $__('The SAML SSO endpoint URL from your IdP. Leave blank if using Metadata URL.'),
                'configuration' => array('size' => 90, 'length' => 512),
            )),

            'idp-slo-url' => new TextboxField(array(
                'label'         => $__('IdP SLO URL (Single Logout)'),
                'hint'          => $__('Optional. Single Logout Service URL from your IdP.'),
                'configuration' => array('size' => 90, 'length' => 512),
                'required'      => false,
            )),

            'idp-cert' => new TextareaField(array(
                'label'         => $__('IdP X.509 Certificate'),
                'hint'          => $__('Paste the base64-encoded X.509 certificate from your IdP
                    (without -----BEGIN CERTIFICATE----- header/footer). Leave blank if using Metadata URL.'),
                'configuration' => array('rows' => 8, 'cols' => 70),
                'required'      => false,
            )),

            // ── SP / osTicket settings ─────────────────────────────────────
            'sp-section' => new SectionBreakField(array(
                'label' => $__('Service Provider (osTicket) Settings'),
                'hint'  => $__('Register these values in your IdP when creating the SAML application.'),
            )),

            'sp-entity-id' => new TextboxField(array(
                'label'         => $__('SP Entity ID (Issuer)'),
                'hint'          => $__('Unique identifier for osTicket as a Service Provider.
                    Typically your osTicket base URL. Example: https://helpdesk.example.com'),
                'configuration' => array('size' => 90, 'length' => 512),
                'required'      => false,
            )),

            // ── Attribute mapping ──────────────────────────────────────────
            'attr-section' => new SectionBreakField(array(
                'label' => $__('SAML Attribute Mapping'),
                'hint'  => $__('Map SAML assertion attributes to osTicket user fields.
                    Use the attribute name exactly as sent by your IdP.'),
            )),

            'attr-email' => new TextboxField(array(
                'label'         => $__('Email Attribute'),
                'hint'          => $__('SAML attribute containing the user\'s email address.
                    SafeNet STA: use "email" (matching what you set in STA Return Attributes).
                    Azure AD: use the full URN "http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress".
                    Leave blank to fall back to the SAML NameID value.'),
                'default'       => 'email',
                'configuration' => array('size' => 90, 'length' => 256),
            )),

            'attr-username' => new TextboxField(array(
                'label'         => $__('Username / NameID Attribute'),
                'hint'          => $__('Leave blank to use the SAML NameID as the username (recommended for SafeNet STA).
                    SafeNet STA maps the NameID to the email or user ID you chose in the STA app config.'),
                'configuration' => array('size' => 90, 'length' => 256),
                'required'      => false,
            )),

            'attr-firstname' => new TextboxField(array(
                'label'         => $__('First Name Attribute'),
                'hint'          => $__('SafeNet STA: "firstName" (matching your STA Return Attribute name).
                    Azure AD: "http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname".'),
                'default'       => 'firstName',
                'configuration' => array('size' => 90, 'length' => 256),
                'required'      => false,
            )),

            'attr-lastname' => new TextboxField(array(
                'label'         => $__('Last Name Attribute'),
                'hint'          => $__('SafeNet STA: "lastName" (matching your STA Return Attribute name).
                    Azure AD: "http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname".'),
                'default'       => 'lastName',
                'configuration' => array('size' => 90, 'length' => 256),
                'required'      => false,
            )),

            // ── Security ───────────────────────────────────────────────────
            'sec-section' => new SectionBreakField(array(
                'label' => $__('Security Settings'),
            )),

            'validate-sign' => new BooleanField(array(
                'label'   => $__('Validate Assertion Signature'),
                'hint'    => $__('Strongly recommended. Validates that SAML assertions are signed by the IdP.
                    Disable only for debugging.'),
                'default' => true,
            )),

            'sp-cert' => new TextareaField(array(
                'label'         => $__('SP Certificate (optional)'),
                'hint'          => $__('Optional. Base64 X.509 certificate for this SP (for signed requests / encryption).'),
                'configuration' => array('rows' => 5, 'cols' => 70),
                'required'      => false,
            )),

            'sp-key' => new TextareaField(array(
                'label'         => $__('SP Private Key (optional)'),
                'hint'          => $__('Optional. Private key matching the SP certificate above.'),
                'configuration' => array('rows' => 5, 'cols' => 70),
                'required'      => false,
            )),

            // ── Debug ──────────────────────────────────────────────────────
            'debug-section' => new SectionBreakField(array(
                'label' => $__('Debug'),
            )),

            'debug-mode' => new BooleanField(array(
                'label'   => $__('Enable Debug Logging'),
                'hint'    => $__('Logs SAML request/response details to the osTicket system log.
                    Disable in production.'),
                'default' => false,
            )),
        );
    }
}
