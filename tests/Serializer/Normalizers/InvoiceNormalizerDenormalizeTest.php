<?php

namespace NAV\OnlineInvoice\Tests\Serializer\Normalizers;

use NAV\OnlineInvoice\Model\Enums\CustomerVatStatusEnum;
use NAV\OnlineInvoice\Model\Enums\InvoiceAppearanceEnum;
use NAV\OnlineInvoice\Model\Enums\PaymentMethodEnum;
use NAV\OnlineInvoice\Model\Invoice;
use NAV\OnlineInvoice\Serializer\Normalizers\InvoiceItemNormalizer;
use NAV\OnlineInvoice\Serializer\Normalizers\InvoiceNormalizer;
use NAV\OnlineInvoice\Serializer\Normalizers\VatRateNormalizer;
use NAV\OnlineInvoice\Serializer\Normalizers\VatRateSummaryNormalizer;
use NAV\OnlineInvoice\Tests\Fixtures\AllInOneFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\XmlEncoder;
use Symfony\Component\Serializer\Serializer;

/**
 * Denormalization of the invoiceData of a QueryInvoiceData response with the
 * optional elements left out, as NAV returns them.
 */
#[CoversClass(InvoiceNormalizer::class)]
class InvoiceNormalizerDenormalizeTest extends TestCase
{
    private Serializer $serializer;

    protected function setUp(): void
    {
        $vatRateNormalizer = new VatRateNormalizer(new AllInOneFactory());
        $vatRateSummaryNormalizer = new VatRateSummaryNormalizer($vatRateNormalizer);

        $this->serializer = new Serializer([
            new InvoiceNormalizer($vatRateSummaryNormalizer),
            new InvoiceItemNormalizer($vatRateNormalizer),
            $vatRateSummaryNormalizer,
            $vatRateNormalizer,
        ]);
    }

    private function denormalize(string $customerInfo, string $invoiceDetailExtra, string $summaries): Invoice
    {
        $xml = <<<XML
<InvoiceData xmlns="http://schemas.nav.gov.hu/OSA/3.0/data" xmlns:base="http://schemas.nav.gov.hu/OSA/3.0/base">
    <invoiceNumber>TEST/0001</invoiceNumber>
    <invoiceIssueDate>2026-01-02</invoiceIssueDate>
    <completenessIndicator>false</completenessIndicator>
    <invoiceMain>
        <invoice>
            <invoiceHead>
                <supplierInfo>
                    <supplierTaxNumber>
                        <base:taxpayerId>12345678</base:taxpayerId>
                        <base:vatCode>2</base:vatCode>
                        <base:countyCode>42</base:countyCode>
                    </supplierTaxNumber>
                    <supplierName>Supplier Ltd.</supplierName>
                    <supplierAddress>
                        <base:simpleAddress>
                            <base:countryCode>HU</base:countryCode>
                            <base:postalCode>1000</base:postalCode>
                            <base:city>Budapest</base:city>
                            <base:additionalAddressDetail>Example street 1.</base:additionalAddressDetail>
                        </base:simpleAddress>
                    </supplierAddress>
                </supplierInfo>
                {$customerInfo}
                <invoiceDetail>
                    <invoiceCategory>NORMAL</invoiceCategory>
                    <invoiceDeliveryDate>2026-01-01</invoiceDeliveryDate>
                    <currencyCode>HUF</currencyCode>
                    <exchangeRate>1</exchangeRate>
                    {$invoiceDetailExtra}
                    <invoiceAppearance>PAPER</invoiceAppearance>
                </invoiceDetail>
            </invoiceHead>
            <invoiceLines>
                <mergedItemIndicator>false</mergedItemIndicator>
                <line>
                    <lineNumber>1</lineNumber>
                    <lineExpressionIndicator>false</lineExpressionIndicator>
                    <lineDescription>Item</lineDescription>
                    <lineAmountsNormal>
                        <lineNetAmountData>
                            <lineNetAmount>100</lineNetAmount>
                            <lineNetAmountHUF>100</lineNetAmountHUF>
                        </lineNetAmountData>
                        <lineVatRate>
                            <vatPercentage>0.27</vatPercentage>
                        </lineVatRate>
                    </lineAmountsNormal>
                </line>
            </invoiceLines>
            <invoiceSummary>
                <summaryNormal>
                    {$summaries}
                    <invoiceNetAmount>200</invoiceNetAmount>
                    <invoiceNetAmountHUF>200</invoiceNetAmountHUF>
                    <invoiceVatAmount>32</invoiceVatAmount>
                    <invoiceVatAmountHUF>32</invoiceVatAmountHUF>
                </summaryNormal>
            </invoiceSummary>
        </invoice>
    </invoiceMain>
</InvoiceData>
XML;

        return $this->serializer->denormalize((new XmlEncoder())->decode($xml, 'xml'), Invoice::class, 'xml');
    }

