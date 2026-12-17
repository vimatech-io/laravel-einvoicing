# Receiving documents

How to read inbound documents from a network, how they are decoded and typed, and what happens to one that cannot be recognised.

```php
foreach (EInvoice::receive('peppol') as $inbound) {
    $inbound->contents;  // decoded document body
    $inbound->senderId;  // sender electronic address
}
// each inbound document also fires an EInvoiceReceived event
```

## Encoding and message ids

Bodies arrive base64-encoded. The batch stops with a `NetworkException` naming the message id when a body is absent, is not valid base64 or decodes to nothing. The package will not hand you a document it could not decode.

The batch also stops on a document with no message id (`id`, or `messageId` on `peppol`), because two such documents could not be told apart. So every `InboundDocument` has a non-empty `messageId` you can deduplicate on.

If your partner returns unencoded bodies, extend the driver and override `decodeInbound()`. Do not accept both forms. They cannot be told apart, and a wrong guess silently yields a corrupt invoice.

## Document format

Each `InboundDocument` carries a `format`. If the partner declares a value of `Format`, the package uses it as declared. Otherwise it reads the format from the decoded contents and never assumes one:

- A body starting with `%PDF-` is `Format::FacturX`.
- An XML root `CrossIndustryInvoice` in the CII namespace is `Format::Cii`.
- An XML root `Invoice` or `CreditNote` in the UBL namespace is `Format::Ubl`.

A root with the right name but no namespace, or another namespace, matches none of these. If you branch on `$inbound->format`, handle `Format::FacturX`.

## Unrecognised documents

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
