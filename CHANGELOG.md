# Changelog

All notable changes to `vimatech/laravel-einvoicing` will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.0.0/), and this project
adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.5.0] - 2026-12-17

### Upgrading

**Breaking: Laravel 11 is no longer supported.** An application on Laravel 11
resolves to the last release that declared it.

**Stricter validation.** Each change below makes an invoice that generated on 2.4 raise
`InvalidInvoice` (or a dispatch raise a `NetworkException`). Details are under Fixed.

- Lines and VAT breakdowns must agree per category and rate. A breakdown's taxable amount must equal
  its lines exactly: a 0.01 gap is refused.
- The line net amount may differ from quantity × price ÷ base quantity by 0.02, in any currency. In a
  zero-decimal currency this is stricter than before: a yen line of 3 × 33.50 stated as 101 is
  refused. The price is also now divided by the base quantity: 200 items at 5.00 per 100 with a line
  of 1000.00 is refused.
- A breakdown in a category that carries no VAT (`Z`, `E`, `AE`, `K`, `G`, `O`) must have a VAT amount
  of exactly 0.
- Text with control characters or invalid UTF-8 is refused, naming the field. A blank optional value
  now counts as absent and no longer satisfies a rule that requires it.
- These are refused: reverse charge without the identifiers `BR-AE-02` requires, a VAT identifier on
  an invoice not subject to VAT, category `O` mixed with another category, a negative item price, a
  negative paid amount and an unknown VAT category code.

**Configuration and inbound documents.**

- An inbound document without a message id now stops `receive()`.
- An invalid `default_format`, or a routing entry that is not a string, raises `EInvoicingException`.

**Error handling.** Catch `RequestRefused` and `UnreadableResponse` before `NetworkException`. Both
extend it, so a retry loop on `NetworkException` alone would resend a refused invoice, or one the
partner may have accepted.

- `RequestRefused`: fix the invoice, do not retry.
- `UnreadableResponse`: reconcile with the partner, do not resend.
- Cap the attempts of any retry loop. HTTP 401, 403, 404 and 409 are transport failures that do not
  succeed on a retry until something else changes.

### Rendering changes

Regenerating a stored invoice can now produce different bytes from the ones you issued. To send again
what you issued, transmit the stored document (`GeneratedDocument::fromStored()`, then `transmit()`)
instead of rendering the invoice anew.

- CII: the electronic address (BT-34, BT-49) is the party's endpoint and scheme. The contact email no
  longer appears in `ram:URIUniversalCommunication` with the scheme `EM`. The contact name, telephone
  and email go in `ram:DefinedTradeContact`.
- CII: `ram:BasisQuantity`, `ram:CountrySubDivisionName`, `ram:TradingBusinessName`,
  `ram:PayeeSpecifiedCreditorFinancialInstitution/ram:BICID` and `ram:BuyerAssignedID` are emitted
  when the model carries them.
- UBL credit notes with a due date carry it in `cac:PaymentMeans/cbc:PaymentDueDate` and in
  `cac:PaymentTerms/cbc:Note`.
- UBL items with both identifiers emit `cac:BuyersItemIdentification` before
  `cac:SellersItemIdentification`.
- A line in category `O` carries no line VAT rate.
- Quantities and base quantities with 5 or 6 decimals keep them. They used to be rounded to 4.
- Blank optional strings emit no element.

### Removed

- **Laravel 11 support.** Laravel 11 stopped receiving security fixes on 12 March 2026. Advisories
  published for the framework on 9 December 2026 cover every 11.x release, with no fix to come.
  Composer 2.11 refuses to install any of them unless advisory blocking is turned off. An application
  on Laravel 11 resolves to the last release that declared it. Supported versions are now PHP 8.3 to
  8.5 and Laravel 12 and 13.

### Added

- `Vimatech\EInvoicing\Exceptions\RequestRefused`, extending `NetworkException`. It carries the
  `network`, the HTTP `status`, the partner's `reason` and the decoded `payload`. Code that catches
  `NetworkException` keeps catching it.
- `Vimatech\EInvoicing\Exceptions\UnreadableResponse`, extending `NetworkException`. It carries the
  `network`, the HTTP `status` and the raw `body`. After a submission the partner may have accepted
  the document: reconcile with it, do not resend.
- `AbstractHttpDriver::partnerReason()` reads the reason from a partner payload. Override it in a
  driver whose partner uses another key.
- `AbstractHttpDriver::exchangeSubmission()` is the counterpart of `exchange()` for a request that
  submits a document.
- `AbstractHttpDriver::requiredInboundMessageId()` refuses an inbound document without an id.

### Changed