    private static function summary(string $rate, string $net, string $vat): string
    {
        return <<<XML
<summaryByVatRate>
    <vatRate><vatPercentage>{$rate}</vatPercentage></vatRate>
    <vatRateNetData><vatRateNetAmount>{$net}</vatRateNetAmount><vatRateNetAmountHUF>{$net}</vatRateNetAmountHUF></vatRateNetData>
    <vatRateVatData><vatRateVatAmount>{$vat}</vatRateVatAmount><vatRateVatAmountHUF>{$vat}</vatRateVatAmountHUF></vatRateVatData>
</summaryByVatRate>
XML;
    }

    public function testPrivatePersonWithoutOptionalElements(): void
    {
        $invoice = $this->denormalize(
            '<customerInfo><customerVatStatus>PRIVATE_PERSON</customerVatStatus></customerInfo>',
            '',
            self::summary('0.27', '100', '27'),
        );

        $this->assertSame('TEST/0001', $invoice->getInvoiceNumber());
        $this->assertSame(CustomerVatStatusEnum::PrivatePerson, $invoice->getCustomerVatStatus());
        $this->assertNull($invoice->getCustomerName());
        $this->assertNull($invoice->getCustomerAddress());
        $this->assertNull($invoice->getCustomerTaxNumber());
        $this->assertNull($invoice->getSupplierBankAccountNumber());
        $this->assertNull($invoice->getSupplierCommunityVatNumber());
        $this->assertFalse($invoice->getSelfBillingIndicator());
        $this->assertFalse($invoice->getCashAccountingIndicator());
        $this->assertNull($invoice->getPaymentMethod());
        $this->assertSame(InvoiceAppearanceEnum::Paper, $invoice->getInvoiceAppearance());
        $this->assertNull($invoice->getInvoiceGrossAmount());
        $this->assertCount(1, $invoice->getVatRateSummaries());
    }

    public function testOptionalElementsAndMoreVatRates(): void
    {
        $invoice = $this->denormalize(
            '<customerInfo>
                <customerVatStatus>DOMESTIC</customerVatStatus>
                <customerVatData>
                    <customerTaxNumber>
                        <base:taxpayerId>87654321</base:taxpayerId>
                        <base:vatCode>2</base:vatCode>
                        <base:countyCode>13</base:countyCode>
                    </customerTaxNumber>
                </customerVatData>
                <customerName>Customer Ltd.</customerName>
                <customerAddress>
                    <base:simpleAddress>
                        <base:countryCode>HU</base:countryCode>
                        <base:postalCode>2000</base:postalCode>
                        <base:city>Szentendre</base:city>
                        <base:additionalAddressDetail>Main square 2.</base:additionalAddressDetail>
                    </base:simpleAddress>
                </customerAddress>
            </customerInfo>',
            '<selfBillingIndicator>true</selfBillingIndicator>
            <paymentMethod>CARD</paymentMethod>
            <paymentDate>2026-01-10</paymentDate>
            <cashAccountingIndicator>true</cashAccountingIndicator>',
            self::summary('0.27', '100', '27').self::summary('0.05', '100', '5'),
        );

        $this->assertSame('87654321213', $invoice->getCustomerTaxNumber());
        $this->assertSame('Customer Ltd.', $invoice->getCustomerName());
        $this->assertSame('Szentendre', $invoice->getCustomerAddress()->getCity());
        $this->assertTrue($invoice->getSelfBillingIndicator());
        $this->assertTrue($invoice->getCashAccountingIndicator());
        $this->assertSame(PaymentMethodEnum::Card, $invoice->getPaymentMethod());
        $this->assertSame('2026-01-10', $invoice->getPaymentDate()->format('Y-m-d'));

        $summaries = $invoice->getVatRateSummaries();
        $this->assertCount(2, $summaries);
        $this->assertSame('27', (string) $summaries[0]->getVatAmount());
        $this->assertSame('5', (string) $summaries[1]->getVatAmount());
    }
}
