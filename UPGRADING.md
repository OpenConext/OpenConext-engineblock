# UPGRADE NOTES

## Unreleased

EngineBlock now uses saml2 v7 for its SAML messages. Session state written by earlier releases cannot be used: users
whose login moves to the new release must restart it.

- Upgrade from 7.3.1, and roll back to 7.3.1 if needed. Earlier releases lack the security fix for
  GHSA-753q-m5jf-v3m2, so rolling back past 7.3.1 reintroduces it.
- Add `session_cookie_name` to `parameters.yaml`, suggested value: `engineblock_session_v7`. Earlier releases used the
  fixed cookie name `main`.
- The upgrade, a rollback and every roll forward require separate or purged session storage. The upgrade and every
  roll forward use a fresh cookie name when switching all traffic at once. Deployments with isolated stores and
  load-balancer draining can retain `main`. A rollback to 7.3.1 uses `main`. PHP deserializes session data before
  EngineBlock can check it, so a new cookie name alone does not keep releases apart. See
  [docs/session_cutover.md](docs/session_cutover.md).
- **Attribute manipulations in Manage:** manipulations are evaluated on every login for that SP or IdP, so an error
  fails all logins through that entity. Migrate affected manipulations **before** deploying so they work on both 7.3.1
  and this release (required for blue/green deployments and rollbacks). The following constructions break:
  1. Any `\SAML2\…` class or constant (`saml2` 4.x is removed), e.g. `new \SAML2\XML\saml\NameID()` or
     `\SAML2\Constants::NAMEID_*`.
  2. These methods no longer exist on `$responseObj` and `$requestObj`: `toUnsignedXML`, `toSignedXML`,
     `addExtension`, `validate`, `addValidator`, `getCertificates`/`setCertificates`,
     `getSignatureKey`/`setSignatureKey` and `isMessageConstructedWithSignature`. On `$requestObj`, these no longer
     exist either: `getAudiences`/`setAudiences`, `setProviderName`, `setAssertionConsumerServiceIndex`,
     `setAttributeConsumingServiceIndex`, `getSubjectConfirmation`/`setSubjectConfirmation` and
     `encryptNameId`/`decryptNameId`.
  3. Objects returned by wrapper getters (`$responseObj->getAssertion()`, `getIssuer()`, `getNameId()`) are now
     read-only `saml2` v7 objects with a different API: `Assertion` has no setters and no `getAttributes()` /
     `getNotOnOrAfter()`, `getIssuer()->getValue()` / `getNameId()->getValue()` changed to `getContent()->getValue()`,
     and `getFormat()` returns a value object instead of a string.
  4. **Silent change:** `$requestObj->getDestination()` now returns the full URL
     (`https://…/authentication/idp/single-sign-on`) instead of only the path.

  Dual-compatible replacements (work on both 7.3.1 and this release):
  - Override `CustomNameId` using an array with both `Value` and `Format`:
    `$response['__']['CustomNameId'] = ['Value' => '…', 'Format' => '…'];`
  - Read issuer and other message fields from the `$response` array instead of from returned `saml2` objects.
  - Use string literals (e.g. `'urn:oasis:names:tc:SAML:2.0:nameid-format:persistent'`) instead of `\SAML2\Constants`.
  - Use `parse_url($requestObj->getDestination(), PHP_URL_PATH)` where code expects only the path.
  - Where a manipulation must still use an object returned by a wrapper getter, check which API it has, e.g.
    `method_exists($nameId, 'getContent') ? $nameId->getContent()->getValue() : $nameId->getValue()`.
- **Signatures and RSA-SHA1:** EngineBlock verifies every signed AuthnRequest (including voluntary signatures) and
  rejects RSA-SHA1 everywhere: incoming AuthnRequests, incoming IdP Responses and Assertions, and outgoing signing for
  entities configured with `metadata:coin:signature_method` set to RSA-SHA1. Redirect verification and outgoing signing
  require RSA-SHA256, RSA-SHA384 or RSA-SHA512. Move affected partners and Manage settings to RSA-SHA2.
- Signed AuthnRequests require a `Destination`. If supplied, it must exactly match the configured base or routed SSO URL.
- Outgoing authentication requests accept one response from the intended IdP at the intended ACS. They expire after
  1800 seconds (30 minutes) by default; expiry rejections are logged separately (`Pending authentication request expired
  before IdP response arrived`). Set `saml_request_lifetime_seconds` to a positive value to change the limit.
- Every `RequesterID` in an AuthnRequest must be an absolute URI. A malformed value now rejects the request.
  An unknown but well-formed `RequesterID` is still ignored for WAYF scoping.
- Metadata pushes require absolute URIs for MFA methods, `defaultRAC` and Stepup LoAs. The
  `transparent_authn_context` setting still forwards the SP's context.
- A successful response to an AuthnRequest must include a bearer confirmation with `Recipient` set to the
  expected ACS and `InResponseTo` matching the request ID. IdPs that omit either value must update their response.
  Reloading a consent page that resubmits the IdP response requires restarting the login.
- `encryption_keys` entries are validated when the container is built: every key needs `publicFile`, local keys need
  `privateFile`, and unknown fields are rejected. Configure the SAML bundle through `encryption_keys` and
  `private_key_agent` only; `surfnet_saml.hosted` and `surfnet_saml.private_key_agent` must not be set.
- Optional: EngineBlock signing keys and the `default` decryption key can be held by a Private Key Agent instead of a
  local `privateFile`. See [docs/private_key_agent.md](docs/private_key_agent.md).

### Pre-upgrade inventory

Before upgrading, you can identify affected entities in your current deployment:

- **SPs signing AuthnRequests (and their signature algorithm):** search EngineBlock logs for
  `Received signed AuthnRequest from Issuer "…" with signature method algorithm "…"`.
- **IdPs signing Responses or Assertions with RSA-SHA1:** search EngineBlock logs for entries containing both
  `Received Assertion from Issuer` and `xmldsig#rsa-sha1`. The entry lists the algorithm for each signature.
- **Entities configured with RSA-SHA1 outgoing signing:**
  ```sql
  SELECT type, entity_id
  FROM sso_provider_roles_eb5
  WHERE coins LIKE '%xmldsig#rsa-sha1%';
  ```
- **Entities with attribute manipulations to review for breaking constructions:**
  ```sql
  SELECT type, entity_id, manipulation
  FROM sso_provider_roles_eb5
  WHERE manipulation IS NOT NULL AND TRIM(manipulation) != '';
  ```

## 7.3.0

### Configuration changes

#### WAYF "Remember My Choice" (Per-SP mode)

EngineBlock 7.3.0 introduces a per-SP "remember my choice" mode for the WAYF (`feature_enable_wayf_remember_choice_per_idp`), which can be used instead of the global mode (`wayf.remember_choice`). See `docs/wayf_remember_choice.md` for comprehensive documentation.

* **Mutual Exclusivity:** `wayf.remember_choice` and `feature_enable_wayf_remember_choice_per_idp` are mutually exclusive. EngineBlock refuses to build its container (during `cache:clear` or `cache:warmup`) if both are set to `true`. When enabling per-SP mode, ensure `wayf.remember_choice` is set to `false`.
* **New Parameters:** Add or update the following parameters in `parameters.yaml` (or `parameters.yml`):
    * `feature_enable_wayf_remember_choice_per_idp`: Set to `true` to enable per-SP remember choice mode, or `false` to keep it disabled (default: `false`).
    * `wayf.remember_choice_per_idp_lifetime`: Lifetime of a remembered choice in seconds (default: `7776000`, 90 days).
    * `wayf.remember_choice_per_idp_max`: Maximum number of remembered SP choices stored per cookie before oldest-expiring entries are pruned. Choices are stored in a browser cookie; do not set this value too high, because the cookie size is limited (default: `16`).
    * `wayf.reset_choice_per_idp_redirect`: Default redirect URL after a user visits `/reset-remember-wayf` to clear their remembered choices. Shoudl point to Profile (`https://profile.openconext.org/`) unless you have a different application replacing it. **Must not be empty**.
    * `wayf.reset_choice_allowed_redirect_hosts`: List of allowed hostnames for the optional `redirect` query parameter on `/reset-remember-wayf` (e.g. `[ profile.example.org ]`). If a requested redirect host is not in this list, EngineBlock falls back to `wayf.reset_choice_per_idp_redirect`.
* **SP Metadata Opt-in:** Individual SPs must be opted in through Manage metadata by setting `coin:wayf_remember_choice: true`. This metadata field is present by default in Manage >=9.9, but you can also manually add it to earlier versions.

Example configuration snippet in `parameters.yaml`:

```yaml
parameters:
    wayf.remember_choice: false
    feature_enable_wayf_remember_choice_per_idp: true
    wayf.remember_choice_per_idp_lifetime: 7776000
    wayf.remember_choice_per_idp_max: 16
    wayf.reset_choice_per_idp_redirect: "https://profile.openconext.org/"
    wayf.reset_choice_allowed_redirect_hosts:
        - "profile.openconext.org"
```

#### Removed Parameters

