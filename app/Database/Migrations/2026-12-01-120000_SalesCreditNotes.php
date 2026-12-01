<?php

namespace App\Database\Migrations;

use App\Libraries\ArcaService;
use CodeIgniter\Database\Migration;

/**
 * Notas de crédito de venta automáticas:
 * - número fiscal asignado por ARCA en cada venta (necesario para CbtesAsoc);
 * - vínculo entre la devolución/ajuste y la NC fiscal emitida.
 */
class SalesCreditNotes extends Migration
{
    private array $saleFields = [
        'arca_cbte_tipo' => ['type' => 'SMALLINT', 'null' => true],
        'arca_pto_vta' => ['type' => 'INT', 'null' => true],
        'arca_cbte_nro' => ['type' => 'INT', 'null' => true],
    ];

    private array $returnFields = [
        'credit_note_sale_id' => ['type' => 'VARCHAR', 'constraint' => 36, 'null' => true],
        'mode' => ['type' => 'VARCHAR', 'constraint' => 20, 'default' => 'return'],
        'settlement' => ['type' => 'VARCHAR', 'constraint' => 20, 'null' => true],
        'refund_method' => ['type' => 'VARCHAR', 'constraint' => 30, 'null' => true],
    ];

    public function up()
    {
        foreach ($this->saleFields as $field => $definition) {
            if (! $this->db->fieldExists($field, 'sales')) {
                $this->forge->addColumn('sales', [$field => $definition]);
            }
        }
        foreach ($this->returnFields as $field => $definition) {
            if (! $this->db->fieldExists($field, 'sale_returns')) {
                $this->forge->addColumn('sale_returns', [$field => $definition]);
            }
        }

        $this->backfillFiscalNumbers();
    }

    public function down()
    {
        foreach (array_keys($this->returnFields) as $field) {
            if ($this->db->fieldExists($field, 'sale_returns')) {
                $this->forge->dropColumn('sale_returns', $field);
            }
        }
        foreach (array_keys($this->saleFields) as $field) {
            if ($this->db->fieldExists($field, 'sales')) {
                $this->forge->dropColumn('sales', $field);
            }
        }
    }

    /** Recupera el número fiscal de las ventas ya autorizadas desde su evento ARCA. */
    private function backfillFiscalNumbers(): void
    {
        if (! $this->db->tableExists('sales_arca_events')) {
            return;
        }
        $rows = $this->db->table('sales s')
            ->select('s.id, e.request_payload, e.response_payload')
            ->join('sales_arca_events e', 'e.id = s.arca_request_id')
            ->where('s.cae IS NOT NULL', null, false)
            ->where('s.arca_cbte_nro IS NULL', null, false)
            ->where('e.status', 'authorized')
            ->get()->getResultArray();

        foreach ($rows as $row) {
            $voucher = ArcaService::fiscalVoucherFromPayload(
                json_decode((string) $row['request_payload'], true) ?: [],
                json_decode((string) $row['response_payload'], true) ?: []
            );
            if ($voucher) {
                $this->db->table('sales')->where('id', $row['id'])->update([
                    'arca_cbte_tipo' => $voucher['tipo'],
                    'arca_pto_vta' => $voucher['pto_vta'],
                    'arca_cbte_nro' => $voucher['nro'],
                ]);
            }
        }
    }
}
