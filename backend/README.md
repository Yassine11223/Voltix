# Voltix PHP backend — Part 1

A PHP 8.2+ foundation with one database readiness endpoint: **GET /api/health**. It uses PDO_PGSQL to connect to the existing **voltix_review** database and executes only **SELECT 1**. It does not load or execute any SQL file, inspect application tables, or modify the frontend.

## Layout

| File | Responsibility |
| --- | --- |
| ../.env.example | Safe configuration template; copy to the ignored repository-root .env |
| bootstrap.php | Explicit includes and lazy environment/connection setup; no Composer dependency |
| public/index.php | HTTP entry point and development-server router; generic error handling |
| src/Application.php | Health route, method handling and sanitized dependency failures |
| src/Config/Environment.php | Literal local environment loader; existing process variables take precedence |
| src/Config/DatabaseConfig.php | Validated configuration, strict TLS and safe libpq DSN construction |
| src/Database/Connection.php | Nonpersistent PDO factory and SELECT 1 probe |
| src/Database/ConnectionFailure.php | Allowlisted local error categories; native error text is discarded |
| src/Http/JsonResponse.php | Consistent JSON envelopes, HTTP status and response headers |
| tests/run.php | Offline configuration, routing, response and secret-redaction tests |
| bin/diagnose-db.php | Private CLI-only diagnosis using the same environment loader and PDO probe as the API |

Only **backend/public** is an HTTP document root. Environment files, source, tests, SQL files and repository metadata stay outside it. The entry point also acts as the PHP development-server router and never delegates unknown paths to a static file server.

## Windows PowerShell setup

Run the commands from the repository root. Substitute your PHP installation path; no global PATH change is necessary.

### 1. Install/check PHP

