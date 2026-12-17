# Faking a network in your tests

How to swap a network for `FakeDriver` and assert on what was sent.

`FakeDriver` is made for your own test suite. There is no HTTP and no credentials:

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
