<?php

namespace App\Libraries;

/**
 * AccountingService — Core accounting engine.
 * Handles chart of accounts, journal entries, and financial statements.
 */
class AccountingService
{
    /**
     * Create a journal entry with balanced debit/credit lines.
     */
    public function createJournalEntry(string $companyId, array $data, array $lines): array
    {
        $db = db_connect();
        $db->transBegin();

        try {
            $totalDebit  = array_sum(array_column($lines, 'debit'));
            $totalCredit = array_sum(array_column($lines, 'credit'));

            if (round($totalDebit, 2) !== round($totalCredit, 2)) {
                throw new \RuntimeException("Asiento desbalanceado: Debe={$totalDebit}, Haber={$totalCredit}");
            }

            $lastEntry = $db->table('journal_entries')
                ->where('company_id', $companyId)
                ->selectMax('entry_number')
                ->get()->getRowArray();
            $nextNumber = ((int) ($lastEntry['entry_number'] ?? 0)) + 1;

            $entryId = app_uuid();
            $entry = [
                'id'             => $entryId,
                'company_id'     => $companyId,
                'entry_number'   => $nextNumber,
                'entry_date'     => $data['entry_date'] ?? date('Y-m-d'),
                'description'    => $data['description'] ?? '',
                'reference_type' => $data['reference_type'] ?? 'manual',
                'reference_id'   => $data['reference_id'] ?? null,
                'status'         => $data['status'] ?? 'draft',
                'total_debit'    => round($totalDebit, 2),
                'total_credit'   => round($totalCredit, 2),
                'user_id'        => $data['user_id'] ?? (auth_user() ? (auth_user()['id'] ?? null) : null),
                'posted_at'      => ($data['status'] ?? 'draft') === 'posted' ? date('Y-m-d H:i:s') : null,
                'created_at'     => date('Y-m-d H:i:s'),
            ];

            $db->table('journal_entries')->insert($entry);

            foreach ($lines as $line) {
                $db->table('journal_entry_lines')->insert([
                    'id'               => app_uuid(),
                    'journal_entry_id' => $entryId,
                    'account_id'       => $line['account_id'],
                    'description'      => $line['description'] ?? null,
                    'debit'            => (float) ($line['debit'] ?? 0),
                    'credit'           => (float) ($line['credit'] ?? 0),
                    'created_at'       => date('Y-m-d H:i:s'),
                ]);
            }

            $db->transCommit();
            return ['ok' => true, 'entry_id' => $entryId, 'entry_number' => $nextNumber];
        } catch (\Throwable $e) {
            $db->transRollback();
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    public function postEntry(string $companyId, string $entryId): bool
    {
        $db = db_connect();
        $ok = $db->table('journal_entries')->where(['id' => $entryId, 'company_id' => $companyId, 'status' => 'draft'])
            ->update(['status' => 'posted', 'posted_at' => date('Y-m-d H:i:s')]);
        return $ok && $db->affectedRows() === 1;
    }

    public function journalFromSale(string $companyId, array $sale, array $map): array
    {
        $db = db_connect();
        $db->transBegin();
        try {
            if (!empty($sale['id'])) {
                // Serialize both confirmation paths on the same sale.
                $sql = 'SELECT id FROM ' . $db->prefixTable('sales') . ' WHERE id = ? AND company_id = ?';
                if ($db->DBDriver === 'MySQLi') { $sql .= ' FOR UPDATE'; }
                if (!$db->query($sql, [$sale['id'], $companyId])->getRowArray()) {
                    throw new \RuntimeException('Venta no disponible para esta empresa.');
                }
                $existing = $db->table('journal_entries')->where('company_id', $companyId)
                    ->where('reference_type', 'sale')->where('reference_id', $sale['id'])->get()->getRowArray();
                if ($existing) {
                    $db->transCommit();
                    return ['ok' => true, 'already_synced' => true, 'entry_id' => $existing['id']];
                }
            }
            $result = $this->createSaleJournal($companyId, $sale, $map);
            if (!$result['ok'] || !$db->transStatus()) {
                throw new \RuntimeException($result['error'] ?? 'No se pudo contabilizar la venta.');
            }
            $db->transCommit();
            return $result;
        } catch (\Throwable $e) {
            $db->transRollback();
            return ['ok' => false, 'error' => $e->getMessage()];
        }
    }

    private function createSaleJournal(string $companyId, array $sale, array $map): array
    {
        $items = !empty($sale['id']) ? db_connect()->table('sale_items')->where('sale_id', $sale['id'])->orderBy('line_number')->get()->getResultArray() : [];
        [$sale] = PaymentFiscalPolicy::forSale($sale, $items);
        $lines = [];
        $total = (float) ($sale['total'] ?? 0);
        $sub   = (float) ($sale['subtotal'] ?? 0) - (float) ($sale['global_discount_total'] ?? 0);
        $tax   = (float) ($sale['tax_total'] ?? 0);

        if (!empty($map['receivable'])) $lines[] = ['account_id' => $map['receivable'], 'debit' => $total, 'credit' => 0, 'description' => 'Venta #' . ($sale['sale_number'] ?? '')];
        if (!empty($map['revenue']))    $lines[] = ['account_id' => $map['revenue'], 'debit' => 0, 'credit' => $sub, 'description' => 'Ingreso por venta'];
        if (!empty($map['iva_debito']) && $tax > 0) $lines[] = ['account_id' => $map['iva_debito'], 'debit' => 0, 'credit' => $tax, 'description' => 'IVA Debito Fiscal'];

        return $this->createJournalEntry($companyId, [
            'description' => 'Venta #' . ($sale['sale_number'] ?? ''), 'entry_date' => substr($sale['issue_date'] ?? $sale['sale_date'] ?? date('Y-m-d'), 0, 10),
            'user_id' => $sale['user_id'] ?? $sale['created_by'] ?? null,
            'reference_type' => 'sale', 'reference_id' => $sale['id'] ?? null, 'status' => 'posted',
        ], $lines);
    }

    public function journalFromPurchase(string $companyId, array $inv, array $map): array
    {
        $lines = [];
        $total = (float) ($inv['total'] ?? 0);
        $sub   = (float) ($inv['subtotal'] ?? 0);
        $tax   = (float) ($inv['tax_total'] ?? 0);

        if (!empty($map['expense']))     $lines[] = ['account_id' => $map['expense'], 'debit' => $sub, 'credit' => 0, 'description' => 'Compra FC #' . ($inv['invoice_number'] ?? '')];
        if (!empty($map['iva_credito']) && $tax > 0) $lines[] = ['account_id' => $map['iva_credito'], 'debit' => $tax, 'credit' => 0, 'description' => 'IVA Credito Fiscal'];
        if (!empty($map['payable']))     $lines[] = ['account_id' => $map['payable'], 'debit' => 0, 'credit' => $total, 'description' => 'Proveedor'];

        return $this->createJournalEntry($companyId, [
            'description' => 'Compra FC #' . ($inv['invoice_number'] ?? ''), 'entry_date' => $inv['invoice_date'] ?? date('Y-m-d'),
            'reference_type' => 'purchase', 'reference_id' => $inv['id'] ?? null, 'status' => 'posted',
        ], $lines);
    }

    public function trialBalance(string $companyId, string $asOfDate): array
    {
        $db = db_connect();
        $accountsTable = $db->prefixTable('accounts');
        $linesTable = $db->prefixTable('journal_entry_lines');
        $entriesTable = $db->prefixTable('journal_entries');
        $rows = $db->query("
            SELECT a.id, a.code, a.name, a.account_type, a.is_group, a.level,
                COALESCE(SUM(jl.debit),0) AS total_debit, COALESCE(SUM(jl.credit),0) AS total_credit,
                COALESCE(SUM(jl.debit),0) - COALESCE(SUM(jl.credit),0) AS balance
            FROM {$accountsTable} a
            LEFT JOIN ({$linesTable} jl INNER JOIN {$entriesTable} je ON je.id = jl.journal_entry_id AND je.status='posted' AND je.entry_date <= ?) ON jl.account_id = a.id
            WHERE a.company_id = ? AND a.active = 1
            GROUP BY a.id, a.code, a.name, a.account_type, a.is_group, a.level ORDER BY a.code
        ", [$asOfDate, $companyId])->getResultArray();

        $td = array_sum(array_column($rows, 'total_debit'));
        $tc = array_sum(array_column($rows, 'total_credit'));
        return ['as_of_date' => $asOfDate, 'accounts' => $rows, 'total_debit' => $td, 'total_credit' => $tc, 'balanced' => round($td,2) === round($tc,2)];
    }

    public function balanceSheet(string $companyId, string $asOfDate): array
    {
        $trial = $this->trialBalance($companyId, $asOfDate);
        $assets = array_filter($trial['accounts'], fn($a) => $a['account_type'] === 'asset');
        $liabilities = array_filter($trial['accounts'], fn($a) => $a['account_type'] === 'liability');
        $equity = array_filter($trial['accounts'], fn($a) => $a['account_type'] === 'equity');
        $ta = array_sum(array_column($assets, 'balance'));
        $tl = abs(array_sum(array_column($liabilities, 'balance')));
        $te = abs(array_sum(array_column($equity, 'balance')));
        $pl = $this->incomeStatement($companyId, date('Y-01-01'), $asOfDate);

        return [
            'as_of_date' => $asOfDate,
            'assets' => ['accounts' => array_values($assets), 'total' => $ta],
            'liabilities' => ['accounts' => array_values($liabilities), 'total' => $tl],
            'equity' => ['accounts' => array_values($equity), 'total' => $te, 'net_income' => $pl['net_income'], 'total_with_income' => $te + $pl['net_income']],
            'balanced' => round($ta, 2) === round($tl + $te + $pl['net_income'], 2),
        ];
    }

    public function incomeStatement(string $companyId, string $from, string $to): array
    {
        $db = db_connect();
        $accountsTable = $db->prefixTable('accounts');
        $linesTable = $db->prefixTable('journal_entry_lines');
        $entriesTable = $db->prefixTable('journal_entries');
        $rows = $db->query("
            SELECT a.id, a.code, a.name, a.account_type,
                COALESCE(SUM(jl.credit),0) - COALESCE(SUM(jl.debit),0) AS balance
            FROM {$accountsTable} a
            LEFT JOIN ({$linesTable} jl INNER JOIN {$entriesTable} je ON je.id = jl.journal_entry_id AND je.status='posted' AND je.entry_date BETWEEN ? AND ?) ON jl.account_id = a.id
            WHERE a.company_id = ? AND a.active = 1 AND a.account_type IN ('revenue','expense')
            GROUP BY a.id, a.code, a.name, a.account_type ORDER BY a.account_type DESC, a.code
        ", [$from, $to, $companyId])->getResultArray();

        $rev = array_filter($rows, fn($a) => $a['account_type'] === 'revenue');
        $exp = array_filter($rows, fn($a) => $a['account_type'] === 'expense');
        $tr = array_sum(array_column($rev, 'balance'));
        $te = abs(array_sum(array_column($exp, 'balance')));

        return ['from_date' => $from, 'to_date' => $to, 'revenue' => ['accounts' => array_values($rev), 'total' => $tr],
            'expenses' => ['accounts' => array_values($exp), 'total' => $te], 'net_income' => $tr - $te,
            'profit_margin' => $tr > 0 ? round(($tr - $te) / $tr * 100, 2) : 0];
    }

    public function accountLedger(string $companyId, string $accountId, string $from, string $to): array
    {
        if (!db_connect()->table('accounts')->where(['id' => $accountId, 'company_id' => $companyId])->countAllResults()) {
            throw new \InvalidArgumentException('Cuenta no disponible en esta empresa.');
        }
        $rows = db_connect()->table('journal_entry_lines jl')
            ->select('jl.*, je.entry_number, je.entry_date, je.description AS entry_description')
            ->join('journal_entries je', 'je.id = jl.journal_entry_id')
            ->where('jl.account_id', $accountId)->where('je.company_id', $companyId)->where('je.status', 'posted')
            ->where('je.entry_date >=', $from)->where('je.entry_date <=', $to)
            ->orderBy('je.entry_date')->orderBy('je.entry_number')->get()->getResultArray();

        $bal = 0;
        foreach ($rows as &$r) { $bal += (float)$r['debit'] - (float)$r['credit']; $r['running_balance'] = round($bal, 2); }
        return ['account_id' => $accountId, 'from' => $from, 'to' => $to, 'entries' => $rows, 'final_balance' => $bal];
    }

    public function chartOfAccounts(string $companyId): array
    {
        $accounts = db_connect()->table('accounts')->where('company_id', $companyId)->where('active', 1)->orderBy('code')->get()->getResultArray();
        return $this->buildTree($accounts);
    }

    private function buildTree(array $items, ?string $parentId = null): array
    {
        $result = [];
        foreach ($items as $item) { if ($item['parent_id'] === $parentId) { $item['children'] = $this->buildTree($items, $item['id']); $result[] = $item; } }
        return $result;
    }

    // ── Sync methods called by Sales/Purchases controllers ──

    /**
     * Sync accounting for a confirmed sale.
     */
    public function syncSale(string $companyId, string $saleId, string $userId): array
    {
        $db = db_connect();
        $sale = $db->table('sales')->where('id', $saleId)->where('company_id', $companyId)->get()->getRowArray();
        if (!$sale || ($sale['status'] ?? '') !== 'confirmed') {
            return ['ok' => false, 'error' => 'Sale not found or not confirmed'];
        }

        $document = !empty($sale['document_type_id']) ? $db->table('sales_document_types')->where('company_id', $companyId)->where('id', $sale['document_type_id'])->get()->getRowArray() : null;
        if ($document && DeliveryNoteService::isDelivery($document)) return ['ok' => true, 'delivery_note' => true];
        // La NC se contabiliza como reverso en syncSaleReturn(), no como venta.
        if (($document['category'] ?? '') === 'credit_note') return ['ok' => true, 'credit_note' => true];

        if (!$db->transBegin()) {
            throw new \RuntimeException('No se pudo iniciar la contabilidad de la venta.');
        }
        try {
            $map = $this->getAccountMapping($companyId);
            if (empty($map)) throw new \RuntimeException('Falta configurar las cuentas contables de la empresa.');
            $sale['user_id'] = $userId;
            $result = $this->journalFromSale($companyId, $sale, $map);
            if (empty($result['ok'])) throw new \RuntimeException($result['error'] ?? 'No se pudo contabilizar la venta.');
            // Separate the sale invoice from its settled, directly associated collections.
            $payments=$db->table('sale_payments')->where('sale_id',$saleId)->where('sales_receipt_id',null)->get()->getResultArray();
            foreach ($payments as $payment) {
                if (!PaymentIntegrityService::settled($payment)) continue;
                $collection=$this->syncSalePayment($companyId,$payment['id'],$userId);
                if (empty($collection['ok'])) throw new \RuntimeException($collection['error'] ?? 'No se pudo contabilizar el cobro.');
            }
            if (!$db->transStatus() || !$db->transCommit()) throw new \RuntimeException('No se pudo confirmar la contabilidad de venta y cobranza.');
            return $result;
        } catch (\Throwable $e) {
            $db->transRollback();
            throw $e;
        }
    }

    /**
     * Sync accounting for a sales receipt (cobro).
     */
    public function syncSalesReceipt(string $companyId, string $receiptId, string $userId): array
    {
        $db = db_connect();
        $receipt = $db->table('sales_receipts')->where('id', $receiptId)->where('company_id', $companyId)->get()->getRowArray();
        if (!$receipt) return ['ok' => false, 'error' => 'Receipt not found'];
        if ($db->table('journal_entries')->where('company_id', $companyId)->where('reference_type', 'sales_receipt')->where('reference_id', $receiptId)->countAllResults()) {
            return ['ok' => true, 'already_synced' => true];
        }

        $map = $this->getAccountMapping($companyId);
        if (empty($map)) {
            throw new \RuntimeException("Falta configuracion de mapeo de cuentas contables para la empresa.");
        }

        $lines = [];
        $amount = (float)($receipt['total_amount'] ?? 0);

        if (($receipt['status'] ?? '') !== 'applied') throw new \RuntimeException('Solo se contabilizan recibos aplicados.');
        $payments = json_decode($receipt['payment_details'] ?? '[]', true, 512, JSON_THROW_ON_ERROR);
        if (!$payments) $payments = [['payment_method'=>$receipt['payment_method'],'amount'=>$amount]];
        $lines = $this->collectionLines($map, $payments, $amount);

        return $this->createJournalEntry($companyId, [
            'description' => 'Cobro recibo #' . ($receipt['receipt_number'] ?? ''),
            'entry_date' => $receipt['issue_date'] ?? date('Y-m-d'),
            'reference_type' => 'sales_receipt', 'reference_id' => $receiptId,
            'status' => 'posted', 'user_id' => $userId,
        ], $lines);
    }

    private function collectionLines(array $map, array $payments, float $total): array
    {
        if (empty($map['receivable']) || $total <= 0) throw new \RuntimeException('Falta la cuenta de clientes o el importe del cobro es invalido.');
        $lines=[];$sum=0;
        foreach ($payments as $payment) {
            $key=CollectionAccountingService::paymentAccount((string) ($payment['payment_method'] ?? ''));
            if (empty($map[$key])) throw new \RuntimeException('Falta configurar la cuenta contable '.$key.' para este medio de cobro.');
            $amount=(new PaymentIntegrityService())->cents($payment['amount'] ?? 0);$sum+=$amount;
            if ($amount>0) $lines[]=['account_id'=>$map[$key],'debit'=>$amount/100,'credit'=>0,'description'=>'Cobro por '.$payment['payment_method']];
        }
        if ($sum !== (int)round($total*100)) throw new \RuntimeException('El desglose contable del cobro no coincide con su total.');
        $lines[]=['account_id'=>$map['receivable'],'debit'=>0,'credit'=>$total,'description'=>'Cobranza cliente'];
        return $lines;
    }

    public function syncSalePayment(string $companyId, string $paymentId, string $userId): array
    {
        $db=db_connect();
        $payment=$db->table('sale_payments p')->select('p.*')->join('sales s','s.id=p.sale_id')->where('s.company_id',$companyId)->where('p.id',$paymentId)->get()->getRowArray();
        if (!$payment || !PaymentIntegrityService::settled($payment) || !empty($payment['sales_receipt_id'])) throw new \RuntimeException('Pago no disponible para contabilizar.');
        if ($db->table('journal_entries')->where('company_id',$companyId)->where('reference_type','sale_payment')->where('reference_id',$paymentId)->countAllResults()) return ['ok'=>true,'already_synced'=>true];
        (new CollectionAccountingService())->post($companyId, 'sale_payment', $paymentId, $userId,
            CollectionAccountingService::paymentAccount($payment['payment_method']), 'receivable', (float) $payment['amount'], 'Cobro de venta');
        return ['ok' => true];
    }

    public function reverseSalesReceipt(string $companyId, string $receiptId, string $userId, string $reason): array
    {
        $db = db_connect();
        if ($db->table('journal_entries')->where('company_id', $companyId)->where('reference_type', 'receipt_reversal')->where('reference_id', $receiptId)->countAllResults()) {
            return ['ok' => true, 'already_synced' => true];
        }
        $entries = $db->table('journal_entries')->where('company_id', $companyId)->whereIn('reference_type', ['sales_receipt', 'receipt_line', 'advance_application', 'receipt_settlement'])->where('reference_id', $receiptId)->get()->getResultArray();
        $lines = [];
        foreach ($entries as $entry) {
            if ($entry['status'] !== 'posted') { throw new \RuntimeException('El asiento original requiere revisión antes del reverso.'); }
            foreach ($db->table('journal_entry_lines')->where('journal_entry_id', $entry['id'])->get()->getResultArray() as $line) {
                $lines[] = ['account_id' => $line['account_id'], 'debit' => (float) $line['credit'], 'credit' => (float) $line['debit'], 'description' => 'Reverso: ' . $reason];
            }
        }
        if (! $entries) { return ['ok' => true, 'skipped' => 'legacy_receipt_without_journal']; }
        return $this->createJournalEntry($companyId, ['description' => 'Anulación de recibo: ' . $reason,
            'reference_type' => 'receipt_reversal', 'reference_id' => $receiptId, 'status' => 'posted', 'user_id' => $userId], $lines);
    }

    /** Reverse the unpaid sale balance, including already posted returns. Caller holds the sale lock. */
    public function reverseCancelledSale(string $companyId, string $saleId, string $userId): void
    {
        $db = db_connect();
        if (!$db->table('sales')->where('company_id', $companyId)->where('id', $saleId)->where('status', 'cancelled')->countAllResults()) throw new \RuntimeException('Venta no cancelada.');
        if ($db->table('journal_entries')->where('company_id', $companyId)->where('reference_type', 'sale_cancellation')->where('reference_id', $saleId)->countAllResults()) return;
        $returns = $db->table('sale_returns')->select('id')->where('sale_id', $saleId);
        $entries = $db->table('journal_entries')->where('company_id', $companyId)->where('status', 'posted')->groupStart()
            ->groupStart()->where('reference_type', 'sale')->where('reference_id', $saleId)->groupEnd()
            ->orGroupStart()->where('reference_type', 'sale_return')->whereIn('reference_id', $returns)->groupEnd()->groupEnd()->get()->getResultArray();
        if (!$entries) return;
        $lines = [];
        foreach ($entries as $entry) {
            foreach ($db->table('journal_entry_lines')->where('journal_entry_id', $entry['id'])->get()->getResultArray() as $line) {
                $lines[] = ['account_id' => $line['account_id'], 'debit' => (float) $line['credit'], 'credit' => (float) $line['debit'], 'description' => 'Cancelacion de venta'];
            }
        }
        $result = $this->createJournalEntry($companyId, ['reference_type' => 'sale_cancellation', 'reference_id' => $saleId, 'status' => 'posted', 'user_id' => $userId, 'description' => 'Cancelacion de venta'], $lines);
        if (empty($result['ok'])) throw new \RuntimeException($result['error'] ?? 'No se pudo revertir la venta.');
    }

    /**
     * Sync accounting for a sale return (NC).
     */
    public function syncSaleReturn(string $companyId, string $returnId, string $userId): array
    {
        $db = db_connect();
        $ret = $db->table('sale_returns r')->select('r.*')->join('sales s', 's.id=r.sale_id')->where('r.id', $returnId)->where('s.company_id', $companyId)->where('r.status', 'confirmed')->get()->getRowArray();
        if ($db->table('journal_entries')->where('company_id', $companyId)->where('reference_type', 'sale_return')->where('reference_id', $returnId)->countAllResults()) return ['ok' => true, 'already_synced' => true];
        if (!$ret) return ['ok' => false, 'error' => 'Return not found'];

        $map = $this->getAccountMapping($companyId);
        if (empty($map)) {
            throw new \RuntimeException("Falta configuracion de mapeo de cuentas contables para la empresa.");
        }

        $lines = [];
        $total = (float)($ret['total'] ?? 0);
        $tax = 0.0;
        $returnItems = $db->table('sale_return_items r')->select('r.line_total, i.tax_rate')->join('sale_items i', 'i.id=r.sale_item_id')->where('r.sale_return_id', $returnId)->get()->getResultArray();
        foreach ($returnItems as $item) {
            $rate = max(0, (float) ($item['tax_rate'] ?? 0));
            $tax += (float) $item['line_total'] * $rate / (100 + $rate);
        }
        $tax = round($tax, 2);
        $sub   = $total - $tax;

        // Reverse the sale entry
        if (!empty($map['revenue']))    $lines[] = ['account_id' => $map['revenue'], 'debit' => $sub, 'credit' => 0, 'description' => 'NC - Devolucion venta'];
        if (!empty($map['iva_debito']) && $tax > 0) $lines[] = ['account_id' => $map['iva_debito'], 'debit' => $tax, 'credit' => 0, 'description' => 'NC - IVA Debito Fiscal'];
        if (!empty($map['receivable'])) $lines[] = ['account_id' => $map['receivable'], 'debit' => 0, 'credit' => $total, 'description' => 'NC - Cuenta cliente'];

        if (empty($lines)) {
            throw new \RuntimeException("Falta configurar las cuentas contables de devolucion (revenue/receivable) para registrar la NC de venta.");
        }

        return $this->createJournalEntry($companyId, [
            'description' => 'NC Devolucion #' . ($ret['return_number'] ?? ''),
            'entry_date' => $ret['return_date'] ?? date('Y-m-d'),
            'reference_type' => 'sale_return', 'reference_id' => $returnId,
            'status' => 'posted', 'user_id' => $userId,
        ], $lines);
    }

    /**
     * Sync accounting for a purchase receipt (remito ingreso).
     */
    public function syncPurchaseReceipt(string $companyId, string $receiptId, string $userId): array
    {
        $db = db_connect();
        $receipt = $db->table('purchase_receipts')->where('id', $receiptId)->get()->getRowArray();
        if (!$receipt) return ['ok' => false, 'error' => 'Purchase receipt not found'];

        $map = $this->getAccountMapping($companyId);
        if (empty($map)) {
            throw new \RuntimeException("Falta configuracion de mapeo de cuentas contables para la empresa.");
        }

        // Purchase receipts don't always generate journal entries (only invoices do)
        // But if there's an inventory account, we can track the stock value
        $invAccount = $map['inventory'] ?? null;
        if (!$invAccount) {
            throw new \RuntimeException("Falta configurar la cuenta contable de inventario (inventory) para registrar el remito de compra.");
        }

        $total = (float)($receipt['total'] ?? 0);
        if ($total <= 0) return ['ok' => true, 'skipped' => 'zero_amount'];

        $lines = [
            ['account_id' => $invAccount, 'debit' => $total, 'credit' => 0, 'description' => 'Ingreso mercaderia'],
            ['account_id' => $map['goods_received'] ?? $map['payable'] ?? $invAccount, 'debit' => 0, 'credit' => $total, 'description' => 'Mercaderia recibida'],
        ];

        return $this->createJournalEntry($companyId, [
            'description' => 'Remito ingreso #' . ($receipt['receipt_number'] ?? ''),
            'entry_date' => $receipt['receipt_date'] ?? date('Y-m-d'),
            'reference_type' => 'purchase_receipt', 'reference_id' => $receiptId,
            'status' => 'posted', 'user_id' => $userId,
        ], $lines);
    }

    /**
     * Sync accounting for a purchase return.
     */
    public function syncPurchaseReturn(string $companyId, string $returnId, string $userId): array
    {
        $db = db_connect();
        $ret = $db->table('purchase_returns')->where('id', $returnId)->get()->getRowArray();
        if (!$ret) return ['ok' => false, 'error' => 'Purchase return not found'];

        $map = $this->getAccountMapping($companyId);
        if (empty($map)) {
            throw new \RuntimeException("Falta configuracion de mapeo de cuentas contables para la empresa.");
        }

        $total = (float)($ret['total'] ?? 0);
        $tax   = (float)($ret['tax_total'] ?? 0);
        $sub   = $total - $tax;
        $lines = [];

        if (!empty($map['payable']))     $lines[] = ['account_id' => $map['payable'], 'debit' => $total, 'credit' => 0, 'description' => 'NC Proveedor - Devolucion'];
        if (!empty($map['expense']))     $lines[] = ['account_id' => $map['expense'], 'debit' => 0, 'credit' => $sub, 'description' => 'Reversa gasto compra'];
        if (!empty($map['iva_credito']) && $tax > 0) $lines[] = ['account_id' => $map['iva_credito'], 'debit' => 0, 'credit' => $tax, 'description' => 'Reversa IVA Credito'];

        if (empty($lines)) {
            throw new \RuntimeException("Falta configurar las cuentas contables de compras/proveedores (expense/payable) para registrar la NC de compra.");
        }

        return $this->createJournalEntry($companyId, [
            'description' => 'NC Proveedor Dev. #' . ($ret['return_number'] ?? ''),
            'entry_date' => $ret['return_date'] ?? date('Y-m-d'),
            'reference_type' => 'purchase_return', 'reference_id' => $returnId,
            'status' => 'posted', 'user_id' => $userId,
        ], $lines);
    }

    /**
     * Sync accounting for a purchase payment.
     */
    public function syncPurchasePayment(string $companyId, string $paymentId, string $userId): array
    {
        $db = db_connect();
        $payment = $db->table('purchase_payments')->where('company_id',$companyId)->where('id', $paymentId)->get()->getRowArray();
        if (!$payment) return ['ok' => false, 'error' => 'Payment not found'];
        if (($payment['status'] ?? 'posted')!=='posted') return ['ok'=>true,'skipped'=>'pending'];
        if ($db->table('journal_entries')->where('company_id',$companyId)->where('reference_type','purchase_payment')->where('reference_id',$paymentId)->countAllResults()) return ['ok'=>true,'already_synced'=>true];

        $map = $this->getAccountMapping($companyId);
        if (empty($map)) {
            throw new \RuntimeException("Falta configuracion de mapeo de cuentas contables para la empresa.");
        }

        $amount = round((float)($payment['amount'] ?? 0)*(float)($payment['exchange_rate'] ?? 1),2);
        $lines = [];

        // Debit: Accounts Payable
        if (!empty($map['payable'])) $lines[] = ['account_id' => $map['payable'], 'debit' => $amount, 'credit' => 0, 'description' => 'Pago proveedor'];
        // Credit: Cash or Bank
        $cashAccount = $map['cash'] ?? $map['bank'] ?? null;
        if (!empty($payment['payment_method_snapshot'])) {
            $snapshot=json_decode($payment['payment_method_snapshot'],true,512,JSON_THROW_ON_ERROR);
            $destination=$snapshot['funds_destination'] ?? '';
            if ($destination==='clearing') {
                $cashAccount=(new CollectionAccountingService())->account($companyId,CollectionAccountingService::paymentAccount($payment['payment_method']));
            } elseif (in_array($destination,['cash','bank'],true)) {
                $cashAccount=(new CollectionAccountingService())->account($companyId,$destination);
            } else throw new \RuntimeException('Destino de fondos inválido para el pago.');
            (new CollectionAccountingService())->account($companyId,'payable');
            if (empty($map['payable']) || $map['payable']===$cashAccount) throw new \RuntimeException('Configura cuentas diferentes de proveedores y fondos.');
        }
        if ($cashAccount) $lines[] = ['account_id' => $cashAccount, 'debit' => 0, 'credit' => $amount, 'description' => 'Egreso por pago'];

        if (empty($lines)) {
            throw new \RuntimeException("Falta configurar las cuentas de proveedores o caja/banco para registrar el pago de compra.");
        }

        return $this->createJournalEntry($companyId, [
            'description' => 'Pago proveedor #' . ($payment['payment_number'] ?? $paymentId),
            'entry_date' => $payment['paid_at'] ?? date('Y-m-d'),
            'reference_type' => 'purchase_payment', 'reference_id' => $paymentId,
            'status' => 'posted', 'user_id' => $userId,
        ], $lines);
    }

    /**
     * Sync accounting for a cash closure.
     */
    public function syncCashClosure(string $companyId, string $closureId, string $userId): array
    {
        $db = db_connect();
        $closure = $db->table('cash_closures')->where('id', $closureId)->get()->getRowArray();
        if (!$closure) {
            return ['ok' => false, 'error' => 'Cash closure not found'];
        }

        // Check if already synced
        $existing = $db->table('journal_entries')
            ->where('company_id', $companyId)
            ->where('reference_type', 'cash_closure')
            ->where('reference_id', $closureId)
            ->countAllResults();
        if ($existing > 0) {
            return ['ok' => true, 'already_synced' => true];
        }

        $map = $this->getAccountMapping($companyId);
        if (empty($map)) {
            throw new \RuntimeException("Falta configuracion de mapeo de cuentas contables para la empresa.");
        }

        $difference = (float) ($closure['difference_amount'] ?? 0);
        if (abs($difference) < 0.01) {
            return ['ok' => true, 'skipped' => 'no_difference'];
        }

        $lines = [];
        $cashAccount = $map['cash'] ?? $map['bank'] ?? null;
        $differenceAccount = $map['cash_difference'] ?? $map['expense'] ?? null;

        if (!$cashAccount || !$differenceAccount) {
            throw new \RuntimeException("Falta configurar las cuentas de caja o diferencias de caja (cash_difference) para registrar la diferencia del cierre.");
        }

        if ($difference > 0) {
            // Sobrante de caja: debito Caja, credito Diferencia
            $lines[] = ['account_id' => $cashAccount, 'debit' => abs($difference), 'credit' => 0, 'description' => 'Sobrante cierre de caja'];
            $lines[] = ['account_id' => $differenceAccount, 'debit' => 0, 'credit' => abs($difference), 'description' => 'Sobrante cierre de caja'];
        } else {
            // Faltante de caja: debito Diferencia, credito Caja
            $lines[] = ['account_id' => $differenceAccount, 'debit' => abs($difference), 'credit' => 0, 'description' => 'Faltante cierre de caja'];
            $lines[] = ['account_id' => $cashAccount, 'debit' => 0, 'credit' => abs($difference), 'description' => 'Faltante cierre de caja'];
        }

        return $this->createJournalEntry($companyId, [
            'description' => 'Cierre de caja - Diferencia $' . number_format(abs($difference), 2, '.', ''),
            'entry_date' => $closure['closed_at'] ?? date('Y-m-d'),
            'reference_type' => 'cash_closure',
            'reference_id' => $closureId,
            'status' => 'posted',
            'user_id' => $userId,
        ], $lines);
    }

    /**
     * Sync accounting for an inventory revaluation.
     */
    public function syncRevaluation(string $companyId, string $revaluationId, string $userId): array
    {
        $db = db_connect();
        $reval = $db->table('inventory_revaluations')->where('id', $revaluationId)->get()->getRowArray();
        if (!$reval) return ['ok' => false, 'error' => 'Revaluation not found'];

        // Check if already synced
        $existing = $db->table('journal_entries')
            ->where('company_id', $companyId)->where('reference_type', 'inventory_revaluation')->where('reference_id', $revaluationId)
            ->countAllResults();
        if ($existing > 0) return ['ok' => true, 'already_synced' => true];

        $map = $this->getAccountMapping($companyId);
        if (empty($map)) {
            throw new \RuntimeException("Falta configuracion de mapeo de cuentas contables para la empresa.");
        }

        $invAccount = $map['inventory'] ?? null;
        if (!$invAccount) {
            throw new \RuntimeException("Falta configurar la cuenta contable de inventario (inventory) para registrar la revalorización.");
        }

        $difference = (float)($reval['difference_amount'] ?? 0);
        if (abs($difference) < 0.01) {
            return ['ok' => true, 'skipped' => 'no_difference'];
        }

        // Revaluation difference account: fallback to revaluation or holding_gain_loss or cash_difference or expense
        $diffAccount = $map['revaluation'] ?? $map['holding_gain_loss'] ?? $map['cash_difference'] ?? $map['expense'] ?? $map['revenue'] ?? null;
        if (!$diffAccount) {
            throw new \RuntimeException("Falta configurar la cuenta de resultado por revalorización o diferencia de cambio/caja para registrar el ajuste.");
        }

        $lines = [];
        if ($difference > 0) {
            // Gain: Debit Inventory Asset, Credit Revaluation Gain
            $lines[] = ['account_id' => $invAccount, 'debit' => abs($difference), 'credit' => 0, 'description' => 'Ajuste de valorización (Mercadería)'];
            $lines[] = ['account_id' => $diffAccount, 'debit' => 0, 'credit' => abs($difference), 'description' => 'Ganancia por revalorización'];
        } else {
            // Loss: Debit Revaluation Loss, Credit Inventory Asset
            $lines[] = ['account_id' => $diffAccount, 'debit' => abs($difference), 'credit' => 0, 'description' => 'Pérdida por revalorización'];
            $lines[] = ['account_id' => $invAccount, 'debit' => 0, 'credit' => abs($difference), 'description' => 'Ajuste de valorización (Mercadería)'];
        }

        return $this->createJournalEntry($companyId, [
            'description' => 'Revalorización de Inventario - Dif. $' . number_format(abs($difference), 2, '.', ''),
            'entry_date' => $reval['issued_at'] ?? date('Y-m-d'),
            'reference_type' => 'inventory_revaluation', 'reference_id' => $revaluationId,
            'status' => 'posted', 'user_id' => $userId,
        ], $lines);
    }

    /**
     * Standard Argentine chart of accounts template.
     */
    public function standardArgentineChart(): array
    {
        return [
            // ── ACTIVO ──
            ['code' => '1',     'name' => 'ACTIVO',                        'account_type' => 'asset',     'is_group' => 1, 'level' => 1, 'accepts_entries' => 0, 'parent_id' => null],
            ['code' => '1.1',   'name' => 'Activo Corriente',              'account_type' => 'asset',     'is_group' => 1, 'level' => 2, 'accepts_entries' => 0, 'parent_id' => null],
            ['code' => '1.1.01','name' => 'Caja',                          'account_type' => 'asset',     'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '1.1.02','name' => 'Banco Cuenta Corriente',        'account_type' => 'asset',     'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '1.1.03','name' => 'Valores a Depositar',           'account_type' => 'asset',     'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '1.1.04','name' => 'Deudores por Ventas',           'account_type' => 'asset',     'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '1.1.05','name' => 'Documentos a Cobrar',           'account_type' => 'asset',     'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '1.1.06','name' => 'IVA Credito Fiscal',            'account_type' => 'asset',     'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '1.1.07','name' => 'Anticipos a Proveedores',       'account_type' => 'asset',     'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '1.1.08','name' => 'Bienes de Cambio',              'account_type' => 'asset',     'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '1.1.09','name' => 'Tarjetas por Acreditar',          'account_type' => 'asset', 'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '1.1.10','name' => 'Cheques en Cartera',              'account_type' => 'asset', 'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '1.1.11','name' => 'Billeteras por Acreditar',        'account_type' => 'asset', 'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '1.2',   'name' => 'Activo No Corriente',           'account_type' => 'asset',     'is_group' => 1, 'level' => 2, 'accepts_entries' => 0, 'parent_id' => null],
            ['code' => '1.2.01','name' => 'Rodados',                       'account_type' => 'asset',     'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '1.2.02','name' => 'Muebles y Utiles',             'account_type' => 'asset',     'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '1.2.03','name' => 'Equipos de Computacion',        'account_type' => 'asset',     'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '1.2.04','name' => 'Inmuebles',                     'account_type' => 'asset',     'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '1.2.05','name' => 'Depreciacion Acumulada',        'account_type' => 'asset',     'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],

            // ── PASIVO ──
            ['code' => '2',     'name' => 'PASIVO',                        'account_type' => 'liability', 'is_group' => 1, 'level' => 1, 'accepts_entries' => 0, 'parent_id' => null],
            ['code' => '2.1',   'name' => 'Pasivo Corriente',              'account_type' => 'liability', 'is_group' => 1, 'level' => 2, 'accepts_entries' => 0, 'parent_id' => null],
            ['code' => '2.1.01','name' => 'Proveedores',                   'account_type' => 'liability', 'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '2.1.02','name' => 'Documentos a Pagar',            'account_type' => 'liability', 'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '2.1.03','name' => 'IVA Debito Fiscal',             'account_type' => 'liability', 'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '2.1.04','name' => 'Cargas Sociales a Pagar',       'account_type' => 'liability', 'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '2.1.05','name' => 'Sueldos a Pagar',               'account_type' => 'liability', 'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '2.1.06','name' => 'Impuestos a Pagar',             'account_type' => 'liability', 'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '2.1.07','name' => 'Retenciones a Depositar',       'account_type' => 'liability', 'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '2.1.08','name' => 'Percepciones a Depositar',      'account_type' => 'liability', 'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '2.1.09','name' => 'Anticipos de Clientes',         'account_type' => 'liability', 'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '2.2',   'name' => 'Pasivo No Corriente',           'account_type' => 'liability', 'is_group' => 1, 'level' => 2, 'accepts_entries' => 0, 'parent_id' => null],
            ['code' => '2.2.01','name' => 'Prestamos Bancarios',           'account_type' => 'liability', 'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],

            // ── PATRIMONIO NETO ──
            ['code' => '3',     'name' => 'PATRIMONIO NETO',               'account_type' => 'equity',    'is_group' => 1, 'level' => 1, 'accepts_entries' => 0, 'parent_id' => null],
            ['code' => '3.1.01','name' => 'Capital Social',                'account_type' => 'equity',    'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '3.1.02','name' => 'Reserva Legal',                 'account_type' => 'equity',    'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '3.1.03','name' => 'Resultados Acumulados',         'account_type' => 'equity',    'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '3.1.04','name' => 'Resultado del Ejercicio',       'account_type' => 'equity',    'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],

            // ── INGRESOS ──
            ['code' => '4',     'name' => 'INGRESOS',                      'account_type' => 'revenue',   'is_group' => 1, 'level' => 1, 'accepts_entries' => 0, 'parent_id' => null],
            ['code' => '4.1.01','name' => 'Ventas',                        'account_type' => 'revenue',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '4.1.02','name' => 'Intereses Ganados',             'account_type' => 'revenue',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '4.1.03','name' => 'Descuentos Obtenidos',          'account_type' => 'revenue',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '4.1.04','name' => 'Resultado por Tenencia',        'account_type' => 'revenue',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],

            // ── EGRESOS ──
            ['code' => '5',     'name' => 'EGRESOS',                       'account_type' => 'expense',   'is_group' => 1, 'level' => 1, 'accepts_entries' => 0, 'parent_id' => null],
            ['code' => '5.1',   'name' => 'Costo de Ventas',               'account_type' => 'expense',   'is_group' => 1, 'level' => 2, 'accepts_entries' => 0, 'parent_id' => null],
            ['code' => '5.1.01','name' => 'Costo Mercaderias Vendidas',    'account_type' => 'expense',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '5.2',   'name' => 'Gastos de Administracion',      'account_type' => 'expense',   'is_group' => 1, 'level' => 2, 'accepts_entries' => 0, 'parent_id' => null],
            ['code' => '5.2.01','name' => 'Sueldos y Jornales',            'account_type' => 'expense',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '5.2.02','name' => 'Cargas Sociales',               'account_type' => 'expense',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '5.2.03','name' => 'Alquileres',                    'account_type' => 'expense',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '5.2.04','name' => 'Servicios (Luz, Gas, Tel)',      'account_type' => 'expense',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '5.2.05','name' => 'Depreciaciones',                'account_type' => 'expense',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '5.2.06','name' => 'Honorarios Profesionales',      'account_type' => 'expense',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '5.2.07','name' => 'Gastos Bancarios',              'account_type' => 'expense',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '5.2.08','name' => 'Impuesto Ingresos Brutos',      'account_type' => 'expense',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '5.3',   'name' => 'Gastos de Comercializacion',    'account_type' => 'expense',   'is_group' => 1, 'level' => 2, 'accepts_entries' => 0, 'parent_id' => null],
            ['code' => '5.3.01','name' => 'Comisiones por Ventas',         'account_type' => 'expense',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '5.3.02','name' => 'Publicidad y Propaganda',       'account_type' => 'expense',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '5.3.03','name' => 'Fletes y Acarreos',            'account_type' => 'expense',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '5.3.04','name' => 'Descuentos Otorgados',          'account_type' => 'expense',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '5.4',   'name' => 'Gastos Financieros',            'account_type' => 'expense',   'is_group' => 1, 'level' => 2, 'accepts_entries' => 0, 'parent_id' => null],
            ['code' => '5.4.01','name' => 'Intereses Pagados',             'account_type' => 'expense',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
            ['code' => '5.4.02','name' => 'Diferencia de Cambio',          'account_type' => 'expense',   'is_group' => 0, 'level' => 3, 'accepts_entries' => 1, 'parent_id' => null],
        ];
    }

    /**
     * Set up standard accounting plan, fiscal period, and integration mappings for a company.
     */
    public function setupCompanyAccounting(string $companyId): void
    {
        $db = db_connect();

        // 1. Seed accounts if none exist (in the company's base currency)
        $existingAccounts = $db->table('accounts')->where('company_id', $companyId)->countAllResults();
        if ($existingAccounts === 0) {
            $accounts = $this->standardArgentineChart();
            $now = date('Y-m-d H:i:s');
            $currency = (string) ($db->table('companies')->select('currency_code')->where('id', $companyId)->get()->getRowArray()['currency_code'] ?? '') ?: 'ARS';
            foreach ($accounts as $account) {
                $db->table('accounts')->insert(array_merge($account, [
                    'id'            => app_uuid(),
                    'company_id'    => $companyId,
                    'active'        => 1,
                    'currency_code' => $currency,
                    'created_at'    => $now,
                ]));
            }
        }

        // 2. Seed default open fiscal period for current year if none exists
        $year = date('Y');
        $existingPeriods = $db->table('fiscal_periods')
            ->where('company_id', $companyId)
            ->where('start_date', "{$year}-01-01")
            ->countAllResults();
        if ($existingPeriods === 0) {
            $db->table('fiscal_periods')->insert([
                'id'         => app_uuid(),
                'company_id' => $companyId,
                'name'       => "Ejercicio {$year}",
                'start_date' => "{$year}-01-01",
                'end_date'   => "{$year}-12-31",
                'status'     => 'open',
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        // 3. Auto-map integration accounts in company_settings
        $accounts = $db->table('accounts')->where('company_id', $companyId)->get()->getResultArray();
        $mappingsToFind = [
            'cash'            => 'Caja',
            'bank'            => 'Banco Cuenta Corriente',
            'receivable'      => 'Deudores por Ventas',
            'customer_advances' => 'Anticipos de Clientes',
            'card_clearing' => 'Tarjetas por Acreditar',
            'check_clearing' => 'Cheques en Cartera',
            'qr_clearing' => 'Billeteras por Acreditar',
            'payable'         => 'Proveedores',
            'revenue'         => 'Ventas',
            'expense'         => 'Costo Mercaderias Vendidas',
            'iva_debito'      => 'IVA Debito Fiscal',
            'iva_credito'     => 'IVA Credito Fiscal',
            'goods_received'  => 'Bienes de Cambio',
            'inventory'       => 'Bienes de Cambio', // Map both goods_received and inventory to 'Bienes de Cambio'
            'cash_difference' => 'Diferencia de Cambio',
            'revaluation'     => 'Resultado por Tenencia',
            'perceptions_payable'  => 'Percepciones a Depositar',
            'withholdings_payable' => 'Retenciones a Depositar',
        ];

        foreach ($mappingsToFind as $mapKey => $accountName) {
            $matchedAccount = null;
            foreach ($accounts as $acc) {
                if (strcasecmp($acc['name'], $accountName) === 0) {
                    $matchedAccount = $acc;
                    break;
                }
            }

            if ($matchedAccount) {
                $settingKey = 'account_' . $mapKey;
                $accountId = $matchedAccount['id'];

                $existing = $db->table('company_settings')
                    ->where('company_id', $companyId)
                    ->where('key', $settingKey)
                    ->get()->getRowArray();

                if ($existing) {
                    $db->table('company_settings')
                        ->where('id', $existing['id'])
                        ->update([
                            'value' => $accountId,
                            'updated_at' => date('Y-m-d H:i:s'),
                        ]);
                } else {
                    $db->table('company_settings')->insert([
                        'id'         => app_uuid(),
                        'company_id' => $companyId,
                        'key'        => $settingKey,
                        'value'      => $accountId,
                        'created_at' => date('Y-m-d H:i:s'),
                        'updated_at' => date('Y-m-d H:i:s'),
                    ]);
                }
            }
        }
    }

    /** Integration functions a company maps to accounts (key => label shown in the setup). */
    public static function mappingKeys(): array
    {
        return [
            'cash' => 'Caja', 'bank' => 'Banco', 'check_clearing' => 'Cheques / valores a depositar', 'card_clearing' => 'Tarjetas por acreditar',
            'qr_clearing' => 'Billeteras / QR por acreditar', 'receivable' => 'Clientes (deudores por ventas)', 'customer_advances' => 'Anticipos de clientes',
            'iva_credito' => 'IVA crédito fiscal', 'inventory' => 'Inventario (bienes de cambio)', 'goods_received' => 'Mercadería recibida',
            'payable' => 'Proveedores', 'iva_debito' => 'IVA débito fiscal', 'perceptions_payable' => 'Percepciones practicadas a depositar',
            'withholdings_payable' => 'Retenciones practicadas a depositar', 'revenue' => 'Ventas', 'expense' => 'Costo de mercaderías vendidas',
            'cash_difference' => 'Diferencia de cambio', 'revaluation' => 'Resultado por tenencia',
        ];
    }

    /** Current mapping (key => account id) for the setup screen. */
    public function accountMapping(string $companyId): array
    {
        return $this->getAccountMapping($companyId);
    }

    /** Maps an integration function to a postable, active account of the company in its base currency. */
    public function saveMapping(string $companyId, string $key, string $accountId): void
    {
        if (! array_key_exists($key, self::mappingKeys())) {
            throw new \RuntimeException('Función contable no válida.');
        }
        $db = db_connect();
        $account = $db->table('accounts')->where('company_id', $companyId)->where('id', $accountId)->get()->getRowArray();
        if (! $account || ! (int) $account['active'] || (int) $account['is_group'] === 1 || ! (int) $account['accepts_entries']) {
            throw new \RuntimeException('Elige una cuenta activa de movimiento de esta empresa para ' . self::mappingKeys()[$key] . '.');
        }
        $currency = (string) ($db->table('companies')->select('currency_code')->where('id', $companyId)->get()->getRowArray()['currency_code'] ?? '');
        if ($currency !== '' && ($account['currency_code'] ?? $currency) !== $currency) {
            throw new \RuntimeException('La cuenta debe estar en la moneda base de la empresa.');
        }
        $settingKey = 'account_' . $key;
        $now = date('Y-m-d H:i:s');
        $existing = $db->table('company_settings')->where('company_id', $companyId)->where('key', $settingKey)->get()->getRowArray();
        if ($existing) {
            $db->table('company_settings')->where('id', $existing['id'])->update(['value' => $accountId, 'updated_at' => $now]);
        } else {
            $db->table('company_settings')->insert(['id' => app_uuid(), 'company_id' => $companyId, 'key' => $settingKey, 'value' => $accountId, 'created_at' => $now, 'updated_at' => $now]);
        }
    }

    /** Opens the fiscal period of a calendar year (idempotent). */
    public function openFiscalPeriod(string $companyId, int $year): array
    {
        if ($year < 2000 || $year > 2100) {
            throw new \RuntimeException('Año de ejercicio no válido.');
        }
        $db = db_connect();
        $existing = $db->table('fiscal_periods')->where('company_id', $companyId)->where('start_date', "{$year}-01-01")->get()->getRowArray();
        if ($existing) {
            return $existing;
        }
        $row = ['id' => app_uuid(), 'company_id' => $companyId, 'name' => "Ejercicio {$year}", 'start_date' => "{$year}-01-01",
            'end_date' => "{$year}-12-31", 'status' => 'open', 'created_at' => date('Y-m-d H:i:s')];
        $db->table('fiscal_periods')->insert($row);

        return $row;
    }

    /**
     * Get accounting mapping from company_settings.
     */
    private function getAccountMapping(string $companyId): array
    {
        try {
            $query = db_connect()->table('company_settings')
                ->where('company_id', $companyId)
                ->like('key', 'account_', 'after')
                ->get();

            $settings = $query ? $query->getResultArray() : [];
        } catch (\Throwable $e) {
            log_message('warning', 'getAccountMapping: ' . $e->getMessage());
            return [];
        }

        $map = [];
        foreach ($settings as $s) {
            $key = str_replace('account_', '', $s['key'] ?? '');
            if ($key !== '' && !empty($s['value'])) {
                $map[$key] = $s['value'];
            }
        }
        // The default chart maps both keys to "Bienes de Cambio"; companies configured before
        // 'inventory' existed only have 'goods_received'. Use it instead of blocking receipts.
        if (empty($map['inventory']) && !empty($map['goods_received'])) {
            $map['inventory'] = $map['goods_received'];
        }
        return $map;
    }

}
