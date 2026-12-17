# Validation

What the package checks before it renders or sends an invoice, and what it leaves to you.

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

## Arithmetic tolerances

The arithmetic runs at the currency's scale:

- A line net amount (BT-131) may differ from quantity × price by 0.02, in any currency (`PEPPOL-EN16931-R120`).
- A breakdown's VAT amount (BT-117) may differ from taxable × rate by two of the currency's smallest units. In a category that carries no VAT, it may not differ at all.
- A breakdown's taxable amount (BT-116) must equal the sum of its lines exactly.

## Text fields

A blank optional value (`''`, or only spaces) counts as absent and emits no element. It does not satisfy a rule that requires the value: a blank `buyerReference` is not a buyer reference, and a blank `endpointId` is not an electronic address.

Text that is not valid UTF-8, or that holds a control character other than tab, line feed and carriage return, cannot be carried by XML 1.0. The package refuses it with an `InvalidInvoice` naming the field. It never strips it.

## Where the native checks differ from the CEN artefacts

CEN publishes the official EN 16931 validation artefacts. The native checks differ from them in four places:

- The VAT amount check (`BR-CO-17`) allows two smallest units. The artefacts allow anything under one whole unit. A VAT amount computed by summing many rounded lines can be refused here and accepted there.
- The line net amount check (`PEPPOL-EN16931-R120`) also runs for CII. The artefacts do not check it there.
- A breakdown's taxable amount must match its lines exactly in both syntaxes. The CEN UBL binding of `BR-S-08` and the CII binding of `BR-E-08` allow a gap under one unit.
- A VAT breakdown that no line carries is refused, even with a zero taxable amount. The UBL artefacts accept it.

## What is not checked natively

- Currency code lists (`BR-CL-03`).
- Electronic address schemes and payment means.
- The country prefix of a VAT identifier (`BR-CO-09`).
- The mandate reference that payment means `49` and `59` need (`PEPPOL-EN16931-R061`).
- The delivery information that category `K` needs (`BR-IC-11`, `BR-IC-12`). The model cannot carry it yet.

Run generated XML through the official [Peppol BIS / EN 16931 validator](https://ecosio.com/en/peppol-and-xml-document-validator/) or the CEN Schematron before production. The native validation is a fast pre-flight check. It does not replace them.
