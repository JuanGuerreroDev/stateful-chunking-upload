# Security Policy

## Supported Versions

Security fixes are provided for the latest stable release line. Please make sure
you are on the most recent version before reporting an issue.

| Version | Supported          |
| ------- | ------------------ |
| 1.x     | :white_check_mark: |
| < 1.0   | :x:                |

Use **1.0.1 or later**. It is the first release that Composer refuses to install
next to a `symfony/http-foundation` affected by CVE-2026-149603, a flaw in how
Symfony builds uploaded files from multipart requests.

## Reporting a Vulnerability

**Please do not report security vulnerabilities through public GitHub issues,
pull requests, or discussions.**

Instead, [report them privately on GitHub](https://github.com/JuanGuerreroDev/stateful-chunking-upload/security/advisories/new).
You can also reach that form from the **Security** tab of this repository, under
**Report a vulnerability**.

This opens a private channel visible only to the maintainer, so the issue can be
triaged and fixed before any public disclosure.

### What to include

To help reproduce and assess the issue quickly, please provide:

- A clear description of the vulnerability and its impact.
- The affected version(s) and, if relevant, the Laravel and PHP versions.
- Step-by-step instructions or a minimal proof of concept to reproduce it.
- Any relevant configuration (cache store, storage disk, route setup).

### What to expect

- **Acknowledgement** of your report within a few days.
- An initial assessment and, where confirmed, a plan and rough timeline for a fix.
- A released patch and a published advisory once the fix is available, crediting
  you if you wish.

Please give us a reasonable window to address the issue before any public
disclosure. Thank you for helping keep this package and its users safe.

## Secure Deployment

### Run a patched PHP

Upload endpoints are directly exposed to flaws in how PHP parses requests, and
this package cannot patch the interpreter under it. Composer's `"php": "^8.2"`
constraint is a compatibility floor, not a security one: it accepts vulnerable
builds.

As of the PHP security releases of 17 December 2026, run at least:

| Branch | Minimum version | Security support ends |
| ------ | --------------- | --------------------- |
| 8.2    | 8.2.37          | 31 December 2026      |
| 8.3    | 8.3.38          | 31 December 2027      |
| 8.4    | 8.4.29          | 31 December 2028      |
| 8.5    | 8.5.14          | 31 December 2029      |

This table ages. Check the [PHP security advisories](https://github.com/php/php-src/security/advisories)
and the [supported versions](https://www.php.net/supported-versions.php) for the
current state. If your distribution backports fixes, follow its own version
numbers instead.

These fixes matter for an upload endpoint in particular:

- [CVE-2026-109618](https://github.com/php/php-src/security/advisories/GHSA-w8hw-w9fx-j79w)
  and [CVE-2026-109619](https://github.com/php/php-src/security/advisories/GHSA-6wmf-4rv5-p3rp):
  unauthenticated remote code execution, reachable through multipart parsing and
  session upload progress. An attack can run before any application code, so
  neither this package nor your middleware can stop it.
- [CVE-2024-8928](https://github.com/php/php-src/security/advisories/GHSA-626f-5vcj-8h2p):
  aborted requests leave temporary upload files behind until the disk fills.

Restart every PHP worker after upgrading. If you cannot upgrade yet, follow the
mitigations in those advisories; they reduce exposure but do not replace the
update.

### Limit the request size

Each upload request carries a single chunk, 2 MB by default, never the whole
file. You can therefore keep the limits low even for multi-gigabyte uploads:

- Set `upload_max_filesize` a little above `STATEFUL_CHUNKING_UPLOAD_SIZE_BYTES`,
  and `post_max_size` a little above that. For the default chunk size, 4M and 8M
  are enough.
- Keep both well below `memory_limit`.
- Enforce a matching body size limit in your web server or proxy.
- Set `session.upload_progress.enabled=0` in `php.ini` or the FPM pool. This
  package does not use it.

### Authenticate the endpoints

The package does not authenticate callers. By default it publishes its five
endpoints under `/api/chunks` with the `api` middleware group, which
authenticates nobody.

- **If you keep the automatic routes**, add a guard to `routes.middleware` in
  `config/stateful-chunking-upload.php`, for example `['api', 'auth:sanctum']`.
- **If you mount them yourself** with `StatefulChunking::routes()` (not available
  in 1.0.x), also set `STATEFUL_CHUNKING_UPLOAD_ROUTES_ENABLED=false`. Otherwise
  the unauthenticated copy stays published next to yours.

Check the result with `php artisan route:list`, and confirm that an anonymous
`POST` to the `initiate` endpoint returns `401` or `403`.

Without a guard, callers are identified by IP address. Everyone behind the same
proxy or NAT then counts as one owner and shares its sessions and rate limits, so
always authenticate multi-tenant applications.

### Other settings

- **Schedule `stateful-chunking-upload:clear-stale`**, for example hourly.
  Abandoned uploads stay on disk until it runs. See
  [ADR-0004](docs/decisions/0004-staged-chunk-lifecycle-and-garbage-collection.md).
- **Use a private storage disk** for staged files.
- **Keep `STATEFUL_CHUNKING_UPLOAD_EXPOSE_SERVER_PATHS=false`**, the default, and
  `APP_DEBUG=false` in production.
- **Restrict CORS** in your application's `config/cors.php` to the origins that
  upload files.
