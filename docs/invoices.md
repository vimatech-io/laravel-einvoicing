# Building an invoice

How to build a `CanonicalInvoice`, how amounts and quantities are rendered, and how to set the currency scale and write credit notes.

`CanonicalInvoice` is the only model you build. It knows nothing about formats or networks. See the [Quick start in the README](https://github.com/vimatech-io/laravel-einvoicing#quick-start) for a full example.

You do not pass the document totals (line extension, tax exclusive, tax inclusive, payable). The package derives them from the lines and the VAT breakdowns.

Two `Party` fields need a word:

- `endpointId` is the party's Peppol electronic address, without its prefix. In EN 16931 this is business term BT-34 (seller) or BT-49 (buyer).
- `endpointScheme` is the code that says what kind of identifier `endpointId` is (for example `0208` for a Belgian enterprise number). The standard calls it the EAS scheme. It is written as the `schemeID` attribute.

## Precision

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

## Quantities

A prorated quantity (a third of a month) has no exact decimal form, so it is rounded, not refused.

The line net amount (BT-131) is then checked against the quantity as emitted, times the price, divided by the base quantity as emitted when there is one. A rounding that moves the line by more than 0.02 is refused (rule `PEPPOL-EN16931-R120`), in every currency. In yen, a line of 3 × 33.50 cannot be stated as 101.

## Currencies with another scale

Derived totals and arithmetic checks are rounded at two decimals by default. For another scale, pass `amountDecimals`: the ISO 4217 minor unit of the currency, as you fixed it when issuing.

```php
new CanonicalInvoice(
    // ...
    currency: 'JPY',
    amountDecimals: 0, // 0 for JPY, 2 for EUR, 3 for TND; 0 to 4 accepted
);
```

`amountDecimals` governs the model, not the XML. A UBL or CII document still refuses an amount with a real third decimal, so a TND invoice of 1.235 cannot be emitted. A JPY invoice renders whole amounts as `1000.00`.

## Credit notes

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
