<?php

declare(strict_types=1);

use Vimatech\EInvoicing\Dtos\CanonicalInvoice;
use Vimatech\EInvoicing\Dtos\Party;
use Vimatech\EInvoicing\Dtos\PrecedingInvoiceReference;
use Vimatech\EInvoicing\Enums\Format;
use Vimatech\EInvoicing\Formats\CiiGenerator;
use Vimatech\EInvoicing\Tests\Support\InvoiceFactory;

function ciiNamespaces(DOMXPath $xpath): void
{
    $xpath->registerNamespace('rsm', 'urn:un:unece:uncefact:data:standard:CrossIndustryInvoice:100');
    $xpath->registerNamespace('ram', 'urn:un:unece:uncefact:data:standard:ReusableAggregateBusinessInformationEntity:100');
    $xpath->registerNamespace('qdt', 'urn:un:unece:uncefact:data:standard:QualifiedDataType:100');
}

it('produces well-formed EN 16931 CII', function () {
    $document = (new CiiGenerator)->generate(InvoiceFactory::standardInvoice());

    expect($document->format)->toBe(Format::Cii)
        ->and($document->profile)->toBe(CiiGenerator::GUIDELINE_ID)
        ->and($document->filename)->toBe('INV-2024-0001-cii.xml');

    $dom = new DOMDocument;
    expect($dom->loadXML($document->contents))->toBeTrue();
});

it('carries the EN 16931 guideline identifier and totals', function () {
    $xml = (new CiiGenerator)->generate(InvoiceFactory::standardInvoice())->contents;

    $dom = new DOMDocument;
    $dom->loadXML($xml);
    $xpath = new DOMXPath($dom);
    ciiNamespaces($xpath);

    expect($xpath->evaluate('string(//ram:GuidelineSpecifiedDocumentContextParameter/ram:ID)'))
        ->toBe(CiiGenerator::GUIDELINE_ID)
        ->and($xpath->evaluate('string(//ram:SpecifiedTradeSettlementHeaderMonetarySummation/ram:DuePayableAmount)'))
        ->toBe('1512.50')
        ->and($xpath->evaluate('count(//ram:IncludedSupplyChainTradeLineItem)'))
        ->toBe(2.0);
});

it('emits the preceding invoice reference after the monetary summation', function () {
    $xml = (new CiiGenerator)->generate(InvoiceFactory::creditNoteCorrecting())->contents;

    $dom = new DOMDocument;
    $dom->loadXML($xml);
    $xpath = new DOMXPath($dom);
    ciiNamespaces($xpath);

    $referenced = '//ram:ApplicableHeaderTradeSettlement/ram:InvoiceReferencedDocument';

    expect($xpath->evaluate("string({$referenced}/ram:IssuerAssignedID)"))
        ->toBe('INV-2024-0001')
        ->and($xpath->evaluate("string({$referenced}/ram:FormattedIssueDateTime/qdt:DateTimeString)"))
        ->toBe('20240115')
        ->and($xpath->evaluate("string({$referenced}/ram:FormattedIssueDateTime/qdt:DateTimeString/@format)"))
        ->toBe('102')
        ->and($xpath->evaluate("count({$referenced}/preceding-sibling::ram:SpecifiedTradeSettlementHeaderMonetarySummation)"))
        ->toBe(1.0);
});

it('omits the issue date when the preceding reference carries none', function () {
    $creditNote = InvoiceFactory::creditNoteCorrecting();
    $invoice = new CanonicalInvoice(
        number: $creditNote->number,
        issueDate: $creditNote->issueDate,
        currency: $creditNote->currency,
        seller: $creditNote->seller,
        buyer: $creditNote->buyer,
        lines: $creditNote->lines,
        taxBreakdowns: $creditNote->taxBreakdowns,
        typeCode: $creditNote->typeCode,
        buyerReference: $creditNote->buyerReference,
        precedingInvoiceReference: new PrecedingInvoiceReference('INV-2024-0001'),
    );

    $xml = (new CiiGenerator)->generate($invoice)->contents;

    $dom = new DOMDocument;
    $dom->loadXML($xml);
    $xpath = new DOMXPath($dom);
    ciiNamespaces($xpath);

    expect($xpath->evaluate('string(//ram:InvoiceReferencedDocument/ram:IssuerAssignedID)'))
        ->toBe('INV-2024-0001')
        ->and($xpath->evaluate('count(//ram:InvoiceReferencedDocument/ram:FormattedIssueDateTime)'))
        ->toBe(0.0);
});

it('omits InvoiceReferencedDocument when no preceding invoice is referenced', function () {
    $xml = (new CiiGenerator)->generate(InvoiceFactory::creditNote())->contents;

    expect($xml)->not->toContain('InvoiceReferencedDocument');
});

