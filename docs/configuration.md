# Configuration

The keys in `config/einvoicing.php`, how to adapt a built-in driver to your partner, and why credentials cannot change at runtime.

Publish the file with `php artisan vendor:publish --tag=einvoicing-config`. It declares the networks, the country-to-network routing table and the default format. Credentials come from the environment.

```php
'networks' => [
    'peppol' => [
        'driver' => 'peppol',
        'base_url' => env('PEPPOL_BASE_URL'),
        'token' => env('PEPPOL_API_TOKEN'),
        'paths' => ['send' => '/documents', 'status' => '/documents/{id}/status', 'inbound' => '/inbound'],
        'status_map' => [],   // map partner status strings -> LifecycleStatus values
    ],
    'fr_pdp' => ['driver' => 'fr_pdp', 'base_url' => env('FR_PDP_BASE_URL'), 'token' => env('FR_PDP_API_TOKEN')],
    'sandbox' => ['driver' => 'null'],
],

'routing' => [
    'FR' => 'fr_pdp',
    'BE' => 'peppol',
    'NL' => 'peppol',
    // ...
],

'fallback' => env('EINVOICING_FALLBACK_NETWORK'), // null => unmatched countries throw
```

`default_format` must be `ubl`, `cii` or `facturx`, in lower case. A routing entry or a `fallback` must be a network key or `null` (no route, no fallback). Any other value raises `EInvoicingException` the first time the package is used.

HTTP drivers read `base_url`, `token`, `auth`, `timeout`, `headers`, `verify`, `paths` and `status_map`. A setting that cannot be read as the type it needs raises `InvalidDriverConfig`. Environment strings such as `"120"` and `"false"` are understood.

## The configuration is read once per container

You cannot supply per-tenant credentials by changing the configuration at runtime.

The package copies the `einvoicing` configuration the first time it is resolved in a container. Each network driver is built once per key from that copy. Changing the configuration afterwards does nothing for that container:

- `config(['einvoicing.networks.peppol.token' => ...])` before a second `send()` still sends the first token.
- `EInvoice::networks()->forget('peppol')` rebuilds the driver from the same copy, not from the new configuration.
- The same goes for `routing`, `fallback` and `default_format`.

A queue worker (`queue:work`) keeps one container for every job it runs. Every tenant would send with the credentials of the first one resolved.

Instead, declare one network key per set of credentials and pick it with `networkKey` or a routing override. Or register your own driver.

## Adapting a built-in driver to your partner

`PeppolDriver` and `FrPdpDriver` speak a small, neutral REST shape. To point them at your access point or PDP, override `paths` and, where the vocabulary differs, `status_map`. No code is needed:

```php
'peppol' => [
    'driver' => 'peppol',
    'base_url' => env('PEPPOL_BASE_URL'),
    'token' => env('PEPPOL_API_TOKEN'),
    'timeout' => env('PEPPOL_TIMEOUT', 30),
    'paths' => [
        'send' => '/v2/outbound',
        'status' => '/v2/messages/{id}',
        'inbound' => '/v2/inbound',
    ],
    'status_map' => [
        'in_progress' => 'in_transit',
        'done' => 'delivered',
    ],
],
```

A missing or empty `token` is refused, because an unauthenticated request is rejected without a reason you can act on. If your partner authenticates another way (mutual TLS, a signed header), declare it and configure no token:

```php
'peppol' => [
    'driver' => 'peppol',
    'base_url' => env('PEPPOL_BASE_URL'),
    'auth' => 'none',
    'headers' => ['X-Api-Signature' => env('PEPPOL_SIGNATURE')],
],
```
