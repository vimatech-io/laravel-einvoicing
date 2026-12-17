# Errors and retries

Which exceptions a network call throws, and which ones are safe to retry.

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

## The partner refuses the request

This is an HTTP 400 or 422. The HTTP drivers throw `Vimatech\EInvoicing\Exceptions\RequestRefused`.

The partner read the request and refused it, so sending it again unchanged is refused again. The exception carries:

- `network`
- `status`: the HTTP code
- `reason`: the partner's `reason`, or `motif` for `fr_pdp`
- `payload`: the decoded body

`send()` and `transmit()` first fire `EInvoiceDispatched` and `EInvoiceRejected` with a `Rejected` result that carries the reason. Then they rethrow.

## The response cannot be read

If a submission is answered with something that is not a JSON object (an HTML page from a proxy, a bare string, a list), the drivers throw `Vimatech\EInvoicing\Exceptions\UnreadableResponse`. It carries `network`, `status` and the raw `body`.

Do not retry an `UnreadableResponse` blindly. The partner may have accepted the document. Reconcile with the partner first, or the invoice may be sent twice. No event fires.

On reads (`fetchStatus()`, `receive()`), an empty body reports nothing (`Unknown`, no documents). A body that is not JSON raises `UnreadableResponse`.

## Success with an empty body

This is often HTTP 202. It means the partner accepted the document without details. `send()` returns `Submitted` with no message id.

## Any other failure

No answer, a timeout, HTTP 409, any 4xx other than 400 and 422, and 5xx all throw a plain `NetworkException`. It fires neither `EInvoiceDispatched` nor `EInvoiceRejected`.

Some of these do not succeed on a retry until something else changes (401, 403, 404, 409). Cap the attempts of any retry loop.