it('omits the line VAT rate of an item not subject to VAT (BR-O-05)', function () {
    $dom = new DOMDocument;
    $dom->loadXML((new CiiGenerator)->generate(InvoiceFactory::outOfScopeInvoice())->contents);
    $xpath = new DOMXPath($dom);
    ciiNamespaces($xpath);

    $lineTax = '//ram:SpecifiedLineTradeSettlement/ram:ApplicableTradeTax';

    expect($xpath->evaluate("count({$lineTax}/ram:RateApplicablePercent)"))->toBe(0.0)
        ->and($xpath->evaluate("string({$lineTax}/ram:CategoryCode)"))->toBe('O');
});

it('carries the endpoint as the electronic address and the email as the contact (BT-34, BT-43)', function () {
    $dom = new DOMDocument;
    $dom->loadXML((new CiiGenerator)->generate(InvoiceFactory::standardInvoice())->contents);
    $xpath = new DOMXPath($dom);
    ciiNamespaces($xpath);

    $seller = '//ram:SellerTradeParty';

    expect($xpath->evaluate("string({$seller}/ram:URIUniversalCommunication/ram:URIID)"))->toBe('0123456789')
        ->and($xpath->evaluate("string({$seller}/ram:URIUniversalCommunication/ram:URIID/@schemeID)"))->toBe('0208')
        ->and($xpath->evaluate("string({$seller}/ram:DefinedTradeContact/ram:PersonName)"))->toBe('John Doe')
        ->and($xpath->evaluate("string({$seller}/ram:DefinedTradeContact/ram:TelephoneUniversalCommunication/ram:CompleteNumber)"))->toBe('+32 25 21 12 34')
        ->and($xpath->evaluate("string({$seller}/ram:DefinedTradeContact/ram:EmailURIUniversalCommunication/ram:URIID)"))->toBe('john.doe@supplier.test')
        ->and($xpath->evaluate("count({$seller}/ram:DefinedTradeContact/following-sibling::ram:PostalTradeAddress)"))->toBe(1.0)
        ->and($xpath->evaluate("count({$seller}/ram:URIUniversalCommunication/following-sibling::ram:SpecifiedTaxRegistration)"))->toBe(1.0)
        ->and($xpath->evaluate('string(//ram:BuyerTradeParty/ram:URIUniversalCommunication/ram:URIID)'))->toBe('9876543210');
});

it('emits no electronic address for a party without an endpoint', function () {
    $base = InvoiceFactory::standardInvoice();
    $seller = new Party(...array_merge(get_object_vars($base->seller), ['endpointId' => null, 'endpointScheme' => null]));
    $invoice = new CanonicalInvoice(...array_merge(get_object_vars($base), ['seller' => $seller]));

    $dom = new DOMDocument;
    $dom->loadXML((new CiiGenerator)->generate($invoice)->contents);
    $xpath = new DOMXPath($dom);
    ciiNamespaces($xpath);

    expect($xpath->evaluate('count(//ram:SellerTradeParty/ram:URIUniversalCommunication)'))->toBe(0.0);
});

it('emits no empty element for a blank optional value', function () {
    $base = InvoiceFactory::blankOptionalTextInvoice();
    $invoice = new CanonicalInvoice(...array_merge(get_object_vars($base), [
        'buyer' => new Party(...array_merge(get_object_vars($base->buyer), ['endpointId' => '', 'endpointScheme' => ' '])),
        'buyerReference' => '',
    ]));

    $dom = new DOMDocument;
    $dom->loadXML((new CiiGenerator)->generate($invoice)->contents);
    $xpath = new DOMXPath($dom);
    ciiNamespaces($xpath);

    expect($xpath->evaluate("count(//*[not(*) and normalize-space(.) = ''][not(self::ram:ApplicableHeaderTradeDelivery)])"))->toBe(0.0);
});

it('carries the trading name, subdivision, BIC and buyer item identifier (BT-28, BT-39, BT-86, BT-156)', function () {
    $dom = new DOMDocument;
    $dom->loadXML((new CiiGenerator)->generate(InvoiceFactory::describedInvoice())->contents);
    $xpath = new DOMXPath($dom);
    ciiNamespaces($xpath);

    $seller = '//ram:SellerTradeParty';
    $means = '//ram:SpecifiedTradeSettlementPaymentMeans';

    expect($xpath->evaluate("string({$seller}/ram:SpecifiedLegalOrganization/ram:ID/following-sibling::ram:TradingBusinessName)"))->toBe('Supplier Shop')
        ->and($xpath->evaluate("string({$seller}/ram:PostalTradeAddress/ram:CountryID/following-sibling::ram:CountrySubDivisionName)"))->toBe('Brussels-Capital')
        ->and($xpath->evaluate("string({$means}/ram:PayeePartyCreditorFinancialAccount/following-sibling::ram:PayeeSpecifiedCreditorFinancialInstitution/ram:BICID)"))->toBe('GEBABEBB')
        ->and($xpath->evaluate('string(//ram:SpecifiedTradeProduct[1]/ram:SellerAssignedID/following-sibling::ram:BuyerAssignedID)'))->toBe('BUYER-7');
});