Install PHP **8.2 or later**, using an appropriate Windows x64 build from the [official PHP downloads](https://www.php.net/downloads.php?os=windows). A Non Thread Safe build works for CLI/development-server use. Follow the download's Visual C++ runtime requirements.

~~~powershell
$phpPath = 'C:\php\php.exe'
& $phpPath -v
& $phpPath --ini
& $phpPath -r "echo extension_loaded('pdo_pgsql') ? 'PDO_PGSQL enabled' : 'PDO_PGSQL missing';"
~~~

In the loaded php.ini, enable the following if they are not already enabled. If no php.ini is loaded, create one from the PHP distribution's template first:

~~~ini
extension_dir = "ext"
extension = pdo_pgsql
~~~

The PHP distribution must also contain its matching libpq/OpenSSL DLL dependencies. Restart the development server after changing php.ini. See [PDO_PGSQL installation](https://www.php.net/manual/en/ref.pdo-pgsql.php).

### 2. Configure a trusted CA bundle

TLS always uses **sslmode=verify-full**, validating both the certificate chain and the configured hostname. There is no downgrade or insecure fallback. Windows PHP/libpq needs a trusted PEM CA bundle; PHP's cURL/openssl ini settings do not replace the explicit libpq root-certificate setting used here. See [Neon's secure connection instructions](https://neon.com/docs/connect/connect-securely).

You may use an existing trusted bundle, or download the [Mozilla CA bundle maintained by curl](https://curl.se/docs/caextract.html) over HTTPS into a local directory outside the repository:

~~~powershell
$caDirectory = Join-Path $env:LOCALAPPDATA 'Voltix\certificates'
New-Item -ItemType Directory -Path $caDirectory -Force | Out-Null
$caBundle = Join-Path $caDirectory 'cacert.pem'
Invoke-WebRequest -Uri 'https://curl.se/ca/cacert.pem' -OutFile $caBundle
~~~

Set DB_SSLROOTCERT to that file's absolute path in your local .env. Forward slashes, such as C:/Users/your-user/AppData/Local/Voltix/certificates/cacert.pem, work on Windows. Do not include semicolons in the path: PDO_PGSQL rewrites DSN semicolons. Spaces and apostrophes in the path are escaped for libpq. A missing, relative or unreadable bundle path fails closed.

### 3. Create private configuration

~~~powershell
if (-not (Test-Path -LiteralPath '.env')) {
    Copy-Item -LiteralPath '.env.example' -Destination '.env'
}
~~~

Edit **.env** privately at the repository root. Do not paste its contents into logs, chat, screenshots or commits. In Neon's Connect dialog, select the **existing voltix_review database** and an existing SQL role. Copy individual values into the corresponding variables; do not paste a full connection URL into DB_HOST or DB_USER. An existing limited runtime role is preferred; this implementation creates no roles or grants.

| Variable | Value |
| --- | --- |
| DB_HOST | Full Neon DNS hostname from Connect; use the hostname, not an IP address or URL, for certificate hostname verification |
| DB_PORT | 5432, or the port supplied by your existing connection settings |
| DB_NAME | voltix_review; Part 1 rejects any other database name |
| DB_USER | Existing PostgreSQL login role, not a Voltix employee email |
| DB_PASSWORD | That role's private password |
| DB_SSLMODE | verify-full; all weaker modes are rejected |
| DB_SSLROOTCERT | Absolute path to the trusted PEM CA bundle |
| DB_CONNECT_TIMEOUT | Integer from 2 through 30 seconds; template uses 10 |

All eight values are required. The template contains placeholders and cannot connect as-is. The loader supports blank lines, full-line # comments, KEY=value, literal single/double quoted values, UTF-8 BOMs and Windows line endings. Quotes preserve leading/trailing spaces. It does not expand $variables, interpret backslash escapes, support multiline values or inline comments, or execute shell/PHP text. Quote a password containing spaces. Malformed lines, unmatched quotes and duplicate keys are rejected without printing their contents.

Existing process environment values take precedence over the local file, allowing secure deployment configuration. If you previously set DB_* in PowerShell, update/remove those values privately when changing the local file. Do not use environment dumps for troubleshooting.

The root .gitignore ignores .env variants, secrets directories, private keys, PEM bundles and logs, while allowing the safe .env.example:

~~~powershell
git check-ignore --no-index .env .env.local secrets/private.key certificates/cacert.pem
~~~

Serve only backend/public with the API server. Do not serve the repository root through a generic static server after adding .env; ignore rules do not prevent HTTP access. Keep the existing frontend separate for now.

### 4. Run syntax and offline checks

These commands do not load the real .env, connect to Neon, or execute SQL:

~~~powershell
Get-ChildItem -LiteralPath 'backend' -Recurse -Filter '*.php' | ForEach-Object {
    & $phpPath -l $_.FullName
    if ($LASTEXITCODE -ne 0) { throw 'PHP syntax check failed.' }
}

& $phpPath backend/tests/run.php
if ($LASTEXITCODE -ne 0) { throw 'Offline backend checks failed.' }
~~~

The offline tests use synthetic values and a temporary certificate-path fixture, with an injected readiness callback. They cover literal environment parsing and precedence, malformed files, TLS downgrade rejection, DSN injection, credential redaction, configuration validation, JSON responses, 404/405 behavior, HEAD and sanitized 503 errors. They do not prove a successful database connection or TLS handshake.

### 5. Start the local API

~~~powershell
& $phpPath -d display_errors=0 -d display_startup_errors=0 -d expose_php=0 -S 127.0.0.1:8000 -t backend/public backend/public/index.php
~~~

Leave that terminal running and use a second terminal for requests. Stop with Ctrl+C. This binds the development server to loopback; the PHP built-in server is for local development, not public hosting. Future hosting must likewise expose only backend/public and route API requests to index.php. [PHP's development-server documentation](https://www.php.net/manual/en/features.commandline.webserver.php) describes the router/document-root behavior.

### 6. Test HTTP behavior

~~~powershell
curl.exe --silent --show-error --include http://127.0.0.1:8000/api/health
curl.exe --silent --show-error --head http://127.0.0.1:8000/api/health
curl.exe --silent --show-error --include --request POST http://127.0.0.1:8000/api/health
curl.exe --silent --show-error --include http://127.0.0.1:8000/api/products
curl.exe --silent --show-error --include http://127.0.0.1:8000/.env
~~~

| Request/condition | Expected result |
| --- | --- |
| GET /api/health with a working verified connection | 200 and the success JSON below |
| HEAD /api/health | Same readiness check/status and headers, with no response body |
| Missing/invalid configuration, driver unavailable, failed TLS/authentication/connection, or failed SELECT 1 | 503 and a generic SERVICE_UNAVAILABLE error |
| POST or another unsupported method to /api/health | 405 with Allow: GET, HEAD; no database connection |
| Unknown paths, including /api/products, /.env, /.git/config and /database/schema.sql | 404; no database connection |
| Unexpected application error | Generic 500 INTERNAL_ERROR response |

Success:

~~~json
{"success":true,"data":{"status":"ok"}}
~~~

Unavailable:

~~~json
{"success":false,"error":{"code":"SERVICE_UNAVAILABLE","message":"Service is temporarily unavailable."}}
~~~

All application responses use JSON, Cache-Control: no-store and X-Content-Type-Options: nosniff. Errors do not return/log passwords, DSNs, hostnames, role names, certificate paths, native exception messages or stack traces. The server log gets only a fixed diagnostic. Use the private command below to investigate a 503. No HTTP debug endpoint, phpinfo route, CORS configuration or feature API is included.

## Diagnose a local 503 safely

Run from the repository root using the same PHP executable/configuration as your API server. For the current Windows installation:

~~~powershell
Set-Location 'C:\Users\yassi\Music\Voltix'
$phpPath = Join-Path $env:USERPROFILE 'php\php.exe'
& $phpPath -d display_errors=0 -d display_startup_errors=0 -d log_errors=0 -d zend.exception_ignore_args=1 backend/bin/diagnose-db.php
$LASTEXITCODE
~~~

The command returns JSON and exit code **0** for a verified connection plus successful SELECT 1, or **1** for a failure. It never runs the schema, seed or database verification scripts and never reads application tables or changes data. It is outside the public directory and refuses non-CLI requests.

The report contains fixed error categories/explanations, presence/source booleans for the eight known DB_* keys, process-override differences, and CA readability/PEM parsing checks. It contains no configuration values, password lengths/hashes, full paths, DSNs, server identifiers, raw exceptions or traces. Do not add raw exception output to troubleshoot it.

The API and diagnostic both call Environment::loadRoot(), which anchors the file to the repository independently of the current working directory. Single/double quotes are removed once; dollar signs, #, equals signs, backslashes and spaces inside quotes remain literal. The password is passed unchanged as PDO's separate password argument. Do not URL-encode a password copied from Neon's individual password field, and do not copy the percent-encoded password component out of a connection URL. The CA filename is separately escaped for libpq. Keep DB_SSLMODE=verify-full.

If process_overrides_differing_from_file lists keys, a process variable takes priority over .env for those keys. Change/remove those variables privately and restart your API server. The command sees its own process environment; an already-running server may have inherited older variables. Otherwise inspect the reported category:

| Category | Meaning/action |
| --- | --- |
| AUTHENTICATION_FAILED | Neon rejected the SQL role/password. Check both against the Connect dialog for the exact existing endpoint/branch and review database. These are SQL credentials, not the frontend Admin/Staff demo logins. Update the local secret privately if needed. |
| CONFIG_MISSING / ENV_FILE_INVALID / CONFIG_* | Local configuration is missing, malformed or fails validation; variable values are never printed |
| CA_PEM_INVALID / TLS_CA_FILE | A readable filename alone is insufficient: the bundle must contain trusted PEM certificates that libpq can load |
| TLS_CERTIFICATE / TLS_HOSTNAME | Certificate chain/hostname verification failed; check the trusted bundle, correct DNS hostname, system clock or TLS interception without weakening verification |
| DNS_FAILED / CONNECTION_TIMEOUT / CONNECTION_REFUSED / NETWORK_FAILED | Failure in this PHP process's name resolution/network/startup handshake |
| DATABASE_NOT_FOUND / ACCESS_DENIED / ENDPOINT_UNAVAILABLE | Incorrect endpoint/database selection, denied access or unavailable compute |
| CONNECTION_FAILED_UNCLASSIFIED | No known native signature matched; the diagnostic deliberately does not guess a cause or print raw driver text |
| QUERY_FAILED | A connection opened, but SELECT 1 failed |

The original connection catch discarded PDO's error entirely, leaving every cause as the same generic 503. It now classifies native errors in memory, discards them and retains only allowlisted text in ConnectionFailure; HTTP responses and logs remain generic.

During the follow-up on the current local configuration, the command reported **AUTHENTICATION_FAILED**. All eight variables came from the root file without differing process overrides, password_passed_unchanged was true, and the CA bundle contained 118 PEM certificates with a parseable first certificate. The diagnosis is authentication rejection by the selected Neon endpoint. It does not establish whether the role, password or endpoint/branch selection is the mismatched value, and it does not change any of them.

## Compatibility with the existing database

The existing [database handoff](../database/README.md) and [schema](../database/schema.sql) remain unchanged. The connection uses exception mode, associative fetches, native prepared statements, a bounded connection timeout and no persistent PDO sessions. Username/password are passed separately from the DSN. TLS parameters are passed directly to PDO_PGSQL/libpq; see [the PHP connection documentation](https://www.php.net/manual/en/ref.pdo-pgsql.connection.php).

The health probe uses only SELECT 1: success confirms connectivity, authentication and a successful query, not the presence of application tables or their grants. No schema search_path is changed. Future table queries must explicitly use voltix.users, voltix.products, etc., and future writes must follow the existing READ COMMITTED/posting contract. Application role/permission enforcement, transaction endpoints and authentication belong to later parts.

Use the direct Neon endpoint initially. A pre-existing pooled endpoint may also be configured: the code does not rely on session SET statements, persistent connections or temporary tables. No database or schema setup should be run for Part 1; in particular, do not run schema.sql, seed.sql or verify.sql as a backend check.

## Initial Part 1 validation

On **2026-12-07**, repository inspection, static source checks, secret-ignore checks and change-scope checks were performed. No database command or SQL script was executed and no database credentials were requested, printed or written. No local .env was created.

PHP/Composer were not available on PATH or in the common installation directories, and WSL was not installed. Attempts to obtain an official temporary PHP CLI failed because this shell could not resolve the official PHP download hosts. Therefore **PHP lint, the supplied offline tests, HTTP execution, a successful SELECT 1 and a real Neon TLS handshake were not executed here**. Run the commands above once PHP and your private configuration are available. The implementation has no Composer dependency.

No tables, SQL files, frontend files, branches, commits or remote Git state were changed. Only .gitignore and the new backend/configuration-template files are part of this change.

## Follow-up diagnostic validation

The running PHP executable was subsequently found at the user-profile php/php.exe location. On PHP **8.4.28**, all **10 PHP files linted successfully** and **94 offline checks passed**, including root-file anchoring, both password quote styles, override metadata, error-category mapping, discarded native errors and the generic public 503 response. The read-only diagnostic was executed against the current private configuration and returned the authentication failure described above. Live HTTP checks confirmed the exact generic JSON envelopes for health (503), the private diagnostic URL (404), and an unsupported health method (405). No successful SELECT 1 is claimed while those SQL credentials are rejected. The private .env was not edited, no TLS setting was weakened, and no SQL setup/verification script was run.
