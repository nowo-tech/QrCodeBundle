# Configuration

Root key: `nowo_qr_code`.

## Table of contents

- [Profiles (REQ-CFG-001)](#profiles-req-cfg-001)
- [Database overrides (optional)](#database-overrides-optional)
  - [Profiles from your own service (1.13)](#profiles-from-your-own-service-113)
  - [Selecting a profile](#selecting-a-profile)
- [Admin Web UI (layout and CSS)](#admin-web-ui-layout-and-css)
  - [Flat legacy config (BC)](#flat-legacy-config-bc)
- [`error_correction`](#error_correction)
- [`url_allowlist`](#url_allowlist)
  - [Env ceiling for database and provider profiles (1.16)](#env-ceiling-for-database-and-provider-profiles-116)
- [Runtime settings (REQ-RUNTIME-004)](#runtime-settings-req-runtime-004)
- [Container parameters](#container-parameters)
- [Twig template overrides (REQ-TWIG-001)](#twig-template-overrides-req-twig-001)

## Profiles (REQ-CFG-001)

Canonical shape: `default_profile` + `profiles`. Each profile is a complete settings block (`size`, `margin`, `error_correction`, `url_allowlist`).

```yaml
# config/packages/nowo_qr_code.yaml
nowo_qr_code:
    default_profile: default
    profiles:
        default:
            size: 300                 # pixels (64–1024)
            margin: 10                # quiet zone (0–64)
            error_correction: high    # low | medium | quartile | high
            url_allowlist: []         # optional; empty = any http(s) URL
        compact:
            size: 128
            margin: 2
            error_correction: medium
            url_allowlist:
                - example.com
```

- `default_profile` **must** be a key under `profiles` (compile-time validation).
- Runtime APIs accept an optional profile name; omitted/`null` uses `default_profile`.

## Database overrides (optional)

Disabled by default. When enabled, Doctrine rows in `qr_code_profile` override YAML **by profile name** (replace for that name). New DB-only names are also valid at runtime. Since 1.16 a row's `url_allowlist` can only **narrow within the env ceiling** when `url_allowlist_required` is `true` or `url_allowlist_ceiling` is set (see [Env ceiling](#env-ceiling-for-database-and-provider-profiles-116)).

```yaml
nowo_qr_code:
    use_database_config: true
    doctrine:
        table_prefix: ''          # optional; e.g. app_ → app_qr_code_profile
        entity_manager: null      # 1.12.0+: dedicated manager for QrCodeProfileConfig; null = the default manager
    security:
        access_roles: [ROLE_ADMIN]
        allow_unauthenticated: false
    default_profile: default
    profiles:
        default:
            size: 300
            margin: 10
            error_correction: high
            url_allowlist: []
```

| Key | Default | Meaning |
| --- | --- | --- |
| `use_database_config` | `false` | When `true`, loads Doctrine services + admin CRUD; requires `doctrine/orm` ^3.7 |
| `profile_provider` | `null` | Since 1.13.0. Service id of your `Nowo\QrCodeBundle\Config\QrCodeProfileProviderInterface`: its profiles override the YAML ones exactly like database rows do, without Doctrine (see [Profiles from your own service](#profiles-from-your-own-service-113)). Exclusive with `use_database_config`. |
| `doctrine.table_prefix` | `''` | Prefixed onto table `qr_code_profile` |
| `doctrine.entity_manager` | `null` | Since 1.12.0. Dedicated entity manager for `QrCodeProfileConfig`. The entity is mapped on that manager only (removed from every other one, including `auto_mapping` and a default metadata driver such as DoctrineBundle 3.4 `auto_discover_entities`; fixed in Unreleased), the admin reads and writes through it, and on every main request the bundle resets it when a failed flush left it closed (FrankenPHP worker mode without kernel reset) and detaches stale profile rows from it. Other managers of the host, closed or open, are never touched. The build fails when the manager does not exist. `null`: the default manager, as before. |
| `conflict_response.status` | `null` | Since 1.15. Status of a lock conflict on the admin routes: `409` (default) or `503`. `null` follows `nowo_transaction_doctrine.conflict_response`, else 409. See [CONCURRENCY.md](CONCURRENCY.md). |
| `conflict_response.retry_after` | `null` | Since 1.15. `Retry-After` seconds of a `CONFLICT_001` answer. `null` follows transaction-doctrine, else 1. |
| `conflict_response.commit_tracking` | `bundle` | Since 1.15. Commits counted for `CONFLICT_002`: `bundle` (the connection of the bundle's entity manager only), `all` (every Doctrine connection) or `off`. Ignored when transaction-doctrine's `commit_detection` is on (its ledger is reused). |
| `security.access_roles` | `[ROLE_ADMIN]` | Roles allowed to use `/admin/qr-code-profiles`. Empty list = **deny everyone** (fail-closed); use `allow_unauthenticated` to open it |
| `security.allow_unauthenticated` | `false` | Open admin (demo/dev only) |
| `security.access_checker` | `null` | Optional custom `QrCodeAccessCheckerInterface` service id |

**Setup**

1. `composer require doctrine/orm doctrine/doctrine-bundle symfony/form symfony/validator`
2. Set `use_database_config: true`
3. Create schema for `qr_code_profile` (apply `table_prefix` if configured)
4. Ensure routes import `@NowoQrCodeBundle/Resources/config/routing.yaml` (the Flex recipe does). It loads the admin
   routes only while `use_database_config` is `true`; otherwise it imports nothing and `/admin/qr-code-profiles` is a 404.
5. Open `/admin/qr-code-profiles` — use **Import from YAML** or create rows manually
6. Protect the admin path in the host firewall (required when `allow_unauthenticated` is `false`; SecurityBundle is enforced at compile time):

```yaml
# config/packages/security.yaml
security:
    access_control:
        - { path: ^/admin/qr-code-profiles, roles: ROLE_ADMIN }
```

**FrankenPHP worker mode:** with `use_database_config: true`, the bundle does not rely on Doctrine `kernel.reset`. Render uses array hydration; `ClosedEntityManagerSubscriber` recovers a closed EntityManager and detaches managed profile rows on each main request. See [FRANKENPHP-WORKER-AUDIT.md](FRANKENPHP-WORKER-AUDIT.md).

**Merge rules**

| Situation | Result |
| --- | --- |
| Flag off | YAML only (table unused) |
| Flag on, no DB row for name | YAML profile |
| Flag on, DB row with same name | **DB wins** (replace; since 1.16 its `url_allowlist` narrows within the env ceiling when the ceiling is enforced) |
| Flag on, DB-only name | DB profile (ceiling: the YAML `default_profile` allow-list) |

### Profiles from your own service (1.13)

`profile_provider` names a host service implementing `QrCodeProfileProviderInterface` (`find(string $name):
?QrCodeProfile`, `names(): list<string>`). Unlike database rows it does **not** merge with YAML: it is the only
profile source, and it **fails closed** — a name it returns `null` for (an unknown tenant, a lookup that failed
softly) throws `InvalidQrProfileException` instead of falling back to a YAML profile whose allow-list may be wider
(audit LR-Q-L1). The YAML `profiles` stay required by the configuration tree but are not used at runtime. Every profile
it returns must respect the YAML bounds (`size` 64–1024, `margin` 0–64), or the render throws (audit LR-Q-L2; the same
check applies to database rows). Per-tenant or settings-store profiles need no Doctrine and no bundle table. It is called on every render: resolve per call, keep no request state in the service
(FrankenPHP worker mode). `use_database_config` must stay `false` (the two are exclusive), so there is no admin UI.

```yaml
nowo_qr_code:
    profile_provider: App\Infrastructure\Qr\TenantQrProfiles
    default_profile: default
    profiles:
        default: { size: 300, margin: 10, url_allowlist: ['example.com'] }   # required by the tree, unused at runtime
```

Since 1.13 the `QrCodeProfileConfig` entity is mapped only when DoctrineBundle is configured or `use_database_config`
is on, so a host without DoctrineBundle boots even when `doctrine/orm` is installed (before, the mapping pass failed
with "Could not find the manager name parameter").

### Selecting a profile

| Surface | How |
| --- | --- |
| PHP | `QrCodeService::createDataUri($content, ?string $profile = null)` |
| PHP | `QrCodeService::createDataUriForUrl($url, ?string $profile = null)` |
| Twig | `qr_code_data_uri(content, profile|null)` |
| Twig | `qr_code_for_url(url, profile|null)` |

```php
$qrCodeService->createDataUri('EVENT-42', 'compact');
$qrCodeService->createDataUriForUrl('https://example.com/pass', 'compact');
```

```twig
<img src="{{ qr_code_data_uri('Hello', 'compact') }}" alt="QR">
<img src="{{ qr_code_for_url(downloadUrl, 'compact') }}" alt="QR">
```

## Admin Web UI (layout and CSS)

Admin CRUD pages (when `use_database_config` is enabled) follow the UiKit page contract (REQ-UI-003): they extend the
UiKit list / form scaffolds, fed by view models, inside **`nowo_ui_kit.layouts.admin`** (your host layout or a one-file
bridge) and themed once through **`nowo_ui_kit.theme`** / **`nowo_ui_kit.css_framework`**. Pages, data blocks and view
models: [TEMPLATES.md](TEMPLATES.md).

| Key | Default | Meaning |
| --- | --- | --- |
| `web_ui.layout_template` | `null` | Layout the admin pages extend. `null` = `nowo_ui_kit.layouts.admin`. A 1.x layout (no UiKit canonical blocks, renders `body`) is wrapped in a deprecated bridge; the removed 1.x default `@NowoQrCodeBundle/admin/layout.html.twig` maps to `null` |
| `web_ui.templates.<page>` | `{}` | Per-page template override, pages `index` and `form` (unknown ids fail the container compilation). Extend `@!NowoQrCodeBundle/admin/<page>.html.twig` and override a data block |
| `web_ui.css_framework` | `null` | **Deprecated since 1.11**: set `nowo_ui_kit.css_framework`. When set (and the host did not set `nowo_ui_kit.css_framework`) it is copied there (`bootstrap` → `bootstrap5`) |
| `web_ui.list_page_size` | `50` | Profiles per page on the admin list (`?page=N`, 1–500) (REQ-PERF-001) |

```yaml
nowo_ui_kit:
    css_framework: bootstrap5
    layouts:
        admin: 'layouts/admin.html.twig'   # host layout rendering the UiKit canonical blocks (or a bridge)

nowo_qr_code:
    web_ui:
        layout_template: null              # null = nowo_ui_kit.layouts.admin
        list_page_size: 50
        # templates: { index: 'admin/qr/index.html.twig' }
```

**Host integration**

1. Set `nowo_ui_kit.layouts.admin` once (a layout that renders the UiKit canonical blocks — `nowo_ui_page_header`,
   `nowo_ui_flashes`, `nowo_ui_content`, `nowo_ui_modals`, … — e.g. one that `use`s `@NowoUiKit/layout/_bridge.html.twig`).
2. Theme `nowo_ui_kit.theme` (classes, attributes, partials, tokens) once; per-bundle exceptions go under
   `nowo_ui_kit.theme.bundles.NowoQrCodeBundle`.
3. The admin labels come from the `NowoQrCodeBundle` translation domain (en, es, fr, it, pt, de, nl); override keys in
   `translations/NowoQrCodeBundle.<locale>.yaml` (REQ-I18N-001).
4. The admin fails closed without CSRF protection: with `use_database_config: true` the container refuses to compile
   unless `framework.csrf_protection` and `framework.form.csrf_protection` are enabled (`symfony/security-csrf`).

### Flat legacy config (BC)

Options at the root without a `profiles` map are normalized into `profiles.<default_profile>`:

```yaml
nowo_qr_code:
    size: 300
    margin: 10
    error_correction: high
    url_allowlist: []
```

Equivalent to `default_profile: default` with a single `profiles.default` entry.

## `error_correction`

Must be one of: `low`, `medium`, `quartile`, `high` (default `high`). Invalid values fail configuration processing at compile time. The same values are modeled by `Nowo\QrCodeBundle\Enum\QrErrorCorrection`.

## `url_allowlist`

Used by `QrCodeService::createDataUriForUrl` and Twig `qr_code_for_url` **for the selected profile**.

| Pattern form | Behaviour |
| --- | --- |
| Empty list | Any `http`/`https` URL with a host is allowed |
| Host name (no `/`) | Exact host **or** subdomain (e.g. `example.com` matches `cdn.example.com`, **not** `evil-example.com`) |
| Contains `/` | `[scheme://]host[:port]/path-prefix` on the **parsed** URL: host exact or subdomain, scheme/port when given, URL path starts with the pattern path. Empty host (e.g. `/wallet/`) = that path prefix on any host. Paths with dot segments (`..`, `.`) never match. |
| Starts with `#` (`#…#`) | PCRE applied to the parsed **host only** (e.g. `#^(cdn\|img)\.example\.com$#`). A `/` in the pattern is rejected: hosts never contain `/` |
| Starts with `url#` (`url#^…#`) | Explicit opt-in: PCRE applied to the **full URL**. Must be anchored at the start (`url#^https://cdn\.example\.com/#`); an unanchored one is rejected at configuration time and never matches at render time |

Regex patterns (`#…#`, `url#…#`) are validated when the configuration is processed and when the admin form is
submitted: they must compile and may not nest quantifiers (catastrophic backtracking). Prefer anchored regexes
(`^…$`): an unanchored host regex such as `#good\.com#` also matches `good.com.evil.tld`.

> **Changed in 1.11.0 (security):** `#…#` regexes used to be tried against the host **and then the full URL**, so
> `#good\.com#` allowed `https://evil.tld/?x=good.com`. They now match the host only; use `url#^…#` for full-URL
> regexes. See [UPGRADING](UPGRADING.md#to-1150).

Only `http` and `https` schemes are accepted. Schemes such as `javascript:` and `data:` are always rejected.

`url_allowlist_required` (default `false`): when `true` (Flex recipe `when@prod`), compilation fails if the **default** profile allowlist is empty or only the Flex placeholder `example.com` / `www.example.com`. Set real hosts before deploying.

### Env ceiling for database and provider profiles (1.16)

Database rows (`use_database_config`) and `profile_provider` profiles carry their own `url_allowlist`. Before 1.16 it
**fully replaced** the YAML allow-list of the same name, so a QR-profile admin could store `com`, `#.#` or
`url#^https?://#` and allow any host (audit ZJV-Q1). Since 1.16 the env/YAML allow-list is a **ceiling**: a database or
provider profile can only **narrow within it**.

| Key | Type | Default | Meaning |
| --- | --- | --- | --- |
| `url_allowlist_ceiling` | list of patterns | `[]` | Env-only. Patterns every QR URL must also match, whatever the database or the provider says. Same syntax as `url_allowlist`. Empty = the YAML `url_allowlist` of the profile with the same name, else the one of `default_profile` (for names only the database or the provider knows). |

The ceiling is enforced when `url_allowlist_required` is `true` **or** `url_allowlist_ceiling` is not empty. Then
`createDataUriForUrl()`, the `qr_code_for_url` Twig helper and the `NowoQrCode` component accept a URL only when it
matches **both** `QrUrlPolicy(ceiling)` **and** `QrUrlPolicy(resolved profile url_allowlist)` (an AND check):

- a catch-all row (`#.#`, a bare TLD such as `com`, `url#^https?://#`) is capped by the ceiling;
- a narrower row (`shop.example.com` under a `example.com` ceiling) works and is the only effect a row can have;
- with `url_allowlist_required: true` and an **empty ceiling** (the YAML profile of that name has no allow-list, no
  `url_allowlist_ceiling`), every URL QR code of that profile fails closed with `InvalidQrUrlException`.

The ceiling is looked up by the **requested** profile name, never by the name a row or a provider returns, and is never
read from the database. With neither `url_allowlist_required` nor `url_allowlist_ceiling` (the default), behaviour is
unchanged: the database or provider profile replaces the YAML one.

```yaml
when@prod:
    nowo_qr_code:
        url_allowlist_required: true
        url_allowlist_ceiling: ['example.com', 'cdn.example.org']   # optional; else the YAML profile allow-lists
```

## Runtime settings (REQ-RUNTIME-004)

Every key of `nowo_qr_code`, classified per REQ-RUNTIME-004 rule 6. No key is read from
`.env` at compile time with a `%env()%` decision. The bundle needs no new provider port: the only values worth editing
at runtime are the **profiles**, and they already have one — `QrCodeProfileProviderInterface`, served by the bundle's
Doctrine table (`use_database_config`) or by a host service (`profile_provider`). Both are read on every render (no
memo, FrankenPHP worker safe) and every value they return is clamped by the bundle (`size` 64–1024, `margin` 0–64,
`error_correction` enum, `url_allowlist` patterns validated and capped by the env ceiling).

| Key | Type | Default | Secret | Env-only | Why |
| --- | --- | --- | --- | --- | --- |
| `profiles.<name>.size` | int | `300` | no | no (profile store) | DB-capable through the profile store; clamped 64–1024 |
| `profiles.<name>.margin` | int | `10` | no | no (profile store) | DB-capable through the profile store; clamped 0–64 |
| `profiles.<name>.error_correction` | enum | `high` | no | no (profile store) | DB-capable through the profile store; enum-checked |
| `profiles.<name>.url_allowlist` | list | `[]` | no | **yes (security control)** | The YAML value is the env ceiling; a profile-store value can only narrow within it (since 1.16) |
| `url_allowlist_required` | bool | `false` | no | **yes (security control)** | Fails closed on an empty allow-list or ceiling |
| `url_allowlist_ceiling` | list | `[]` | no | **yes (security control)** | Since 1.16; caps every database / provider allow-list |
| `default_profile` | string | `default` | no | yes (compile time) | Validated against `profiles` when the container is built |
| `profile_provider` | service id | `null` | no | yes (bootstrap) | Wires a service |
| `use_database_config` | bool | `false` | no | yes (bootstrap) | Decides whether the table, the mapping and the admin routes exist |
| `doctrine.table_prefix` | string | `''` | no | yes (bootstrap) | Table name / mapping, needed before the database |
| `doctrine.entity_manager` | string | `null` | no | yes (bootstrap) | Mapping and wiring |
| `security.access_roles` | list | `[ROLE_ADMIN]` | no | **yes (security control)** | Who may edit the profiles |
| `security.access_checker` | service id | `null` | no | **yes (security control)** | Wires a service |
| `security.allow_unauthenticated` | bool | `false` | no | **yes (security control)** | Opens the admin |
| `web_ui.layout_template` | string | `null` | no | yes (compile time) | Template wiring |
| `web_ui.templates` | map | `{}` | no | yes (compile time) | Template wiring, validated at build |
| `web_ui.css_framework` | enum | `null` | no | yes (compile time) | Deprecated, copied into UiKit at build |
| `web_ui.list_page_size` | int | `50` | no | yes (compile time) | Admin UI tuning, no operational need to change it at runtime |
| `conflict_response.status` | int | `null` | no | yes (compile time) | Error-handling wiring shared with transaction-doctrine |
| `conflict_response.retry_after` | int | `null` | no | yes (compile time) | Same |
| `conflict_response.commit_tracking` | enum | `bundle` | no | yes (bootstrap) | Decides which DBAL middleware is registered |

The bundle owns no secret and calls no outbound URL (rules 7 and 8 do not apply). The URL allow-list is a security
control (rule 6): its env/YAML value can never be widened from the database or a provider (rule 9, fail closed).

## Container parameters

| Parameter | Meaning |
| --- | --- |
| `nowo_qr_code.default_profile` | Default profile name |
| `nowo_qr_code.profiles` | Full profiles map |
| `nowo_qr_code.size` / `margin` / `error_correction` / `url_allowlist` | Convenience mirrors of the **default** profile |
| `nowo_qr_code.web_ui.layout_template` | Admin layout override (`null` = `nowo_ui_kit.layouts.admin`) |
| `nowo_qr_code.web_ui.templates` | Per-page template overrides (`index`, `form`) |
| `nowo_qr_code.web_ui.css_framework` | Deprecated: normalized `web_ui.css_framework` (`bootstrap` → `bootstrap5`), `null` when unset |

Twig globals `nowo_qr_code_layout_template` and `nowo_qr_code_css_framework` (`custom` when unset) are **deprecated
since 1.11**: the pages no longer read them (REQ-UI-003); they are removed in 2.0.

## Twig template overrides (REQ-TWIG-001)

Namespace: **`NowoQrCodeBundle`**. Freeze rule, upgrade-safe alternatives, recovery procedure and the full subpath
table: [TEMPLATES.md](TEMPLATES.md#overriding-templates-req-twig-001).