- `NetworkException` is no longer `final`, so `RequestRefused` can extend it.
- `Formats\Support\Decimal` is marked `@internal`, like the rest of that namespace. It formats values
  for the generators and is not public API.
- The README now says that the configuration is copied when the package is first resolved and that
  each driver is cached per key. Credentials changed at runtime (per tenant, for example) are not
  used, even after `NetworkManager::forget()`. Documentation only, no behaviour change.
- `composer.json`: the package `homepage` is now `https://vimatech.io/open-source/`, and the author
  entry has a `homepage` (`https://adelzemzemi.com/`). Packagist metadata only, no code change.

### Fixed

#### VAT and line arithmetic

- **Lines and VAT breakdowns are compared per category and rate.** The validator used to compare them
  only through their grand totals (`BR-CO-10`). A line at 20 % under a breakdown at 10 %, or a
  zero-rated line under a standard-rated breakdown, produced a document whose VAT did not match its
  lines. Now:
  - every line must be covered by a breakdown of the same category and rate (`BR-S-01`, `BR-Z-01` and
    the equivalents for the other categories);
  - each breakdown's taxable amount must equal the sum of the line net amounts at its category and
    rate exactly, to the currency's smallest unit (`BR-S-08`, `BR-Z-08`, ...);
  - a line in category `Z`, `E`, `AE`, `G`, `K` or `O` must carry a zero rate (`BR-Z-05`, ...);
  - the grand-total comparison is removed. It allowed 0.02 of difference and let a 0.01 gap through,
    although the CII binding of `BR-S-08` refuses it.

  **Behaviour change:** an invoice whose lines and breakdowns disagree, and which generated until now,
  raises `InvalidInvoice` naming the category, the rate and the amounts. The artefacts do not all
  refuse such a document: the UBL binding of `BR-S-08` and the CII binding of `BR-E-08` accept a
  taxable gap under one unit. A UBL invoice whose standard-rated breakdown is 0.01 away from its
  lines, accepted there, is refused here.
- **The tolerance no longer depends on binary floats.** The checks compared floats against 0.02, so
  the result at the boundary varied: a VAT amount 0.02 away was refused while a line net amount 0.02
  away was accepted. Now the VAT amount (`BR-CO-17`) compares in the currency's smallest units: two
  units of difference are accepted, three refused. The line net amount allows 0.02 in any currency, as
  `PEPPOL-EN16931-R120` states, instead of two smallest units. **Behaviour change:** in a zero-decimal
  currency a line may no longer differ by up to 2 whole units (3 × 33.50 yen stated as 101 is
  refused). In a three-decimal currency the allowance widens from 0.002 to 0.02.
- **The price base quantity (BT-149) is part of the line check.** 200 items at 5.00 per 100 with a
  line net amount of 10.00 was refused as not matching 1000.00. The price is now divided by the base
  quantity as emitted, as EN 16931 defines the line net amount.
  - **Behaviour change:** the inverse case, the same line stated as 1000.00, validated until now and
    is refused.
  - CII documents did not carry the base quantity, so a receiver read the price as per unit. It is
    now emitted as `ram:BasisQuantity`.
  - A base quantity that is not greater than zero at the six decimals it is emitted with is refused
    (`PEPPOL-EN16931-R121`). A value such as `0.0000004`, above zero but emitted as `0.00`, used to
    raise `DivisionByZeroError` from `violations()` and both generators.
- **Quantities (BT-129) and base quantities (BT-149) are no longer rounded to four decimals.** The line
  check used the unrounded value, so a prorated quantity of 1/3 at 3000.00 passed validation as
  1000.00 and was emitted as `0.3333`, which a receiver computes as 999.90 (`PEPPOL-EN16931-R120`). A
  quantity of 0.00004 was emitted as `0.00`. Quantities are now emitted with up to six decimals, and
  the line net amount (BT-131) is checked against the quantity as emitted: a rounding that changes the
  line is refused, not shipped. Quantities with at most four decimals render exactly as before.
- **A VAT breakdown in a category that carries no VAT** (`Z`, `E`, `AE`, `K`, `G`, `O`) passed with a
  VAT amount of up to 0.02 and was emitted with it, which the CEN artefacts refuse. **Behaviour
  change:** its VAT amount must now be exactly 0 (`BR-Z-09`, `BR-E-09`, `BR-AE-09`, `BR-IC-09`,
  `BR-G-09`, `BR-O-09`).
- **Category `O` lines no longer carry a VAT rate.** A line with VAT category `O` (not subject to VAT)
  carried an item VAT rate (BT-152), `0.00`, as `cbc:Percent` in UBL and `ram:RateApplicablePercent`
  in CII. `BR-O-05` forbids the element, so every such document failed the CEN validation artefacts.
  The line rate is now omitted. The VAT breakdown (BT-119) is unchanged.

