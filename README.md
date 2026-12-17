<a href="https://vimatech.io/open-source">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="https://vimatech.io/packages/header/laravel-einvoicing/dark.webp">
    <img alt="Laravel E-Invoicing" src="https://vimatech.io/packages/header/laravel-einvoicing/light.webp">
  </picture>
</a>

# Structured e-invoices for Laravel, with no third-party library

[![CI](https://github.com/vimatech-io/laravel-einvoicing/actions/workflows/ci.yml/badge.svg)](https://github.com/vimatech-io/laravel-einvoicing/actions/workflows/ci.yml)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/vimatech/laravel-einvoicing.svg)](https://packagist.org/packages/vimatech/laravel-einvoicing)
[![Total Downloads](https://img.shields.io/packagist/dt/vimatech/laravel-einvoicing.svg)](https://packagist.org/packages/vimatech/laravel-einvoicing)
[![License](https://img.shields.io/packagist/l/vimatech/laravel-einvoicing.svg)](https://packagist.org/packages/vimatech/laravel-einvoicing)

Build an invoice once, turn it into a Peppol BIS Billing 3.0 (UBL) or EN 16931 CII XML document, and send it through the network you choose. A network is a Peppol access point, a French PDP (an approved invoicing platform) or your own driver. Routing is per country.

## Why Laravel E-Invoicing?

- The XML is built by the package itself, with PHP's `ext-dom`. It uses no UBL, CII or PDF library.
- Network calls use Laravel's HTTP client. The package has no other runtime dependency.
- You build one neutral invoice object. No format or vendor concept leaks into your application.
- The invoice is checked before anything is rendered or sent.

```
CanonicalInvoice ──► format generator ──► GeneratedDocument
       │              (Ubl / Cii / FacturX)
       │
       └──► router (by country) ──► network driver ──► DispatchResult
                                    (Peppol / FrPdp / Null / Fake / yours)
```

## Features

| Feature | Supported |
|---|---|
| Peppol BIS Billing 3.0 (UBL invoice and credit note) | Yes |
| EN 16931 CII | Yes |
| Factur-X (PDF/A-3) | No, it throws `NotImplemented` |
| One neutral invoice model (`CanonicalInvoice`) | Yes |
| Validation before rendering or sending, with one message per problem | Yes |
| Money is never rounded silently | Yes |
| Peppol, French PDP, null and fake drivers | Yes |
| Your own driver | Yes |
| Per-country routing, with a fallback and a per-tenant override | Yes |
| Receiving inbound documents | Yes |
| Lifecycle events | Yes |
| Document-level allowances and charges | No |
| Multi-currency VAT accounting | No |

## Requirements

- PHP 8.3, 8.4 or 8.5
- Laravel 12 or 13
- Extensions: `ext-dom`, `ext-mbstring`

## Installation

```bash
composer require vimatech/laravel-einvoicing
```

Publish the config if you want to edit it:

```bash
php artisan vendor:publish --tag=einvoicing-config
```

## Upgrading

Version 2.5.0 drops Laravel 11 and refuses more invoices than 2.4 did. Some rendering also changed. Read the [2.5.0 entry in the changelog](https://github.com/vimatech-io/laravel-einvoicing/blob/main/CHANGELOG.md) before you update.

## Quick start

Build an invoice, generate the XML, send it.

```php
use Vimatech\EInvoicing\Dtos\{CanonicalInvoice, Party, LineItem, TaxBreakdown};
use Vimatech\EInvoicing\Enums\Format;
use Vimatech\EInvoicing\Facades\EInvoice;

$invoice = new CanonicalInvoice(
    number: 'INV-2024-0001',
    issueDate: new DateTimeImmutable('2024-01-15'),
    currency: 'EUR',
    seller: new Party(
        name: 'Acme Trading Ltd.',
        countryCode: 'BE',
        endpointId: '0123456789',
        endpointScheme: '0208',
        vatId: 'BE0123456789',
        legalRegistrationId: '0123456789',
        legalRegistrationScheme: '0208',
        street: 'Main street 1',
        city: 'Brussels',
        postalZone: '1050',
    ),
    buyer: new Party(
        name: 'Globex NV',
        countryCode: 'BE',
        endpointId: '9876543210',
        endpointScheme: '0208',
        vatId: 'BE9876543210',
        street: 'Market square 9',
        city: 'Antwerp',
        postalZone: '2000',
    ),
    lines: [new LineItem(id: '1', name: 'Laptop computer', quantity: 5.0, netPrice: 200.0, lineExtensionAmount: 1000.0, taxCategory: 'S', taxPercent: 21.0)],
    taxBreakdowns: [new TaxBreakdown(category: 'S', percent: 21.0, taxableAmount: 1000.0, taxAmount: 210.0)],
    dueDate: new DateTimeImmutable('2024-02-14'),
    buyerReference: 'PO-98765',
);

$document = EInvoice::format(Format::Ubl)->generate($invoice);
$document->save('/path/to/INV-2024-0001.xml');

$result = EInvoice::send($invoice); // routed by the buyer's country
$result->successful();              // bool
```

`send()` renders the invoice again and uses the format set in `einvoicing.default_format`. The sections below explain each step.

## Building an invoice

`CanonicalInvoice` is the only model you build. It knows nothing about formats or networks.

You do not pass the document totals (line extension, tax exclusive, tax inclusive, payable). The package derives them from the lines and the VAT breakdowns.

Two `Party` fields need a word:

- `endpointId` is the party's Peppol electronic address, without its prefix. In EN 16931 this is business term BT-34 (seller) or BT-49 (buyer).
- `endpointScheme` is the code that says what kind of identifier `endpointId` is (for example `0208` for a Belgian enterprise number). The standard calls it the EAS scheme. It is written as the `schemeID` attribute.

### Precision and currency scale

Each value is rendered at the precision it carries. If its XML field cannot hold the value, the package refuses it. It does not round it.

| Field | Rendered as | Refused when |
|---|---|---|
| Amounts (BT-106 to BT-117, BT-131) | exactly 2 decimals | the value has a third decimal (EN 16931 rule `BR-DEC`) |
| Unit price (BT-146) | 2 to 6 decimals, trailing zeros trimmed | the value has a seventh decimal |
| VAT rate (BT-119, BT-152) | 2 to 4 decimals, trailing zeros trimmed | the value has a fifth decimal |
| Quantity (BT-129) and price base quantity (BT-149) | up to 6 decimals, trailing zeros trimmed, a whole number as `5.00` | never: rounded at the sixth decimal |

The message always names the business term. A BT number is the standard's code for one field of the invoice.

Floats built from exact decimals are read as those decimals: `0.1 + 0.2` renders as `0.30`.

Other refusals:

- A base quantity that is not greater than zero at six decimals. `0.0000004` is refused like `0`.
- A number that is not finite (`NAN`, `INF`) in any field. The message names the field.

#### Quantities

A prorated quantity (a third of a month) has no exact decimal form, so it is rounded, not refused.

The line net amount (BT-131) is then checked against the quantity as emitted, times the price, divided by the base quantity as emitted when there is one. A rounding that moves the line by more than 0.02 is refused (rule `PEPPOL-EN16931-R120`), in every currency. In yen, a line of 3 × 33.50 cannot be stated as 101.

#### Currencies with another scale

Derived totals and arithmetic checks are rounded at two decimals by default. For another scale, pass `amountDecimals`: the ISO 4217 minor unit of the currency, as you fixed it when issuing.

```php
new CanonicalInvoice(
    // ...
    currency: 'JPY',
    amountDecimals: 0, // 0 for JPY, 2 for EUR, 3 for TND; 0 to 4 accepted
);
```

`amountDecimals` governs the model, not the XML. A UBL or CII document still refuses an amount with a real third decimal, so a TND invoice of 1.235 cannot be emitted. A JPY invoice renders whole amounts as `1000.00`.

## Generating a document

```php
use Vimatech\EInvoicing\Facades\EInvoice;
use Vimatech\EInvoicing\Enums\Format;

$document = EInvoice::format(Format::Ubl)->generate($invoice);

$document->contents;        // the XML string
$document->mimeType;        // application/xml
$document->profile;         // the Peppol BIS Billing 3.0 customization identifier
$document->save('/path/to/INV-2024-0001.xml');
```

For CII, use `Format::Cii`.

### Credit notes

Set `typeCode: CanonicalInvoice::TYPE_CREDIT_NOTE`. The generator switches to the `CreditNote` root and `CreditedQuantity` for you.

To name the invoice a credit note corrects, use `precedingInvoiceReference` (EN 16931 group BG-3):

```php
use Vimatech\EInvoicing\Dtos\PrecedingInvoiceReference;

$creditNote = new CanonicalInvoice(
    // ...
    typeCode: CanonicalInvoice::TYPE_CREDIT_NOTE,
    precedingInvoiceReference: new PrecedingInvoiceReference(
        number: 'INV-2024-0001',                       // BT-25
        issueDate: new DateTimeImmutable('2024-01-15'), // BT-26, optional
    ),
);
```

It is written as `cac:BillingReference/cac:InvoiceDocumentReference` in UBL and `ram:InvoiceReferencedDocument` in CII.

EN 16931 makes this group optional, so the package does not require it. Some profiles do, including the French PDP rules: they reject a credit note without it.

The field is also valid on a standard invoice (type code `380`). There it points at the partial or pre-payment invoices that the final invoice completes.

### Validation

If a mandatory field is missing or the arithmetic does not balance, generation throws `InvalidInvoice` with the full list of problems:

```php
use Vimatech\EInvoicing\Exceptions\InvalidInvoice;

try {
    EInvoice::format(Format::Ubl)->generate($invoice);
} catch (InvalidInvoice $e) {
    $e->violations(); // ['BT-1: invoice number is required', ...]
}
```

The EN 16931 core rules run on every document. Which extra rules run depends on the format:

- `Format::Cii` carries the plain EN 16931 guideline identifier. It is checked against the core rules only.
- `Format::Ubl` carries the Peppol BIS Billing 3.0 customization identifier and adds the Peppol rules. Both parties need an electronic address. Rule `PEPPOL-EN16931-R003` needs a buyer reference (BT-10) or a purchase order reference (BT-13). The core rules make both optional, so a CII document does not need them.

To validate without generating anything:

```php
use Vimatech\EInvoicing\Enums\ValidationProfile;
use Vimatech\EInvoicing\Formats\Support\InvoiceValidator;

InvoiceValidator::assertConformsTo($invoice, ValidationProfile::PeppolBis);

(new InvoiceValidator)->violations($invoice); // EN 16931 core, as a list
```

Use `ValidationProfile::PeppolBis` on a CII document when you send it through Peppol. Use it too for a CIUS with the same requirement. A CIUS is a national or sector rule set built on top of EN 16931. For example, XRechnung enforces the buyer reference through `BR-DE-15`. Chorus Pro needs a service code or an engagement number for the public entities whose directory entry asks for one.

#### Arithmetic tolerances

The arithmetic runs at the currency's scale:

- A line net amount (BT-131) may differ from quantity × price by 0.02, in any currency (`PEPPOL-EN16931-R120`).
- A breakdown's VAT amount (BT-117) may differ from taxable × rate by two of the currency's smallest units. In a category that carries no VAT, it may not differ at all.
- A breakdown's taxable amount (BT-116) must equal the sum of its lines exactly.

#### Text fields

A blank optional value (`''`, or only spaces) counts as absent and emits no element. It does not satisfy a rule that requires the value: a blank `buyerReference` is not a buyer reference, and a blank `endpointId` is not an electronic address.

Text that is not valid UTF-8, or that holds a control character other than tab, line feed and carriage return, cannot be carried by XML 1.0. The package refuses it with an `InvalidInvoice` naming the field. It never strips it.

#### Where the native checks differ from the CEN artefacts

CEN publishes the official EN 16931 validation artefacts. The native checks differ from them in four places:

- The VAT amount check (`BR-CO-17`) allows two smallest units. The artefacts allow anything under one whole unit. A VAT amount computed by summing many rounded lines can be refused here and accepted there.
- The line net amount check (`PEPPOL-EN16931-R120`) also runs for CII. The artefacts do not check it there.
- A breakdown's taxable amount must match its lines exactly in both syntaxes. The CEN UBL binding of `BR-S-08` and the CII binding of `BR-E-08` allow a gap under one unit.
- A VAT breakdown that no line carries is refused, even with a zero taxable amount. The UBL artefacts accept it.

#### What is not checked natively

- Currency code lists (`BR-CL-03`).
- Electronic address schemes and payment means.
- The country prefix of a VAT identifier (`BR-CO-09`).
- The mandate reference that payment means `49` and `59` need (`PEPPOL-EN16931-R061`).
- The delivery information that category `K` needs (`BR-IC-11`, `BR-IC-12`). The model cannot carry it yet.

Run generated XML through the official [Peppol BIS / EN 16931 validator](https://ecosio.com/en/peppol-and-xml-document-validator/) or the CEN Schematron before production. The native validation is a fast pre-flight check. It does not replace them.

### Formats and scope

- UBL carries the Peppol BIS Billing 3.0 `CustomizationID` and the `ProfileID` `urn:fdc:peppol.eu:2017:poacc:billing:01:1.0`.
- CII carries the EN 16931 guideline `urn:cen.eu:en16931:2017`.
- Only the business terms needed for the supported fields are emitted, in UBL 2.1 and CII sequence order.
- Document-level allowances and charges, and multi-currency VAT accounting, are not supported.
- UBL output is asserted byte for byte against committed samples (`tests/fixtures/peppol/`) shaped after the official Peppol BIS 3.0 examples.

## Sending

`send()` renders the document, routes it by the buyer's country, transmits it and fires the lifecycle events:

```php
$result = EInvoice::send($invoice); // Format defaults to config('einvoicing.default_format')

$result->status;       // LifecycleStatus::Delivered | Submitted | Rejected | ...
$result->messageId;    // poll later with fetchStatus()
$result->successful(); // bool
```

To force a format or a network:

```php
EInvoice::send($invoice, Format::Ubl, networkKey: 'peppol');
```

To resolve a network yourself:

```php
EInvoice::route('BE');        // network responsible for Belgium
EInvoice::network('peppol');  // a network by key

// messageId is null when the network returned none (NullDriver, or a partner that
// does not send an id), so check before polling.
if ($result->messageId !== null) {
    $status = EInvoice::network('peppol')->fetchStatus($result->messageId);
}
```

### Adding a country

Add a row to `routing` pointing at any configured network key:

```php
'routing' => [
    'ES' => 'peppol',
    'IT' => 'peppol',
],
```

Unmatched countries throw `UnsupportedCountry` unless a `fallback` network is set.

### Per-tenant routing override

To override routing per tenant or per invoice, register a resolver in a service provider. A returned network key wins over the static map. Returning `null` defers to the map.

The router is a singleton, so the resolver lives for the whole process. Under Octane, registering it inside a request leaks it to every later request on that worker. Resolve the tenant inside the closure, as below, instead of closing over one:

```php
use Vimatech\EInvoicing\Facades\EInvoice;

EInvoice::router()->overrideUsing(function (string $country, ?CanonicalInvoice $invoice) {
    return tenant()->prefersDirectPeppol() ? 'peppol' : null;
});
```

### Transmit a stored document

`send()` renders the invoice again before sending it. To send the exact file you stored when you issued the invoice, rebuild a `GeneratedDocument` from it and pass it to `transmit()`:

```php
use Vimatech\EInvoicing\Dtos\GeneratedDocument;

$document = GeneratedDocument::fromStored(Format::Ubl, $storedXml, $invoice->number);

$result = EInvoice::transmit($document, $invoice); // or transmit($document, $invoice, 'peppol')
```

- `fromStored()` sets the MIME type, profile and file name that `generate()` would have set. It refuses contents that are not a document of that format with that invoice number.
- `transmit()` routes with the `CanonicalInvoice` and refuses a document issued for another invoice number.
- `transmit()` fires the same events as `send()`, except `EInvoiceGenerated`, because nothing is generated.

### Events

The package fires `EInvoiceGenerated`, `EInvoiceDispatched`, `EInvoiceDelivered`, `EInvoiceRejected` and `EInvoiceReceived`.

- `EInvoiceDispatched` fires whenever the network returns a status or refuses the request.
- `EInvoiceDelivered` fires only for `Delivered` and `Accepted`.
- `EInvoiceRejected` fires only for `Rejected` and `Failed`.

A queued submission, a document still in transit or a status your `status_map` does not cover fires neither `EInvoiceDelivered` nor `EInvoiceRejected`. No delivery event is not a refusal: poll `fetchStatus()`.

## Errors and retries

`RequestRefused` and `UnreadableResponse` both extend `NetworkException`, so catch them first:

```php
use Vimatech\EInvoicing\Exceptions\{NetworkException, RequestRefused, UnreadableResponse};

try {
    EInvoice::send($invoice);
} catch (RequestRefused $e) {
    // fix the invoice: $e->reason
} catch (UnreadableResponse $e) {
    // reconcile with the partner, do not resend
} catch (NetworkException $e) {
    // retry later, a bounded number of times
}
```

### The partner refuses the request

This is an HTTP 400 or 422. The HTTP drivers throw `Vimatech\EInvoicing\Exceptions\RequestRefused`.

The partner read the request and refused it, so sending it again unchanged is refused again. The exception carries:

- `network`
- `status`: the HTTP code
- `reason`: the partner's `reason`, or `motif` for `fr_pdp`
- `payload`: the decoded body

`send()` and `transmit()` first fire `EInvoiceDispatched` and `EInvoiceRejected` with a `Rejected` result that carries the reason. Then they rethrow.

### The response cannot be read

If a submission is answered with something that is not a JSON object (an HTML page from a proxy, a bare string, a list), the drivers throw `Vimatech\EInvoicing\Exceptions\UnreadableResponse`. It carries `network`, `status` and the raw `body`.

**Do not retry an `UnreadableResponse` blindly.** The partner may have accepted the document. Reconcile with the partner first, or the invoice may be sent twice. No event fires.

On reads (`fetchStatus()`, `receive()`), an empty body reports nothing (`Unknown`, no documents). A body that is not JSON raises `UnreadableResponse`.

### Success with an empty body

This is often HTTP 202. It means the partner accepted the document without details. `send()` returns `Submitted` with no message id.

### Any other failure

No answer, a timeout, HTTP 409, any 4xx other than 400 and 422, and 5xx all throw a plain `NetworkException`. It fires neither `EInvoiceDispatched` nor `EInvoiceRejected`.

Some of these do not succeed on a retry until something else changes (401, 403, 404, 409). Cap the attempts of any retry loop.

## Receiving documents

```php
foreach (EInvoice::receive('peppol') as $inbound) {
    $inbound->contents;  // decoded document body
    $inbound->senderId;  // sender electronic address
}
// each inbound document also fires an EInvoiceReceived event
```

### Encoding and message ids

Bodies arrive base64-encoded. The batch stops with a `NetworkException` naming the message id when a body is absent, is not valid base64 or decodes to nothing. The package will not hand you a document it could not decode.

The batch also stops on a document with no message id (`id`, or `messageId` on `peppol`), because two such documents could not be told apart. So every `InboundDocument` has a non-empty `messageId` you can deduplicate on.

If your partner returns unencoded bodies, extend the driver and override `decodeInbound()`. Do not accept both forms. They cannot be told apart, and a wrong guess silently yields a corrupt invoice.

### Document format

Each `InboundDocument` carries a `format`. If the partner declares a value of `Format`, the package uses it as declared. Otherwise it reads the format from the decoded contents and never assumes one:

- A body starting with `%PDF-` is `Format::FacturX`.
- An XML root `CrossIndustryInvoice` in the CII namespace is `Format::Cii`.
- An XML root `Invoice` or `CreditNote` in the UBL namespace is `Format::Ubl`.

A root with the right name but no namespace, or another namespace, matches none of these. If you branch on `$inbound->format`, handle `Format::FacturX`.

### Unrecognised documents

A document is unrecognised when its format is not declared and cannot be read from its contents. It is never returned. The other documents of the batch are returned as usual.

What happens to it depends on the driver:

- `peppol`, `fr_pdp` and any `AbstractHttpDriver` subclass referenced by class report it to your exception handler as `Vimatech\EInvoicing\Exceptions\UnrecognisedInboundDocument`. This needs one condition: if the subclass defines a constructor, it must take the fourth argument (an `ExceptionHandler`) and pass it to `parent::__construct()`.
- A driver without an exception handler throws the exception instead, and the batch stops. This is the case for a driver built by hand, built in an `extend()` factory, or built by a constructor that drops the argument.

The exception has the properties `network`, `messageId`, `declaredFormat` and `raw` (the provider's entry, with its body still encoded). To keep or alert on these documents:

```php
use Vimatech\EInvoicing\Exceptions\UnrecognisedInboundDocument;

$exceptions->reportable(function (UnrecognisedInboundDocument $e) {
    // $e->network, $e->messageId, $e->declaredFormat, $e->raw
});
```

## Configuration

`config/einvoicing.php` declares the networks, the country-to-network routing table and the default format. Credentials come from the environment.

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

`default_format` must be `ubl`, `cii` or `facturx`, in lower case. A routing entry or a `fallback` must be a network key or `null` (no route, no fallback). Any other value raises `EInvoicingException` the first time the package is used. It is never replaced by UBL or dropped.

HTTP drivers read `base_url`, `token`, `auth`, `timeout`, `headers`, `verify`, `paths` and `status_map`. A setting that cannot be read as the type it needs raises `InvalidDriverConfig`. Environment strings such as `"120"` and `"false"` are understood. A value you set is applied or reported, never dropped.

### The configuration is read once per container

**You cannot supply per-tenant credentials by changing the configuration at runtime.**

The package copies the `einvoicing` configuration the first time it is resolved in a container. Each network driver is built once per key from that copy. Changing the configuration afterwards does nothing for that container:

- `config(['einvoicing.networks.peppol.token' => ...])` before a second `send()` still sends the first token.
- `EInvoice::networks()->forget('peppol')` rebuilds the driver from the same copy, not from the new configuration.
- The same goes for `routing`, `fallback` and `default_format`.

A queue worker (`queue:work`) keeps one container for every job it runs. Every tenant would send with the credentials of the first one resolved.

Instead, declare one network key per set of credentials and pick it with `networkKey` or a routing override. Or register your own driver.

### Adapting a built-in driver to your partner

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

### Adding a driver

Implement `EInvoiceNetwork`, or extend `AbstractHttpDriver` for a REST partner. Keep every vendor concept inside the driver:

```php
namespace App\EInvoicing;

use Vimatech\EInvoicing\Contracts\EInvoiceNetwork;
use Vimatech\EInvoicing\Dtos\{CanonicalInvoice, DispatchResult, GeneratedDocument, NetworkCapabilities};
use Vimatech\EInvoicing\Enums\{Format, LifecycleStatus};

final class AcmeDriver implements EInvoiceNetwork
{
    public function __construct(private array $config, private string $key) {}

    public function key(): string { return $this->key; }

    public function send(GeneratedDocument $document, CanonicalInvoice $invoice): DispatchResult
    {
        // ... call your partner, then normalise the response ...
        return new DispatchResult(LifecycleStatus::Submitted, $this->key, messageId: '...');
    }

    public function fetchStatus(string $messageId): DispatchResult { /* ... */ }
    public function receive(): array { return []; }
    public function capabilities(): NetworkCapabilities
    {
        return new NetworkCapabilities($this->key, formats: [Format::Ubl]);
    }
}
```

Reference it by class in the config. The container resolves it:

```php
'networks' => [
    'acme' => ['driver' => App\EInvoicing\AcmeDriver::class, /* ... */],
],
```

Or register a factory for a driver alias at runtime. `extend()` is keyed by the driver name, so the network entry must name that alias:

```php
'networks' => [
    'acme' => ['driver' => 'acme', 'base_url' => env('ACME_BASE_URL')],
],
```

```php
app(\Vimatech\EInvoicing\Networks\NetworkManager::class)
    ->extend('acme', fn (array $config, string $key) => new App\EInvoicing\AcmeDriver($config, $key));
```

## Faking a network in your tests

`FakeDriver` is made for your own test suite. Swap any network for it and assert on what was sent. There is no HTTP and no credentials:

```php
use Vimatech\EInvoicing\Facades\EInvoice;
use Vimatech\EInvoicing\Enums\LifecycleStatus;

it('sends the invoice to Peppol', function () {
    $fake = EInvoice::fake('peppol');

    EInvoice::send($invoice);

    $fake->assertSent(fn ($invoice) => $invoice->number === 'INV-2024-0001');
    $fake->assertSentCount(1);
    expect($fake->lastSent()->number)->toBe('INV-2024-0001');
});

it('handles a rejection', function () {
    EInvoice::fake('peppol')->alwaysReturn(LifecycleStatus::Rejected);

    expect(EInvoice::send($invoice)->rejected())->toBeTrue();
});
```

`FakeDriver` also has `pushInbound()` for `receive()` flows, the inspection methods (`sent()`, `sentCount()`, `hasSent()`, `lastSent()`) and the `assert*` helpers.

## Testing

```bash
composer test      # Pest + orchestra/testbench
composer analyse   # PHPStan, level max
composer format    # Laravel Pint
```

## Changelog

See [CHANGELOG.md](https://github.com/vimatech-io/laravel-einvoicing/blob/main/CHANGELOG.md).

## Contributing

Contributions are welcome. Run `composer test`, `composer analyse` and `composer format` before you open a pull request. See [CONTRIBUTING](https://github.com/vimatech-io/laravel-einvoicing/blob/main/CONTRIBUTING.md).

## Security

Do not open a public issue for a vulnerability. Follow the [security policy](https://github.com/vimatech-io/laravel-einvoicing/blob/main/SECURITY.md).

## License

MIT. See the [license file](https://github.com/vimatech-io/laravel-einvoicing/blob/main/LICENSE).

## Credits

Built and maintained by [Vimatech](https://vimatech.io).
Created by [Adel Zemzemi](https://adelzemzemi.com/?utm_source=github&utm_medium=package&utm_campaign=laravel-einvoicing), Senior Laravel Consultant for SaaS.
