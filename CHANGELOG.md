# Changelog

All notable changes to kpapy. The format follows [Keep a Changelog](https://keepachangelog.com/) and the project uses [semantic versioning](https://semver.org/).
Documentation is in English and Catalan: [README_EN.md](README_EN.md) · [README_CA.md](README_CA.md).

## [Unreleased]

## [1.3.1] - 2026-12-25

### Security

- **The limits per IP count an IPv6 address by its /64 network** (`rateLimitPublic`, `rateLimitLogin` and `rateLimitFailures`): one connection could use a different address in each request and never reach them. An IPv4 address written as IPv6 (`::ffff:192.0.2.1`) counts as the IPv4 one.

## [1.3.0] - 2026-12-25

Fixes of the security review of 2026-12-25 (ISO/IEC 27001 and ISO/IEC 5055). **Read "Changed" before updating.**

### Security

- **Deactivated users** (`active = 0` in Shield) can no longer use the API nor renew a token they had. `Config\Kpapy::$requireActiveUser = false` restores the previous behaviour.
- **Invalid scopes never give every scope**: `POST auth/token` answers `422` when `scopes` is empty or has one that is not valid, and renewing a token without scopes gives another without them. A token whose scopes are missing can do nothing.
- **Wrong second-factor codes count per user**, whatever the challenge and the address (`$codeAttemptsPerUser` = 10 in `$codeAttemptsWindow` = 900 seconds, then `429`); a right password does not clear them. Attempts are reserved before the code is checked, and only one request can use a code.
- **Requests with tokens that do not exist are limited** per IP (`$rateLimitFailures` = 30 a minute); tokens that exist are not affected.
- `purge` in a bulk action, without soft deletes, needs the permission and the scope of `delete`: `unsetDelete()` did not close it.
- A bulk action without `permission` needs the scope `resource.<key>` in a token with limited scopes; `resource.list` was enough.
- `?include=` only takes relations whose field is returned, and `?fields=` in a list, without the `show` permission, only the fields of the list.
- Cursors are encrypted (they had the real id with `cursorPagination('id')` and masked ids) and ETags are keyed.
- The encryption key of CodeIgniter, when it is used instead of `$maskKey`, must have at least 16 bytes.

### Fixed

- **A `DELETE` stopped by a foreign key answered `204`**, ran the `after` hooks and deleted the uploaded files, although the record was still there. Now it is `409 conflict` and nothing changes; in a bulk action that record is in `skipped` and the others are done.
- After a transaction that failed, the following ones of the same request were undone in silence.
- A write that left `where()` was saved and answered `404`. Now it is undone and answers `403`. `where('table.field', …)` of the own table is enforced as `field`.
- `%` and `_` are literal in `?q=` and `[like]`, as the documentation said. Filters of multiselect fields with accents or `/`, and with CSV storage on MySQL.
- `?page=` too large and malformed cursors are `400`, not `500`; also a nested list in a multiselect field.
- If the second of two files cannot be stored, the first one is deleted.

### Added

- `$tokenMaxAge`: maximum age of a session that is being renewed (off by default; table `kpapy_token_sessions`, `php spark migrate -n Kpapy`).
- Events `kpapy.auth.refreshed` and `kpapy.auth.revoked`. In development, a warning in the log when a resource lets the client write every column.
- `SECURITY.md`, `LICENSE`, static analysis (`phpstan.neon.dist`, level 5) and checks in GitHub Actions, started by hand.

### Changed

- Requires **PHP 8.2** and **CodeIgniter 4.7.7**, the first version without known vulnerabilities, and declares the PHP extensions it uses.
- A renewed token keeps the lifetime of the old one, never more than `$tokenLifetime`; a token of one hour became one of 30 days.
- Cursors given before updating are not valid (`400`): the client starts from the first page.
- Bulk `delete`, `restore` and `purge` load the records with one query for each 500.
- `Challenges::complete()` returns whether the challenge was still open; own controllers can call `attempt()` before checking a code.

## [1.2.0] - 2026-11-09

### Added

- **`where(Closure)`**: `fn (BaseBuilder $builder, Resource $api)` adds conditions of your own (`OR`, subqueries) to every
  query of the resource (list, details, counts, writes, deletion, custom operations, bulk actions), wrapped in parentheses so
  an `OR` cannot widen the scope; values are bound by the Query Builder. Not enforced on write.

## [1.1.0] - 2026-11-09

### Security

- **`GET me/tokens` and `DELETE me/tokens/{id}` now require the `tokens.manage` scope** (behaviour
  change). Until now any token of a user, even one limited to e.g. `books.list`, could list the user's
  other tokens and revoke them. Now a token needs unrestricted scopes (`*`), the scope
  `Config\Kpapy::$tokensScope` (default `tokens.manage`) or its wildcard (`tokens.*`); otherwise the
  answer is `403`. Tokens created by the app login with the default scopes (`['*']`) and requests without
  a token are not affected. Set `Config\Kpapy::$tokensScopeRequired = false` to restore the previous
  behaviour.

### Added

- **Pluggable storage for upload fields**: the `Kpapy\Storage\UploadHandler` interface (`store()`,
  `delete()`, `url()`; the same as in kpcrudy), the optional `UploadReader` (serve private files with
  signed URLs) and `UploadValidator` (replace kpapy's file checks) interfaces, and
  `Kpapy\Storage\LocalUploadHandler`, the default, which keeps the previous behaviour. Configured with
  `Config\Kpapy::$uploadHandler` or the `handler` option of `fieldType()`.
- `AuthRoutes::register()` takes the login controller and the `me/tokens` controller as optional
  parameters (subclasses of `LoginController` / `TokenController`), also configurable with
  `Config\Kpapy::$loginController` and `$tokenController`.
- **Own endpoints in the OpenAPI document**: the `openapi` route option and
  `Kpapy\OpenApi\Generator::addPath()` (and `clearPaths()`) describe plain controllers such as
  `GET api/v1/me`; path parameters, a default response and the security of public routes are added.
- `TokenService::create()` takes an `$options` array: `kind` marks a token (stored in the `secret2`
  column of Shield's `auth_identities`, unused for access tokens). `TokenService::list()` takes an
  optional `$kind` filter, `TokenService::kindOf()` reads the mark, and `POST auth/token/refresh` keeps it.
- The `kpapy.token.used` event (`user`, `token`, `token_id`, `ip`, `user_agent`) on every request
  authenticated with a token, and, with `Config\Kpapy::$trackTokenIps = true`, the last IP address of
  each token in the new `kpapy_token_usage` table (migration `CreateTokenUsage`,
  `php spark migrate -n Kpapy`), returned as `last_ip`.
- `TokenService::list()` and `GET me/tokens` return `kind` and `last_ip` (`null` when unknown).

### Changed

- The download of private files (`GET /{id}/files/{field}`) detects the MIME type from the content and
  goes through the upload handler; the default handler only serves files inside the field's directory
  (symbolic links out of it are refused).

## [1.0.1] - 2026-11-06

### Fixed

- `POST auth/token` with an unknown email answered 500 about 6 % of the time instead of 401: the
  dummy password used to keep the response time constant came from `random_bytes(16)`, and bcrypt
  throws a `ValueError` when it contains a null byte. It is now hex-encoded. Besides the error,
  the 500 hinted that the account did not exist and skipped the `kpapy.auth.failed` event.

## [1.0.0] - 2026-11-03

### Added

- **Resources** (`Kpapy\Resource`) from a table or a model with a fluent API:
  fields, list fields, write fields (mass-assignment protection, `strictInput`), `hideFields()`,
  read-only, required and default values, validation rules (also inferred from the table), field types
  (int, float, decimal, bool, date, datetime, json, enum, multiselect, password, upload/image, virtual),
  `callbackField()` and `transform()`.
- **Listing**: pagination by page or by cursor, `withoutTotal()`, filters with the operators `eq`, `ne`,
  `lt`, `lte`, `gt`, `gte`, `in`, `between`, `like`, `null` and `notnull`, search, sorting, sparse fields,
  includes of 1-N and N-N relations, trash (`?trashed=`).
- **Operations**: `GET`, `POST`, `PATCH` (partial), `PUT` (full), `DELETE` (trash or permanent), restore and
  purge, custom operations (`addOperation()`), bulk actions (`addBulkAction()` and the built-in delete,
  restore and purge), hooks (`before*`, `after*`, `afterWrite`), `fail()`.
- **Translated fields** in a child table (`setTranslations()`), with `?lang=`, `Accept-Language`, a fallback
  chain and `?lang=*`.
- **Files**: uploads in multipart requests or `POST /{id}/files/{field}`, public URLs or signed, expiring URLs
  for private files.
- **Responses** with a simple envelope (`data`, `meta`, `links`), errors as RFC 9457
  `application/problem+json` translated into six languages, ETags, conditional `GET` (`304`) and optimistic
  concurrency with `If-Match` (`412`, `428` with `requireIfMatch`).
- **Permissions**: a central `PermissionResolver`,
  `setResource()`, `setPermission()`, `unset*()`, `readOnly()`, `isAllowed()`, `permissionCatalogue()`,
  `impliedPermissions()`, `denyByDefault`.
- **Masked ids** (AES-256-CTR, deterministic per table, replaceable `IdMasker`).
- The **`kpapy` filter**: Shield access tokens or HMAC tokens, public and optional modes, token scopes
  intersected with permissions, CORS, rate limits per token, per IP and for the login, HTTPS in production.
- **App login with two-factor authentication** (`AuthRoutes::register()`): the user's active method
  (TOTP authenticator app, email code) or, for users without 2FA, a code shown in their web profile
  (`AuthRoutes::pendingLogins()`, `AuthRoutes::web()`); token refresh, logout, `me/tokens`;
  `TokenService` for personal tokens in the web profile; `TwoFactorProvider` and `TotpProvider` extension
  points; `kpapy.auth.*` events.
- **OpenAPI 3.1** generated from the resources (`Generator`, `DocsController` with a CSP-friendly
  documentation page and the JSON document).
- **Try it** on the documentation page (`docsTryIt`, by default only outside production): a form per
  endpoint with its parameters and a JSON body prefilled from the schema (`OpenApi\Example`), real
  requests with a pasted token or after signing in like an app with the second factor, status, headers
  and body of the response, and **Copy as curl**; external script, compatible with a strict CSP.
- **Commands**: `kpapy:make` (also into modules), `kpapy:openapi`, `kpapy:routes`, `kpapy:token`,
  `kpapy:publish`, `kpapy:demo`.
- **Demo**: a library API with Shield demo users (TOTP and web-code sign-in), central permissions, own
  records, a public catalogue, a web console and the documentation, installed with
  `php spark kpapy:demo install`.
- PHPUnit tests in `demo/tests/unit/Kpapy`; documentation in Catalan and English.

## Publishing

Published on [Packagist](https://packagist.org/packages/siensis/kpapy) from the Git tags
(`vX.Y.Z`, semantic versioning). Install with `composer require siensis/kpapy` (`^1.0`) and update
with `composer update siensis/kpapy`. The Composer package does not include the test application
(`demo/`) nor the screenshots (`.gitattributes`); the documentation (`docs/`) and the integrated
demo (`src/Demo`) are included.

[Unreleased]: https://github.com/SIENSIS/kpapy/compare/v1.3.1...HEAD
[1.3.1]: https://github.com/SIENSIS/kpapy/compare/v1.3.0...v1.3.1
[1.3.0]: https://github.com/SIENSIS/kpapy/compare/v1.2.0...v1.3.0
[1.2.0]: https://github.com/SIENSIS/kpapy/compare/v1.1.0...v1.2.0
[1.1.0]: https://github.com/SIENSIS/kpapy/compare/v1.0.1...v1.1.0
[1.0.1]: https://github.com/SIENSIS/kpapy/compare/v1.0.0...v1.0.1
[1.0.0]: https://github.com/SIENSIS/kpapy/releases/tag/v1.0.0