#### New refusals

- Several EN 16931 rules were not checked, so the invoice was generated and then refused by the CEN
  artefacts. **Behaviour change:** each of these now raises `InvalidInvoice` before anything is
  rendered:
  - reverse charge (`AE`) without the seller VAT identifier, or without the buyer VAT identifier and
    legal registration identifier (`BR-AE-02`);
  - a VAT identifier on an invoice not subject to VAT (`BR-O-02`), and category `O` combined with any
    other category (`BR-O-11`, `BR-O-12`), reported once;
  - a negative item net price (`BR-27`): carry the sign on the quantity instead;
  - a negative paid amount (BT-113). It was left out of the document but still deducted from the
    amount due, so the document failed `BR-CO-16`;
  - a VAT category code outside the ones EN 16931 accepts (`BR-CL-17`, `BR-CL-18`). Split payment
    (`B`) is one of them and stays accepted.

  The seller VAT identifier check for standard-rated VAT (`BR-S-02`) now looks at the lines, as the
  rule does, not at the breakdowns, and is reported once.
- **Control characters and invalid UTF-8.** Text holding a control character (other than tab, line
  feed and carriage return) or bytes that are not valid UTF-8, in any field, produced a UBL or CII
  document that was not well-formed XML. **Behaviour change:** such an invoice now raises
  `InvalidInvoice` naming the field (`note`, `seller.name`, `lines[0].description`, ...). The text is
  refused, not stripped, so nothing you sent is altered without notice.
- **Blank optional values.** A blank value (`''`, or only spaces) was treated as present. It was
  emitted as an empty element (`PEPPOL-EN16931-R008`), and an empty `endpointId` counted as an
  electronic address in CII (`BR-63`, `BR-CL-25`). A blank value is now absent everywhere: nothing is
  emitted, and `Party::hasElectronicAddress()` and `Party::hasVatId()` return `false`. **Behaviour
  change:** a blank value no longer satisfies a rule that requires one. A Peppol invoice whose only
  buyer reference is blank is refused (`PEPPOL-EN16931-R003`), and so is a breakdown whose only
  exemption reason is blank (`BR-E-10`, ...).
- **Non-finite numbers.** A number that is not finite (`NAN`, `INF`) in a price, an amount, a rate or
  the paid amount passed `violations()` with no finding, then failed inside the generator with an
  `EInvoicingException` that named no field. It is now a violation naming the field. The arithmetic
  checks, which cannot be evaluated on it, are skipped, and every other check still runs. Only values
  a document renders are checked: the `metadata` array is never inspected.
- **Better rule references in messages.** The check of a standard-rated breakdown's rate cited
  `BR-S-05`, a rule on invoice lines. It now names the business term, BT-119, and the missing
  exemption reason names its rule (`BR-E-10`, `BR-AE-10`, ...). A breakdown that no line carries cites
  `BR-x-08` when it declares a taxable amount, as the artefacts do, and `BG-23` when it declares none.
  A breakdown at the wrong rate, or a missing VAT breakdown, is no longer reported twice. One defect
  can still break more than one rule: a wrong line net amount is reported on the line (BT-131) and,
  when the breakdown holds the correct sum, on the breakdown (`BR-S-08`).

#### Rendering

- **CII electronic address.** CII documents carried each party's contact email (BT-43, BT-58) as its
  electronic address (BT-34, BT-49), in `ram:URIUniversalCommunication` with the scheme `EM`, and
  never carried the `endpointId` and `endpointScheme` set on the `Party`. A receiver routing on the
  electronic address got the contact's mailbox. The electronic address is now the endpoint with its
  scheme, and the contact name, telephone and email go in `ram:DefinedTradeContact`, as UBL already
  did. A party without an endpoint now has no electronic address in CII. If you relied on the email
  being used as one, set `endpointId` to the address and `endpointScheme` to `EM`.
- **CII dropped four values the model carries:** the party's subdivision (BT-39, BT-54), its trading
  name (BT-28, BT-45), the payee's BIC (BT-86) and the buyer's item identifier (BT-156). They are now
  emitted as `ram:CountrySubDivisionName`, `ram:TradingBusinessName`,
  `ram:PayeeSpecifiedCreditorFinancialInstitution/ram:BICID` and `ram:BuyerAssignedID`, checked
  against the D16B schema and the CEN artefacts.