* Remove `addgueststatus_guestqualifier` from `parameters.yaml`: The `guest_qualifier` / `AddGuestStatus` feature has been removed as it was unused (#1294).

## 7.2.0

Engineblock is now upgraded to Symfony 7.4 and requires PHP 8.5. Older PHP versions might work, but have not been tested.

This release brings a number of features and changes.

- Monolog has been updated from version 2 to 3; review your monolog configuration if you have customised it outside of
  the defaults.
- Add `metadata_expiration_time` to `parameters.yaml`, suggested value: `86400`. This is the old behaviour in which
  metadata is cached for 24 hours.
- Add `feature_hide_bookmarkable_url` to `parameters.yaml`, suggested value: `false`.
- Add `feature_api_users_nameid_lookup`, `api.users.nameidlookup.username`, `api.users.nameidlookup.password` to
  `parameters.yaml`
- Remove `encrypted_assertions_require_outer_signature` from `parameters.yaml`.

- Reading of environment variables from `.env` and `.env.<env_name>` files has been restored. Please check that

### Database changes

A number of database updates are required. All should be backwards-compatible, but the updates themselves could take a
long time while blocking the database. Do not run the migrations on a production database before reading the notes
below!

All previous migrations have been rolled into a new "initial migration". If you are upgrading from version 7.0 or 7.1,
please run the following query manually to set the new starting point for migrations:

```sql
INSERT INTO migration_versions
values ("OpenConext\\EngineBlock\\Doctrine\\Migrations\\Version20260210000000", NOW(), 42);
```

- The `consent.deleted_at` should be not nullable and have a default value of `0000-00-00 00:00:00`. No explicit
  migratie is provided. Run the following to check if the column is nullable:
  ```sql
  SELECT column_name, is_nullable FROM information_schema.columns WHERE table_name = 'consent' AND column_name = 'deleted_at';
  ```
  If the column is nullable, you need to run the following migration:
  ```sql
  ALTER TABLE consent MODIFY COLUMN deleted_at datetime NOT NULL DEFAULT '0000-00-00 00:00:00';
  ```
  Note this will block database updates and writes during the migration (which can take several hours). Depending on
  your database product and version, an online method might be available.

- Removed unused index `consent.deleted_at`. Delete this from your production database if it's there:
  ```sql
  DROP INDEX IF EXISTS deleted_at ON consent;
  ```
  This is included in Doctrine migration `Version20260224000000`

- Added a new column `attributes_stable` to the `consent` table to support the updated consent handling. Run the
  following SQL:
  ```sql
  ALTER TABLE consent ADD attribute_stable VARCHAR(80) DEFAULT NULL;
  ```
  This is included in Doctrine migration `Version20260315000001`

- The column `saml_persistent_id.persistent_id` should not be NULLable. Check if you have any NULL values:
  ```sql
  SELECT COUNT(*) FROM saml_persistent_id WHERE persistent_id IS NULL;
  ```
  If you have NULL values, you need to fix them before running the migration:
  ```sql
  ALTER TABLE `saml_persistent_id` MODIFY COLUMN `persistent_id` CHAR(40) NOT NULL COMMENT 'SHA1 of COIN: + user_uuid + service_provider_uuid';
  ```
  This is included in Doctrine migration `Version20260331000000`

- The non-unique index `idx_user_uuid` on the `user` table has been replaced by a unique index `uq_user_uuid`, and the
  `uuid` column is now enforced as `NOT NULL`. Before running the migration, ensure no rows have a `NULL` uuid (there
  should be none in a healthy database). Check for NULL values with:
  ```sql
  SELECT COUNT(*) FROM user WHERE uuid IS NULL;
  ```
  Then check if the uniqueness can be enforced:
  ```sql
  SELECT `uuid`, COUNT(*) c FROM `user` GROUP BY `uuid` HAVING c > 1;
  ```
  should return no results. Run the following on your production database (#1974):
  ```sql
  ALTER TABLE `user` CHANGE `uuid` `uuid` CHAR(36) NOT NULL;
  ALTER TABLE `user`
      ADD UNIQUE INDEX `uq_user_uuid` (`uuid`),
      DROP INDEX `idx_user_uuid`;
  ```
  Note that this could impact database availability (query can take a long time while blocking database access). This is
  included in Doctrine migration `Version20260602000000`

### Translation key changes

The following translation keys have been renamed. If you have overridden any of these in your theme translations
(`theme/{name}/translations/messages.*.php`), update the key names accordingly.

| Old key                                     | New key                                |
|---------------------------------------------|----------------------------------------|
| `error_no_message`                          | `error_unable_to_receive_message`      |
| `error_no_message_desc`                     | `error_unable_to_receive_message_desc` |
| `error_stepup_callout_unknown_title`        | `error_stepup_callout_unknown`         |
| `error_stepup_callout_user_cancelled_title` | `error_stepup_callout_user_cancelled`  |

#### `error_invalid_acs_location`

The `error_invalid_acs_location` translation key has changed meaning. Previously it held the **error description** text.
It now holds the **page title**.

If you have overridden this key in your theme translations (`theme/{name}/translations/messages.*.php`), rename it to
`error_invalid_acs_location_desc` and add a new `error_invalid_acs_location` entry for the page title.

**Before:**

```php
'error_invalid_acs_location' => 'Your custom description text.',
```

**After:**

```php
'error_invalid_acs_location'      => 'Error - Invalid ACS location',
'error_invalid_acs_location_desc' => 'Your custom description text.',
```

See https://github.com/OpenConext/OpenConext-engineblock/issues/1758

## 7.1.0

This version adds support for [SBS](https://github.com/SURFscz/SBS)-based authorization and attribute aggregation.

The following configuration option should be added to `parameters.yml`

- `feature_enable_sram_interrupt` (bool): feature flag to enable SBS support and callout. Set to `false` if you don't
  use SBS, in which case all other SBS-related configuration options are ignored (but still need to be present!).
- `sram.api_token` (string): SBS API token for authorization of SBS requests.
- `sram.base_url` (url): URL of the SBS engine. Set to `https://sbs.dev.openconext.org/` for the devconf environment.
- `sram.authz_location` (string): path to the authorization endpoint at SBS. Set to `authz_eb` for default SBS value.
- `sram.attributes_location` (string): path to the attributes endpoint at SBS. Set to `attributes_eb` for default SBS
  value.
- `sram.interrupt_location` (string): path to the interrupt endpoint at SBS.
- `sram.verify_peer`: (bool): wether or not to verify the TLS certificate of the SBS engine. Set to `true`.
- `sram.allowed_attributes` (list of strings): list of atttributes that SBS is allowed to replace in the SAML response.
  Recommended value for SBS:
  `['urn:mace:dir:attribute-def:eduPersonEntitlement', 'urn:mace:dir:attribute-def:eduPersonPrincipalName', 'urn:mace:dir:attribute-def:uid', 'urn:oid:1.3.6.1.4.1.24552.500.1.1.1.13']`

To use SBS integration, the minimum required version of SBS is v69.

## 7.0.0

Upgraded Symfony from **version 3.3** to **version 5.4 (LTS)**. This update brings modernized architecture, performance
improvements, enhanced developer experience and security fixes till February 2029. Additionally, this version requires
PHP 8.2.

### Directory Structure Overhaul - technical changes:

- The `app/` directory has been replaced with `config/` and `src/`
- All configuration files now reside under [config/](config), organized by environment
- Application configuration resides in [config/packages](config/packages)
- The console has moved from `app/console` to [bin/console](bin/console)
- Database migrations have moved to [migrations/](migrations)
- `AppKernel` has been replaced with [Kernel](src/Kernel.php)
- Logs has moved from `app/logs` to [var/log](var/log)
- cache has moved from `app/cache` to [var/cache](var/cache)
- The public access folder has changed from `web/` to [public/](public)
- The entry point has changed from `app.php` to [index.php](public/index.php)
- Some environment variables have changed.
- [index.php](public/index.php) has been updated to load based on environment variables and has some additional
  environment variables checks.
- All configurations injections from inside `src/` has been moved to `config/`

### ⚠️ Breaking Changes - Configurational adjustments required:

#### New public folder

Replace `web/` with `public/`. Ensure the folder `public/` is accessible and your php webservice is pointing to
`public/index.php`. In apache this would mean:

```shell
DocumentRoot /var/www/html/public
<Directory "/var/www/html/public">
    Require all granted
    Options -MultiViews
    RewriteEngine On
    RewriteBase /
    RewriteCond %{REQUEST_FILENAME} !-f
    RewriteRule ^(.*)$ index.php [QSA,L]
</Directory>
```

#### Configuration

1. **Any** configuration parameters should be mapped to a different folder location inside `config/`. Most likely the
   only change will be `app/config/parameters.yml` to `config/packages/[env]/parameters.yml`
2. Overwriting the `config/packages/parameters.yml` will still work however, using the correct environment package is
   encouraged.
3. The value 'secret' in the parameters.yml is no longer used. Instead you should set `APP_SECRET` as an environment
   variable:
   <br>
   Length: While Symfony doesn’t enforce a strict length, at least 32 bytes (64 hex characters) is recommended for
   strong security. Uniqueness: Each application instance should have its own unique secret. Reusing secrets across
   projects or environments is discouraged
4. Remove the following environment variables:
    - `ENGINEBLOCK_ENV`
    - `SYMFONY_ENV`
5. Add the following environment variables:
    - `APP_ENV` set for the correct env. See [README](README.md#configure-http-server)
    - `APP_SECRET`
    - `APP_DEBUG` set to true to enable debug mode.

Example `.env`

```shell
APP_ENV=prod
APP_DEBUG=false
APP_SECRET=04d8ec52d3fd4eb9a8f5d4c69d82cfaec39f764af74b223c44e1ba9574b4b3d6
```

**Swiftmailer > Symfony Mail**
In parameters.yml, the Swiftmailer smtp configuration has been replaced with a SMTP dsn for Symfony Mailer. Replace:

```dotenv
mailer_transport: 'smtp'
mailer_host: 'localhost'
mailer_port: '25'
mailer_user: ''
mailer_password: ''
```

with:
`mailer_dsn: 'smtp://user:password@localhost:25'`

### Devconf

Note:
<br>
See [apache2.conf](docker/ci/apache2.conf) and [docker-compose.yml](docker/docker-compose.yml) as an example.
<br>
See The changes
in [https://github.com/OpenConext/OpenConext-devconf/compare/c5b3fd51b2dbf9b1b153972bfa82595128cfc55b..00e1939dca0240e61f0cbee1e6d2ee766e48786f](https://github.com/OpenConext/OpenConext-devconf/compare/c5b3fd51b2dbf9b1b153972bfa82595128cfc55b..00e1939dca0240e61f0cbee1e6d2ee766e48786f)
as an example

## 6.15 -> 6.18

### Dependencies

Before upgrading to 6.18, first upgrade the following components:

- Manage to version 9.4.0
- PDP to version 7.2.0
- if using Stepup:
    - Stepup-Middleware to version 6.1.1
    - Stepup-RA to version 6.1.0
    - Stepup-Gateway to version 5.1.0
    - Stepup-AzureMFA to version 2.2.0

### Database migration

A new database column was added to the Engineblock database. After upgradign the code, you need to run the following
migration:

```
./app/console doctrine:migrations:migrate --env=prod --no-interaction

                    OpenConext EngineBlock Migrations


Migrating up to 20250206095609 from 20230824090020

  ++ migrating 20250206095609

     -> ALTER TABLE sso_provider_roles_eb5 ADD idp_discoveries LONGTEXT DEFAULT NULL COMMENT '(DC2Type:json)'

  ++ migrated (0.06s)

  ------------------------

  ++ finished in 0.06s
  ++ 1 migrations executed
  ++ 1 sql queries
```

### Manage Push

Make sure that after deploying a new Engine and updating the database, you **FIRST** need to push metadata from Manage
to the **NEW** Engineblock version. Until you do that, Engineblock will not work and you will not be able to log in.
Note in particular that until you repush the metadata from Manage to Engine,
_you_wil_not_be_able_to_login_to_Manage_itself_. Please take measures against locking yourself out, for example by
having a non-federated way to login to Manage, by triggering the push in another way, of by using blue/green deployments
(the old Engineblock will work work with the updated database, so it's safe to deploy to green, update the database,
login to manage using blue, let Manage push to green, than switch authentication to green).

### Changes

To use the new GSSP fallback feature of Setup, you need to add the following keys to parameters.yml:

```
feature_stepup_send_user_attributes: true
stepup.callout_user_attributes:
    - urn:mace:dir:attribute-def:mail
    - urn:mace:terena.org:attribute-def:schacHomeOrganization
```

If you do not use this feature, set `feature_stepup_send_user_attributes` to `false`.

A new configurable client timeout for Attribute Aggregation (AA) and Policy Decision Point (PDP) has been added:
Add this to your parameters.yml

```
http_client:
  timeout: 30  # seconds
```

To prevent resource exhaustion, you can now limit the number of outstanding (concurrent) AuthNRequests per session. If a
user has more than this number of outstanding (still valid) AuthNRequests in a single session, Engineblock will return a
429 error. Add this to your parameters.yml

```
maximum_authentications_per_session: 20
```

Logging is now sent to stderr by default. The following key in parameters.yml has become obsolete:

```
logger.syslog.ident
```

See docs/logging.md for more information, inclusing how to configure logging to syslog.

## 6.13 -> 6.14

Previously the SAML EntityID of the EngineBlock SP that was used to do Stepup (SFO) authentications to the
Stepup-Gateway always was https://<engineblock.sever.domain.name>/authentication/stepup/metadata. For these
authentication the default EngineBlock key is always used for signing.

If you'd like to key-rollover the StepUp entity (baked into EngineBlock). The key used to sign the SAML AuthnRequests
from this SP is the engineblock default key.

To facilitate a rolling configuration update I want the SP entityID that is used for Stepup to be configurable so that
at the same time that the engineblock default key is updated, this entityID can be changed. This then allows two
entities, with two different keys, to be configured in the Stepup-Gateway.

There are two new parameters that configure this behavior.

1. `feature_stepup_sfo_override_engine_entityid` [bool] enables/disables the feature. Default: disabled
2. `stepup.sfo.override_engine_entityid` [string] should be set with the Entity ID you'd like to use for the stepup
   EntityId. Default: ''

The feature flag was added mainly to aid our test suite to easily test this feature.

By default this feature is disabled and the default Entity Id is used for the StepUp entity.

## 6.12 -> 6.13

Some translatable strings have been changed and "raw" use of HTML in translations mostly reduced.

If you override translation strings, the following strings have been replaced:

* `serviceprovider_link`, `terms_of_service_link` and `logout_information_link`. They are now replaced by separate
  `serviceprovider_link_text` (the words) and `serviceprovider_link_target` (the URL to link to), same for the other
  variants.
* `request_access_instructions` is split into `request_access_instructions_head` (the heading line) and
  `request_access_instructions_text` (the body text).

If you've overridden other translatable strings, note that use of HTML may not be possible anymore where it was before,
and you would need to remove it.

## 6.7 -> 6.8

The consent removal feature was introduced in release 6.8. This means that consent that is deleted from the profile
application will result in the soft deletion of the consent row for that person, for the service they requested the
consent removal of.

In order to work with this feature, the latest database migration must be installed on your database (s) containing the
`consent` table. This should be as simple as running `bin/console doctrine:migrations:migrate`. Or executing
`Version20220425090852` manually.

## 6.2 > 6.3

# Removal of incorrect schacHomeOrganization ARP alias

If your federation relies on the release of the urn:oid:1.3.6.1.4.1.1466.115.121.1.15 sHO alias in the ARP. Then please
put the entry back manually. This config can be found in `application/configs/attributes.json` near line 330.

The following alias can be added back (or review the git history):

```
     "urn:oid:1.3.6.1.4.1.25178.1.2.9": "urn:mace:terena.org:attribute-def:schacHomeOrganization",
-->  "urn:oid:1.3.6.1.4.1.1466.115.121.1.15": "urn:mace:terena.org:attribute-def:schacHomeOrganization",
     "urn:mace:terena.org:attribute-def:schacHomeOrganization": {
         # Snipped config section for the sake of brevity
     }
```

## 6.1 > 6.2

# Remove legacy application.ini configuration

The legacy application.ini configuration support is removed in favour of the Symfony configuration. From now on the
`application/configs/application.ini` and the `/etc/openconext/engineblock.ini` are not being evaluated anymore. The
legacy configuration (`app/config/ini_parameters.yml`) which was generated from those files is now merged into the
`parameters.yml`.

If you're using OpenConext-Deploy, Ansible is configured to do this for you and will generate a `parameters.yml` for
you.

If you don't use OpenConext-Deploy you should manually add the `ini_parameters.yml` variables to the`parameters.yml` and
you're good to go.

In version 6.2 the unused `response_processing_service_binding` column is removed from the `sso_provider_roles_eb5`
table.

# Remove Symfony bootstrap cache

Among the cleanup tasks some unused scripts have been removed from the project.

1. The bootstrap.cache.php file, previously used by Symfony was removed
2. config/cli-config.php (once used to run Doctrine interactions) was removed

If you happen to use these files please migrate your scripts to using the new standard.

## 6.0 > 6.1

In version 6.1 the special EngineBlock entities in the roles table aren't used anymore in favor of static entities. You
could now remove the entities below from manage and then execute a metadata push.

* engine.{{ base_domain}./authentication/sp/metadata
* engine.{{ base_domain}//authentication/idp/metadata

## 5.x > 6.0

In version 6 EngineBlock dropped PHP 5.6 support. The amount of backwards breaking changes was kept to a minimum. For
example we did not yet upgrade to Symfony 4. But we did use some PHP 7.2 features like the Throwable interface.

Expect more significant upgrades from a PHP 7 standpoint in the near future.

### For OpenConext-deploy users

Use an OpenConext-deploy release
containing [this revision](https://github.com/OpenConext/OpenConext-deploy/commit/21e75357b1802f346aea0077b8081393865c6112).
No release has been tagged after adding the PHP 7.2 support.

### For non-OpenConext-deploy users

In order to upgrade your EngineBlock instance, simply upgrade your PHP version to 7.2 and install the following PHP
extensions for that version:

- fpm (if you are using php-fpm)
- cli
- pecl-apcu
- pecl-apcu-bc
- curl
- mbstring
- mysql
- soap
- xml
- gd
- xdebug (if you plan to do some development)

Upgrade your webserver to use PHP 7.2 for your EngineBlock application.

### Changed Stepup LoA Configuration

In engineblock.ini, change this form:

```ini
stepup.loa.mapping[http://example.org/assurance/loa2] = "https://gateway.tld/authentication/loa2"
stepup.loa.mapping[http://example.org/assurance/loa3] = "https://gateway.tld/authentication/loa3"
```

to this form:

```ini
stepup.loa.mapping.1.engineblock = "http://example.org/assurance/loa1"
stepup.loa.mapping.1.gateway = "https://gateway.tld/authentication/loa1"
stepup.loa.mapping.2.engineblock = "http://example.org/assurance/loa2"
stepup.loa.mapping.2.gateway = "https://gateway.tld/authentication/loa3"
stepup.loa.mapping.3.engineblock = "http://example.org/assurance/loa3"
stepup.loa.mapping.3.gateway = "https://gateway.tld/authentication/loa3"
```

## 5.11 > 5.12.0

### Serialised column cleanup

In version 5.12.0 multiple `coin` columns are serialised into a single column with serialised data. This change will
allow easier maintenance because then no migrations are needed when adding or removing a `coin`. There is no migration
to populate the old `coin` columns to the new serialised column while this is needed to let EB function properly with
the new changes. Therefore you should push the data from Manage after you have updated the codebase and ran the
`Version20190703235333`.

Be aware that you need to be logged in into manage to push the data after updating the codebase and database schema.

In order to let this work you need to do the following:

1. Login into manage
1. Update codebase
1. Run migrations
1. Push metadata

## 5.10 -> 5.11

### Improved error feedback

The 5.11 release solely improves the error pages. Some new features have been made available to improve the error pages.
Most notable, and requiring changes to the parameters.yml, is the possibility to provide custom Wiki links for specific
error pages. You are now also able to display an IdP support button, for IdP related error pages.

The parameters.yml.dist file goes into more detail on how to configure this.

## 5.9 -> 5.10.0

### Add the possibility to sign a SAML response

According to saml2int 0.2, the assertion element must be directly signed, which we do. This suffices for most SP's.
However, some SP's require the outer Response element to be signed directly. If configured to do so for that SP,
Engineblock will sign the outer response element in addition to the signed Assertion element.

Therefore if the option `metadata:coin:sign_response` on the SP is set the response will be signed. Also a migration
`Version20190425205743` is added to add the required column.

To support rolling-updates this migration needs to be executed before updating the code and before the rolling update
column cleanup migrations as described below.

### Metadata push memory configurable

The memory used in php for the metadata push is now configurable with the `engineblock.metadata_push_memory_limit`
configuration option.

### Rolling update column cleanup

The features from 5.8.3 to support rolling updates have been dropped as they are no longer used. Running the migrations
`Version20180910134145` and `Version20180910175453` will take care of this. Be aware that the logic used to update the
columns are also dropped in this release. So you first have to update the code and after that you should run the
migrations to drop the columns.

The features were introduced in 5.8 but were partially reverted to support rolling updates in 5.8.3 because in these
features table columns were dropped. To be able to role back to a version before 5.8.3 while maintaining database
integrity both version were kept. Currently the columns aren't used anymore so therefore the old implementations could
be dropped completely.

## 5.7 -> 5.8

### Stored metadata incompatibility

Metadata pushed to EngineBlock in earlier versions (EB<5.8) is not compatible with this version. A metadata push is
required after upgrading to EB 5.8. In order to upgrade from 5.7 to 5.8 you need to go to 5.8.3 to prevent backwards
compatibility breaking changes. From version 5.8.3 rolling updates are supported.

### New user data deprovision API

A new API for deprovisioning user data can be enabled by configuring the following INI settings:

    engineApi.features.deprovision = 1
    engineApi.users.deprovision.username = "..."
    engineApi.users.deprovision.password = "..."

Please note that these settings for now are mandatory! For Engine to work correctly specify a username and password.

### Consent screen additions

The consent screen can now show an IdP provided message. To render this information correctly two new configuration
parameters where introduced:

1. `defaults.logo` The logo of the suite engine block is configured for. This logo isrendered in the NameID section on
   the consent screen but might be used in other situations.
2. `openconext.supportUrlNameId` A link to the support page giving more information on the NameID strategies available
   in the OpenConext platform.

### Who's Janus?

All references to Janus have been removed from the EngineBlock codebase and has been substituted with metadata push.
This also includes the configuration settings. Be sure to set the correct values in the INI settings for the push
mechanism to work.

```
; old
engineApi.users.janus.username = "..."
engineApi.users.janus.password = "..."

; new
engineApi.users.metadataPush.username = "..."
engineApi.users.metadataPush.password = "..."
```

### Attribute aggregation required setting

The attribute aggregation was enabled/disabled explicitly in previous releases of Engineblock. This value was based on a
feature flag set in the metadata repository (Manage). This is no longer required as we can distill whether or not this
feature should be enabled based on the existence (or lack of) source indications on the attribute values.

This changes means that a column was dropped from the `sso_provider_roles_eb5` schema. Running the
`Version20180724175453`
migration takes care of this. Leaving the column in the database should not prove problematic for the time being.

### RequesterId required setting

The use of a RequesterId can now be enforced on a trusted proxy. To do so, a new metadata flag can be set in the
metadata repository (Manage).

This change means that a column was added from the `sso_provider_roles_eb5` schema. Running the `Version20180804090135`
migration takes care of this.

## 5.2 -> 5.7

### Database migration tooling

Doctrine Migrations is now the only tool used to manage database schema changes. If your deployment scripts call
`bin/migrate` or `bin/dbpatch.php`, those calls can be removed.

NOTE: Upgrade from EB4.x is no longer supported. Upgrade to EB<=5.6 BEFORE upgrading to 5.7.

https://www.pivotaltracker.com/story/show/148324779

### Removed metadata backends

The Push API is the only supported method of provisioning metadata to EngineBlock. EngineBlock always reads metadata
from the `sso_provider_roles_eb5` table. This means INI configuration regarding metadata repositories can be removed
from your configuration:

    metadataRepository.*
    metadataRepositories[*]
    serviceRegistry.*

If those options are not removed from the configuration, they will be ignored.

https://www.pivotaltracker.com/story/show/154839908

### Stored metadata incompatibility

Metadata pushed to EngineBlock in earlier versions (EB<5.7) is not compatible with this version. A metadata push is
required after upgrading to EB 5.7.

### Configuration of hostname is required

The INI setting 'hostname' was previously optional. EngineBlock used the Host header from the request (HTTP_HOST) when
omitted. Starting from EB5.7, the hostname setting is required and must be present in application.ini or
/etc/openconext/engineblock.ini.

Make sure your INI file contains the hostname setting before deploying EB5.7.

    hostname = engine.example.org

For the development VM:

    hostname = engine.vm.openconext.org

For the demo environment:

    hostname = engine.demo.openconext.org

### Removal of legacy INI settings

The following INI settings are inherited from EB4.x and were never used in EB5.x. They can be safely removed from
configuration files and will be ignored otherwise.

    auth.simplesamlphp.*
    engine.simplesamlphp.*
    defaults.subheader
    defaults.layout
    logger.factory
    logger.conf.handlers
    logger.conf.handler.syslog.factory
    logger.conf.handler.syslog.conf.formatter.factory
    logger.conf.handler.fingers_crossed.factory
    logger.conf.handler.fingers_crossed.conf.handler
    logger.conf.handler.fingers_crossed.conf.activation_strategy.factory
    logger.conf.processor.request_id.factory
    logger.conf.processor.session_id.factory
    error.module
    error.controller
    error.action
    symfony.logPath
    symfony.cachePath

### New configuration parameter openconext.supportUrl

A new INI parameter `openconext.supportUrl` has been added. It is currently only used on the 'about OpenConext' slide-in
on the consent page.

It defaults to "https://www.example.org/support" and should contain a URL to a support page for users to read more about
the platform.

### Migration to Twig as template render engine

All .phtml templates (Zend_Layout) have been rewritten to Twig templates. Any custom theme should be rewritten to
utilize Twig templates.

https://www.pivotaltracker.com/story/show/155358923

Also see the upgraded [theme wiki][eb-wiki-theme-development] page.

### Changes to translation files

The following files have been renamed:

- languages/nl.php -> languages/messages.nl.php
- languages/en.php -> languages/messages.en.php

The placeholder format for translations has been changed from sprintf-style (%1$s) to symfony-style (%named%).

In order to make the default translations less specific to deployment in the educational world, and less specific to
SURFconext, all occurrences of SURFconext and the noun 'institution' are configurable. Instead of translations like:

    'More information about SURFconext'
    'Find your institution'

We now write the translations as:

    'More information about %suiteName%
    'Find your %organisationNoun%

The values of suiteName and organisationNoun are themselves translations, defaulting to:

    'suite_name'        => 'OpenConext',
    'organisation_noun' => 'organisation',

It is possible to override all translations by placing a overrides.en.php or overrides.nl.php inside the languages
folder. For SURFconext, on deployment the two files will have to be added containing at least:

    <?php

    return [
        'suite_name'        => 'SURFconext,
        'organisation_noun' => 'institution,
    ];

## 5.x -> 5.2

### Consent API

Engineblock's Consent API, which is used by [OpenConext-Profile][op-pro]
no longer exposes the most recent date of consent given (last use on). Instead, it offers only the first consent given
(consent given on).

## 4.x -> 5.0

### General

The bulk of the changes between the 4.x and 5.x releases are non-functional. A start has been made to migrate the
application from the custom framework to [Symfony][sf]. This means that the 4.x application is wrapped within a new
symfony based application that will eventually replace the current application, while keeping functionality intact.

### Backwards Compatibility Breaks

#### Profile extracted to OpenConext-Profile

The Profile component has been replaced by a new application, [OpenConext-Profile][op-pro]. This can be deployed using
the [OpenConext-Deploy][op-dep] repository (at the moment of writing, using the `engineblock5-centos7` branch). The
profile functionality has been completely removed from EngineBlock.

#### Different Entrypoint

In the 4.x range, the entrypoint for the EngineBlock application was the `www` folder, with per component (`api`,
`authentication` and `profile` a different folder containing an `index.php`. In the new setup, with Profile removed, a
single entrypoint is used: `web/app.php` (in development `web/app_dev.php`). Please ensure that the virtual hosts or
server blocks are updated accordingly. An example can be found [here][eb-vhost].

#### PHP Versions

As of version 5.0.0-alpha4 the minimum PHP version requirement has been upped to 5.6. This to ensure using a
[safe and supported version of PHP][php1] to run the platform on. This is a strict requirement - components may no
longer work correctly with a version below PHP 5.6

#### UUID Library

The custom UUID implementation has been replaced with [Ramsey UUID][uuid]. If you used the `Surfnet_Zend_Uuid` anywhere
please replace this with `\Ramsey\Uuid\Uuid`.

#### Configuration File Location

Configuration file location was moved from `/etc/surfconext/engineblock.ini` to `/etc/openconext/engineblock.ini`
All other references to `surfconext` have been replaced with `openconext`. Using [OpenConext-Deploy][op-dep] should help
with any issues that could possibly stem from this change.

#### Configuration

Part of the configuration is now also used in `.yml` configuration. In order to have access to the required parameters
when booting, `app/config/ini_parameter.yml` must be present. This file is created automatically by composer during
installation, but can be recreated manually using `bin/composer/dump-required-ini-params.sh`. Also, please ensure that
after unpacking a release, before using the installation, `composer prepare-env --env=prod`
is run so that all requirements for a fully functioning application are met (correct configuration, a warmed cache, etc)

##### Removed Configuration

- `subjectIdAttribute` Due to the migration from LDAP to database storage for registered users, the configuration
  `subjectIdAttribute` has been removed. The equivalent of the `collabpersonid` configuration value will now always be
  used.

##### Added Configuration

Several feature toggles have been added, and several users can now be configured.

- `engineblock.feature.ldap_integration` see below for more information
- `engineApi.features.metadataPush` controls the availability of the metadata push api. Setting this to `1` will enable
  it. Only available for the user with the role `ROLE_API_USER_JANUS` - can be configured through the
  `api.users.janus.username`
  and `api.users.janus.password` settings, which must authenticate using [HTTP Basic Authentication][basic-auth]
- `engineApi.features.consentListing` controls the availability of the consent listing API. Setting this to `1` will
  enable it. Only available for the user with the role `ROLE_API_USER_PROFILE` - can be configured through the
  `api.users.profile.username`
  and `api.users.profile.password` settings, which must authenticate using [HTTP Basic Authentication][basic-auth]
- `engineApi.features.metadatApi` controls the availability of the metadata read API. Setting this to `1` will enable
  it. Only available for the user with the role `ROLE_API_USER_PROFILE` - can be configured through the
  `api.users.profile.username`
  and `api.users.profile.password` settings, which must authenticate using [HTTP Basic Authentication][basic-auth]

For [Attribute Aggregation][op-aag] usage, which can be enabled per service provider by setting the
`attributeAggregationRequired`
configuration value to true, the following configuration has been added:

- `attribute_aggregation.base_url` the base_url of the attribute aggregation service
- `attribute.aggregation.username` the username used to authenticate with the attribute aggregation service
- `attribute.aggregation.password` the password used to authenticate with the attribute aggregation service

##### Database Configuration

The Database configuration changed from master/slave to single host to allow for multi-master clustering. This means the
`.ini`
configuration has changed from (**this will be ignored now**):

```ini
database.master1.dsn = "mysql:host=123.456.78.90;port=3307;dbname=engineblock"
database.master1.password = password
database.master1.user = username
database.slave1.dsn = "mysql:host=123.456.78.91;port=3307;dbname=engineblock"
database.slave1.password = password
database.slave1.user = username
database.masters[] = master1
database.slaves[] = slave1
```

To:

```ini
database.host = 123.456.78.90
database.port = 3307
database.user = username
database.password = password
database.dbname = engineblock
```

When a master/slave setup is still required, this can be configured by creating a `config_local.yml` in `app/config`.
This file will be loaded automatically if present and will allow overriding any configuration present. Do note that in
order to be able to load the file `bin/console cache:clear --env={current_env_as_in_vhost}` must be executed once. More
information on how to configure Doctrine can be found in [the bundle documentation][doct1] and
the [configuration reference documentation][doct2]. Before considering using a master/slave setup, please
review [this documentation][doct3]
as to when a master or slave is used for a connection.

#### Login Tracking

EngineBlock 4.x tracks logins in the log_login table of the database. In EngineBlock 5.0 this has been replaced wih
logging to syslog. This to reduce write load on the database. The log statements are written to syslog using the
specific ident `EBAUTH` as can be seen in the `app/config/logging.yml` file.

For each login a message akin to the following is being logged:

```
Apr  1 11:49:00 apps EBAUTH[4861]: {"channel":"authentication","level":"INFO","message":"login granted","context":{"login_stamp":"2016-04-01T11:49:00+02:00","user_id":"urn:collab:person:engine-test-stand.openconext.org:test145950413313365","sp_entity_id":"https:\/\/engine.vm.openconext.org\/functional-testing\/No%20ARP\/metadata","idp_entity_id":"https:\/\/engine.vm.openconext.org\/functional-testing\/TestIdp\/metadata","key_id":null},"extra":{"session_id":"8zxzInsnhMWUOLJpXyz9uxX2TCa","request_id":"56fe440bc31ea"}}
```

#### User Storage

The users are now stored in the database, and optionally also in the LDAP (to facilitate a graceful rollover). You are
advised to perform a migration as soon as possible, as LDAP functionality is scheduled to be removed in the coming
releases.

[doct1]: http://symfony.com/doc/master/bundles/DoctrineBundle/index.html

[doct2]: http://symfony.com/doc/2.7/reference/configuration/doctrine.html

[doct3]: http://www.doctrine-project.org/api/dbal/2.3/class-Doctrine.DBAL.Connections.MasterSlaveConnection.html

[php1]: http://php.net/supported-versions.php

[op-dep]: https://github.com/OpenConext/OpenConext-deploy

[op-pro]: https://github.com/OpenConext/OpenConext-profile

[op-aag]: https://github.com/OpenConext/OpenConext-attribute-aggregation

[eb-vhost]: https://github.com/OpenConext/OpenConext-deploy/blob/0a0d4aa9805716a31ac54578b3f0963b5c1fcea0/roles/engineblock5/templates/engine.conf.j2

[basic-auth]: https://en.wikipedia.org/wiki/Basic_access_authentication

[uuid]: https://github.com/ramsey/uuid

[sf]: https://symfony.com

[eb-wiki-theme-development]: https://github.com/OpenConext/OpenConext-engineblock/wiki/Development-Guidelines#theme-development
