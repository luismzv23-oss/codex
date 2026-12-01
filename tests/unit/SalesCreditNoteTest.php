<?php

use App\Libraries\ArcaService;
use App\Libraries\SalesCreditNoteService;
use App\Libraries\SalesIntegrityService;
use CodeIgniter\Test\CIUnitTestCase;

final class SalesCreditNoteTest extends CIUnitTestCase
{
    public function testCreditNoteLetterFollowsSourceInvoice(): void
    {
        $this->assertSame('NC_A', SalesCreditNoteService::creditNoteTypeFor(['category' => 'invoice', 'letter' => 'A']));
        $this->assertSame('NC_B', SalesCreditNoteService::creditNoteTypeFor(['category' => 'invoice', 'letter' => 'B']));
        $this->assertSame('NC_C', SalesCreditNoteService::creditNoteTypeFor(['category' => 'invoice', 'letter' => 'C']));
        $this->assertSame('NC_A', SalesCreditNoteService::creditNoteTypeFor(['category' => 'invoice', 'letter' => 'M']));
    }

    public function testTicketUsesAuthorizedVoucherOrIvaCondition(): void
    {
        $ticket = ['category' => 'ticket', 'code' => 'TICKET', 'letter' => null];
        $this->assertSame('NC_B', SalesCreditNoteService::creditNoteTypeFor($ticket, [], ['arca_iva_condition' => 'Responsable Inscripto']));
        $this->assertSame('NC_C', SalesCreditNoteService::creditNoteTypeFor($ticket, [], ['arca_iva_condition' => 'Monotributista']));
        // El tipo que ARCA autorizó manda sobre la configuración.
        $this->assertSame('NC_C', SalesCreditNoteService::creditNoteTypeFor($ticket, ['arca_cbte_tipo' => 11], ['arca_iva_condition' => 'Responsable Inscripto']));
    }

    public function testSettlementRules(): void
    {
        $customer = ['customer_id' => 'c1', 'customer_name_snapshot' => 'Shefri Pizzas', 'customer_document_snapshot' => '30-1'];
        $this->assertSame('none', SalesCreditNoteService::resolveSettlement($customer, 0, 'refund'));
        $this->assertSame('credit', SalesCreditNoteService::resolveSettlement($customer, 100, 'credit'));
        $this->assertSame('refund', SalesCreditNoteService::resolveSettlement($customer, 100, 'refund'));
        // Consumidor Final no puede quedar con saldo a favor.
        $this->assertSame('refund', SalesCreditNoteService::resolveSettlement(['customer_id' => null], 100, 'credit'));
        $this->assertSame('refund', SalesCreditNoteService::resolveSettlement(['customer_id' => 'cf', 'customer_name_snapshot' => 'Consumidor Final'], 100, 'credit'));
    }

    public function testLinesProrateGlobalDiscountLikeReturns(): void
    {
        // Dos ítems por 1210 + 605 = 1815 y un descuento global que deja el total en 1633,50 (-10 %).
        $sale = ['total' => 1633.50];
        $items = [
            ['id' => 'i1', 'quantity' => 2, 'unit_price' => 500, 'discount_amount' => 0, 'subtotal' => 1000, 'tax_total' => 210, 'line_total' => 1210, 'tax_rate' => 21, 'brand' => 'X'],
            ['id' => 'i2', 'quantity' => 1, 'unit_price' => 500, 'discount_amount' => 0, 'subtotal' => 500, 'tax_total' => 105, 'line_total' => 605, 'tax_rate' => 21],
        ];
        $nc = SalesCreditNoteService::buildLines($sale, $items, ['i1' => 1]);

        $this->assertCount(1, $nc['items']);
        $this->assertSame(544.5, $nc['total']);
        $this->assertSame(94.5, $nc['tax_total']);
        $this->assertSame(450.0, $nc['subtotal']);
        $this->assertSame(1, $nc['items'][0]['line_number']);
        $this->assertArrayNotHasKey('id', $nc['items'][0]);
        $this->assertArrayNotHasKey('brand', $nc['items'][0]);
        // Coincide con el precio que usa la devolución para descontar la factura.
        $unit = (new SalesIntegrityService())->returnUnitPrice($sale, $items, $items[0]);
        $this->assertEqualsWithDelta($unit * 1, $nc['total'], 0.01);
    }

