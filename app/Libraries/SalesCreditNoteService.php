<?php

namespace App\Libraries;

use RuntimeException;

/**
 * Reglas de la nota de crédito de venta emitida desde una factura o ticket.
 *
 * Funciones puras (sin base de datos): el controlador las usa para armar la
 * NC fiscal, decidir la letra y cómo se liquida lo ya cobrado.
 */
class SalesCreditNoteService
{
    public const MODES = ['return' => 'Devolución de mercadería', 'adjustment' => 'Ajuste / bonificación (sin stock)'];
    public const SETTLEMENTS = ['credit' => 'Saldo a favor del cliente', 'refund' => 'Reintegro en caja'];
    public const REFUND_METHODS = ['cash' => 'Efectivo', 'transfer' => 'Transferencia'];

    /** Código del tipo de NC que corresponde al comprobante de origen. */
    public static function creditNoteTypeFor(array $sourceDocument, array $source = [], array $settings = []): string
    {
        $byAfip = [1 => 'A', 6 => 'B', 11 => 'C', 51 => 'A'];
        $letter = strtoupper(trim((string) ($sourceDocument['letter'] ?? '')));
        if ($letter === '' && !empty($source['arca_cbte_tipo'])) {
            $letter = $byAfip[(int) $source['arca_cbte_tipo']] ?? '';
        }
        if ($letter === '' && ($sourceDocument['category'] ?? '') === 'ticket') {
            $letter = ArcaService::afipVoucherType($sourceDocument, $settings) === 11 ? 'C' : 'B';
        }
        return match ($letter) {
            'A', 'M' => 'NC_A',
            'C' => 'NC_C',
            default => 'NC_B',
        };
    }

    /** Venta sin cliente identificable: no puede quedar saldo a favor. */
    public static function isAnonymousCustomer(array $sale): bool
    {
        if (empty($sale['customer_id'])) {
            return true;
        }
        $name = mb_strtolower(trim((string) ($sale['customer_name_snapshot'] ?? '')));
        $document = strtoupper(trim((string) ($sale['customer_document_snapshot'] ?? '')));
        return $name === 'consumidor final' || $document === 'CF';
    }

    /**
     * Cómo se liquida lo cobrado: 'none' si no hay pagos, 'refund' obligatorio
     * para clientes anónimos, o lo elegido ('credit' por defecto).
     */
    public static function resolveSettlement(array $sale, float $paid, string $requested): string
    {
        if ($paid <= 0) {
            return 'none';
        }
        if (self::isAnonymousCustomer($sale)) {
            return 'refund';
        }
        return $requested === 'refund' ? 'refund' : 'credit';
    }

    /**
     * Ítems y totales de la NC para las cantidades acreditadas.
     * Prorratea descuentos globales y recargos igual que la devolución
     * (SalesIntegrityService::returnUnitPrice): total de la NC = Σ precio devuelto.
     *
     * @param array $saleItems ítems de la venta de origen
     * @param array $quantities [sale_item_id => cantidad]
     */
    public static function buildLines(array $sale, array $saleItems, array $quantities): array
    {
        $gross = array_sum(array_map(static fn(array $i): float => (float) $i['line_total'], $saleItems));
        $factor = $gross > 0 ? (float) $sale['total'] / $gross : 0.0;
        $lines = [];
        $line = 1;
        foreach ($saleItems as $item) {
            $qty = (float) ($quantities[$item['id']] ?? 0);
            $sold = (float) $item['quantity'];
            if ($qty <= 0 || $sold <= 0) {
                continue;
            }
            $share = $qty / $sold * $factor;
            $total = round((float) $item['line_total'] * $share, 2);
            $tax = round((float) ($item['tax_total'] ?? 0) * $share, 2);
            $row = $item;
            unset($row['id'], $row['sale_id'], $row['created_at'], $row['updated_at'], $row['brand']);
            $lines[] = array_merge($row, [
                'line_number' => $line++,
                'quantity' => $qty,
                'returned_quantity' => 0,
                'unit_price' => round((float) $item['unit_price'] * $factor, 4),
                'discount_amount' => round((float) ($item['discount_amount'] ?? 0) * $qty / $sold * $factor, 2),
                'subtotal' => round($total - $tax, 2),
                'tax_total' => $tax,
                'line_total' => $total,
            ]);
        }
        $total = round(array_sum(array_column($lines, 'line_total')), 2);
        $tax = round(array_sum(array_column($lines, 'tax_total')), 2);
        return ['items' => $lines, 'total' => $total, 'tax_total' => $tax, 'subtotal' => round($total - $tax, 2)];
    }

    /** Valida tipo y liquidación recibidos del formulario. */
    public static function normalizeInput(array $input): array
    {
        $mode = (string) ($input['mode'] ?? 'return');
        if (!isset(self::MODES[$mode])) {
            throw new RuntimeException('Tipo de nota de crédito no válido.');
        }
        $method = (string) ($input['refund_method'] ?? 'cash');
        return [
            'mode' => $mode,
            'settlement' => (string) ($input['settlement'] ?? 'credit'),
            'refund_method' => isset(self::REFUND_METHODS[$method]) ? $method : 'cash',
        ];
    }
}
