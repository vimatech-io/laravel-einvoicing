# Sending and routing

How to send an invoice, route it by country, transmit a stored document and listen to the lifecycle events.

`send()` renders the document with the format in `einvoicing.default_format`, routes it by the buyer's country, transmits it and fires the lifecycle events:

```php
$result = EInvoice::send($invoice);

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

## Adding a country

Add a row to `routing` pointing at any configured network key:

```php
'routing' => [
    'ES' => 'peppol',
    'IT' => 'peppol',
],
```

Unmatched countries throw `UnsupportedCountry` unless a `fallback` network is set.

## Per-tenant routing override

To override routing per tenant or per invoice, register a resolver in a service provider. A returned network key wins over the static map. Returning `null` defers to the map.

The router is a singleton, so the resolver lives for the whole process. Under Octane, registering it inside a request leaks it to every later request on that worker. Resolve the tenant inside the closure, as below, instead of closing over one:

```php
use Vimatech\EInvoicing\Facades\EInvoice;

EInvoice::router()->overrideUsing(function (string $country, ?CanonicalInvoice $invoice) {
    return tenant()->prefersDirectPeppol() ? 'peppol' : null;
});
```

## Transmit a stored document

`send()` renders the invoice again before sending it. To send the exact file you stored when you issued the invoice, rebuild a `GeneratedDocument` from it and pass it to `transmit()`:

```php
use Vimatech\EInvoicing\Dtos\GeneratedDocument;

$document = GeneratedDocument::fromStored(Format::Ubl, $storedXml, $invoice->number);

$result = EInvoice::transmit($document, $invoice); // or transmit($document, $invoice, 'peppol')
```

- `fromStored()` sets the MIME type, profile and file name that `generate()` would have set. It refuses contents that are not a document of that format with that invoice number.
- `transmit()` routes with the `CanonicalInvoice` and refuses a document issued for another invoice number.
- `transmit()` fires the same events as `send()`, except `EInvoiceGenerated`, because nothing is generated.

## Events

The package fires `EInvoiceGenerated`, `EInvoiceDispatched`, `EInvoiceDelivered`, `EInvoiceRejected` and `EInvoiceReceived`.

- `EInvoiceDispatched` fires whenever the network returns a status or refuses the request.
- `EInvoiceDelivered` fires only for `Delivered` and `Accepted`.
- `EInvoiceRejected` fires only for `Rejected` and `Failed`.

A queued submission, a document still in transit or a status your `status_map` does not cover fires neither `EInvoiceDelivered` nor `EInvoiceRejected`. No delivery event is not a refusal: poll `fetchStatus()`.