- **UBL credit note due date.** A UBL credit note dropped its due date (BT-9) without notice. UBL 2.1
  has no `cbc:DueDate` on a `CreditNote`, and the Peppol BIS Billing 3.0 credit note syntax binds BT-9
  to `cac:PaymentMeans/cbc:PaymentDueDate`, where it is now emitted. A credit note with a due date
  also carries it in `cac:PaymentTerms/cbc:Note` (`Payment due by ...`, BT-20), as an invoice already
  does. Together they raise no CEN or Peppol assertion. `cac:PaymentMeans` cannot exist without a
  payment means code (BT-81), so a credit note with a due date and no `paymentMeansCode` still has no
  BT-9 and keeps its due date in that note only. Set `paymentMeansCode` to carry BT-9 itself.
- **UBL item identifiers.** An item carrying both identifiers emitted `cac:SellersItemIdentification`
  before `cac:BuyersItemIdentification`, which the UBL 2.1 schema refuses. The buyer's identifier now
  comes first.

#### Networks and configuration

- **Partner refusals (HTTP 400 or 422).** They surfaced as the same `NetworkException` as a timeout,
  with the partner's answer flattened into the message, and `EInvoiceRejected` never fired. A
  consumer retrying on `NetworkException` resent a refused invoice indefinitely, and a listener on
  `EInvoiceRejected` never heard of the refusal. The HTTP drivers now throw `RequestRefused`, and
  `send()` and `transmit()` fire `EInvoiceDispatched` and `EInvoiceRejected` with a `Rejected` result
  before rethrowing it. Every other failure is unchanged.
- **Unreadable submission responses.** A success status with a body that is not a JSON object (an HTML
  page from a proxy, a bare string) was recorded as `Submitted` with no message id, so the invoice
  could never be polled or told apart. The HTTP drivers now raise `UnreadableResponse`. The rules:
  - an empty body is an acceptance without details and still returns `Submitted`;
  - a read (`fetchStatus()`, `receive()`) answered with an empty body still reports `Unknown` or no
    documents;
  - any other body that is not JSON (not a JSON object, for a submission) raises `UnreadableResponse`.
    Its message advises reconciling with the partner only after a submission.
- **Listener exceptions no longer hide a refusal.** A listener of `EInvoiceDispatched` or
  `EInvoiceRejected` that threw while a refusal was announced replaced the `RequestRefused`, so the
  caller never learnt the partner had refused the invoice. The refusal is now always thrown, with the
  listener's exception chained to it.
- **Inbound documents without a message id.** They were returned with `messageId` set to `''`, so two
  such documents shared an id and an application deduplicating on it kept one and silently dropped
  the other. `PeppolDriver::receive()` and `FrPdpDriver::receive()` now raise `NetworkException`, like
  for an undecodable body, which stops the batch. If your partner sends the id under another key,
  `receive()` now fails where it used to return documents with an empty id. Write a driver that reads
  that key.
- **Invalid configuration was silently replaced.** An invalid `default_format` (`CII` in upper case, a
  typo, an empty `EINVOICING_FORMAT`) was replaced by UBL. A routing entry or a `fallback` that was
  not a string (an array, a number, a boolean) was dropped, so invoices for that country went to the
  fallback network or failed as unsupported. Both now raise `EInvoicingException` naming the setting,
  the first time the package is used. A `null` routing entry still means no route for that country.

## [2.4.0] - 2026-10-05

### Fixed

- `FrPdpDriver::capabilities()` listed `Format::FacturX`, which the package cannot generate: an
  application choosing its format with `supports(Format::FacturX)` was told yes, then
  `generate()` threw `NotImplemented`. The driver now declares `Format::Ubl` and `Format::Cii` only.
- An inbound document whose `format` field was absent or not a value of `Format` was labelled with
  a default: `cii` by `FrPdpDriver::receive()`, `ubl` by `PeppolDriver::receive()`. A Factur-X PDF
  delivered without a format reached the application as a CII invoice, and a CII document on a
  Peppol inbox as a UBL one. Both drivers now read the decoded contents instead: a PDF (`%PDF-`) is
  `Format::FacturX`; an XML document whose root is `CrossIndustryInvoice` in the CII namespace is
  `Format::Cii`; a root `Invoice` or `CreditNote` in its UBL namespace is `Format::Ubl`. A root
  with the right name but no namespace, or another namespace, is not taken for either. A format the
  partner declares and the package knows is still used as declared.
