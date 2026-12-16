<?php

declare(strict_types=1);

namespace Vimatech\EInvoicing;

use DateTimeImmutable;
use Illuminate\Contracts\Events\Dispatcher;
use Vimatech\EInvoicing\Contracts\EInvoiceNetwork;
use Vimatech\EInvoicing\Contracts\FormatGenerator;
use Vimatech\EInvoicing\Dtos\CanonicalInvoice;
use Vimatech\EInvoicing\Dtos\DispatchResult;
use Vimatech\EInvoicing\Dtos\GeneratedDocument;
use Vimatech\EInvoicing\Dtos\InboundDocument;
use Vimatech\EInvoicing\Enums\Format;
use Vimatech\EInvoicing\Enums\LifecycleStatus;
use Vimatech\EInvoicing\Events\EInvoiceDelivered;
use Vimatech\EInvoicing\Events\EInvoiceDispatched;
use Vimatech\EInvoicing\Events\EInvoiceGenerated;
use Vimatech\EInvoicing\Events\EInvoiceReceived;
use Vimatech\EInvoicing\Events\EInvoiceRejected;
use Vimatech\EInvoicing\Exceptions\EInvoicingException;
use Vimatech\EInvoicing\Exceptions\RequestRefused;
use Vimatech\EInvoicing\Formats\CiiGenerator;
use Vimatech\EInvoicing\Formats\FacturXGenerator;
use Vimatech\EInvoicing\Formats\UblGenerator;
use Vimatech\EInvoicing\Networks\FakeDriver;
use Vimatech\EInvoicing\Networks\NetworkManager;
use Vimatech\EInvoicing\Routing\EInvoiceRouter;

/**
 * The package's public entry point (resolved behind the EInvoice facade).
 *
 * It composes the format generators, the network manager and the country
 * router, and is the single place lifecycle events are dispatched from.
 */
final class EInvoiceManager
{
    /** @var array<string, FormatGenerator> */
    private array $generators = [];

    public function __construct(
        private readonly NetworkManager $networks,
        private readonly EInvoiceRouter $router,
        private readonly Dispatcher $events,
        private readonly Format $defaultFormat = Format::Ubl,
    ) {}

    public function format(Format $format): FormatGenerator
    {
        return $this->generators[$format->value] ??= match ($format) {
            Format::Ubl => new UblGenerator,
            Format::Cii => new CiiGenerator,
            Format::FacturX => new FacturXGenerator,
        };
    }

    public function generate(CanonicalInvoice $invoice, ?Format $format = null): GeneratedDocument
    {
        $document = $this->format($format ?? $this->defaultFormat)->generate($invoice);

        $this->events->dispatch(new EInvoiceGenerated($invoice, $document));

        return $document;
    }

    public function network(string $key): EInvoiceNetwork
    {
        return $this->networks->network($key);
    }

    public function route(string $country): EInvoiceNetwork
    {
        return $this->router->routeFor($country);
    }

    public function router(): EInvoiceRouter
    {
        return $this->router;
    }

    public function networks(): NetworkManager
    {
        return $this->networks;
    }

    public function send(
        CanonicalInvoice $invoice,
        ?Format $format = null,
        ?string $networkKey = null,
    ): DispatchResult {
        return $this->transmit($this->generate($invoice, $format), $invoice, $networkKey);
    }

    /**
     * Transmit a document already rendered, such as the file stored when the
     * invoice was issued. A status that is neither a delivery nor a refusal (a
     * queued submission, or a status the partner vocabulary does not cover)
     * dispatches EInvoiceDispatched alone: poll fetchStatus() for the outcome.
     *
     * A partner refusing the request (RequestRefused) is announced like a rejected status, then
     * rethrown.
     *
     * @throws EInvoicingException when the document belongs to another invoice
     * @throws RequestRefused
     */
    public function transmit(
        GeneratedDocument $document,
        CanonicalInvoice $invoice,
        ?string $networkKey = null,
    ): DispatchResult {
        if ($document->invoiceNumber !== $invoice->number) {
            throw new EInvoicingException(sprintf(
                'The document of invoice "%s" cannot be transmitted as invoice "%s".',
                $document->invoiceNumber,
                $invoice->number,
            ));
        }

        $network = $networkKey !== null
            ? $this->networks->network($networkKey)
            : $this->router->route($invoice);

        try {
            $result = $network->send($document, $invoice);
        } catch (RequestRefused $e) {
            // A failing listener must not hide the refusal: PHP chains its exception onto it.
            try {
                $this->announce($invoice, $document, new DispatchResult(
                    status: LifecycleStatus::Rejected,
                    network: $e->network,
                    reason: $e->reason,
                    occurredAt: new DateTimeImmutable,
                    raw: $e->payload,
                ));
            } finally {
                throw $e;
            }
        }

        $this->announce($invoice, $document, $result);

        return $result;
    }

    private function announce(CanonicalInvoice $invoice, GeneratedDocument $document, DispatchResult $result): void
    {
        $this->events->dispatch(new EInvoiceDispatched($invoice, $document, $result));

        match ($result->status) {
            LifecycleStatus::Delivered, LifecycleStatus::Accepted => $this->events->dispatch(new EInvoiceDelivered($result, $invoice)),
            LifecycleStatus::Rejected, LifecycleStatus::Failed => $this->events->dispatch(new EInvoiceRejected($result, $invoice)),
            default => null,
        };
    }

    /**
     * @return list<InboundDocument>
     */
    public function receive(string $networkKey): array
    {
        $documents = $this->networks->network($networkKey)->receive();

        foreach ($documents as $document) {
            $this->events->dispatch(new EInvoiceReceived($document));
        }

        return $documents;
    }

    public function fake(string $networkKey): FakeDriver
    {
        return $this->networks->fake($networkKey);
    }
}
