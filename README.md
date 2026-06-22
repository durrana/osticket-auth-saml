# osTicket SAML 2.0 Authentication Plugin

Provides SAML 2.0 Single Sign-On for **osTicket 1.15+**, compatible with any standards-compliant IdP including:

- **SafeNet Trusted Access (STA)** — Thales/Gemalto MFA platform ✓
- Microsoft Entra ID (Azure AD)
- Okta
- ADFS
- Google Workspace
- Keycloak / Shibboleth / SimpleSAMLphp

Supports SSO for **staff (agents)**, **clients (users)**, or both.

---

## Requirements

| Component | Version |
|-----------|---------|
| osTicket  | 1.15 or later |
| PHP       | 7.4 or later (8.x recommended) |
| Composer  | For dependency installation |
| php-saml  | onelogin/php-saml ^4.1 (installed via Composer) |

---

## Installation

### 1. Copy plugin to osTicket

```bash
cp -r auth-saml/ /path/to/osticket/include/plugins/
```

### 2. Install the SAML library

```bash
cd /path/to/osticket/include/plugins/auth-saml/
composer install --no-dev --optimize-autoloader
```

> **No Composer?** Manually download [onelogin/php-saml](https://github.com/onelogin/php-saml)
> and place the contents in `lib/`. The plugin checks `vendor/autoload.php` first,
> then `lib/onelogin/php-saml/_toolkit_loader.php`.

### 3. Enable in osTicket Admin Panel

1. Go to **Admin Panel → Plugins → Add New Plugin**
2. Select **SAML 2.0 Authentication** and click **Install**
3. Click the plugin name to **add an instance**
4. Fill in the configuration (see below) and set **Status → Enabled**

---

## Configuration

### SP values to register in your IdP

| Value | Example |
|-------|---------|
| **SP Entity ID** | `https://helpdesk.example.com` |
| **ACS URL** | `https://helpdesk.example.com/api/auth/saml` |
| **SLO URL** | `https://helpdesk.example.com/api/auth/saml?action=slo` |
| **SP Metadata XML** | `https://helpdesk.example.com/api/auth/saml?action=metadata` |

---

## SafeNet Trusted Access (STA) — Step-by-Step

STA (Thales) is the primary use case for this plugin. It acts as the IdP and handles MFA (TOTP, push, hardware tokens) transparently — osTicket just sees a completed SAML assertion after the user passes authentication.

### Step 1 — Add osTicket as an application in STA

1. Log into the **STA Access Management Console**
2. Go to **Applications** → **Add Application**
3. Search for a template — if there's no osTicket template, select **Generic Template**
4. Give it a display name, e.g. `osTicket Helpdesk`

### Step 2 — Configure the SP in STA (Step 01: SP Setup)

STA will show you a "Step 01" screen where you enter the SP details. Use these values:

| STA Field | Value |
|-----------|-------|
| **Assertion Consumer Service (ACS) URL** | `https://helpdesk.example.com/api/auth/saml` |
| **SP Entity ID / Audience** | `https://helpdesk.example.com` |
| **Name ID Format** | `Email Address` (recommended) or `Unspecified` |
| **Name ID** | Map to **Email Address** (or UPN if preferred) |
| **Logout URL** | `https://helpdesk.example.com/api/auth/saml?action=slo` |
| **Federation Mode** | SP Initiated (or SP & IdP Initiated) |

### Step 3 — Add Return Attributes in STA

STA uses **short, custom attribute names** — not long URN-style names. Add these under **Return Attributes**:

| Return Attribute Name | User Attribute (STA) |
|-----------------------|----------------------|
| `email` | Email Address |
| `firstName` | First Name |
| `lastName` | Last Name |

> You choose the Return Attribute names yourself in STA — use the short names above and match them exactly in the plugin config below.

### Step 4 — Download STA IdP Metadata

1. In STA, on the **Step 02: STA Setup** screen, click **Download Metadata File**
2. This gives you an XML file — you can either:
   - Copy the **Metadata URL** shown in STA and paste it into the plugin's **IdP Metadata URL** field (easiest), OR
   - Open the XML file and manually copy the Entity ID, SSO URL, and X.509 certificate into the plugin config fields

### Step 5 — Configure the osTicket plugin

In **Admin Panel → Plugins → SAML 2.0 Authentication → [your instance]**:

| Plugin Field | Value |
|-------------|-------|
| **Authentication Target** | Staff only / Clients only / Both |
| **Auto-provision** | Recommended: enabled for clients, disabled for staff |
| **Login Button Label** | `Sign in with SafeNet` |
| **IdP Metadata URL** | Paste from STA (preferred), OR leave blank and fill fields below |
| **IdP Entity ID** | From STA metadata XML, e.g. `https://idp.safenetid.com/...` |
| **IdP SSO URL** | From STA metadata XML |
| **IdP X.509 Certificate** | From STA metadata XML (base64 content only, no headers) |
| **SP Entity ID** | `https://helpdesk.example.com` |
| **Email Attribute** | `email` |
| **First Name Attribute** | `firstName` |
| **Last Name Attribute** | `lastName` |
| **Username / NameID Attribute** | Leave blank (uses NameID from STA, which is the email) |
| **Validate Assertion Signature** | ✓ Enabled |

### Step 6 — Assign users in STA

In STA, go to the osTicket application → **Assignments** tab → assign to **All Users** or specific groups.

### Step 7 — Test

1. Browse to your osTicket login page — you should see a **"Sign in with SafeNet"** button
2. Clicking it redirects to the STA login portal
3. After passing username + MFA, you're redirected back to osTicket and logged in

---

## STA Troubleshooting

| Symptom | Likely cause | Fix |
|---------|-------------|-----|
| Assertion signature validation fails | STA cert mismatch or metadata stale | Re-download STA metadata; paste fresh cert |
| `No staff account found for user@example.com` | Agent not in osTicket | Pre-create agent in osTicket with same email, or enable auto-provision |
| Redirect loop / blank page after STA login | ACS URL mismatch | Confirm ACS URL in STA matches exactly what's in the plugin SP settings |
| NameID arrives as username not email | STA NameID mapping | In STA app config, set Name ID to map to **Email Address** |
| Attributes empty (firstName/lastName missing) | Return attributes not configured in STA | Add Return Attributes in STA Step 02 as shown in Step 3 above |
| Clock skew error | Server time drift | Sync osTicket server with NTP; SAML assertions have a narrow validity window |
| STA shows authentication succeeded but osTicket errors | Case sensitivity | In STA Advanced Settings, ensure **Case Formatting** matches case of emails in osTicket |

### Debug mode

Enable **Debug Mode** in plugin config — SAML NameID and all received attributes will be written to the PHP error log, so you can see exactly what STA is sending and compare against the attribute names you've configured.

---

## Other IdP Setup Guides

### Microsoft Entra ID (Azure AD)

1. **Entra ID → Enterprise Applications → New Application → Create your own**
2. Set:
   - **Identifier (Entity ID):** `https://helpdesk.example.com`
   - **Reply URL (ACS):** `https://helpdesk.example.com/api/auth/saml`
3. Attributes to add under **Attributes & Claims**:
   - `emailaddress` → `user.mail`
   - `givenname` → `user.givenname`
   - `surname` → `user.surname`
4. Copy the **Federation Metadata XML URL** and paste into **IdP Metadata URL** in plugin config

Plugin attribute config (Azure):

| Plugin Field | Value |
|-------------|-------|
| Email | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/emailaddress` |
| First Name | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/givenname` |
| Last Name | `http://schemas.xmlsoap.org/ws/2005/05/identity/claims/surname` |

---

### Okta

1. **Okta Admin → Applications → Create App Integration → SAML 2.0**
2. Set SSO URL and Audience URI, add attribute statements for `email`, `firstName`, `lastName`
3. Copy the **Identity Provider metadata URL** from the Sign On tab

Plugin attribute config (Okta):

| Plugin Field | Value |
|-------------|-------|
| Email | `email` |
| First Name | `firstName` |
| Last Name | `lastName` |

---

## File Structure

```
auth-saml/
├── plugin.php          # Plugin manifest
├── config.php          # Admin UI config fields
├── authentication.php  # Plugin bootstrap + auth backends + ACS handler
├── composer.json       # Dependency declaration
├── README.md
└── vendor/             # Created by: composer install
```

---

## Security Notes

- Always use HTTPS for both osTicket and your IdP
- Keep **Validate Assertion Signature** enabled — STA signs its assertions by default
- Auto-provisioning agents is intentionally disabled in code by default (uncomment `_createStaff()` in `authentication.php` to enable)
- If STA is configured with **Verify request signature**, you'll need to generate an SP cert/key pair, upload the cert to STA, and paste the cert/key into the SP Certificate fields in the plugin

---

## License

MIT