    public function testFullCreditEqualsInvoiceTotal(): void
    {
        $sale = ['total' => 1815];
        $items = [
            ['id' => 'i1', 'quantity' => 3, 'unit_price' => 100, 'subtotal' => 300, 'tax_total' => 63, 'line_total' => 363],
            ['id' => 'i2', 'quantity' => 4, 'unit_price' => 300, 'subtotal' => 1200, 'tax_total' => 252, 'line_total' => 1452],
        ];
        $nc = SalesCreditNoteService::buildLines($sale, $items, ['i1' => 3, 'i2' => 4]);
        $this->assertSame(1815.0, $nc['total']);
        $this->assertSame(315.0, $nc['tax_total']);
        $this->assertSame(round($nc['subtotal'] + $nc['tax_total'], 2), $nc['total']);
    }

    public function testFiscalVoucherIsReadFromWsfeResponse(): void
    {
        $response = ['FeCabResp' => ['PtoVta' => 6, 'CbteTipo' => 6], 'FeDetResp' => ['FECAEDetResponse' => ['CbteDesde' => 418, 'CAE' => '86473878001110']]];
        $this->assertSame(['tipo' => 6, 'pto_vta' => 6, 'nro' => 418], ArcaService::fiscalVoucherFromPayload([], $response));
    }

    public function testFiscalVoucherFallsBackToRequestPayloads(): void
    {
        $wsfe = ['FeCAEReq' => ['FeCabReq' => ['PtoVta' => 3, 'CbteTipo' => 1], 'FeDetReq' => ['FECAEDetRequest' => ['CbteDesde' => 77]]]];
        $this->assertSame(['tipo' => 1, 'pto_vta' => 3, 'nro' => 77], ArcaService::fiscalVoucherFromPayload($wsfe, []));
        $mtx = ['comprobanteCAERequest' => ['codigoTipoComprobante' => 1, 'numeroPuntoVenta' => 2, 'numeroComprobante' => 15]];
        $this->assertSame(['tipo' => 1, 'pto_vta' => 2, 'nro' => 15], ArcaService::fiscalVoucherFromPayload($mtx, []));
        $this->assertNull(ArcaService::fiscalVoucherFromPayload(['status' => 'authorized'], []));
    }

    public function testAssociatedVoucherUsesSourceFiscalNumber(): void
    {
        $source = ['sale_number' => 'FCB-00001077', 'cae' => '86473878001110', 'arca_cbte_tipo' => 6, 'arca_pto_vta' => 6, 'arca_cbte_nro' => 418, 'issue_date' => '2026-11-21 17:37:00'];
        $this->assertSame(
            ['Tipo' => 6, 'PtoVta' => 6, 'Nro' => 418, 'Cuit' => 30719167124, 'CbteFch' => '20261121'],
            ArcaService::buildAssociatedVoucher($source, '30-71916712-4')
        );
    }

    public function testAssociatedVoucherRequiresAuthorizedSource(): void
    {
        $this->expectException(RuntimeException::class);
        ArcaService::buildAssociatedVoucher(['sale_number' => 'FCA-00000004', 'cae' => null], '30719167124');
    }

    public function testVoucherColumnsOnlyWhenAuthorized(): void
    {
        $this->assertSame([], ArcaService::voucherColumns(['cae' => null, 'voucher' => ['tipo' => 6, 'pto_vta' => 1, 'nro' => 5]]));
        $this->assertSame(['arca_cbte_tipo' => 8, 'arca_pto_vta' => 6, 'arca_cbte_nro' => 9],
            ArcaService::voucherColumns(['cae' => '1', 'voucher' => ['tipo' => 8, 'pto_vta' => 6, 'nro' => 9]]));
        $this->assertSame(1025, ArcaService::sequenceNumber('FCB-00001025'));
    }
}