- A document whose format can be neither read from the declaration nor recognised in its contents
  is no longer returned. It is reported to the application's exception handler as
  `UnrecognisedInboundDocument`, and the other documents of the batch are returned as usual, so one
  unreadable document cannot keep the rest of an inbox from being read. This applies to `peppol`,
  `fr_pdp`, and an `AbstractHttpDriver` subclass referenced by class whose constructor passes the
  fourth argument on to `AbstractHttpDriver`. A driver left without an exception handler (built by
  hand, in an `extend()` factory, or by a constructor that drops the argument) throws the exception
  instead, which stops the batch.

### Added

- `Vimatech\EInvoicing\Exceptions\UnrecognisedInboundDocument`, extending `EInvoicingException`,
  carrying the `network`, the `messageId`, the `declaredFormat` (or `null`) and the provider's `raw`
  entry, including the still-encoded body. Its `context()` (network, message id, declared format) is
  what Laravel adds to the log entry. Register a `reportable()` callback for it to keep or alert on
  the document.
- `AbstractHttpDriver` accepts an optional `ExceptionHandler` as a fourth constructor argument,
  which `NetworkManager` passes to the built-in drivers and to any `AbstractHttpDriver` subclass it
  instantiates by class, and exposes `inboundDocuments()` and `inboundFormat()` to subclasses that read an
  inbox.

### Upgrading from 2.3.0

1. Code that selected Factur-X on the `fr_pdp` network because `supports()` said so was failing at
   generation; it now gets `false` and should fall back to `Format::Cii` or `Format::Ubl`.
2. Inbound documents without a declared format may now carry a different `format` than before.
   Anything that branches on `InboundDocument::$format` should handle `Format::FacturX`.
3. Unrecognisable inbound documents appear in your exception reports instead of in the batch.
4. A subclass of `AbstractHttpDriver` that redefines the constructor needs checking when
   `NetworkManager` builds it by class, since it now passes the `ExceptionHandler` as a fourth
   argument:
   - a constructor whose fourth parameter has another type receives the `ExceptionHandler` there;
   - a constructor with three parameters that calls `parent::__construct($http, $config, $key)`
     drops the handler without any message, and its `receive()` then throws
     `UnrecognisedInboundDocument` and stops the batch on the first unrecognisable document.

   Accept the `ExceptionHandler` as the fourth parameter and pass it to `parent::__construct()`.

## [2.3.0] - 2026-09-26

### Fixed

- The item net price (BT-146) was rendered through the amount formatter and rounded to two decimals:
  a line of 1000 items at 0.125 carried a price of `0.13` next to a line net amount (BT-131) of
  `125.00`. EN 16931 does not limit the decimals of a price, only of amounts. `cbc:PriceAmount` and
  `ram:ChargeAmount` now carry the price at its own precision: at least two decimals, trailing zeros
  trimmed beyond that, up to six. A price with a seventh decimal is refused.
- VAT rates (BT-119, BT-152) were rounded to two decimals: 9.975 % was emitted as `9.98`, so the VAT
  amount (BT-117) no longer matched the rate the document displayed. Rates are now rendered with up
  to four decimals, at least two, trailing zeros trimmed. A rate with a fifth decimal is refused
  rather than rounded.
- Amounts were rounded to two decimals without notice: an amount of 1.235 was emitted as `1.24`,
  so the document stated a value the issuer never invoiced. An amount that two decimals cannot
  represent (EN 16931 `BR-DEC`) is now refused with an `InvalidInvoice` naming the business term
  and, for a line or a VAT breakdown, which one. Binary float noise is not mistaken for a third
  decimal: `0.1 + 0.2` still renders as `0.30`.

### Added

- `CanonicalInvoice::$amountDecimals`, an optional last constructor argument defaulting to `2`: the
  ISO 4217 minor unit of the document currency (BT-5) as the issuer fixed it, from 0 to 4. The
  derived totals (BT-106, BT-110, BT-112, BT-115) are rounded at this scale, and the arithmetic
  checks of `InvoiceValidator` (BT-131, `BR-CO-17`, `BR-CO-10`) round at it and allow two of its
  smallest units as tolerance, which is the former fixed 0.02 at two decimals. It does not relax the
  XML rule above: a JPY document renders `1000.00`, a TND document with a real third decimal is
  refused.
- `EInvoiceManager::transmit()` (and `EInvoice::transmit()`) transmits a `GeneratedDocument` already
  rendered, routed with its `CanonicalInvoice`, firing the same events as `send()`. It refuses a
  document whose invoice number differs from the invoice's. `send()` is now `generate()` followed by
  `transmit()`, with unchanged behaviour.
- `GeneratedDocument::fromStored()` rebuilds a document from stored contents, a `Format` and the
  invoice number, with exactly the MIME type, profile and file name `generate()` sets. It refuses
  contents that are not a UBL invoice or credit note, or a CII invoice, carrying that invoice number,
  and throws `NotImplemented` for `Format::FacturX`.
