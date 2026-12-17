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

Build an invoice once, turn it into a Peppol BIS Billing 3.0 (UBL) or EN 16931 CII XML document, and send it through the network you choose. A network is a Peppol access point, a French PDP (an approved invoicing platform) or your own driver.

## Why Laravel E-Invoicing?

- The XML is built by the package itself, with PHP's `ext-dom`. It uses no UBL, CII or PDF library.
- Network calls use Laravel's HTTP client. The package has no other runtime dependency.
- You build one neutral invoice object. No format or vendor concept leaks into your application.
- The invoice is checked before anything is rendered or sent.

## Features

| Feature | Supported |
|---|---|
| Peppol BIS Billing 3.0 (UBL invoice and credit note) and EN 16931 CII | Yes |
| Factur-X (PDF/A-3) | No, it throws `NotImplemented` |
| One neutral invoice model (`CanonicalInvoice`) | Yes |
| Validation before rendering or sending, with one message per problem | Yes |
| Money is never rounded silently | Yes |
| Peppol, French PDP, null and fake drivers, and your own | Yes |
| Per-country routing, with a fallback and a per-tenant override | Yes |
| Receiving inbound documents and lifecycle events | Yes |
| Document-level allowances and charges, multi-currency VAT accounting | No |

## Requirements

- PHP 8.3, 8.4 or 8.5
- Laravel 12 or 13
- Extensions: `ext-dom`, `ext-mbstring`

## Installation

Install the package:

```bash
composer require vimatech/laravel-einvoicing
```

Publish the config if you want to edit it:

```bash
php artisan vendor:publish --tag=einvoicing-config
```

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

Must know:

- Do not retry an `UnreadableResponse` blindly. The partner may have accepted the document, so a retry can send the invoice twice.
- The package reads the `einvoicing` config once per container. Changing credentials at runtime has no effect, and a queue worker would send every tenant's invoices with the first tenant's credentials.
- The built-in validation is a pre-flight check. Run generated XML through the official Peppol or CEN validator before production.

## Documentation

- [Building an invoice](https://github.com/vimatech-io/laravel-einvoicing/blob/main/docs/invoices.md): the invoice model, precision, currency scale, credit notes.
- [Generating a document](https://github.com/vimatech-io/laravel-einvoicing/blob/main/docs/generating.md): UBL and CII output and what each carries.
- [Validation](https://github.com/vimatech-io/laravel-einvoicing/blob/main/docs/validation.md): which rules run, tolerances, and what is not checked.
- [Sending and routing](https://github.com/vimatech-io/laravel-einvoicing/blob/main/docs/sending.md): send, route by country, transmit a stored document, events.
- [Errors and retries](https://github.com/vimatech-io/laravel-einvoicing/blob/main/docs/errors.md): which exceptions a network call throws and which are safe to retry.
- [Receiving documents](https://github.com/vimatech-io/laravel-einvoicing/blob/main/docs/receiving.md): inbound documents, decoding, format detection.
- [Configuration](https://github.com/vimatech-io/laravel-einvoicing/blob/main/docs/configuration.md): config keys, adapting a driver to your partner, per-tenant credentials.
- [Custom drivers](https://github.com/vimatech-io/laravel-einvoicing/blob/main/docs/custom-drivers.md): add your own network driver.
- [Faking a network in tests](https://github.com/vimatech-io/laravel-einvoicing/blob/main/docs/faking.md): `FakeDriver` and its assertions.

## Testing

```bash
composer test      # Pest + orchestra/testbench
composer analyse   # PHPStan, level max
composer format    # Laravel Pint
```

## Changelog

See [CHANGELOG.md](https://github.com/vimatech-io/laravel-einvoicing/blob/main/CHANGELOG.md). Upgrade notes for each release are in it.

## Contributing

Contributions are welcome. Run `composer test`, `composer analyse` and `composer format` before you open a pull request. See [CONTRIBUTING](https://github.com/vimatech-io/laravel-einvoicing/blob/main/CONTRIBUTING.md).

## Security

Do not open a public issue for a vulnerability. Follow the [security policy](https://github.com/vimatech-io/laravel-einvoicing/blob/main/SECURITY.md).

## License

MIT. See the [license file](https://github.com/vimatech-io/laravel-einvoicing/blob/main/LICENSE).

## Credits

Built and maintained by [Vimatech](https://vimatech.io).
Created by [Adel Zemzemi](https://adelzemzemi.com/?utm_source=github&utm_medium=package&utm_campaign=laravel-einvoicing), senior software and AI engineer, Laravel specialist.
