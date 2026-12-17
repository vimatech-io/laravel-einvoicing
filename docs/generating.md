# Generating a document

How to render a `CanonicalInvoice` as UBL or CII XML, and what each format carries.

```php
use Vimatech\EInvoicing\Facades\EInvoice;
use Vimatech\EInvoicing\Enums\Format;

$document = EInvoice::format(Format::Ubl)->generate($invoice);

$document->contents;        // the XML string
$document->mimeType;        // application/xml
$document->profile;         // the Peppol BIS Billing 3.0 customization identifier
$document->save('/path/to/INV-2024-0001.xml');
```

For CII, use `Format::Cii`. `Format::FacturX` throws `NotImplemented`.

If a mandatory field is missing or the arithmetic does not balance, generation throws `InvalidInvoice`. See [Validation](validation.md).

## Formats and scope

- UBL carries the Peppol BIS Billing 3.0 `CustomizationID` and the `ProfileID` `urn:fdc:peppol.eu:2017:poacc:billing:01:1.0`.
- CII carries the EN 16931 guideline `urn:cen.eu:en16931:2017`.
- Only the business terms needed for the supported fields are emitted, in UBL 2.1 and CII sequence order.
- Document-level allowances and charges, and multi-currency VAT accounting, are not supported.