- `Format::profile()` and `Format::filename()`, now the single source of both values for the
  generators and `fromStored()`.
- `Decimal::unitPrice()`, and an optional business-term label on `Decimal::amount()` and
  `Decimal::percent()` used in their error messages.
- The namespace constants `UblGenerator::CBC`, `UblGenerator::INVOICE_NS`,
  `UblGenerator::CREDIT_NOTE_NS`, `CiiGenerator::RSM` and `CiiGenerator::RAM` are public.

### Upgrading from 2.2.x

1. Documents whose amounts carry at most two decimals, rates at most two and prices at most two
   generate byte for byte as before.
2. Generation now throws `InvalidInvoice` for an amount with a third decimal, a rate with a fifth or
   a price with a seventh, where it used to round. Round such values in your application, at the
   point where the rounding is a business decision, before building the invoice.
3. To transmit the file you stored at issuance rather than a document rendered again, replace
   `EInvoice::send($invoice)` with
   `EInvoice::transmit(GeneratedDocument::fromStored($format, $contents, $invoice->number), $invoice)`.
4. For a currency whose minor unit is not 2, pass `amountDecimals` so the totals and the checks run
   at its scale.

## [2.2.0] - 2026-09-04

### Fixed

- The validator refused every invoice that carried neither a buyer reference (BT-10) nor a purchase
  order reference (BT-13), reporting it as `BR-AB`. **No rule with that identifier exists.** In the
  EN 16931 semantic model both terms are `0..1`, and none of the core rules published in the CEN
  validation artefacts references either one. The requirement is `PEPPOL-EN16931-R003` ("A buyer
  reference or purchase order reference MUST be provided"), which belongs to Peppol BIS Billing 3.0,
  not to the standard it profiles.

  Enforcing it on every document rejected invoices that EN 16931 accepts, including the ordinary
  business-to-business invoice of a seller who has no purchase order to quote. The practical
  consequence was worse than the rejection: the only way past it was to put an invented reference on
  a fiscal document. CII output was affected too, although it carries the plain EN 16931 guideline
  identifier and no Peppol rule governs it.

### Added

- `ValidationProfile` enum selecting the rule set a `CanonicalInvoice` is validated against:
  `En16931` for the semantic core, `PeppolBis` for the core plus the Peppol BIS Billing 3.0
  additions. `UblGenerator` selects `PeppolBis`, `CiiGenerator` selects `En16931`.
- `InvoiceValidator::assertConformsTo()` and `InvoiceValidator::violations()`, both taking a
  `ValidationProfile` and defaulting to `En16931`.

### Deprecated

- `InvoiceValidator::assert()` and `InvoiceValidator::collect()`, and their
  `$requireElectronicAddress` argument. That argument only ever meant "validate for Peppol", so
  `true` now selects `ValidationProfile::PeppolBis` and behaviour is unchanged for every existing
  caller. Both are removed in 3.0.0; pass a `ValidationProfile` instead.

### Upgrading from 2.1.x

1. Nothing is required. Every document that generated before still generates, byte for byte.
2. Invoices previously refused for a missing buyer or purchase order reference now generate as CII
   and as plain EN 16931. If you relied on that refusal (because you transmit through Peppol, or to
   a CIUS that carries the requirement, such as XRechnung via `BR-DE-15`), validate explicitly with
   `InvoiceValidator::assertConformsTo($invoice, ValidationProfile::PeppolBis)`.
3. The requirement remains enforced, unchanged, for every UBL document: `UblGenerator` emits Peppol
   BIS Billing 3.0 and validates against it.

## [2.1.0] - 2026-09-03

### Added

- `PrecedingInvoiceReference` DTO and the optional `CanonicalInvoice::$precedingInvoiceReference`
  constructor argument, carrying EN 16931 group **BG-3**: the number of the referenced invoice
  (BT-25) and, optionally, its issue date (BT-26). The canonical model previously had no way to
  express which invoice a credit note corrects, so the information could not reach a document at
  all, and a credit note that names no preceding invoice is rejected by the profiles that require
  the group, at transmission rather than at build time.
- `UblGenerator` emits it as `cac:BillingReference/cac:InvoiceDocumentReference`, sequenced between
  `cac:OrderReference` and `cac:AccountingSupplierParty`.
- `CiiGenerator` emits it as `ram:InvoiceReferencedDocument` under
  `ram:ApplicableHeaderTradeSettlement`, sequenced **after**
  `ram:SpecifiedTradeSettlementHeaderMonetarySummation` as `HeaderTradeSettlementType` requires.
- `InvoiceValidator` refuses a reference whose number is blank rather than emitting an empty
  `cbc:ID` / `ram:IssuerAssignedID`.

The argument is appended after `$metadata`, so no existing positional or named call changes. The
group is emitted only when it is set: documents built by 2.0.x code are byte-identical.

Neither generator keys the group on the document type. EN 16931 makes BG-3 conditional (0..n) and
valid on a `380` invoice, where it references the partial or pre-payment invoices a final invoice
completes; a credit note is not required by the standard itself to carry it. Requiring it for
`typeCode` `381` would refuse documents the standard accepts and would break every consumer already
producing credit notes without it. It is therefore not enforced here, and remains a candidate for
a future major.

## [2.0.0] - 2026-09-01

This release removes the paths where a misconfiguration, or a partner response the driver could
not read, produced a plausible-looking result instead of an error. Several of them changed no
signature and were therefore invisible: a configured timeout that never applied, an invoice
announced as delivered while it was still queued, an undecodable document body handed on as the
invoice itself. Every entry below under **Changed**, **Fixed** and **Removed** can alter what a
1.x application observes at runtime; the upgrade notes at the end list what to check.

### Fixed

- Inbound documents whose body could not be base64-decoded were handed to the application as the
  raw, undecoded string, presented as a valid invoice body: a corrupt fiscal document indexed and
  processed as a real one. `PeppolDriver::receive()` and `FrPdpDriver::receive()` now raise
  `NetworkException` naming the offending message id, and the batch stops rather than returning the
  readable part of it. A body that was valid base64 but decoded to a falsy string (`"0"`) was
  returned undecoded by the same expression.
- HTTP drivers sent **unauthenticated** requests when `token` was absent, empty or not a string.
  Only `base_url` was checked. On an accredited platform this means invoices rejected with no
  usable reason. A token is now required, with `'auth' => 'none'` as the explicit opt-out for
  partners that authenticate by mutual TLS or a signed header.
- `DriverConfig` silently substituted its default for any value that was not already of the exact
  PHP type it wanted. Environment variables are strings, so `PEPPOL_TIMEOUT=120` left the timeout
  at `30` and `PEPPOL_VERIFY=0` left certificate verification on. A malformed `headers` entry,
  `countries` entry or `paths` entry was dropped without a word. Whole-number and boolean strings
  are now understood; anything unreadable raises `InvalidDriverConfig`.
- `EInvoiceDelivered` was dispatched for every status not classed as a failure, including
  `Submitted` and `InTransit`, announcing the delivery of an invoice that was merely queued. It is
  now dispatched only for `Delivered` and `Accepted`.
- `EInvoiceRejected` was dispatched for `Unknown`, reporting a status absent from the driver's
  `status_map` as a refusal by the recipient. It is now dispatched only for `Rejected` and
  `Failed`; a status that is neither an arrival nor a refusal dispatches `EInvoiceDispatched`
  alone.
- `AbstractHttpDriver::exchange()` converted every exception into a transport failure, including a
  configuration error raised while building the request, presenting a permanent misconfiguration
  as a retryable network fault.
- `NetworkException::transport()` discarded the original exception. It is now chained as
  `$previous`, so the partner's response body and the original stack trace survive.
- `GeneratedDocument::save()` returned `0` instead of failing when the file could not be written.
- `DomBuilder::toXml()` cast a failed `DOMDocument::saveXML()` to an empty string, yielding an
  empty document that would then be transmitted as an invoice.
- `Decimal::amount()`, `percent()` and `quantity()` rendered `NAN` and `INF` as the literals
  `"nan"` and `"inf"`, which XSD decimal does not accept.
- `Decimal::quantity()` documented a two-fraction-digit minimum it did not apply to fractional
  values.
- README and config comments: `composer lint` does not exist (it is `composer format`); the
  `NetworkManager::extend()` example could never resolve, because `extend()` is keyed by driver
  alias and the example's config named a class; `fetchStatus($result->messageId)` passed a nullable
  value to a non-nullable parameter; and the quick-start emitted a Peppol `EndpointID` with the
  scheme duplicated into the element value instead of carried by `schemeID` alone.

### Added

- `InvalidDriverConfig`, raised for operator configuration mistakes. Separate from
  `NetworkException` so a consumer retrying a failed dispatch does not retry a fault that will
  never succeed.
- `auth` driver setting: `"token"` (default) or `"none"`.
- `AbstractHttpDriver::decodeInbound()`, a protected extension point for a partner that returns
  unencoded document bodies. Override it rather than accepting both forms, which cannot be told
  apart.

### Changed

- `DriverConfig::__construct()` now takes the network key as its first argument, so its exceptions
  can name the network at fault.
- A missing `base_url` raises `InvalidDriverConfig` instead of `NetworkException`.

### Removed

- The undocumented `payload` fallback key in `PeppolDriver`'s inbound mapping, which read an
  alternate response shape by guesswork.
- `ext-xmlwriter` and `ext-libxml` from `require`. `ext-xmlwriter` is not used anywhere in the package. `ext-libxml` is used only by `GeneratedDocument` (`libxml_use_internal_errors()` and `LIBXML_NONET`) and comes with `ext-dom`, which stays required.

### Upgrading from 1.x

1. Every HTTP network must have a `token`, or declare `'auth' => 'none'`. A network with neither
   now throws on its first request instead of transmitting unauthenticated.
2. Check the values your `networks` config actually passes. Settings that were being ignored are
   now applied: a `timeout` or `verify` you set but never took effect will start taking effect,
   and a value that cannot be read now throws at request time instead of falling back.
3. Remove any `(int)` or `(bool)` cast around `env()` in your network config. The cast turns an
   unparseable value into `0` or `false`; passing the raw value lets the package report it.
4. `receive()` can now throw `NetworkException`. If your partner returns unencoded document bodies,
   extend the driver and override `decodeInbound()`.
5. If you treat `EInvoiceDelivered` as "the invoice reached the recipient", that is now what it
   means; you will stop receiving it for submissions still in flight. If you relied on
   `EInvoiceRejected` firing for `Unknown`, poll `fetchStatus()` instead, and complete your
   `status_map` so the partner's vocabulary is actually covered.
6. `GeneratedDocument::save()` throws instead of returning `0`; drop any `if ($bytes === 0)` check.

## [1.0.0] - 2026-06-26

### Added

- Initial release.
- `CanonicalInvoice`, `Party`, `LineItem`, `TaxBreakdown`, `GeneratedDocument`, `DispatchResult`,
  `NetworkCapabilities` and `InboundDocument` readonly DTOs: the neutral, format/network-agnostic
  domain model.
- `Format` (`Ubl`, `Cii`, `FacturX`) and `LifecycleStatus` enums.
- Native `UblGenerator` producing Peppol BIS Billing 3.0 invoices and credit notes with
  `DOMDocument`, with no third-party libraries.
- Native `CiiGenerator` producing EN 16931 Cross Industry Invoice.
- `FacturXGenerator` placeholder that throws `NotImplemented` until the isolated PDF/A-3 module ships.
- Native EN 16931 mandatory-field and arithmetic validation (`InvoiceValidator`) throwing
  `InvalidInvoice` with the full list of violations.
- `EInvoiceNetwork` contract with `PeppolDriver`, `FrPdpDriver`, `NullDriver` and a documented,
  dependency-free `FakeDriver` for consumer test suites.
- Config-driven `NetworkManager` (built-in driver aliases, custom class resolution, `extend()`,
  `fake()`).
- `EInvoiceRouter`: per-country resolution with explicit fallback (`UnsupportedCountry`) and a
  per-tenant override hook.
- `EInvoice` facade and `EInvoiceManager` orchestrator.
- Lifecycle events: `EInvoiceGenerated`, `EInvoiceDispatched`, `EInvoiceDelivered`,
  `EInvoiceRejected`, `EInvoiceReceived`.
- Publishable `config/einvoicing.php` with drivers map, country routing and default profile.
- Test suite (Pest + orchestra/testbench) including UBL golden-file assertions, validation, routing
  and fallback, FakeDriver send/status/receive, events and a `Http::fake`-driven Peppol driver test.
- CI tooling: Pint (PSR-12 + strict types), PHPStan/Larastan level max.

[Unreleased]: https://github.com/vimatech-io/laravel-einvoicing/compare/v2.5.0...HEAD
[2.5.0]: https://github.com/vimatech-io/laravel-einvoicing/compare/v2.4.0...v2.5.0
[2.4.0]: https://github.com/vimatech-io/laravel-einvoicing/compare/v2.3.0...v2.4.0
[2.3.0]: https://github.com/vimatech-io/laravel-einvoicing/compare/v2.2.0...v2.3.0
[2.2.0]: https://github.com/vimatech-io/laravel-einvoicing/compare/v2.1.0...v2.2.0
[2.1.0]: https://github.com/vimatech-io/laravel-einvoicing/compare/v2.0.0...v2.1.0
[2.0.0]: https://github.com/vimatech-io/laravel-einvoicing/compare/v1.0.0...v2.0.0
[1.0.0]: https://github.com/vimatech-io/laravel-einvoicing/releases/tag/v1.0.0
