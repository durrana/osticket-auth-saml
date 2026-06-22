<?php
/**
 * osTicket SAML 2.0 Authentication Plugin
 *
 * Supports staff (agent) and client (user) SSO via any SAML 2.0 IdP
 * (Microsoft Entra ID / Azure AD, Okta, ADFS, Google Workspace, etc.)
 *
 * Depends on the onelogin/php-saml library placed in lib/
 *
 * Installation:
 *   1. Copy this folder to <osticket>/include/plugins/auth-saml/
 *   2. Run: composer require onelogin/php-saml  (inside the auth-saml folder)
 *      OR manually place the php-saml library in lib/
 *   3. In osTicket Admin Panel → Plugins → Add New Plugin → SAML Authentication
 *   4. Configure IdP metadata URL or XML, then enable for Staff and/or Clients
 */

return array(
    'id'          => 'auth:saml',          // notrans
    'version'     => '1.0.0',
    'name'        => /* trans */ 'SAML 2.0 Authentication',
    'author'      => 'Net-Ctrl',
    'description' => /* trans */ 'Provides SAML 2.0 Single Sign-On (SSO) for staff and clients.
        Compatible with Microsoft Entra ID (Azure AD), Okta, ADFS, Google Workspace, and any
        standards-compliant SAML 2.0 Identity Provider.',
    'url'         => '',
    'plugin'      => 'authentication.php:SamlAuthPlugin',
);
