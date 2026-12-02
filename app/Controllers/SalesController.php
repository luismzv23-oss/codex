<?php

namespace App\Controllers;

use App\Libraries\SalesIntegrityService;

use App\Libraries\AccountingService;
use App\Libraries\ArcaService;
use App\Libraries\SalesCreditNoteService;
use App\Libraries\CashService;
use App\Models\CashCheckModel;
use App\Models\CashPaymentGatewayModel;
use App\Models\BranchModel;
use App\Models\CompanyModel;
use App\Models\CompanySystemModel;
use App\Models\CustomerModel;
use App\Models\AuditLogModel;
use App\Models\DocumentEventModel;
use App\Models\HardwareLogModel;
use App\Models\IntegrationLogModel;
use App\Models\InventoryMovementModel;
use App\Models\InventoryProductModel;
use App\Models\InventoryReservationModel;
use App\Models\InventorySettingModel;
use App\Models\InventoryStockLevelModel;
use App\Models\InventoryWarehouseModel;
use App\Models\SaleItemModel;
use App\Models\SaleModel;
use App\Models\SalePaymentModel;
use App\Models\SaleReturnItemModel;
use App\Models\SaleReturnModel;
use App\Models\SalesAgentModel;
use App\Models\SalesAuthorizationModel;
use App\Models\SalesCreditFlagModel;
use App\Models\SalesConditionModel;
use App\Models\SalesCommissionModel;
use App\Models\SalesDiscountPolicyModel;
use App\Models\SalesDocumentTypeModel;
use App\Models\SalesArcaEventModel;
use App\Models\SalesPointOfSaleModel;
use App\Models\PosDeviceSettingModel;
use App\Models\SalesPriceListItemModel;
use App\Models\SalesPriceListModel;
use App\Models\SalesPromotionItemModel;
use App\Models\SalesPromotionModel;
use App\Models\SalesReceiptItemModel;
use App\Models\SalesReceiptModel;
use App\Models\SalesReceivableModel;
use App\Models\SalesSettingModel;
use App\Models\SalesZoneModel;
use App\Models\SystemModel;
use App\Models\TaxModel;
use App\Models\UserSystemModel;
use App\Models\VoucherSequenceModel;
use CodeIgniter\HTTP\RedirectResponse;
use Dompdf\Dompdf;
use Dompdf\Options;

class SalesController extends BaseController
{
    public function index()
    {
        $context = $this->salesContext('view');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $filters = $this->salesFilters();
        // Force only ARCA-submitted or authorized records on this screen
        $companyId = $context['company']['id'];
        $arcaSales = $this->salesRowsArca($companyId, $filters);

        return view('sales/index', [
            'pageTitle' => 'Ventas',
            'user' => $this->currentUser(),
            'context' => $context,
            'companies' => $this->salesCompanies(),
            'selectedCompanyId' => $companyId,
            'customers' => $this->customerOptions($companyId),
            'summary' => $this->salesSummary($companyId, $filters),
            'filters' => $filters,
            'sales' => $arcaSales,
            'priceLists' => $this->priceListOptions($companyId),
            'promotions' => $this->activePromotions($companyId),
            'receivableSummary' => $this->receivableSummary($companyId),
        ]);
    }

    public function daily()
    {
        $context = $this->salesContext('view');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $filters = $this->salesFilters();
        // Without an explicit range, show the current month instead of the whole history.
        if ($filters['date_from'] === '' && $filters['date_to'] === '') {
            $filters['date_from'] = date('Y-m-01');
            $filters['date_to'] = date('Y-m-d');
        }
        $companyId = $context['company']['id'];

        return view('sales/daily', [
            'pageTitle' => 'Diarios',
            'user' => $this->currentUser(),
            'context' => $context,
            'companies' => $this->salesCompanies(),
            'selectedCompanyId' => $companyId,
            'customers' => $this->customerOptions($companyId),
            'summary' => $this->salesSummary($companyId, $filters),
            'filters' => $filters,
            'sales' => $this->salesRows($companyId, $filters),
            'quotes' => $this->quoteRows($companyId, $filters),
            'orders' => $this->orderRows($companyId, $filters),
            'deliveryNotes' => $this->deliveryNoteRows($companyId, $filters),
            'priceLists' => $this->priceListOptions($companyId),
            'promotions' => $this->activePromotions($companyId),
            'receivableSummary' => $this->receivableSummary($companyId),
        ]);
    }

    public function pos()
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $companyId = $context['company']['id'];

        if ($this->roleSlug() === 'vendedor') {
            $hasOpen = (new \App\Models\CashSessionModel())
                ->where('company_id', $companyId)
                ->where('status', 'open')
                ->where('opened_by', $this->currentUser()['id'] ?? '')
                ->countAllResults() > 0;
            if (!$hasOpen) {
                return redirect()->to(site_url('caja'))->with('error', 'No tienes ninguna caja abierta. Por favor, selecciona y abre una caja para poder vender.');
            }
        }

        // Verify a POS cash session is open before allowing access
        $cashSession = $this->resolveCashSession($companyId, 'pos');
        if (!$cashSession) {
            return redirect()
                ->to($this->salesRoute('ventas', $companyId))
                ->with('error', 'Para operar en POS debes abrir primero la caja CAJA-POS desde el modulo de Caja.');
        }

        return view('sales/forms/sale', [
            'pageTitle' => 'POS Ventas',
            'useConfiguredPayments' => true,
            'paymentBranchId' => $this->currentUser()['branch_id'] ?? null,
            'paymentMethods' => (new \App\Libraries\SalesPaymentService())->catalog($companyId),
            'paymentGateways' => (new CashPaymentGatewayModel())->where('company_id', $companyId)->where('active', 1)->orderBy('name')->findAll(),
            'paymentChecks' => (new CashCheckModel())->where('company_id', $companyId)->whereIn('status', ['portfolio', 'received', 'cartera'])->orderBy('check_number')->findAll(),
            'paymentDiscounts' => (new SalesDiscountPolicyModel())->where('company_id', $companyId)->where('policy_type', 'payment_method_discount')->where('active', 1)->orderBy('discount_rate', 'DESC')->findAll(),
            'context' => $context,
            'sale' => null,
            'saleItems' => [],
            'salePayments' => [],
            'customers' => $this->customerOptions($companyId),
            'warehouses' => $this->salesWarehouses($companyId),
            'products' => $this->salesProductCatalog($companyId),
            'taxes' => $this->taxOptions($companyId),
            'priceLists' => $this->priceListOptions($companyId),
            'promotions' => $this->activePromotions($companyId),
            'documentTypes' => $this->documentTypeOptions($companyId, 'standard'),
            'pointsOfSale' => $this->pointOfSaleOptions($companyId, 'standard'),
            'agents' => $this->salesAgentOptions($companyId),
            'zones' => $this->salesZoneOptions($companyId),
            'conditions' => $this->salesConditionOptions($companyId),
            'currencyOptions' => $this->companyCurrencyOptions($companyId, $this->salesSettings($companyId)['default_currency_code'] ?? ($context['company']['currency_code'] ?? null)),
            'salesSettings' => $this->salesSettings($companyId),
            'currencyCode' => $context['company']['currency_code'] ?? 'ARS',
            'formAction' => $this->salesRoute('ventas/pos', $companyId),
            'companyId' => $companyId,
            'isPopup' => false,
            'cashSession' => $cashSession,
            'activeSessions' => (new CashService($this->roleSlug() === 'vendedor' ? (string) ($this->currentUser()['id'] ?? '') : null))->activeSessions($companyId),
            'selectedRegisterId' => session()->get('active_cash_register_id') ?? '',
        ]);

    }

    public function storePos()
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            if ($this->request->isAJAX()) {
                $msg = session()->getFlashdata('error') ?? 'Sesión expirada o sin permisos de acceso. Por favor recarga la página.';
                return $this->response->setJSON(['status' => 'error', 'message' => $msg, 'csrf_token' => csrf_hash()])->setStatusCode(401);
            }
            return $context;
        }

        try {
            $companyId = $context['company']['id'];
            $isAdmin = in_array($this->roleSlug(), ['superadmin', 'admin'], true);
            if ($isAdmin) {
                $formRegisterId = trim((string) $this->request->getPost('cash_register_id'));
                if ($formRegisterId !== '') {
                    session()->set('active_cash_register_id', $formRegisterId);
                }
            }
            $cashSession = $this->resolveCashSession($companyId, 'pos');

            if (!$cashSession) {
                $msg = 'No se puede registrar la venta. Debes abrir primero la caja CAJA-POS desde el modulo de Caja.';
                if ($this->request->isAJAX()) {
                    return $this->response->setJSON(['status' => 'error', 'message' => $msg, 'csrf_token' => csrf_hash()])->setStatusCode(422);
                }
                return redirect()->back()->withInput()->with('error', $msg);
            }
            $payload = $this->salePayload($companyId, [], $context['access_level'] ?? 'manage', true);

            if ($payload instanceof RedirectResponse) {
                if ($this->request->isAJAX()) {
                    $errors = session()->getFlashdata('error') ?? 'Error de validación en la factura.';
                    return $this->response->setJSON(['status' => 'error', 'message' => $errors, 'csrf_token' => csrf_hash()])->setStatusCode(422);
                }
                return $payload;
            }

            $documentType = $payload['documentType'];
            $saleNumber = $this->nextSequenceNumber($companyId, $documentType['sequence_key'], $documentType['default_prefix'] ?: 'VTA');
            $saleId = (new SaleModel())->insert(array_merge($payload['sale'], [
                'company_id' => $companyId,
                'branch_id' => $this->currentUser()['branch_id'] ?? null,
                'cash_register_id' => $cashSession['cash_register_id'],
                'cash_session_id' => $cashSession['id'],
                'sale_number' => $saleNumber,
                'document_code' => $documentType['code'],
                'created_by' => $this->currentUser()['id'],
                'pos_mode' => 1,
            ]), true);

            $this->persistSaleChildren($saleId, $payload['items'], $payload['payments']);
            $result = $this->confirmSaleTransaction($companyId, $saleId);

            if ($result !== true) {
                if ($this->request->isAJAX()) {
                    return $this->response->setJSON(['status' => 'error', 'message' => $result, 'csrf_token' => csrf_hash()])->setStatusCode(422);
                }
                return redirect()->to($this->salesRoute('ventas/pos', $companyId))->with('error', $result);
            }

            $authorizeArca = $this->request->getPost('authorize_arca') === '1';
            $arcaResult = [];
            if ($authorizeArca) {
                $saleFresh = $this->ownedSale($companyId, $saleId);
                $arcaResult = $this->authorizeSaleInArca($companyId, $saleFresh);
            } else {
                $arcaResult = $this->processArcaAfterConfirmation($companyId, $saleId);
            }
            $this->recordHardwareEvent($companyId, 'pos', 'printer', 'sale_confirmed', 'ok', 'sale', $saleId, [
                'sale_number' => $saleNumber,
                'cash_session_id' => $cashSession['id'],
            ], 'Venta POS confirmada y enviada a mostrador.');

            if ($this->request->isAJAX()) {
                return $this->response->setJSON([
                    'status' => 'ok',
                    'message' => 'Venta POS confirmada correctamente.',
                    'receipt_url' => $this->salesRoute('ventas/' . $saleId . '/pdf', $companyId),
                    'sale_number' => $saleNumber,
                    'sale_id' => $saleId,
                    'arca_cae' => $arcaResult['cae'] ?? null,
                    'csrf_token' => csrf_hash(),
                ]);
            }

            return redirect()->to($this->salesRoute('ventas', $companyId))->with('message', 'Venta POS confirmada correctamente.');
        } catch (\Throwable $e) {
            log_message('error', 'SalesController::storePos exception: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            if ($this->request->isAJAX()) {
                return $this->response->setJSON([
                    'status' => 'error',
                    'message' => 'Error al procesar la venta POS: ' . $e->getMessage(),
                    'csrf_token' => csrf_hash(),
                ])->setStatusCode(500);
            }
            return redirect()->back()->withInput()->with('error', 'Error al registrar venta POS: ' . $e->getMessage());
        }
    }


    public function reports()
    {
        $context = $this->salesContext('view');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $filters = $this->reportFilters();
        $report = $this->salesReportData($context['company']['id'], $filters);

        return view('sales/reports', [
            'pageTitle' => 'Reportes de ventas',
            'context' => $context,
            'companies' => $this->salesCompanies(),
            'selectedCompanyId' => $context['company']['id'],
            'filters' => $filters,
            'report' => $report,
        ]);
    }

    public function reportsCsv()
    {
        $context = $this->salesContext('view');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $report = $this->salesReportData($context['company']['id'], $this->reportFilters());
        $filename = 'ventas-reportes-' . date('Ymd-His') . '.csv';
        $rows = [
            [
                'Fecha',
                'Comprobante',
                'Cliente',
                'Estado',
                'Vendedor',
                'Zona',
                'Total',
                'Cobrado',
                'Margen',
            ]
        ];

        foreach (($report['sales'] ?? []) as $sale) {
            $rows[] = [
                (string) (!empty($sale['issue_date']) ? date('d/m/Y H:i', strtotime($sale['issue_date'])) : ''),
                (string) ($sale['sale_number'] ?? ''),
                (string) ($sale['customer_name'] ?? $sale['customer_name_snapshot'] ?? 'Consumidor Final'),
                (string) ($sale['status'] ?? ''),
                (string) ($sale['sales_agent_name'] ?? 'Sin vendedor'),
                (string) ($sale['sales_zone_name'] ?? 'Sin zona'),
                number_format((float) ($sale['total'] ?? 0), 2, '.', ''),
                number_format((float) ($sale['paid_total'] ?? 0), 2, '.', ''),
                number_format((float) ($sale['margin_total'] ?? 0), 2, '.', ''),
            ];
        }

        $rows[] = [];
        $rows[] = ['Resumen', 'Valor'];
        $rows[] = ['Ventas', (string) ($report['summary']['sales_count'] ?? 0)];
        $rows[] = ['Facturado', number_format((float) ($report['summary']['gross_total'] ?? 0), 2, '.', '')];
        $rows[] = ['Cobrado', number_format((float) ($report['summary']['paid_total'] ?? 0), 2, '.', '')];
        $rows[] = ['Margen', number_format((float) ($report['summary']['margin_total'] ?? 0), 2, '.', '')];
        $rows[] = ['Comisiones', number_format((float) ($report['summary']['commission_total'] ?? 0), 2, '.', '')];

        return $this->csvResponse($rows, $filename);
    }

    public function receivables()
    {
        $context = $this->salesContext('view');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $companyId = $context['company']['id'];

        return view('sales/receivables', [
            'pageTitle' => 'Cobranzas',
            'context' => $context,
            'companies' => $this->salesCompanies(),
            'selectedCompanyId' => $companyId,
            'receivableSummary' => $this->receivableSummary($companyId),
            'receivables' => $this->receivableRows($companyId),
            'receipts' => $this->receiptRows($companyId),
            'unsettledPayments' => $context['canManage'] ? db_connect()->table('sale_payments p')->select('p.*, s.sale_number, s.currency_code')->join('sales s', 's.id=p.sale_id')->where('s.company_id', $companyId)->whereIn('p.payment_method', ['card', 'check', 'qr'])->whereIn('p.status', ['registered', 'confirmed'])->where('p.sales_receipt_id', null)->whereNotIn('p.id', db_connect()->table('journal_entries')->select('reference_id')->where('company_id', $companyId)->where('reference_type', 'payment_settlement'))->get()->getResultArray() : [],
            'pendingPayments' => $context['canManage'] ? db_connect()->table('sale_payments p')->select('p.*, s.sale_number, s.currency_code')->join('sales s', 's.id = p.sale_id')->where('s.company_id', $companyId)->where('p.status', 'pending')->whereIn('s.status', ['confirmed', 'returned_partial'])->where('p.sales_receipt_id', null)->get()->getResultArray() : [],
        ]);
    }

    public function createReceiptForm()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        return view('sales/forms/receipt', [
            'paymentMethods' => (new \App\Libraries\SalesPaymentService())->catalog($context['company']['id']),
            'pointsOfSale' => $this->pointOfSaleOptions($context['company']['id']),
            'paymentBranchId' => $this->currentUser()['branch_id'] ?? null,
            'pageTitle' => 'Nuevo recibo',
            'customers' => $this->customerOptions($context['company']['id']),
            'companyId' => $context['company']['id'],
            'receivables' => $this->receivableRows($context['company']['id']),
            'gateways' => (new CashPaymentGatewayModel())->where('company_id', $context['company']['id'])->where('active', 1)->orderBy('name', 'ASC')->findAll(),
            'checks' => (new CashCheckModel())->where('company_id', $context['company']['id'])->orderBy('created_at', 'DESC')->findAll(),
            'currencyCode' => $context['company']['currency_code'] ?? 'ARS',
            'formAction' => site_url('ventas/cobranzas'),
            'isPopup' => $this->isPopupRequest(),
        ]);
    }

    public function collectionAccounts()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        if (!in_array($this->roleSlug(), ['admin', 'superadmin'], true)) return redirect()->back()->with('error', 'Solo administradores pueden configurar cuentas.');
        $companyId = $context['company']['id'];
        if (strtolower($this->request->getMethod()) === 'post') {
            try {
                (new \App\Libraries\SalesCollectionService())->configureAccounts($companyId, (array) $this->request->getPost('accounts'));
                return $this->popupOrRedirect($this->salesRoute('ventas/cobranzas', $companyId), 'Cuentas actualizadas.');
            } catch (\Throwable $e) { return redirect()->back()->withInput()->with('error', $e->getMessage()); }
        }
        $mapping = [];
        foreach (db_connect()->table('company_settings')->where('company_id', $companyId)->like('key', 'account_', 'after')->get()->getResultArray() as $setting) $mapping[substr($setting['key'], 8)] = $setting['value'];
        return view('sales/forms/collection_accounts', [
            'pageTitle' => 'Cuentas de cobranzas', 'companyId' => $companyId, 'mapping' => $mapping,
            'accounts' => db_connect()->table('accounts')->where('company_id', $companyId)->where('active', 1)->where('is_group', 0)->where('accepts_entries', 1)->orderBy('code')->get()->getResultArray(),
            'isPopup' => $this->isPopupRequest(),
        ]);
    }

    public function refundAdvance(string $id)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        try {
            $payload = (array) $this->request->getPost();
            (new \App\Libraries\SalesCollectionService(null, new CashService($this->roleSlug() === 'vendedor' ? (string) $this->currentUser()['id'] : null)))->refundAdvance($context['company']['id'], $id, $this->currentUser()['id'], $payload);
            return $this->popupOrRedirect($this->salesRoute('ventas/cobranzas', $context['company']['id']), 'Reintegro registrado.');
        } catch (\Throwable $e) { return redirect()->back()->withInput()->with('error', $e->getMessage()); }
    }

    public function applyAdvance(string $id)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        try {
            $payload = (array) $this->request->getPost();
            $payload['items'] = [];
            foreach ((array) ($payload['items_receivable_id'] ?? []) as $i => $receivableId) {
                $payload['items'][] = ['receivable_id' => $receivableId, 'applied_amount' => $payload['items_applied_amount'][$i] ?? 0];
            }
            $service = new \App\Libraries\SalesCollectionService();
            $service->applyAdvance($context['company']['id'], $id, $this->currentUser()['id'], $payload);
            return $this->popupOrRedirect($this->salesRoute('ventas/cobranzas', $context['company']['id']), 'Operacion registrada correctamente.');
        } catch (\Throwable $e) { return redirect()->back()->withInput()->with('error', $e->getMessage()); }
    }

    public function settleReceiptPayment(string $id, string $paymentId)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        try {
            $payload = (array) $this->request->getPost();

            $service = new \App\Libraries\SalesCollectionService();
            $service->settleReceiptPayment($context['company']['id'], $id, $paymentId, $this->currentUser()['id'], trim((string) ($payload['evidence'] ?? '')));
            return $this->popupOrRedirect($this->salesRoute('ventas/cobranzas', $context['company']['id']), 'Operacion registrada correctamente.');
        } catch (\Throwable $e) { return redirect()->back()->withInput()->with('error', $e->getMessage()); }
    }

    public function settleSalePayment(string $saleId, string $paymentId)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        try {
            $payload = (array) $this->request->getPost();

            $service = new \App\Libraries\SalesCollectionService();
            $service->settleSalePayment($context['company']['id'], $saleId, $paymentId, $this->currentUser()['id'], trim((string) ($payload['evidence'] ?? '')));
            return $this->popupOrRedirect($this->salesRoute('ventas/cobranzas', $context['company']['id']), 'Operacion registrada correctamente.');
        } catch (\Throwable $e) { return redirect()->back()->withInput()->with('error', $e->getMessage()); }
    }

    public function confirmReceipt(string $id)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) { return $context; }
        try {
            $payload = (array) $this->request->getPost();
            (new \App\Libraries\SalesCollectionService(null, new CashService($this->roleSlug() === 'vendedor' ? (string) ($this->currentUser()['id'] ?? '') : null)))->confirm($context['company']['id'], $id, $this->currentUser()['id'], trim((string) ($payload['confirmation_note'] ?? '')), trim((string) ($payload['payment_id'] ?? '')) ?: null);
            return $this->popupOrRedirect($this->salesRoute('ventas/cobranzas', $context['company']['id']), 'Operación registrada correctamente.');
        } catch (\Throwable $e) { return redirect()->back()->withInput()->with('error', $e->getMessage()); }
    }

    public function confirmSalePayment(string $saleId, string $paymentId)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) { return $context; }
        try {
            $payload = (array) $this->request->getPost();
            (new \App\Libraries\SalesCollectionService(null, new CashService($this->roleSlug() === 'vendedor' ? (string) ($this->currentUser()['id'] ?? '') : null)))->confirmSalePayment($context['company']['id'], $saleId, $paymentId, $this->currentUser()['id'], trim((string) ($payload['confirmation_note'] ?? '')));
            return redirect()->to($this->salesRoute('ventas/cobranzas', $context['company']['id']))->with('message', 'Pago verificado.');
        } catch (\Throwable $e) { return redirect()->back()->withInput()->with('error', $e->getMessage()); }
    }

    public function storeReceipt()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) { return $context; }
        $companyId = $context['company']['id'];
        try {
            $payload = (array) $this->request->getPost();
            $payload['branch_id'] = $this->currentUser()['branch_id'] ?? null;
            $payload['items'] = [];
            foreach ((array) ($payload['items_receivable_id'] ?? []) as $i => $id) {
                $payload['items'][] = ['receivable_id' => $id, 'applied_amount' => $payload['items_applied_amount'][$i] ?? 0];
            }
            $receipt = (new \App\Libraries\SalesCollectionService(null, new CashService($this->roleSlug() === 'vendedor' ? (string) ($this->currentUser()['id'] ?? '') : null)))->create($companyId, $this->currentUser()['id'], $payload,
                fn() => $this->nextSequenceNumber($companyId, 'RECIBO', 'REC'));
            return $this->popupOrRedirect($this->salesRoute('ventas/cobranzas', $companyId), in_array($receipt['status'], ['pending', 'partial'], true) ? 'Medios recibidos aplicados. Quedan medios pendientes de verificar.' : 'Cobro registrado correctamente.');
        } catch (\Throwable $e) { return redirect()->back()->withInput()->with('error', $e->getMessage()); }
    }

    public function receiptDetail(string $id)
    {
        $context = $this->salesContext('view');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $companyId = $context['company']['id'];
        $receipt = (new SalesReceiptModel())->where('company_id', $companyId)->where('id', $id)->first();
        if (!$receipt) {
            return redirect()->to($this->salesRoute('ventas/cobranzas', $companyId))->with('error', 'Recibo no encontrado.');
        }

        $receiptItems = db_connect()->table('sales_receipt_items sri')
            ->select('sri.*, c.name AS customer_name')
            ->join('sales_receivables sr', 'sr.id = sri.sales_receivable_id', 'left')
            ->join('customers c', 'c.id = sr.customer_id', 'left')
            ->where('sri.sales_receipt_id', $id)
            ->orderBy('sri.created_at', 'ASC')
            ->get()
            ->getResultArray();

        $customer = !empty($receipt['customer_id']) ? (new CustomerModel())->find($receipt['customer_id']) : null;

        return view('sales/receipt_detail', [
            'pageTitle' => 'Detalle de recibo',
            'context' => $context,
            'companies' => $this->salesCompanies(),
            'selectedCompanyId' => $companyId,
            'receipt' => $receipt,
            'receiptItems' => $receiptItems,
            'availableAdvance' => (new \App\Libraries\SalesCollectionService())->availableAdvance($receipt),
            'receivables' => array_values(array_filter($this->receivableRows($companyId), static fn($r) => $r['customer_id'] === $receipt['customer_id'])),
            'customer' => $customer,
            'isPopup' => $this->isPopupRequest(),
        ]);
    }

    public function voidReceipt(string $id)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) { return $context; }
        try {
            $payload = (array) $this->request->getPost();
            (new \App\Libraries\SalesCollectionService(null, new CashService($this->roleSlug() === 'vendedor' ? (string) ($this->currentUser()['id'] ?? '') : null)))->reverse($context['company']['id'], $id, $this->currentUser()['id'], trim((string) ($payload['reason'] ?? '')));
            return $this->popupOrRedirect($this->salesRoute('ventas/cobranzas', $context['company']['id']), 'Operación registrada correctamente.');
        } catch (\Throwable $e) { return redirect()->back()->withInput()->with('error', $e->getMessage()); }
    }

    public function reportsPdf()
    {
        $context = $this->salesContext('view');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $filters = $this->reportFilters();
        $report = $this->salesReportData($context['company']['id'], $filters);

        return $this->renderPdf('sales/pdf/reports', [
            'company' => $context['company'],
            'filters' => $filters,
            'report' => $report,
            'generatedAt' => date('d/m/Y H:i'),
        ], 'reporte-ventas.pdf');
    }

    private function csvResponse(array $rows, string $filename)
    {
        $stream = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($stream, $row, ';');
        }
        rewind($stream);
        $csv = stream_get_contents($stream) ?: '';
        fclose($stream);

        return $this->response
            ->setHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->setHeader('Content-Disposition', 'attachment; filename="' . $filename . '"')
            ->setBody("\xEF\xBB\xBF" . $csv);
    }

    public function configuration()
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $settings = $this->salesSettings($context['company']['id']);
        $arcaService = new ArcaService();

        return view('sales/configuration', [
            'pageTitle' => 'Configuracion de Ventas',
            'context' => $context,
            'companies' => $this->salesCompanies(),
            'selectedCompanyId' => $context['company']['id'],
            'settings' => $settings,
            'currencies' => (new \App\Models\CurrencyModel())->where('company_id', $context['company']['id'])->where('active', 1)->orderBy('code', 'ASC')->findAll(),
            'arcaServices' => $arcaService->statusSummary($settings),
            'arcaReadiness' => $arcaService->readiness($settings),
            'arcaDiagnostics' => $arcaService->certificateDiagnostics($settings),
            'arcaEnvironments' => $arcaService->environmentDiagnostics($settings),
            'arcaEvents' => $this->arcaEventRows($context['company']['id']),
            'documentTypes' => $this->documentTypeOptions($context['company']['id']),
            'pointsOfSale' => $this->pointOfSaleOptions($context['company']['id']),
            'receivableSummary' => $this->receivableSummary($context['company']['id']),
            'deviceSettings' => (new PosDeviceSettingModel())->where('company_id', $context['company']['id'])->orderBy('channel', 'ASC')->orderBy('device_type', 'ASC')->findAll(),
            'hardwareLogs' => (new HardwareLogModel())->where('company_id', $context['company']['id'])->orderBy('created_at', 'DESC')->findAll(20),
        ]);
    }

    public function editSettingsForm()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $settings = $this->salesSettings($context['company']['id']);
        $arcaService = new ArcaService();

        // Show paths in portable {writable} format in the form
        $portablePaths = $arcaService->toPortableSettings($settings, $context['company']['id']);
        $settings['certificate_path'] = $portablePaths['certificate_path'] ?? ($settings['certificate_path'] ?? '');
        $settings['private_key_path'] = $portablePaths['private_key_path'] ?? ($settings['private_key_path'] ?? '');
        $settings['token_cache_path'] = $portablePaths['token_cache_path'] ?? ($settings['token_cache_path'] ?? '');

        return view('sales/forms/settings', [
            'pageTitle' => 'Configuracion de Ventas',
            'settings' => $settings,
            'currencyOptions' => $this->companyCurrencyOptions($context['company']['id'], $context['company']['currency_code'] ?? null),
            'companyId' => $context['company']['id'],
            'formAction' => site_url('ventas/configuracion'),
            'isPopup' => $this->isPopupRequest(),
            'arcaReadiness' => $arcaService->readiness($this->salesSettings($context['company']['id'])),
            'arcaDiagnostics' => $arcaService->certificateDiagnostics($this->salesSettings($context['company']['id'])),
        ]);
    }

    public function createDeviceForm()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        return view('sales/forms/device', [
            'pageTitle' => 'Dispositivo de mostrador',
            'companyId' => $context['company']['id'],
            'formAction' => site_url('ventas/dispositivos'),
            'isPopup' => $this->isPopupRequest(),
        ]);
    }

    public function storeDevice()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $companyId = $context['company']['id'];
        $channel = trim((string) $this->request->getPost('channel')) ?: 'standard';
        $deviceType = trim((string) $this->request->getPost('device_type')) ?: 'printer';
        $deviceName = trim((string) $this->request->getPost('device_name'));
        $deviceCode = trim((string) $this->request->getPost('device_code'));
        if ($deviceName === '' || $deviceCode === '') {
            return redirect()->back()->withInput()->with('error', 'Debes indicar nombre y codigo del dispositivo.');
        }

        (new PosDeviceSettingModel())->insert([
            'company_id' => $companyId,
            'channel' => $channel,
            'device_type' => $deviceType,
            'device_name' => $deviceName,
            'device_code' => $deviceCode,
            'settings_json' => json_encode([
                'paper_width' => trim((string) $this->request->getPost('paper_width')) ?: '80mm',
                'driver' => trim((string) $this->request->getPost('driver')) ?: 'browser',
                'endpoint' => trim((string) $this->request->getPost('endpoint')),
            ], JSON_UNESCAPED_UNICODE),
            'active' => $this->request->getPost('active') === '0' ? 0 : 1,
        ]);

        return $this->popupOrRedirect($this->salesRoute('ventas/configuracion', $companyId), 'Dispositivo registrado correctamente.');
    }

    public function diagnoseArca()
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $settings = $this->salesSettings($context['company']['id']);
        $service = new ArcaService();
        $diagnostics = $service->certificateDiagnostics($settings);
        $readiness = $service->readiness($settings);

        (new SalesSettingModel())->update($settings['id'], [
            'arca_certificate_expires_at' => $diagnostics['metadata']['valid_to'] ?? ($settings['arca_certificate_expires_at'] ?? null),
            'arca_last_error' => ($diagnostics['bundle_valid'] ?? false) ? null : ($diagnostics['summary'] ?? 'Bundle fiscal invalido'),
            'arca_last_sync_at' => date('Y-m-d H:i:s'),
        ]);

        $this->recordArcaEvent($context['company']['id'], null, 'local_bundle', 'diagnostics', [
            'status' => ($diagnostics['bundle_valid'] ?? false) ? 'ok' : 'error',
            'result_code' => ($diagnostics['bundle_valid'] ?? false) ? 'CERT_OK' : 'CERT_INVALID',
            'message' => $diagnostics['summary'] ?? 'Diagnostico local',
            'environment' => $settings['arca_environment'] ?? 'homologacion',
            'response_payload' => $diagnostics,
        ], ['readiness' => $readiness]);

        $this->logIntegration($context['company']['id'], 'arca', 'certificate_bundle', 'settings', (string) $settings['id'], ($diagnostics['bundle_valid'] ?? false) ? 'ok' : 'error', ['settings_id' => $settings['id']], $diagnostics, $diagnostics['summary'] ?? null);

        return redirect()->to($this->salesRoute('ventas/configuracion', $context['company']['id']))
            ->with(($diagnostics['bundle_valid'] ?? false) ? 'message' : 'error', $diagnostics['summary'] ?? 'Diagnostico ARCA ejecutado.');
    }

    public function updateSettings()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $settings = $this->salesSettings($context['company']['id']);
        $arcaService = new ArcaService();
        $currencyCode = trim((string) $this->request->getPost('default_currency_code'));
        if ($currencyCode !== '' && !$this->isAllowedCurrencyCode($currencyCode, $context['company']['id'], $settings['default_currency_code'] ?? null)) {
            return redirect()->back()->withInput()->with('error', 'La moneda por defecto de Ventas debe pertenecer a las monedas activas de la empresa.');
        }

        $settingsPayload = [
            'arca_enabled' => $this->request->getPost('arca_enabled') === '1' ? 1 : 0,
            'arca_cuit' => trim((string) $this->request->getPost('arca_cuit')),
            'certificate_path' => trim((string) $this->request->getPost('certificate_path')),
            'private_key_path' => trim((string) $this->request->getPost('private_key_path')),
            'token_cache_path' => trim((string) $this->request->getPost('token_cache_path')),
        ];
        $validation = $arcaService->validateSettings($settingsPayload, $context['company']['id']);
        if (!$validation['valid']) {
            return redirect()->back()->withInput()->with('error', implode(' ', $validation['errors']));
        }
        $normalized = $validation['settings'];

        // Convert absolute paths to portable {writable} format for storage
        $portable = $arcaService->toPortableSettings($normalized, $context['company']['id']);

        (new SalesSettingModel())->update($settings['id'], [
            'invoice_mode_standard_enabled' => $this->request->getPost('invoice_mode_standard_enabled') === '0' ? 0 : 1,
            'invoice_mode_kiosk_enabled' => $this->request->getPost('invoice_mode_kiosk_enabled') === '1' ? 1 : 0,
            'default_currency_code' => $currencyCode ?: null,
            'allow_negative_stock_sales' => $this->request->getPost('allow_negative_stock_sales') === '1' ? 1 : 0,
            'strict_company_currencies' => $this->request->getPost('strict_company_currencies') === '0' ? 0 : 1,
            'arca_enabled' => $this->request->getPost('arca_enabled') === '1' ? 1 : 0,
            'arca_environment' => trim((string) $this->request->getPost('arca_environment')) ?: 'homologacion',
            'arca_cuit' => trim((string) $this->request->getPost('arca_cuit')),
            'arca_iva_condition' => trim((string) $this->request->getPost('arca_iva_condition')),
            'arca_iibb' => trim((string) $this->request->getPost('arca_iibb')),
            'arca_start_activities' => trim((string) $this->request->getPost('arca_start_activities')) ?: null,
            'arca_alias' => trim((string) $this->request->getPost('arca_alias')) ?: null,
            'arca_auto_authorize' => $this->request->getPost('arca_auto_authorize') === '1' ? 1 : 0,
            'arca_certificate_expires_at' => str_replace('T', ' ', trim((string) $this->request->getPost('arca_certificate_expires_at'))) ?: null,
            'point_of_sale_standard' => max(1, (int) $this->request->getPost('point_of_sale_standard')),
            'point_of_sale_kiosk' => max(1, (int) $this->request->getPost('point_of_sale_kiosk')),
            'kiosk_document_label' => trim((string) $this->request->getPost('kiosk_document_label')) ?: 'Ticket Consumidor Final',
            'wsaa_enabled' => $this->request->getPost('wsaa_enabled') === '0' ? 0 : 1,
            'wsfev1_enabled' => $this->request->getPost('wsfev1_enabled') === '0' ? 0 : 1,
            'wsmtxca_enabled' => $this->request->getPost('wsmtxca_enabled') === '1' ? 1 : 0,
            'wsfexv1_enabled' => $this->request->getPost('wsfexv1_enabled') === '1' ? 1 : 0,
            'wsbfev1_enabled' => $this->request->getPost('wsbfev1_enabled') === '1' ? 1 : 0,
            'wsct_enabled' => $this->request->getPost('wsct_enabled') === '1' ? 1 : 0,
            'wsseg_enabled' => $this->request->getPost('wsseg_enabled') === '1' ? 1 : 0,
            'certificate_path' => $portable['certificate_path'] ?? '',
            'private_key_path' => $portable['private_key_path'] ?? '',
            'token_cache_path' => $portable['token_cache_path'] ?? '',
        ]);

        $posModel       = new SalesPointOfSaleModel();
        $stdPosNumber   = max(1, (int) $this->request->getPost('point_of_sale_standard'));
        $kioskPosNumber = max(1, (int) $this->request->getPost('point_of_sale_kiosk'));

        $posModel->where('company_id', $context['company']['id'])->where('channel', 'standard')->set('afip_pos_number', $stdPosNumber)->update();
        $posModel->where('company_id', $context['company']['id'])->where('channel', 'kiosk')->set('afip_pos_number', $kioskPosNumber)->update();

        return $this->popupOrRedirect($this->salesRoute('ventas/configuracion', $context['company']['id']), 'Configuracion de Ventas actualizada.');
    }

    public function createAgentForm()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        return view('sales/forms/agent', [
            'pageTitle' => 'Vendedor',
            'formAction' => site_url('ventas/vendedores'),
            'companyId' => $context['company']['id'],
            'isPopup' => $this->isPopupRequest(),
        ]);
    }

    public function storeAgent()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $name = trim((string) $this->request->getPost('name'));
        if ($name === '') {
            return redirect()->back()->withInput()->with('error', 'Debes indicar el nombre del vendedor.');
        }

        $id = (new SalesAgentModel())->insert([
            'company_id' => $context['company']['id'],
            'name' => $name,
            'email' => trim((string) $this->request->getPost('email')),
            'phone' => trim((string) $this->request->getPost('phone')),
            'commission_rate' => (float) $this->request->getPost('commission_rate'),
            'active' => $this->request->getPost('active') === '0' ? 0 : 1,
        ], true);

        $this->logAudit($context['company']['id'], 'sales', 'sales_agent', $id, 'create', null, (new SalesAgentModel())->find($id));
        return $this->popupOrRedirect($this->salesRoute('ventas', $context['company']['id']), 'Vendedor registrado correctamente.');
    }

    public function createZoneForm()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        return view('sales/forms/zone', [
            'pageTitle' => 'Zona comercial',
            'formAction' => site_url('ventas/zonas'),
            'companyId' => $context['company']['id'],
            'isPopup' => $this->isPopupRequest(),
        ]);
    }

    public function storeZone()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $name = trim((string) $this->request->getPost('name'));
        if ($name === '') {
            return redirect()->back()->withInput()->with('error', 'Debes indicar el nombre de la zona.');
        }

        $id = (new SalesZoneModel())->insert([
            'company_id' => $context['company']['id'],
            'name' => $name,
            'description' => trim((string) $this->request->getPost('description')),
            'active' => $this->request->getPost('active') === '0' ? 0 : 1,
        ], true);

        $this->logAudit($context['company']['id'], 'sales', 'sales_zone', $id, 'create', null, (new SalesZoneModel())->find($id));
        return $this->popupOrRedirect($this->salesRoute('ventas', $context['company']['id']), 'Zona comercial registrada correctamente.');
    }

    public function createConditionForm()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        return view('sales/forms/condition', [
            'pageTitle' => 'Condicion comercial',
            'formAction' => site_url('ventas/condiciones'),
            'companyId' => $context['company']['id'],
            'isPopup' => $this->isPopupRequest(),
        ]);
    }

    public function storeCondition()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $name = trim((string) $this->request->getPost('name'));
        $code = trim((string) $this->request->getPost('code'));
        if ($name === '' || $code === '') {
            return redirect()->back()->withInput()->with('error', 'Debes indicar nombre y codigo de la condicion.');
        }

        $id = (new SalesConditionModel())->insert([
            'company_id' => $context['company']['id'],
            'name' => $name,
            'code' => strtoupper($code),
            'payment_terms_days' => max(0, (int) $this->request->getPost('payment_terms_days')),
            'credit_limit' => (float) $this->request->getPost('credit_limit'),
            'requires_invoice' => $this->request->getPost('requires_invoice') === '1' ? 1 : 0,
            'active' => $this->request->getPost('active') === '0' ? 0 : 1,
        ], true);

        $this->logAudit($context['company']['id'], 'sales', 'sales_condition', $id, 'create', null, (new SalesConditionModel())->find($id));
        return $this->popupOrRedirect($this->salesRoute('ventas', $context['company']['id']), 'Condicion comercial registrada correctamente.');
    }

    public function testArcaConnection()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $settings = $this->salesSettings($context['company']['id']);
        $result = (new ArcaService())->testAuthentication($settings);
        $this->recordArcaEvent($context['company']['id'], null, $result['service_slug'] ?? 'wsaa', 'test_auth', $result, ['settings' => $settings]);

        if (($result['status'] ?? '') === 'ok') {
            (new SalesSettingModel())->update($settings['id'], [
                'arca_last_wsaa_at' => date('Y-m-d H:i:s'),
                'arca_last_ticket_expires_at' => $result['ticket_expires_at'] ?? null,
                'arca_last_sync_at' => date('Y-m-d H:i:s'),
                'arca_last_error' => null,
            ]);
            $this->logIntegration($context['company']['id'], 'arca', 'wsaa', 'settings', $settings['id'], 'ok', ['settings_id' => $settings['id']], $result, $result['message'] ?? null);

            return redirect()->to($this->salesRoute('ventas/configuracion', $context['company']['id']))->with('message', $result['message']);
        }

        (new SalesSettingModel())->update($settings['id'], [
            'arca_last_sync_at' => date('Y-m-d H:i:s'),
            'arca_last_error' => $result['message'] ?? 'Error de autenticacion ARCA',
        ]);
        $this->logIntegration($context['company']['id'], 'arca', 'wsaa', 'settings', $settings['id'], 'error', ['settings_id' => $settings['id']], $result, $result['message'] ?? null);

        return redirect()->to($this->salesRoute('ventas/configuracion', $context['company']['id']))->with('error', $result['message']);
    }

    public function authorizeArca(string $id)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $sale = $this->ownedSale($context['company']['id'], $id);
        if (!$sale) {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'Comprobante no disponible.');
        }

        $result = $this->authorizeSaleInArca($context['company']['id'], $sale);
        $flash = in_array($result['status'] ?? '', ['Authorizado', 'No Aplica'], true) ? 'message' : 'error';

        return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with($flash, $result['message'] ?? 'Operacion fiscal procesada.');
    }

    public function consultArca(string $id)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $sale = $this->ownedSale($context['company']['id'], $id);
        if (!$sale) {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'Comprobante no disponible.');
        }

        $result = $this->consultSaleInArca($context['company']['id'], $sale);
        return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('message', $result['message'] ?? 'Estado fiscal consultado.');
    }

    public function kiosk()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $companyId = $context['company']['id'];

        if ($this->roleSlug() === 'vendedor') {
            $hasOpen = (new \App\Models\CashSessionModel())
                ->where('company_id', $companyId)
                ->where('status', 'open')
                ->where('opened_by', $this->currentUser()['id'] ?? '')
                ->countAllResults() > 0;
            if (!$hasOpen) {
                return redirect()->to(site_url('caja'))->with('error', 'No tienes ninguna caja abierta. Por favor, selecciona y abre una caja para poder vender.');
            }
        }

        // Auto-open CAJA-KIOSCO session when entering the kiosk screen
        $cashSession = $this->resolveCashSession($companyId, 'kiosk');

        $db = db_connect();
        $rawTicketSettings = $db->table('company_settings')
            ->where('company_id', $companyId)
            ->like('key', 'ticket_', 'after')
            ->get()->getResultArray();

        $settingsMap = [];
        foreach ($rawTicketSettings as $s) {
            $settingsMap[$s['key']] = $s['value'];
        }

        $defaults = [
            'header_title' => '',
            'company_subtitle' => '',
            'company_address' => '',
            'company_phone' => '',
            'footer_notes' => '',
            'paper_width' => '80mm',
            'font_family' => 'Courier',
            'bold_top_left' => 1,
            'bold_top_right' => 0,
            'custom_text_top_left' => 'IVA: Responsable Inscripto',
            'custom_text_top_right' => "Ing. Brutos: CM. 901-111111-0\nInicio de Actividades: 01/04/1994",
            'show_sku' => 1,
            'show_brand' => 1,
            'show_item_breakdown' => 1,
            'show_customer' => 1,
            'show_user' => 1,
        ];

        $defaults += \App\Libraries\KioskTicketDesign::defaults();
        $ticketSettings = [];
        foreach ($defaults as $subKey => $defaultVal) {
            $kioskKey = 'ticket_kiosk_' . $subKey;
            $legacyKey = 'ticket_' . $subKey;

            if (array_key_exists($kioskKey, $settingsMap)) {
                $ticketSettings['ticket_' . $subKey] = $settingsMap[$kioskKey];
            } elseif (array_key_exists($legacyKey, $settingsMap)) {
                $ticketSettings['ticket_' . $subKey] = $settingsMap[$legacyKey];
            } else {
                $ticketSettings['ticket_' . $subKey] = $defaultVal;
            }
        }

        $sequences = [];
        foreach ($this->documentTypeOptions($companyId) as $dt) {
            $sequences[$dt['id']] = $this->previewSequenceNumber($companyId, $dt['sequence_key'], $dt['default_prefix'] ?: 'DOC');
        }

        return view('sales/forms/kiosk', [
            'context' => $context,
            'pageTitle' => 'Ticket Kiosco',
            'paymentDiscounts' => (new SalesDiscountPolicyModel())->where('company_id', $companyId)->where('policy_type', 'payment_method_discount')->where('active', 1)->orderBy('discount_rate', 'DESC')->findAll(),
            'paymentPointId' => $this->defaultPointOfSale($companyId, 'kiosk')['id'] ?? null,
            'paymentBranchId' => $this->currentUser()['branch_id'] ?? ($this->defaultPointOfSale($companyId, 'kiosk')['branch_id'] ?? null),
            'paymentMethods' => (new \App\Libraries\SalesPaymentService())->catalog($companyId),
            'paymentGateways' => (new CashPaymentGatewayModel())->where('company_id', $companyId)->where('active', 1)->orderBy('name')->findAll(),
            'paymentChecks' => (new CashCheckModel())->where('company_id', $companyId)->whereIn('status', ['portfolio', 'received', 'cartera'])->orderBy('check_number')->findAll(),
            'company' => $context['company'],
            'products' => $this->salesProductCatalog($companyId),
            'customers' => $this->customerOptions($companyId),
            'warehouses' => $this->salesWarehouses($companyId),
            'currencyOptions' => $this->companyCurrencyOptions($companyId, $this->salesSettings($companyId)['default_currency_code'] ?? ($context['company']['currency_code'] ?? null)),
            'companyId' => $companyId,
            'formAction' => $this->salesRoute('ventas/kiosco', $companyId),
            'isPopup' => $this->isPopupRequest(),
            'settings' => $this->salesSettings($companyId),
            'ticketSettings' => $ticketSettings,
            'documentReference' => $this->previewDocumentReference($companyId, 'kiosk'),
            'documentType' => $this->defaultDocumentType($companyId, 'kiosk'),
            'pointOfSale' => $this->defaultPointOfSale($companyId, 'kiosk'),
            'cashSession' => $cashSession,
            'taxes' => $this->taxOptions($companyId),
            'defaultTax' => (new TaxModel())->getDefaultTax($companyId),
            'sequences' => $sequences,
            'invoiceDocumentTypes' => array_values(array_filter(
                $this->documentTypeOptions($companyId, 'standard'),
                fn($dt) => ($dt['category'] ?? '') === 'invoice'
            )),
        ]);
    }



    public function storeKiosk()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            if ($this->request->isAJAX()) {
                $msg = session()->getFlashdata('error') ?? 'Sesión expirada o sin permisos de acceso. Por favor recarga la página.';
                return $this->response->setJSON(['status' => 'error', 'message' => $msg, 'csrf_token' => csrf_hash()])->setStatusCode(401);
            }
            return $context;
        }

        try {
            $companyId = $context['company']['id'];
            $cashSession = $this->resolveCashSession($companyId, 'kiosk');
            if (!$cashSession) {
                $msg = 'No se puede registrar la venta. Debes abrir primero la caja CAJA-KIOSCO desde el modulo de Caja.';
                if ($this->request->isAJAX()) {
                    return $this->response->setJSON(['status' => 'error', 'message' => $msg, 'csrf_token' => csrf_hash()])->setStatusCode(422);
                }
                return redirect()->back()->withInput()->with('error', $msg);
            }
            $consumer = $this->ensureConsumerFinalCustomer($companyId);
            $customerId = trim((string) ($this->request->getPost('customer_id') ?? ''));
            if ($customerId === '') {
                $customerId = $consumer['id'] ?? null;
            }
            $kioskDocumentType = $this->defaultDocumentType($companyId, 'kiosk');
            $authorizeArca    = $this->request->getPost('authorize_arca') === '1';
            $facturaDocTypeId = trim((string) ($this->request->getPost('factura_document_type_id') ?? ''));

            if ($authorizeArca && $facturaDocTypeId !== '') {
                $effectiveDocType = (new SalesDocumentTypeModel())->find($facturaDocTypeId) ?? $kioskDocumentType;
            } else {
                $effectiveDocType = $kioskDocumentType;
            }
            $documentReference = $this->nextSequenceNumber($companyId, $effectiveDocType['sequence_key'], $effectiveDocType['default_prefix'] ?: 'TCK');

            $payload = $this->salePayload($companyId, [
                'customer_id' => $customerId,
                'pos_mode' => '1',
                'price_list_name' => 'KIOSCO',
                'document_type_id' => $effectiveDocType['id'] ?? null,
                'point_of_sale_id' => $this->defaultPointOfSale($companyId, 'kiosk')['id'] ?? null,
                'payments' => [
                    0 => [
                        'reference' => $documentReference,
                    ],
                ],
            ]);

            if ($payload instanceof RedirectResponse) {
                if ($this->request->isAJAX()) {
                    $errors = session()->getFlashdata('error') ?? 'Error de validación en la factura.';
                    return $this->response->setJSON(['status' => 'error', 'message' => $errors, 'csrf_token' => csrf_hash()])->setStatusCode(422);
                }
                return $payload;
            }

            $saleId = (new SaleModel())->insert(array_merge($payload['sale'], [
                'company_id' => $companyId,
                'branch_id' => $this->currentUser()['branch_id'] ?? null,
                'cash_register_id' => $cashSession['cash_register_id'],
                'cash_session_id' => $cashSession['id'],
                'sale_number' => $documentReference,
                'document_code' => $effectiveDocType['code'] ?? 'TICKET',
                'created_by' => $this->currentUser()['id'],
                'pos_mode' => 1,
            ]), true);

            $this->persistSaleChildren($saleId, $payload['items'], $payload['payments']);
            $result = $this->confirmSaleTransaction($companyId, $saleId);

            if ($result !== true) {
                if ($this->request->isAJAX()) {
                    return $this->response->setJSON(['status' => 'error', 'message' => $result, 'csrf_token' => csrf_hash()])->setStatusCode(422);
                }
                return redirect()->to($this->salesRoute('ventas/kiosco', $companyId))->with('error', $result);
            }

            $arcaResult = [];
            if ($authorizeArca) {
                $saleFresh  = $this->ownedSale($companyId, $saleId);
                $arcaResult = $this->authorizeSaleInArca($companyId, $saleFresh);
            } else {
                $arcaResult = $this->processArcaAfterConfirmation($companyId, $saleId);
            }
            $this->recordHardwareEvent($companyId, 'kiosk', 'printer', 'sale_confirmed', 'ok', 'sale', $saleId, [
                'sale_number' => $documentReference,
                'cash_session_id' => $cashSession['id'],
            ], 'Venta kiosco confirmada y lista para impresion.');

            if ($this->request->isAJAX()) {
                return $this->response->setJSON([
                    'status' => 'ok',
                    'message' => 'Factura kiosco registrada correctamente.',
                    'receipt_url' => $this->salesRoute('ventas/' . $saleId . '/ticket', $companyId),
                    'ticket_fiscal' => \App\Libraries\KioskTicketFiscal::fromResult($arcaResult),
                    'sale_number' => $documentReference,
                    'sale_id' => $saleId,
                    'arca_cae'     => $arcaResult['cae'] ?? null,
                    'arca_status'  => $arcaResult['status'] ?? null,
                    'arca_message' => $arcaResult['message'] ?? null,
                    'csrf_token' => csrf_hash(),
                ]);
            }

            return redirect()->to($this->salesRoute('ventas', $companyId))->with('message', 'Factura kiosco registrada correctamente.');
        } catch (\Throwable $e) {
            log_message('error', 'SalesController::storeKiosk exception: ' . $e->getMessage() . "\n" . $e->getTraceAsString());
            if ($this->request->isAJAX()) {
                return $this->response->setJSON([
                    'status' => 'error',
                    'message' => 'Error al procesar la venta: ' . $e->getMessage(),
                    'csrf_token' => csrf_hash(),
                ])->setStatusCode(500);
            }
            return redirect()->back()->withInput()->with('error', 'Error al registrar: ' . $e->getMessage());
        }
    }

    public function createPriceListForm()
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        return view('sales/forms/price_list', [
            'pageTitle' => 'Lista de precios',
            'formAction' => site_url('ventas/listas-precio'),
            'products' => [],
            'companyId' => $context['company']['id'],
            'isPopup' => $this->isPopupRequest(),
        ]);
    }

    public function priceListProducts()
    {
        $context=$this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $this->response->setStatusCode(403)->setJSON(['error'=>'No tienes permiso para gestionar listas de precios.']);
        $company=$context['company']['id'];$db=db_connect();$selected=(string)$this->request->getGet('list_id');
        if ($this->request->getMethod()==='post') {
            try {
                $input=$this->request->getJSON(true) ?: [];
                $selected=(new \App\Libraries\InventoryIntegrityService())->transaction($company,function() use($input,$company,$db) {
                    $id=trim((string)($input['list_id']??''));
                    $list=$id!==''?(new SalesPriceListModel())->where('company_id',$company)->find($id):null;
                    if ($id!=='' && !$list) throw new \RuntimeException('Lista no disponible en esta empresa.');
                    if (($input['action']??'')==='metadata') {
                        $name=trim((string)($input['name']??''));
                        if ($name==='' || mb_strlen($name)>120) throw new \RuntimeException('Indica un nombre de hasta 120 caracteres.');
                        $values=['company_id'=>$company,'name'=>$name,'description'=>mb_substr(trim((string)($input['description']??'')),0,1000),'is_default'=>!empty($input['is_default'])?1:0,'active'=>!empty($input['active'])?1:0];
                        if ($values['is_default'] && !$values['active']) throw new \RuntimeException('La lista predeterminada debe estar activa.');
                        if ($values['is_default']) $db->table('sales_price_lists')->where('company_id',$company)->update(['is_default'=>0]);
                        $model=new SalesPriceListModel();
                        if ($list) { if (!$model->update($id,$values)) throw new \RuntimeException('No se pudo actualizar la lista.'); }
                        else { $id=$model->insert($values,true);if(!$id)throw new \RuntimeException('No se pudo crear la lista.'); }
                    } else {
                        if (!$list) throw new \RuntimeException('Primero selecciona o crea una lista.');
                        $product=$db->table('inventory_products')->where('company_id',$company)->where('id',(string)($input['product_id']??''))->get()->getRowArray();
                        $price=filter_var($input['price']??null,FILTER_VALIDATE_FLOAT);
                        if (!$product || $price===false || !is_finite($price) || $price<=0 || $price>9999999999) throw new \RuntimeException('Selecciona un producto y un precio mayor que cero.');
                        $model=new SalesPriceListItemModel();$existing=$model->where('price_list_id',$id)->where('product_id',$product['id'])->first();
                        $values=['price_list_id'=>$id,'product_id'=>$product['id'],'price'=>round($price,2)];
                        $ok=$existing?$model->update($existing['id'],$values):$model->insert($values);
                        if (!$ok) throw new \RuntimeException('No se pudo actualizar el precio.');
                    }
                    return $id;
                });
            } catch (\Throwable $e) {return $this->response->setStatusCode(422)->setJSON(['error'=>$e instanceof \RuntimeException?$e->getMessage():'No se pudo guardar el cambio.','csrf'=>csrf_hash()]);}
        }
        $lists=(new SalesPriceListModel())->where('company_id',$company)->orderBy('is_default','DESC')->orderBy('name')->findAll();
        if ($selected==='') $selected=$lists[0]['id']??'';
        if ($selected!=='' && !in_array($selected,array_column($lists,'id'),true)) return $this->response->setStatusCode(404)->setJSON(['error'=>'Lista no disponible.']);
        $products=$db->table('inventory_products')->select('id,sku,name,brand,unit,sale_price,active')->where('company_id',$company)->orderBy('name')->get()->getResultArray();
        $stock=$db->table('inventory_stock_levels')->select('product_id, SUM(quantity) AS stock, SUM(reserved_quantity) AS reserved',false)->where('company_id',$company)->groupBy('product_id')->get()->getResultArray();
        $stock=array_column($stock,null,'product_id');
        $prices=$selected!==''?(new SalesPriceListItemModel())->where('price_list_id',$selected)->findAll():[];$prices=array_column($prices,'price','product_id');
        foreach($products as &$product){$product['list_price']=$prices[$product['id']]??null;$product['stock']=(float)($stock[$product['id']]['stock']??0);$product['available']=$product['stock']-(float)($stock[$product['id']]['reserved']??0);}unset($product);
        return $this->response->setStatusCode(200)->setHeader('Cache-Control','no-store')->setJSON(['lists'=>$lists,'list_id'=>$selected,'products'=>$products,'csrf'=>csrf_hash()]);
    }

    public function storePriceList()
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $name = trim((string) $this->request->getPost('name'));
        if ($name === '') {
            return redirect()->back()->withInput()->with('error', 'Debes indicar el nombre de la lista.');
        }

        $model = new SalesPriceListModel();
        $isDefault = $this->request->getPost('is_default') === '1' ? 1 : 0;
        if ($isDefault === 1) {
            $model->where('company_id', $context['company']['id'])->set(['is_default' => 0])->update();
        }

        $priceListId = $model->insert([
            'company_id' => $context['company']['id'],
            'name' => $name,
            'description' => trim((string) $this->request->getPost('description')),
            'is_default' => $isDefault,
            'active' => $this->request->getPost('active') === '0' ? 0 : 1,
        ], true);

        $itemModel = new SalesPriceListItemModel();
        foreach ((array) $this->request->getPost('items') as $item) {
            $productId = trim((string) ($item['product_id'] ?? ''));
            $price = (float) ($item['price'] ?? 0);
            if ($productId === '' || $price <= 0) {
                continue;
            }
            $itemModel->insert([
                'price_list_id' => $priceListId,
                'product_id' => $productId,
                'price' => $price,
            ]);
        }

        return $this->popupOrRedirect($this->salesRoute('ventas', $context['company']['id']), 'Lista de precios registrada correctamente.');
    }

    public function createPromotionForm()
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        if (!in_array($this->roleSlug(), ['admin','operador','superadmin'], true)) return $this->response->setStatusCode(403)->setBody('Solo administradores y operadores pueden gestionar promociones.');
        return view('sales/forms/promotion', [
            'pageTitle' => 'Promocion',
            'formAction' => site_url('ventas/promociones'),
            'products' => [],
            'gateways' => (new CashPaymentGatewayModel())->where('company_id', $context['company']['id'])->where('active', 1)->orderBy('name', 'ASC')->findAll(),
            'companyId' => $context['company']['id'],
            'isPopup' => $this->isPopupRequest(),
        ]);
    }

    public function productPromotions()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $this->response->setStatusCode(403)->setJSON(['error'=>'Acceso no disponible.']);
        if (!in_array($this->roleSlug(), ['admin','operador','superadmin'], true)) return $this->response->setStatusCode(403)->setJSON(['error'=>'Solo administradores y operadores pueden gestionar promociones.']);
        $company = $context['company']['id']; $db = db_connect();
        if ($this->request->getMethod() === 'post') {
            try {
                $input = $this->request->getJSON(true) ?: [];
                $product = $db->table('inventory_products')->where('company_id',$company)->where('id',(string)($input['product_id'] ?? ''))->where('active',1)->get()->getRowArray();
                if (!$product) throw new \RuntimeException('Selecciona un producto disponible.');
                $price = filter_var($input['price'] ?? null, FILTER_VALIDATE_FLOAT);
                if ($price === false || !is_finite($price) || $price <= 0 || $price >= (float)$product['sale_price']) throw new \RuntimeException('El precio promocional debe ser mayor que cero y menor que el precio actual.');
                $start = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',(string)($input['start'] ?? ''));
                $end = \DateTimeImmutable::createFromFormat('!Y-m-d\TH:i',(string)($input['end'] ?? ''));
                if (!$start || !$end || $start->format('Y-m-d\TH:i') !== ($input['start'] ?? '') || $end->format('Y-m-d\TH:i') !== ($input['end'] ?? '') || $end <= $start || $end->getTimestamp() <= time()) throw new \RuntimeException('Indica una vigencia valida; el fin debe ser posterior al inicio y al momento actual.');
                (new \App\Libraries\InventoryIntegrityService())->transaction($company, function () use ($company,$product,$price,$start,$end,$db) {
                    $overlap=$db->table('sales_promotions sp')->join('sales_promotion_items si','si.promotion_id=sp.id')->where('sp.company_id',$company)->where('si.product_id',$product['id'])->where('sp.active',1)->groupStart()->where('sp.start_date IS NULL')->orWhere('sp.start_date <=',$end->format('Y-m-d H:i:s'))->groupEnd()->groupStart()->where('sp.end_date IS NULL')->orWhere('sp.end_date >=',$start->format('Y-m-d H:i:s'))->groupEnd()->countAllResults();
                    if ($overlap) throw new \RuntimeException('Este producto ya tiene una promocion en esas fechas. Elige otro periodo.');
                    $id=(new SalesPromotionModel())->insert(['company_id'=>$company,'name'=>$product['sku'].' - '.$product['name'],'promotion_type'=>'price','scope'=>'selected','value'=>round($price,2),'start_date'=>$start->format('Y-m-d H:i:s'),'end_date'=>$end->format('Y-m-d H:i:s'),'active'=>1],true);
                    if (!$id || !(new SalesPromotionItemModel())->insert(['promotion_id'=>$id,'product_id'=>$product['id']])) throw new \RuntimeException('No se pudo guardar la promocion.');
                });
            } catch (\Throwable $e) { return $this->response->setStatusCode(422)->setJSON(['error'=>$e instanceof \RuntimeException ? $e->getMessage() : 'No se pudo guardar la promocion.','csrf'=>csrf_hash()]); }
        }
        $rows=$db->table('sales_promotions sp')->select('sp.id, sp.name, sp.promotion_type, sp.value, sp.start_date, sp.end_date, sp.active, p.sku, p.name AS product_name, p.sale_price')->join('sales_promotion_items si','si.promotion_id=sp.id')->join('inventory_products p','p.id=si.product_id AND p.company_id=sp.company_id')->where('sp.company_id',$company)->orderBy('sp.created_at','DESC')->get()->getResultArray();
        return $this->response->setStatusCode(200)->setHeader('Cache-Control','no-store')->setJSON(['rows'=>$rows,'csrf'=>csrf_hash()]);
    }

    public function storePromotion()
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        if (!in_array($this->roleSlug(), ['admin','operador','superadmin'], true)) return $this->response->setStatusCode(403)->setBody('Solo administradores y operadores pueden gestionar promociones.');

        $name = trim((string) $this->request->getPost('name'));
        if ($name === '') {
            return redirect()->back()->withInput()->with('error', 'Debes indicar el nombre de la promocion.');
        }

        $promotionId = (new SalesPromotionModel())->insert([
            'company_id' => $context['company']['id'],
            'name' => $name,
            'description' => trim((string) $this->request->getPost('description')),
            'promotion_type' => trim((string) $this->request->getPost('promotion_type')) ?: 'percent',
            'scope' => trim((string) $this->request->getPost('scope')) ?: 'selected',
            'value' => (float) $this->request->getPost('value'),
            'trigger_quantity' => (float) $this->request->getPost('trigger_quantity'),
            'bonus_quantity' => (float) $this->request->getPost('bonus_quantity'),
            'bonus_product_id' => trim((string) $this->request->getPost('bonus_product_id')) ?: null,
            'payment_method' => trim((string) $this->request->getPost('payment_method')) ?: null,
            'bundle_price' => (float) $this->request->getPost('bundle_price'),
            'start_date' => trim((string) $this->request->getPost('start_date')) ?: null,
            'end_date' => trim((string) $this->request->getPost('end_date')) ?: null,
            'active' => $this->request->getPost('active') === '0' ? 0 : 1,
        ], true);

        if (($this->request->getPost('scope') ?? 'selected') === 'selected') {
            $itemModel = new SalesPromotionItemModel();
            foreach ((array) $this->request->getPost('product_ids') as $productId) {
                $productId = trim((string) $productId);
                if ($productId === '') {
                    continue;
                }
                $itemModel->insert([
                    'promotion_id' => $promotionId,
                    'product_id' => $productId,
                ]);
            }
        }

        return $this->popupOrRedirect($this->salesRoute('ventas', $context['company']['id']), 'Promocion registrada correctamente.');
    }

    public function createCustomerForm()
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $customerId = $this->request->getGet('id');
        $customer = null;
        if ($customerId) {
            $customer = (new CustomerModel())
                ->where('company_id', $context['company']['id'])
                ->find($customerId);
        }

        $customers = (new CustomerModel())
            ->where('company_id', $context['company']['id'])
            ->orderBy('name', 'ASC')
            ->findAll();

        return view('sales/forms/customer', [
            'pageTitle' => 'Cliente',
            'customer' => $customer,
            'customers' => $customers,
            'formAction' => site_url('ventas/clientes'),
            'companyId' => $context['company']['id'],
            'branches' => $this->branchOptions($context['company']['id']),
            'priceLists' => $this->priceListOptions($context['company']['id']),
            'agents' => $this->salesAgentOptions($context['company']['id']),
            'zones' => $this->salesZoneOptions($context['company']['id']),
            'conditions' => $this->salesConditionOptions($context['company']['id']),
            'isPopup' => $this->isPopupRequest(),
        ]);
    }

    public function storeCustomer()
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $name = trim((string) $this->request->getPost('name'));
        if ($name === '') {
            return redirect()->back()->withInput()->with('error', 'Debes indicar el nombre del cliente.');
        }

        $priceListId = trim((string) $this->request->getPost('price_list_id')) ?: null;
        $priceList = $priceListId ? (new SalesPriceListModel())->find($priceListId) : null;
        $conditionId = trim((string) $this->request->getPost('sales_condition_id')) ?: null;
        $condition = $conditionId ? (new SalesConditionModel())->where('company_id', $context['company']['id'])->find($conditionId) : null;

        $customerId = $this->request->getPost('id');
        $customerModel = new CustomerModel();

        // Validate unique document number per company
        $documentNumber = trim((string) $this->request->getPost('document_number'));
        if ($documentNumber !== '') {
            $query = $customerModel->where('company_id', $context['company']['id'])
                                  ->where('document_number', $documentNumber);
            if ($customerId) {
                $query->where('id !=', $customerId);
            }
            if ($query->first()) {
                return redirect()->back()->withInput()->with('error', 'El número de documento ya está registrado para otro cliente en esta empresa.');
            }
        }

        $customerData = [
            'company_id' => $context['company']['id'],
            'branch_id' => trim((string) $this->request->getPost('branch_id')) ?: null,
            'name' => $name,
            'billing_name' => trim((string) $this->request->getPost('billing_name')) ?: $name,
            'document_number' => trim((string) $this->request->getPost('document_number')),
            'document_type' => trim((string) $this->request->getPost('document_type')) ?: 'DNI',
            'tax_profile' => trim((string) $this->request->getPost('tax_profile')) ?: 'consumidor_final',
            'vat_condition' => trim((string) $this->request->getPost('vat_condition')),
            'email' => trim((string) $this->request->getPost('email')),
            'phone' => trim((string) $this->request->getPost('phone')),
            'address' => trim((string) $this->request->getPost('address')),
            'price_list_name' => $priceList['name'] ?? trim((string) $this->request->getPost('price_list_name')),
            'price_list_id' => $priceListId,
            'sales_agent_id' => trim((string) $this->request->getPost('sales_agent_id')) ?: null,
            'sales_zone_id' => trim((string) $this->request->getPost('sales_zone_id')) ?: null,
            'sales_condition_id' => $conditionId,
            'credit_limit' => $condition ? (float) ($condition['credit_limit'] ?? 0) : (float) $this->request->getPost('credit_limit'),
            'custom_discount_rate' => (float) $this->request->getPost('custom_discount_rate'),
            'payment_terms_days' => $condition ? max(0, (int) ($condition['payment_terms_days'] ?? 0)) : max(0, (int) $this->request->getPost('payment_terms_days')),
            'active' => $this->request->getPost('active') === '0' ? 0 : 1,
        ];

        if ($customerId) {
            $existing = $customerModel->where('company_id', $context['company']['id'])->find($customerId);
            if (!$existing) {
                return redirect()->back()->with('error', 'El cliente no existe o no pertenece a esta empresa.');
            }
            $customerModel->update($customerId, $customerData);
            $message = 'Cliente actualizado correctamente.';
            $this->logAudit($context['company']['id'], 'sales', 'customer', $customerId, 'update', $existing, $customerData);
        } else {
            $customerId = $customerModel->insert($customerData, true);
            $message = 'Cliente registrado correctamente.';
            $newCustomer = $customerModel->find($customerId);
            $this->logAudit($context['company']['id'], 'sales', 'customer', $customerId, 'create', null, $newCustomer);
        }

        $newCustomer = $customerModel->find($customerId);

        if ($this->isPopupRequest()) {
            return view('sales/forms/customer_popup_close', [
                'customer' => $newCustomer,
                'message' => $message,
            ]);
        }

        return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('message', $message);
    }

    public function exportCustomers()
    {
        $context = $this->salesContext('view');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $companyId = $context['company']['id'];
        $fields = (array) $this->request->getPost('fields');

        if (empty($fields)) {
            return redirect()->back()->with('error', 'Debes seleccionar al menos un campo para exportar.');
        }

        $allFields = [
            'name'                 => 'Nombre',
            'billing_name'         => 'Razón Social / Facturación',
            'document_type'        => 'Tipo Documento',
            'document_number'      => 'Número Documento',
            'tax_profile'          => 'Perfil Fiscal',
            'vat_condition'        => 'Condición IVA',
            'email'                => 'Email',
            'phone'                => 'Teléfono',
            'address'              => 'Dirección',
            'price_list_name'      => 'Lista de Precios',
            'credit_limit'         => 'Límite de Crédito',
            'custom_discount_rate' => 'Tasa de Descuento %',
            'payment_terms_days'   => 'Plazo de Pago (Días)',
            'branch_id'            => 'Sucursal',
            'sales_agent_id'       => 'Vendedor',
            'sales_zone_id'        => 'Zona',
            'sales_condition_id'   => 'Condición de Venta',
            'active'               => 'Estado',
        ];

        $selectedFields = array_intersect(array_keys($allFields), $fields);
        if (empty($selectedFields)) {
            return redirect()->back()->with('error', 'Debes seleccionar al menos un campo válido para exportar.');
        }

        $db = \Config\Database::connect();
        $builder = $db->table('customers c')
            ->select('c.*, b.name as branch_name, sa.name as sales_agent_name, sz.name as sales_zone_name, sc.name as sales_condition_name')
            ->join('branches b', 'b.id = c.branch_id', 'left')
            ->join('sales_agents sa', 'sa.id = c.sales_agent_id', 'left')
            ->join('sales_zones sz', 'sz.id = c.sales_zone_id', 'left')
            ->join('sales_conditions sc', 'sc.id = c.sales_condition_id', 'left')
            ->where('c.company_id', $companyId)
            ->orderBy('c.name', 'ASC');

        $customers = $builder->get()->getResultArray();
        $filename = 'clientes_export_' . date('Ymd_His') . '.xls';

        header("Content-Type: application/vnd.ms-excel; charset=utf-8");
        header("Content-Disposition: attachment; filename=\"$filename\"");
        header("Pragma: no-cache");
        header("Expires: 0");

        echo '<html xmlns:o="urn:schemas-microsoft-com:office:office" xmlns:x="urn:schemas-microsoft-com:office:excel" xmlns="http://www.w3.org/TR/REC-html40">';
        echo '<head>';
        echo '<meta http-equiv="content-type" content="text/html; charset=UTF-8">';
        echo '<style>';
        echo 'table { border-collapse: collapse; }';
        echo 'td, th { border: 0.5pt solid #ccc; font-family: Arial, sans-serif; font-size: 10pt; padding: 5px; }';
        echo 'th { background-color: #212529; color: #ffffff; font-weight: bold; }';
        echo '</style>';
        echo '</head>';
        echo '<body>';
        echo '<table>';

        echo '<tr>';
        foreach ($selectedFields as $f) {
            echo '<th>' . htmlspecialchars($allFields[$f], ENT_QUOTES, 'UTF-8') . '</th>';
        }
        echo '</tr>';

        $taxProfiles = [
            'consumidor_final' => 'Consumidor final',
            'responsable_inscripto' => 'Responsable inscripto',
            'monotributo' => 'Monotributo',
            'exento' => 'Exento'
        ];

        foreach ($customers as $c) {
            echo '<tr>';
            foreach ($selectedFields as $f) {
                $val = '';
                switch ($f) {
                    case 'branch_id':
                        $val = $c['branch_name'] ?? '-';
                        break;
                    case 'sales_agent_id':
                        $val = $c['sales_agent_name'] ?? '-';
                        break;
                    case 'sales_zone_id':
                        $val = $c['sales_zone_name'] ?? '-';
                        break;
                    case 'sales_condition_id':
                        $val = $c['sales_condition_name'] ?? '-';
                        break;
                    case 'tax_profile':
                        $profileKey = $c['tax_profile'] ?? '';
                        $val = $taxProfiles[$profileKey] ?? $profileKey ?: '-';
                        break;
                    case 'active':
                        $val = ((int) ($c['active'] ?? 0) === 1) ? 'Activo' : 'Inactivo';
                        break;
                    case 'credit_limit':
                    case 'custom_discount_rate':
                        $val = number_format((float) ($c[$f] ?? 0), 2, ',', '');
                        break;
                    default:
                        $val = $c[$f] ?? '';
                        break;
                }
                echo '<td>' . htmlspecialchars((string) $val, ENT_QUOTES, 'UTF-8') . '</td>';
            }
            echo '</tr>';
        }

        echo '</table>';
        echo '</body>';
        echo '</html>';
        exit;
    }

    public function create()
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $companyId = $context['company']['id'];

        if ($this->roleSlug() === 'vendedor') {
            $hasOpen = (new \App\Models\CashSessionModel())
                ->where('company_id', $companyId)
                ->where('status', 'open')
                ->where('opened_by', $this->currentUser()['id'] ?? '')
                ->countAllResults() > 0;
            if (!$hasOpen) {
                return redirect()->to(site_url('caja'))->with('error', 'No tienes ninguna caja abierta. Por favor, selecciona y abre una caja para poder vender.');
            }
        }

        $sourceSale = null;
        $sourceSaleId = trim((string) $this->request->getGet('source_sale_id'));
        if ($sourceSaleId !== '') {
            $sourceSale = $this->ownedSale($companyId, $sourceSaleId);
        }

        // Support pre-populating from a sales order (pedido → factura)
        $fromOrderId = trim((string) $this->request->getGet('from_order'));
        $fromOrder = null;
        $fromOrderItems = [];
        if ($fromOrderId !== '') {
            $fromOrder = db_connect()->table('sales_orders')->where('id', $fromOrderId)->where('company_id', $context['company']['id'])->get()->getRowArray();
            if ($fromOrder) {
                $fromOrderItems = db_connect()->table('sales_order_items')
                    ->where('sales_order_id', $fromOrderId)
                    ->orderBy('sort_order')->get()->getResultArray();
            }
        }

        $saleDefaults = null;
        if ($fromOrder) {
            $saleDefaults = [
                'customer_id' => $fromOrder['customer_id'],
                'sales_agent_id' => $fromOrder['sales_agent_id'],
                'sales_condition_id' => $fromOrder['sales_condition_id'],
                'currency_code' => $fromOrder['currency_code'],
                'notes' => $fromOrder['notes'],
            ];
            $mappedItems = array_map(function($i) {
                return [
                    'product_id' => $i['product_id'],
                    'quantity' => $i['quantity'],
                    'unit_price' => $i['unit_price'],
                    'discount_rate' => $i['discount_pct'],
                    // Tax matching would require tax lookup, but form defaults to no-tax or lets user select if we leave empty.
                    // We can try to match the rate to a tax_id later if needed, but for now we let it default.
                    'tax_id' => null
                ];
            }, $fromOrderItems);
        }

        return view('sales/forms/sale', [
            'useConfiguredPayments' => true, 'configuredPaymentsDraft' => true,
            'paymentMethods' => (new \App\Libraries\SalesPaymentService())->catalog($companyId),
            'paymentGateways' => (new CashPaymentGatewayModel())->where('company_id', $companyId)->where('active', 1)->orderBy('name')->findAll(),
            'paymentChecks' => (new CashCheckModel())->where('company_id', $companyId)->whereIn('status', ['portfolio', 'received', 'cartera'])->orderBy('check_number')->findAll(),
            'paymentBranchId' => $this->currentUser()['branch_id'] ?? null,
            'paymentDiscounts' => (new SalesDiscountPolicyModel())->where('company_id', $companyId)->where('policy_type', 'payment_method_discount')->where('active', 1)->findAll(),
            'pageTitle' => 'Nueva venta',
            'context' => $context,
            'companies' => $this->salesCompanies(),
            'selectedCompanyId' => $companyId,
            'sale' => $saleDefaults,
            'saleItems' => $fromOrder ? $mappedItems : [],
            'salePayments' => [],
            'customers' => $this->customerOptions($companyId),
            'warehouses' => $this->salesWarehouses($companyId),
            'products' => $this->salesProductCatalog($companyId),
            'taxes' => $this->taxOptions($companyId),
            'priceLists' => $this->priceListOptions($companyId),
            'promotions' => $this->activePromotions($companyId),
            'agents' => $this->salesAgentOptions($companyId),
            'zones' => $this->salesZoneOptions($companyId),
            'conditions' => $this->salesConditionOptions($companyId),
            'documentTypes' => $this->documentTypeOptions($companyId, 'standard'),
            'pointsOfSale' => $this->pointOfSaleOptions($companyId, 'standard'),
            'currencyOptions' => $this->companyCurrencyOptions($companyId, $this->salesSettings($companyId)['default_currency_code'] ?? ($context['company']['currency_code'] ?? null)),
            'salesSettings' => $this->salesSettings($companyId),
            'currencyCode' => $context['company']['currency_code'] ?? 'ARS',
            'formAction' => site_url('ventas'),
            'companyId' => $companyId,
            'isPopup' => $this->isPopupRequest(),
            'sourceSale' => $sourceSale,
            'fromOrder' => $fromOrder,
            'fromOrderItems' => $fromOrderItems,
            'activeSessions' => (new CashService($this->roleSlug() === 'vendedor' ? (string) ($this->currentUser()['id'] ?? '') : null))->activeSessions($companyId),
            'selectedRegisterId' => session()->get('active_cash_register_id') ?? '',
        ]);

    }

    public function store()
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $companyId = $context['company']['id'];
        $fromOrderId = trim((string) $this->request->getPost('from_order_id'));
        if ($fromOrderId !== '' && ! db_connect()->table('sales_orders')->where('company_id', $companyId)->where('id', $fromOrderId)->countAllResults()) {
            return redirect()->back()->withInput()->with('error', 'Pedido no disponible.');
        }
        $isAdmin = in_array($this->roleSlug(), ['superadmin', 'admin'], true);
        if ($isAdmin) {
            $formRegisterId = trim((string) $this->request->getPost('cash_register_id'));
            if ($formRegisterId !== '') {
                session()->set('active_cash_register_id', $formRegisterId);
            }
        }
        $payload = $this->salePayload($companyId, [], $context['access_level'] ?? 'manage');



        if ($payload instanceof RedirectResponse) {
            return $payload;
        }

        $documentType = $payload['documentType'];
        $saleNumber = $this->nextSequenceNumber($companyId, $documentType['sequence_key'], $documentType['default_prefix'] ?: 'VTA');
        $saleId = (new SaleModel())->insert(array_merge($payload['sale'], [
            'company_id' => $companyId,
            'branch_id' => $this->currentUser()['branch_id'] ?? null,
            'sale_number' => $saleNumber,
            'document_code' => $documentType['code'],
            'created_by' => $this->currentUser()['id'],
        ]), true);

        $this->persistSaleChildren($saleId, $payload['items'], $payload['payments']);
        $this->logAudit($companyId, 'sales', 'sale', $saleId, 'create_draft', null, (new SaleModel())->find($saleId));
        $this->logDocumentEvent($companyId, 'sales', 'sale', $saleId, 'draft_created', ['sale_number' => $saleNumber]);

        $fromOrderId = trim((string) $this->request->getPost('from_order_id'));
        if ($fromOrderId !== '') {
            db_connect()->table('sales_orders')->where('id', $fromOrderId)->where('company_id', $context['company']['id'])
                ->update(['converted_to_sale_id' => $saleId, 'updated_at' => date('Y-m-d H:i:s')]);
        }

        return $this->popupOrRedirect($this->salesRoute('ventas', $companyId), 'Venta guardada como borrador.');
    }

    public function edit(string $id)
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $sale = $this->ownedSale($context['company']['id'], $id);
        if (!$sale) {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'Venta no disponible.');
        }

        $deliveryLink = (new \App\Libraries\DeliveryNoteService())->link($context['company']['id'], $id);
        if ($deliveryLink) {
            $origin = $deliveryLink['source_sale_id'] ? 'sale' : 'cycle';
            $sourceId = $deliveryLink['source_sale_id'] ?: $deliveryLink['delivery_note_id'];
            $url = $this->salesRoute('ventas/remitos/' . $origin . '/' . $sourceId . '/facturar', $context['company']['id']);
            return redirect()->to($url . (strpos($url, '?') === false ? '?' : '&') . http_build_query(['draft' => $id, 'popup' => $this->isPopupRequest() ? '1' : '0']));
        }
        if (($sale['status'] ?? 'draft') !== 'draft') {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'Solo los borradores pueden editarse.');
        }

        return view('sales/forms/sale', [
            'useConfiguredPayments' => true, 'configuredPaymentsDraft' => true,
            'paymentMethods' => (new \App\Libraries\SalesPaymentService())->catalog($context['company']['id']),
            'paymentGateways' => (new CashPaymentGatewayModel())->where('company_id', $context['company']['id'])->where('active', 1)->orderBy('name')->findAll(),
            'paymentChecks' => (new CashCheckModel())->where('company_id', $context['company']['id'])->whereIn('status', ['portfolio', 'received', 'cartera'])->orderBy('check_number')->findAll(),
            'paymentBranchId' => $this->currentUser()['branch_id'] ?? null,
            'paymentDiscounts' => (new SalesDiscountPolicyModel())->where('company_id', $context['company']['id'])->where('policy_type', 'payment_method_discount')->where('active', 1)->findAll(),
            'pageTitle' => 'Editar venta',
            'context' => $context,
            'companies' => $this->salesCompanies(),
            'selectedCompanyId' => $context['company']['id'],
            'sale' => $sale,
            'saleItems' => $this->saleItems($id),
            'salePayments' => $this->salePayments($id),
            'customers' => $this->customerOptions($context['company']['id']),
            'warehouses' => $this->salesWarehouses($context['company']['id']),
            'products' => $this->salesProductCatalog($context['company']['id']),
            'taxes' => $this->taxOptions($context['company']['id']),
            'priceLists' => $this->priceListOptions($context['company']['id']),
            'promotions' => $this->activePromotions($context['company']['id']),
            'agents' => $this->salesAgentOptions($context['company']['id']),
            'zones' => $this->salesZoneOptions($context['company']['id']),
            'conditions' => $this->salesConditionOptions($context['company']['id']),
            'documentTypes' => $this->documentTypeOptions($context['company']['id'], ((int) ($sale['pos_mode'] ?? 0) === 1) ? 'kiosk' : 'standard'),
            'pointsOfSale' => $this->pointOfSaleOptions($context['company']['id'], ((int) ($sale['pos_mode'] ?? 0) === 1) ? 'kiosk' : 'standard'),
            'currencyOptions' => $this->companyCurrencyOptions($context['company']['id'], $sale['currency_code'] ?? ($context['company']['currency_code'] ?? null)),
            'salesSettings' => $this->salesSettings($context['company']['id']),
            'currencyCode' => $sale['currency_code'] ?? ($context['company']['currency_code'] ?? 'ARS'),
            'formAction' => site_url('ventas/' . $id . '/actualizar'),
            'companyId' => $context['company']['id'],
            'isPopup' => $this->isPopupRequest(),
            'sourceSale' => !empty($sale['source_sale_id']) ? $this->ownedSale($context['company']['id'], (string) $sale['source_sale_id']) : null,
            'activeSessions' => (new CashService($this->roleSlug() === 'vendedor' ? (string) ($this->currentUser()['id'] ?? '') : null))->activeSessions($context['company']['id']),
            'selectedRegisterId' => session()->get('active_cash_register_id') ?? '',
        ]);

    }

    public function convert(string $id, string $targetCode)
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $sourceSale = $this->ownedSale($context['company']['id'], $id);
        if (!$sourceSale) {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'Documento origen no disponible.');
        }

        $targetDocument = (new SalesDocumentTypeModel())
            ->where('company_id', $context['company']['id'])
            ->where('code', strtoupper(trim($targetCode)))
            ->where('active', 1)
            ->first();

        if (!$targetDocument) {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'El comprobante destino no esta disponible.');
        }

        if (($targetDocument['category'] ?? '') === 'credit_note') {
            return redirect()->to($this->salesRoute('ventas/' . $id . '/devolucion', $context['company']['id']));
        }

        $sourceDoc = (new SalesDocumentTypeModel())->find($sourceSale['document_type_id']);
        if ($sourceDoc && \App\Libraries\DeliveryNoteService::isDelivery($sourceDoc) && ($targetDocument['category'] ?? '') === 'invoice') {
            return redirect()->to(site_url('ventas/remitos/sale/' . $id . '/facturar') . '?' . http_build_query(['company_id' => $context['company']['id'], 'mode' => 'total', 'popup' => $this->isPopupRequest() ? '1' : '0']));
        }
        if (!$this->canConvertDocument($sourceSale, $targetDocument)) {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'La conversion solicitada no es valida para este documento.');
        }

        $targetSaleId = $this->createDraftFromSource($context['company']['id'], $sourceSale, $targetDocument);

        return redirect()->to($this->salesRoute('ventas/' . $targetSaleId . '/editar', $context['company']['id']))->with('message', 'Documento generado a partir del origen seleccionado.');
    }

    public function update(string $id)
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $sale = $this->ownedSale($context['company']['id'], $id);
        if (!$sale) {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'Venta no disponible.');
        }

        if (($sale['status'] ?? 'draft') !== 'draft') {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'Solo los borradores pueden editarse.');
        }

        if ((new \App\Libraries\DeliveryNoteService())->link($context['company']['id'], $id)) {
            return redirect()->back()->with('error', 'Modifica esta factura desde el popup del remito para conservar sus vínculos.');
        }
        try {
            (new SalesIntegrityService())->locked(db_connect(), 'sales', $context['company']['id'], $id, ['draft'], function (array $sale) use ($id, $context) {
                $payload = $this->salePayload($context['company']['id'], [], $context['access_level'] ?? 'manage', false, $id);
                if ($payload instanceof RedirectResponse) throw new \RuntimeException(session()->getFlashdata('error') ?: 'Revisa los datos del borrador.');

                if (!(new SaleModel())->update($id, $payload['sale'])) throw new \RuntimeException('No se pudo actualizar el borrador.');
                (new SaleItemModel())->where('sale_id', $id)->delete();
                foreach ($payload['items'] as $item) (new SaleItemModel())->insert($item + ['sale_id'=>$id]);
                (new \App\Libraries\SalesPaymentService())->replaceDraft($context['company']['id'], $id, $payload['payments']);
                $this->logAudit($context['company']['id'], 'sales', 'sale', $id, 'update_draft', $sale, (new SaleModel())->find($id));
                $this->logDocumentEvent($context['company']['id'], 'sales', 'sale', $id, 'draft_updated', ['sale_number' => $sale['sale_number'] ?? null]);

            });
        } catch (\Throwable $e) { return redirect()->back()->withInput()->with('error', $e->getMessage()); }

        return $this->popupOrRedirect($this->salesRoute('ventas', $context['company']['id']), 'Venta actualizada correctamente.');
    }

    public function confirm(string $id)
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $sale = $this->ownedSale($context['company']['id'], $id);
        if (!$sale) {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'Venta no disponible.');
        }

        if (($sale['status'] ?? '') !== 'draft') {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'Solo los borradores pueden confirmarse.');
        }

        $result = $this->confirmSaleTransaction($context['company']['id'], $id, $sale);
        if ($result !== true) {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', $result);
        }

        $this->processArcaAfterConfirmation($context['company']['id'], $id);
        $this->logAudit($context['company']['id'], 'sales', 'sale', $id, 'confirm', $sale, (new SaleModel())->find($id));
        $this->logDocumentEvent($context['company']['id'], 'sales', 'sale', $id, 'confirmed', ['sale_number' => $sale['sale_number'] ?? null]);

        return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('message', 'Venta confirmada correctamente.');
    }

    public function cancel(string $id)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) { return $context; }
        try {
            return (new SalesIntegrityService())->locked(db_connect(), 'sales', $context['company']['id'], $id, ['draft', 'confirmed', 'returned_partial'], function () use ($id) {
                return $this->cancelLocked($id);
            });
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
    }

    private function cancelLocked(string $id)
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $sale = $this->ownedSale($context['company']['id'], $id);
        if (!$sale) {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'Venta no disponible.');
        }

        $doc = !empty($sale['document_type_id']) ? (new SalesDocumentTypeModel())->find($sale['document_type_id']) : null;
        if ($doc && \App\Libraries\DeliveryNoteService::isDelivery($doc)) {
            return $this->cancelDeliveryNote('sale', $id);
        }
        if (($doc['category'] ?? '') === 'credit_note' && ($sale['status'] ?? '') !== 'draft') {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'Una nota de crédito emitida no se cancela: para revertirla emití una nota de débito sobre la factura.');
        }
        if (($sale['status'] ?? '') !== 'draft' && db_connect()->table('sale_returns')->where('sale_id', $id)->where('status', 'confirmed')->where('credit_note_sale_id IS NOT NULL', null, false)->countAllResults() > 0) {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'La venta tiene notas de crédito fiscales emitidas: acreditá el saldo restante con otra nota de crédito en lugar de cancelarla.');
        }
        (new \App\Libraries\DeliveryNoteInvoicingService())->assertInvoiceCanCancel($context['company']['id'], $sale);

        if (in_array($sale['status'], ['cancelled', 'returned_total'], true)) {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'La venta ya no puede cancelarse.');
        }

        // Con CAE la venta existe para ARCA: se corrige con nota de crédito. Sin CAE se anula
        // y los cobros directos (kiosco/POS, sin recibo) se reintegran en la misma operación.
        $collections = new \App\Libraries\SalesCollectionService(null, new CashService($this->roleSlug() === 'vendedor' ? (string) ($this->currentUser()['id'] ?? '') : null));
        $refunded = 0.0;
        if (($sale['status'] ?? '') !== 'draft') {
            $paid = \App\Libraries\PaymentIntegrityService::paid($this->salePayments($id));
            if (!empty($sale['cae']) && $paid > 0) {
                return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'La factura ' . $sale['sale_number'] . ' está autorizada en ARCA y cobrada: emití una Nota de crédito para devolver la mercadería y el dinero.');
            }
            if (empty($sale['cae'])) {
                $refunded = $collections->refundDirectPaymentsForCancellation($context['company']['id'], $id, $this->currentUser()['id']);
            }
        }
        $collections->assertSaleCanCancel($context['company']['id'], $id);

        $db = db_connect();


        if (in_array($sale['status'] ?? '', ['confirmed', 'returned_partial'], true)) {
            $documentType = !empty($sale['document_type_id']) ? (new SalesDocumentTypeModel())->find($sale['document_type_id']) : null;
            $category = (string) ($documentType['category'] ?? 'invoice');
            $items = $this->saleItems($id);

            if ($category === 'order' && ($sale['reservation_status'] ?? 'none') === 'active') {
                $this->releaseReservationsForSale($context['company']['id'], $sale, $items, 'cancelled');
            } elseif (in_array($category, ['delivery_note', 'invoice', 'ticket'], true) && (int) ($documentType['impacts_stock'] ?? 0) === 1) {
                $this->restockDeliveredSale($context['company']['id'], $sale, $items, 'ANULACION VENTA');
                $restocked = true;
            }
        }

        (new SaleModel())->update($id, [
            'status' => 'cancelled',
            'cancelled_by' => $this->currentUser()['id'],
            'cancelled_at' => date('Y-m-d H:i:s'),
            'cancellation_reason' => trim((string) $this->request->getPost('cancellation_reason')) ?: 'Cancelacion manual',
        ]);



        if (!$db->transStatus()) {
            throw new \RuntimeException('No se pudo cancelar la venta.');
        }

        (new \App\Libraries\DeliveryNoteInvoicingService())->syncOrder($context['company']['id'], $id);
        $this->syncReceivableForSale($id);
        $this->syncSaleCommission($context['company']['id'], $id);
        (new AccountingService())->reverseCancelledSale($context['company']['id'], $id, $this->currentUser()['id']);
        \App\Libraries\Core\Events\BusinessEvents::sale($context['company']['id'], $id, 'cancelled');
        $this->logAudit($context['company']['id'], 'sales', 'sale', $id, 'cancel', $sale, (new SaleModel())->find($id));
        $this->logDocumentEvent($context['company']['id'], 'sales', 'sale', $id, 'cancelled', ['sale_number' => $sale['sale_number'] ?? null]);

        $message = 'Venta ' . $sale['sale_number'] . ' cancelada.' . (!empty($restocked) ? ' Stock reingresado.' : '');
        if ($refunded > 0) $message .= ' Reintegro registrado en caja: $' . number_format($refunded, 2, ',', '.') . '.';

        return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('message', $message);
    }

    public function approveCommercialAuthorization(string $saleId)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $sale = $this->ownedSale($context['company']['id'], $saleId);
        if (!$sale) {
            return redirect()->to($this->salesRoute('ventas/diarios', $context['company']['id']))->with('error', 'Venta no disponible.');
        }

        $db = db_connect();
        $db->transStart();

        // Update sale
        (new SaleModel())->update($saleId, [
            'authorization_status' => 'approved',
        ]);

        // Update authorization request
        $authModel = new SalesAuthorizationModel();
        $auth = $authModel->where('sale_id', $saleId)->where('status', 'pending')->first();
        if ($auth) {
            $authModel->update($auth['id'], [
                'status' => 'approved',
                'authorized_by' => $this->currentUser()['id'],
                'authorized_at' => date('Y-m-d H:i:s'),
            ]);
        }

        $db->transComplete();

        $this->logAudit($context['company']['id'], 'sales', 'sale', $saleId, 'approve_authorization', $sale, (new SaleModel())->find($saleId));

        return redirect()->to($this->salesRoute('ventas/diarios', $context['company']['id']))->with('message', 'Autorización comercial aprobada.');
    }

    public function rejectCommercialAuthorization(string $saleId)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $sale = $this->ownedSale($context['company']['id'], $saleId);
        if (!$sale) {
            return redirect()->to($this->salesRoute('ventas/diarios', $context['company']['id']))->with('error', 'Venta no disponible.');
        }

        $db = db_connect();
        $db->transStart();

        // Update sale
        (new SaleModel())->update($saleId, [
            'authorization_status' => 'rejected',
        ]);

        // Update authorization request
        $authModel = new SalesAuthorizationModel();
        $auth = $authModel->where('sale_id', $saleId)->where('status', 'pending')->first();
        if ($auth) {
            $authModel->update($auth['id'], [
                'status' => 'rejected',
                'authorized_by' => $this->currentUser()['id'],
                'authorized_at' => date('Y-m-d H:i:s'),
            ]);
        }

        $db->transComplete();

        $this->logAudit($context['company']['id'], 'sales', 'sale', $saleId, 'reject_authorization', $sale, (new SaleModel())->find($saleId));

        return redirect()->to($this->salesRoute('ventas/diarios', $context['company']['id']))->with('message', 'Autorización comercial rechazada.');
    }

    public function createReturnForm(string $id)
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $companyId = $context['company']['id'];
        $sale = $this->ownedSale($companyId, $id);
        if (!$sale || !in_array($sale['status'], ['confirmed', 'returned_partial'], true)) {
            return redirect()->to($this->salesRoute('ventas', $companyId))->with('error', 'La venta no admite notas de crédito.');
        }

        $sourceDocument = !empty($sale['document_type_id']) ? (new SalesDocumentTypeModel())->find($sale['document_type_id']) : null;
        $fiscal = in_array($sourceDocument['category'] ?? '', ['invoice', 'ticket'], true);
        $settings = $this->salesSettings($companyId);

        return view('sales/forms/return', [
            'pageTitle' => 'Nota de crédito',
            'sale' => $sale,
            'saleItems' => $this->saleItems($id),
            'warehouses' => $this->salesWarehouses($companyId),
            'formAction' => site_url('ventas/' . $id . '/devolucion'),
            'companyId' => $companyId,
            'isPopup' => $this->isPopupRequest(),
            'creditNoteCode' => $fiscal ? SalesCreditNoteService::creditNoteTypeFor($sourceDocument, $sale, $settings) : null,
            'creditNoteBlocked' => $fiscal ? $this->creditNoteBlockReason($sale, $sourceDocument, $settings) : null,
            'paidTotal' => \App\Libraries\PaymentIntegrityService::paid($this->salePayments($id)),
            'anonymousCustomer' => SalesCreditNoteService::isAnonymousCustomer($sale),
        ]);
    }

    public function storeReturn(string $id)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) { return $context; }
        $companyId = $context['company']['id'];
        try {
            $result = (new SalesIntegrityService())->locked(db_connect(), 'sales', $companyId, $id, ['confirmed', 'returned_partial'], function () use ($id) {
                return $this->storeReturnLocked($id);
            });
        } catch (\Throwable $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }
        if ($result instanceof RedirectResponse) {
            return $result;
        }

        // La autorización fiscal se pide con la operación ya confirmada.
        $message = $result['message'];
        if (!empty($result['credit_note_id']) && $result['authorize']) {
            $arca = $this->authorizeSaleInArca($companyId, $this->ownedSale($companyId, $result['credit_note_id']));
            $message .= !empty($arca['cae'])
                ? ' Autorizada en ARCA, CAE ' . $arca['cae'] . '.'
                : ' ARCA no la autorizó (' . ($arca['message'] ?? 'sin respuesta') . '): reintentá con "Autorizar ARCA".';
        }

        return $this->popupOrRedirect($this->salesRoute('ventas', $companyId), $message);
    }

    /** Motivo por el que no se puede emitir NC fiscal sobre la venta, o null. */
    private function creditNoteBlockReason(array $sale, ?array $sourceDocument, array $settings): ?string
    {
        if ((new ArcaService())->resolveService($sourceDocument ?? [], $settings) !== null && empty($sale['cae'])) {
            return 'El comprobante ' . $sale['sale_number'] . ' todavía no fue autorizado en ARCA: anulalo (Cancelar) en lugar de emitir una nota de crédito.';
        }
        return null;
    }

    private function storeReturnLocked(string $id)
    {
        $context = $this->salesContext('manage');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $companyId = $context['company']['id'];
        $userId = $this->currentUser()['id'];
        $sale = $this->ownedSale($companyId, $id);
        if (!$sale || !in_array($sale['status'], ['confirmed', 'returned_partial'], true)) {
            return redirect()->to($this->salesRoute('ventas', $companyId))->with('error', 'La venta no admite notas de crédito.');
        }

        $input = SalesCreditNoteService::normalizeInput((array) $this->request->getPost());
        $sourceDocument = !empty($sale['document_type_id']) ? (new SalesDocumentTypeModel())->find($sale['document_type_id']) : null;
        $fiscal = in_array($sourceDocument['category'] ?? '', ['invoice', 'ticket'], true);
        $settings = $this->salesSettings($companyId);
        $creditNoteDocument = null;
        if ($fiscal) {
            if ($blocked = $this->creditNoteBlockReason($sale, $sourceDocument, $settings)) {
                return redirect()->back()->withInput()->with('error', $blocked);
            }
            $code = SalesCreditNoteService::creditNoteTypeFor($sourceDocument, $sale, $settings);
            $creditNoteDocument = (new SalesDocumentTypeModel())->where('company_id', $companyId)->where('code', $code)->where('active', 1)->first();
            if (!$creditNoteDocument) {
                return redirect()->back()->withInput()->with('error', 'Activá el comprobante ' . str_replace('_', ' ', $code) . ' en Ventas > Comprobantes para emitir la nota de crédito.');
            }
        }

        $restock = $input['mode'] === 'return';
        $warehouseId = trim((string) $this->request->getPost('warehouse_id')) ?: ($sale['warehouse_id'] ?: null);
        if ($restock && (!$warehouseId || !$this->ownedWarehouse($companyId, $warehouseId))) {
            return redirect()->back()->withInput()->with('error', 'Debes seleccionar un deposito valido para reingresar stock.');
        }

        $items = $this->parseReturnItems($id);
        if ($items === []) {
            return redirect()->back()->withInput()->with('error', 'Debes indicar al menos una cantidad a acreditar.');
        }

        $paidBefore = \App\Libraries\PaymentIntegrityService::paid($this->salePayments($id));
        $settlement = SalesCreditNoteService::resolveSettlement($sale, $paidBefore, $input['settlement']);
        $reason = trim((string) $this->request->getPost('reason'));

        // NC fiscal: comprobante propio, vinculado a la factura y sin saldo a cobrar.
        $creditNoteId = null;
        $returnNumber = null;
        if ($creditNoteDocument) {
            $lines = SalesCreditNoteService::buildLines($sale, $this->saleItems($id), array_column($items, 'quantity', 'sale_item_id'));
            $returnNumber = $this->nextSequenceNumber($companyId, $creditNoteDocument['sequence_key'], $creditNoteDocument['default_prefix'] ?: 'NC', $sale['branch_id'] ?? null);
            $creditNoteId = (new SaleModel())->insert([
                'company_id' => $companyId,
                'branch_id' => $sale['branch_id'] ?? null,
                'customer_id' => $sale['customer_id'] ?: null,
                'warehouse_id' => $restock ? $warehouseId : ($sale['warehouse_id'] ?: null),
                'document_type_id' => $creditNoteDocument['id'],
                'point_of_sale_id' => $sale['point_of_sale_id'] ?? null,
                'sales_agent_id' => $sale['sales_agent_id'] ?? null,
                'sales_zone_id' => $sale['sales_zone_id'] ?? null,
                'sales_condition_id' => $sale['sales_condition_id'] ?? null,
                'source_sale_id' => $id,
                'sale_number' => $returnNumber,
                'document_code' => $creditNoteDocument['code'],
                'issue_date' => date('Y-m-d H:i:s'),
                'due_date' => date('Y-m-d H:i:s'),
                'status' => 'confirmed',
                'reservation_status' => 'none',
                'payment_status' => 'paid',
                'currency_code' => $sale['currency_code'] ?? 'ARS',
                'fiscal_profile' => $sale['fiscal_profile'] ?? null,
                'customer_name_snapshot' => $sale['customer_name_snapshot'] ?? null,
                'customer_document_snapshot' => $sale['customer_document_snapshot'] ?? null,
                'customer_tax_profile' => $sale['customer_tax_profile'] ?? null,
                'price_list_name' => $sale['price_list_name'] ?? null,
                'price_list_id' => $sale['price_list_id'] ?? null,
                'pos_mode' => 0,
                'subtotal' => $lines['subtotal'],
                'item_discount_total' => 0,
                'global_discount_total' => 0,
                'tax_total' => $lines['tax_total'],
                'margin_total' => 0,
                'total' => $lines['total'],
                'paid_total' => 0,
                'notes' => SalesCreditNoteService::MODES[$input['mode']] . ' sobre ' . ($sourceDocument['name'] ?? 'comprobante') . ' ' . $sale['sale_number'] . ($reason !== '' ? '. Motivo: ' . $reason : ''),
                'created_by' => $userId,
                'confirmed_by' => $userId,
                'confirmed_at' => date('Y-m-d H:i:s'),
            ], true);
            if (!$creditNoteId) {
                throw new \RuntimeException('No se pudo generar la nota de crédito.');
            }
            $this->persistSaleChildren($creditNoteId, $lines['items'], []);
        }
        $returnNumber ??= $this->nextSequenceNumber($companyId, 'NC', 'NC', $sale['branch_id'] ?? null);

        $returnTotal = 0.0;
        $returnModel = new SaleReturnModel();
        $returnId = $returnModel->insert([
            'sale_id' => $id,
            'warehouse_id' => $restock ? $warehouseId : null,
            'return_number' => $returnNumber,
            'status' => 'confirmed',
            'credit_note_number' => $returnNumber,
            'credit_note_sale_id' => $creditNoteId,
            'mode' => $input['mode'],
            'settlement' => $settlement,
            'refund_method' => $settlement === 'refund' ? $input['refund_method'] : null,
            'total' => 0,
            'reason' => $reason,
            'created_by' => $userId,
        ], true);
        if (!$returnId) {
            throw new \RuntimeException('No se pudo registrar la nota de crédito' . ($returnModel->errors() ? ': ' . implode(' ', $returnModel->errors()) : '. Verificá que la base de datos esté actualizada (php spark migrate).'));
        }

        foreach ($items as $item) {
            $lineTotal = (float) $item['unit_price'] * (float) $item['quantity'];
            $returnTotal += $lineTotal;
            (new SaleReturnItemModel())->insert([
                'sale_return_id' => $returnId,
                'sale_item_id' => $item['sale_item_id'],
                'product_id' => $item['product_id'],
                'quantity' => $item['quantity'],
                'unit_price' => $item['unit_price'],
                'line_total' => $lineTotal,
                'reason' => $item['reason'],
            ]);
            (new SaleItemModel())->update($item['sale_item_id'], [
                'returned_quantity' => (float) $item['already_returned'] + (float) $item['quantity'],
            ]);
        }

        if ($restock) {
            foreach ($this->aggregateStockRows($this->expandSaleItemsToStockRows($items)) as $row) {
                $notes = 'Devolucion asociada a venta';
                if (($row['source_product_type'] ?? 'simple') === 'kit') {
                    $notes .= ': componente de kit ' . ($row['source_product_name'] ?? '');
                }

                $this->applyStockDelta($companyId, (string) $row['product_id'], $warehouseId, (float) $row['quantity']);
                $this->registerInventoryMovement([
                    'company_id' => $companyId,
                    'product_id' => (string) $row['product_id'],
                    'movement_type' => 'ingreso',
                    'quantity' => (float) $row['quantity'],
                    'unit_cost' => (float) ($row['unit_cost'] ?? 0),
                    'total_cost' => ((float) ($row['unit_cost'] ?? 0)) * ((float) $row['quantity']),
                    'source_warehouse_id' => null,
                    'destination_warehouse_id' => $warehouseId,
                    'performed_by' => $userId,
                    'occurred_at' => date('Y-m-d H:i:s'),
                    'reason' => 'DEVOLUCION VENTA',
                    'source_document' => $sale['sale_number'],
                    'notes' => $notes . ' (' . $returnNumber . ')',
                ]);
            }
        }

        (new SaleReturnModel())->update($returnId, ['total' => round($returnTotal, 2)]);
        $this->syncSaleReturnStatus($id);

        if (!db_connect()->transStatus()) {
            throw new \RuntimeException('No se pudo registrar la nota de crédito.');
        }

        $this->refreshSalePaymentStatus($id);
        $this->syncReceivableForSale($id);
        $this->syncSaleCommission($companyId, $id);
        $returnAccounting = (new AccountingService())->syncSaleReturn($companyId, (string) $returnId, $userId);
        if (empty($returnAccounting['ok'])) throw new \RuntimeException($returnAccounting['error'] ?? 'No se pudo contabilizar la nota de crédito.');

        $collections = new \App\Libraries\SalesCollectionService(null, new CashService($this->roleSlug() === 'vendedor' ? (string) $userId : null));
        $refunded = 0.0;
        if ($settlement === 'credit') {
            $collections->creditSaleReturn($companyId, $id, (string) $returnId, $userId);
        } elseif ($settlement === 'refund') {
            $refunded = $collections->refundSaleReturn($companyId, $id, (string) $returnId, $input['refund_method'], $userId);
        }

        $this->logAudit($companyId, 'sales', 'sale_return', $returnId, 'create', null, (new SaleReturnModel())->find($returnId));
        $this->logDocumentEvent($companyId, 'sales', 'sale_return', $returnId, 'registered', ['sale_id' => $id, 'credit_note_sale_id' => $creditNoteId]);
        if ($creditNoteId) {
            $this->logDocumentEvent($companyId, 'sales', 'sale', $creditNoteId, 'credit_note_issued', ['source_sale_id' => $id, 'mode' => $input['mode']]);
        }

        $message = 'Nota de crédito ' . $returnNumber . ' emitida por $' . number_format($returnTotal, 2, ',', '.') . '.';
        if ($restock) $message .= ' Stock reingresado.';
        if ($refunded > 0) $message .= ' Reintegro registrado en caja: $' . number_format($refunded, 2, ',', '.') . '.';
        if ($settlement === 'credit') $message .= ' El excedente cobrado quedó como saldo a favor del cliente.';

        return [
            'message' => $message,
            'credit_note_id' => $creditNoteId,
            'authorize' => $creditNoteId !== null && !empty($sale['cae']) && (int) ($settings['arca_auto_authorize'] ?? 0) === 1,
        ];
    }

    public function ticket(string $id)
    {
        $context = $this->salesContext('view');
        if ($context instanceof RedirectResponse) { return $context; }
        $companyId = $context['company']['id'];
        $sale = $this->ownedSale($companyId, $id);
        if (!$sale) { return $this->response->setStatusCode(404)->setBody('Venta no disponible.'); }
        $settings = [];
        foreach (db_connect()->table('company_settings')->where('company_id', $companyId)->like('key', 'ticket_', 'after')->get()->getResultArray() as $row) {
            $settings[$row['key']] = $row['value'];
        }
        $ticketSettings = [];
        foreach ($settings as $key=>$value) {
            if (!str_starts_with($key, 'ticket_pos_') && !str_starts_with($key, 'ticket_kiosk_')) { $ticketSettings[$key] = $value; }
        }
        foreach ($settings as $key=>$value) {
            if (str_starts_with($key, 'ticket_kiosk_')) { $ticketSettings['ticket_' . substr($key, 13)] = $value; }
        }
        $event = !empty($sale['arca_request_id']) ? (new SalesArcaEventModel())->where('company_id', $companyId)->where('sale_id', $id)->find($sale['arca_request_id']) : null;
        $fiscal = \App\Libraries\KioskTicketFiscal::fromResult([
            'status'=>$sale['arca_status'] ?? '', 'cae'=>$sale['cae'] ?? null, 'cae_due_date'=>$sale['cae_due_date'] ?? null,
            'authorized_at'=>$sale['arca_authorized_at'] ?? null, 'environment'=>$event['environment'] ?? '',
            'request_payload'=>json_decode($event['request_payload'] ?? '{}', true) ?: [],
        ]);
        $taxes = [];
        $items = $this->saleItems($id);
        $paymentLines = $this->salePayments($id);
        [$sale, $items] = \App\Libraries\PaymentFiscalPolicy::forReceipt($sale, $items, $paymentLines, $fiscal);
        foreach ($items as &$item) {
            $item['name'] = $item['product_name'];
            $rate = number_format((float)($item['tax_rate'] ?? 0), 2, ',', '.');
            $taxes[$rate] = ($taxes[$rate] ?? 0) + (float)($item['tax_total'] ?? 0);
        }
        unset($item);
        $payments = [];
        foreach ($paymentLines as $line) {
            if (($line['status'] ?? '') === 'reversed') { continue; }
            $payments[] = ['code'=>\App\Libraries\PaymentIntegrityService::label($line),
                'type'=>$line['payment_method'], 'status'=>$line['status'], 'total'=>(float)$line['amount'],
                'rate'=>(float)($line['surcharge_rate'] ?? 0), 'surcharge'=>(float)($line['surcharge_amount'] ?? 0),
                'show_on_receipt'=>(int)($line['show_on_receipt'] ?? 1)];
        }
        $doc = !empty($sale['document_type_id']) ? (new SalesDocumentTypeModel())->where('company_id', $companyId)->find($sale['document_type_id']) : null;
        $creator = !empty($sale['created_by']) ? (new \App\Models\UserModel())->find($sale['created_by']) : null;
        $data = array_merge([
            'companyName'=>$context['company']['legal_name'] ?: $context['company']['name'], 'taxId'=>$context['company']['tax_id'] ?? '',
            'documentCategory'=>$doc['category'] ?? '', 'documentCode'=>$doc['code'] ?? $sale['document_code'],
            'document'=>$doc['name'] ?? $sale['document_code'], 'reference'=>$fiscal['documentNumber'] ?? $sale['sale_number'],
            'date'=>$sale['confirmed_at'] ?? $sale['issue_date'], 'currency'=>$sale['currency_code'],
            'customer'=>$sale['customer_name_snapshot'] ?? '', 'user'=>$creator['name'] ?? '',
            'items'=>$items, 'payments'=>$payments, 'subtotal'=>(float)$sale['subtotal'],
            'discount'=>(float)($sale['global_discount_total'] ?? 0), 'total'=>(float)$sale['total'],
            'taxes'=>array_map(static fn($rate,$amount)=>['label'=>'IVA '.$rate.' %','amount'=>$amount],array_keys($taxes),array_values($taxes)),
            'draft'=>($sale['status'] ?? '') === 'draft',
        ], $fiscal);
        return $this->response->setHeader('Cache-Control','no-store')->setBody(view('sales/ticket', ['ticketSettings'=>$ticketSettings,'ticketData'=>$data]));
    }

    public function pdf(string $id)
    {
        $context = $this->salesContext('view');

        if ($context instanceof RedirectResponse) {
            return $context;
        }

        $sale = $this->ownedSale($context['company']['id'], $id);
        if (!$sale) {
            return redirect()->to($this->salesRoute('ventas', $context['company']['id']))->with('error', 'Venta no disponible.');
        }

        $db = db_connect();
        $rawTicketSettings = $db->table('company_settings')
            ->where('company_id', $context['company']['id'])
            ->like('key', 'ticket_', 'after')
            ->get()->getResultArray();

        $settingsMap = [];
        foreach ($rawTicketSettings as $s) {
            $settingsMap[$s['key']] = $s['value'];
        }

        $defaults = [
            'header_title' => '',
            'company_subtitle' => '',
            'company_address' => '',
            'company_phone' => '',
            'footer_notes' => '',
            'paper_width' => 'A4',
            'font_size' => 'medium',
            'font_family' => 'DejaVu Sans',
            'bold_top_left' => 1,
            'bold_top_right' => 0,
            'custom_text_top_left' => 'IVA: Responsable Inscripto',
            'custom_text_top_right' => "Ing. Brutos: CM. 901-111111-0\nInicio de Actividades: 01/04/1994",
            'custom_text_bottom_left' => "Imprenta Su Imprenta CUIT: 30-12345678-9 Habil. 22222",
            'custom_text_bottom_right' => "Fecha Impresión: " . date('d/m/Y') . " Numeración: 0001-00001601 al 0001-00001700",
            'show_sku' => 1,
            'show_brand' => 1,
            'show_item_breakdown' => 1,
            'show_customer' => 1,
            'show_user' => 1,
        ];

        $defaults += \App\Libraries\PosTicketDesign::defaults();
        $ticketSettings = [];
        foreach ($defaults as $subKey => $defaultVal) {
            $posKey = 'ticket_pos_' . $subKey;
            $legacyKey = 'ticket_' . $subKey;

            if (array_key_exists($posKey, $settingsMap)) {
                $ticketSettings['ticket_' . $subKey] = $settingsMap[$posKey];
            } elseif (array_key_exists($legacyKey, $settingsMap)) {
                $ticketSettings['ticket_' . $subKey] = $settingsMap[$legacyKey];
            } else {
                $ticketSettings['ticket_' . $subKey] = $defaultVal;
            }
        }

        $creator = (new \App\Models\UserModel())->find($sale['created_by'] ?? '');
        $creatorName = $creator ? $creator['name'] : '-';

        $event = !empty($sale['arca_request_id']) ? (new SalesArcaEventModel())->where('company_id', $context['company']['id'])->where('sale_id', $id)->find($sale['arca_request_id']) : null;
        $fiscal = \App\Libraries\KioskTicketFiscal::fromResult([
            'status'=>$sale['arca_status'] ?? '', 'cae'=>$sale['cae'] ?? null, 'cae_due_date'=>$sale['cae_due_date'] ?? null,
            'authorized_at'=>$sale['arca_authorized_at'] ?? null, 'environment'=>$event['environment'] ?? '',
            'request_payload'=>json_decode($event['request_payload'] ?? '{}', true) ?: [],
        ]);
        $paymentLines = $this->salePayments($id);
        [$sale, $items] = \App\Libraries\PaymentFiscalPolicy::forReceipt($sale, $this->saleItems($id), $paymentLines, $fiscal);
        return $this->renderPdf('sales/pdf/pos', [
            'fiscal'=>$fiscal,
            'qrDataUri'=>\App\Libraries\PosTicketDesign::qrDataUri($fiscal['qrUrl'] ?? null),
            'documentType'=>!empty($sale['document_type_id']) ? (new SalesDocumentTypeModel())->where('company_id', $context['company']['id'])->find($sale['document_type_id']) : [],
            'conditionName'=>!empty($sale['sales_condition_id']) ? ($db->table('sales_conditions')->where('company_id', $context['company']['id'])->where('id', $sale['sales_condition_id'])->get()->getRowArray()['name'] ?? '-') : 'Contado',

            'company' => $context['company'],
            'sale' => $sale,
            'customer' => $sale['customer_id'] ? (new CustomerModel())->find($sale['customer_id']) : null,
            'items' => $items,
            'payments' => $paymentLines,
            'returns' => $this->saleReturns($id),
            'generatedAt' => date('d/m/Y H:i'),
            'ticketSettings' => $ticketSettings,
            'creatorName' => $creatorName,
        ], 'venta-' . $sale['sale_number'] . '.pdf');
    }

    protected function salesContext(string $requiredAccess = 'view')
    {
        $companyId = $this->resolveSalesCompanyId();
        if (!$companyId) {
            return redirect()->to('/sistemas')->with('error', 'Debes seleccionar una empresa para operar Ventas.');
        }

        $company = (new CompanyModel())->find($companyId);
        if (!$company) {
            return redirect()->to('/sistemas')->with('error', 'La empresa seleccionada no existe.');
        }

        $system = (new SystemModel())->where('slug', 'ventas')->first();
        if (!$system || (int) ($system['active'] ?? 0) !== 1) {
            return redirect()->to('/sistemas')->with('error', 'El sistema Ventas no esta disponible.');
        }

        $accessLevel = 'view';
        $companyAssignment = (new CompanySystemModel())
            ->where('company_id', $companyId)
            ->where('system_id', $system['id'])
            ->where('active', 1)
            ->first();

        if (!$this->isSuperadmin()) {
            if (!$companyAssignment) {
                return redirect()->to('/sistemas')->with('error', 'La empresa no tiene Ventas asignado.');
            }

            $userAssignment = (new UserSystemModel())
                ->where('company_id', $companyId)
                ->where('user_id', $this->currentUser()['id'] ?? '')
                ->where('system_id', $system['id'])
                ->where('active', 1)
                ->first();

            if (!$userAssignment) {
                if ($this->roleSlug() === 'vendedor') {
                    $accessLevel = 'vendedor';
                } else {
                    return redirect()->to('/sistemas')->with('error', 'Tu usuario no tiene acceso activo a Ventas.');
                }
            } else {
                $accessLevel = $userAssignment['access_level'] ?? 'view';
            }
        }

        $isVendedorAccess = $this->roleSlug() === 'vendedor' || $accessLevel === 'vendedor';

        if ($isVendedorAccess) {
            $method = \Config\Services::router()->methodName();
            $allowedForVendedor = [
                'index', 'pos', 'storePos', 'kiosk', 'storeKiosk', 'posCatalog', 'productSearch',
                'arcaDiagnostics', 'diagnoseArca', 'testArcaConnection',
                'createCustomerForm', 'storeCustomer', 'pdf', 'ticket', 'convert', 'confirm', 'cancel',
                'authorizeArca', 'consultArca', 'createReturnForm', 'storeReturn'
            ];

            if (!in_array($method, $allowedForVendedor, true)) {
                if ($method === 'daily') {
                    return redirect()->to($this->salesRoute('ventas', $companyId));
                }
                return redirect()->to('/dashboard')->with('error', 'Tu acceso a Ventas esta limitado a POS y Kiosco.');
            }
        }

        // User assignment and access level resolution was moved up to correctly check Vendedor access level.

        if ($requiredAccess === 'manage' && !$this->isSuperadmin() && $accessLevel !== 'manage' && !$isVendedorAccess) {
            return redirect()->to($this->salesRoute('ventas', $companyId))->with('error', 'Tu usuario solo tiene acceso de consulta en Ventas.');
        }

        $this->ensureSalesDefaults($companyId);

        return [
            'company' => $company,
            'system' => $system,
            'access_level' => $accessLevel,
            'canManage' => $this->isSuperadmin() || $accessLevel === 'manage',
        ];
    }

    private function resolveSalesCompanyId(): ?string
    {
        return $this->resolveActiveCompanyId();
    }


    private function salesCompanies(): array
    {
        if (!$this->isSuperadmin()) {
            return [];
        }

        return (new CompanyModel())->orderBy('name', 'ASC')->findAll();
    }

    private function salesRoute(string $path, ?string $companyId): string
    {
        if (!$this->isSuperadmin() || !$companyId) {
            return site_url($path);
        }

        return site_url($path . '?company_id=' . $companyId);
    }

    private function ensureSalesDefaults(string $companyId): void
    {
        (new \App\Libraries\CompanyProvisioningService())->sales($companyId);
    }

    private function documentTypeOptions(string $companyId, ?string $channel = null): array
    {
        $model = new SalesDocumentTypeModel();
        $builder = $model->where('company_id', $companyId)->where('active', 1)->orderBy('sort_order', 'ASC')->orderBy('name', 'ASC');
        if ($channel) {
            $builder->groupStart()->where('channel', $channel)->orWhere('channel', 'both')->groupEnd();
        }

        return $builder->findAll();
    }

    private function pointOfSaleOptions(string $companyId, ?string $channel = null): array
    {
        $model = new SalesPointOfSaleModel();
        $builder = $model->where('company_id', $companyId)->where('active', 1)->orderBy('name', 'ASC');
        if ($channel) {
            $builder->groupStart()->where('channel', $channel)->orWhere('channel', 'both')->groupEnd();
        }

        return $builder->findAll();
    }

    public function createDocumentTypeForm()
    {
        $companyId = $this->resolveSalesCompanyId();
        return view('sales/forms/document_type', [
            'pageTitle'  => 'Nuevo comprobante',
            'companyId'  => $companyId,
            'formAction' => site_url('ventas/comprobantes' . ($this->isSuperadmin() ? '?company_id=' . $companyId : '')),
            'isPopup'    => $this->isPopupRequest(),
        ]);
    }

    public function storeDocumentType()
    {
        $companyId = $this->resolveSalesCompanyId();
        $isDefault = $this->request->getPost('is_default') === '1' ? 1 : 0;
        $model     = new SalesDocumentTypeModel();

        if ($isDefault) {
            $model->where('company_id', $companyId)->where('channel', trim((string) $this->request->getPost('channel')) ?: 'standard')->set(['is_default' => 0])->update();
        }

        $model->insert([
            'company_id'         => $companyId,
            'code'               => strtoupper(trim((string) $this->request->getPost('code'))),
            'name'               => trim((string) $this->request->getPost('name')),
            'category'           => trim((string) $this->request->getPost('category')),
            'letter'             => strtoupper(trim((string) $this->request->getPost('letter'))),
            'sequence_key'       => strtoupper(trim((string) $this->request->getPost('sequence_key'))),
            'default_prefix'     => strtoupper(trim((string) $this->request->getPost('default_prefix'))),
            'channel'            => trim((string) $this->request->getPost('channel')) ?: 'standard',
            'impacts_stock'      => $this->request->getPost('impacts_stock') === '0' ? 0 : 1,
            'impacts_receivable' => $this->request->getPost('impacts_receivable') === '0' ? 0 : 1,
            'requires_customer'   => $this->request->getPost('requires_customer') === '1' ? 1 : 0,
            'sort_order'         => (int) ($this->request->getPost('sort_order') ?: 1),
            'is_default'         => $isDefault,
            'active'             => $this->request->getPost('active') === '0' ? 0 : 1,
        ]);

        return $this->popupOrRedirect('/ventas/configuracion?company_id=' . $companyId, 'Comprobante registrado.');
    }

    public function editDocumentTypeForm(string $id)
    {
        $model   = new SalesDocumentTypeModel();
        $docType = $model->find($id);

        if (! $docType) {
            $companyId = $this->resolveSalesCompanyId();
            return redirect()->to('/ventas/configuracion?company_id=' . $companyId)->with('error', 'Comprobante no encontrado.');
        }

        $companyId = $docType['company_id'];
        session()->set('active_company_id', $companyId);

        return view('sales/forms/document_type', [
            'pageTitle'    => 'Editar comprobante',
            'companyId'    => $companyId,
            'documentType' => $docType,
            'formAction'   => site_url('ventas/comprobantes/' . $id . '/actualizar' . ($this->isSuperadmin() ? '?company_id=' . $companyId : '')),
            'isPopup'      => $this->isPopupRequest(),
        ]);
    }

    public function updateDocumentType(string $id)
    {
        $model   = new SalesDocumentTypeModel();
        $docType = $model->find($id);

        if (! $docType) {
            $companyId = $this->resolveSalesCompanyId();
            return redirect()->to('/ventas/configuracion?company_id=' . $companyId)->with('error', 'Comprobante no encontrado.');
        }

        $companyId = $docType['company_id'];
        session()->set('active_company_id', $companyId);
        $isDefault = $this->request->getPost('is_default') === '1' ? 1 : 0;

        if ($isDefault) {
            $model->where('company_id', $companyId)->where('channel', trim((string) $this->request->getPost('channel')) ?: 'standard')->set(['is_default' => 0])->update();
        }

        $model->update($id, [
            'code'               => strtoupper(trim((string) $this->request->getPost('code'))),
            'name'               => trim((string) $this->request->getPost('name')),
            'category'           => trim((string) $this->request->getPost('category')),
            'letter'             => strtoupper(trim((string) $this->request->getPost('letter'))),
            'sequence_key'       => strtoupper(trim((string) $this->request->getPost('sequence_key'))),
            'default_prefix'     => strtoupper(trim((string) $this->request->getPost('default_prefix'))),
            'channel'            => trim((string) $this->request->getPost('channel')) ?: 'standard',
            'impacts_stock'      => $this->request->getPost('impacts_stock') === '0' ? 0 : 1,
            'impacts_receivable' => $this->request->getPost('impacts_receivable') === '0' ? 0 : 1,
            'requires_customer'   => $this->request->getPost('requires_customer') === '1' ? 1 : 0,
            'sort_order'         => (int) ($this->request->getPost('sort_order') ?: 1),
            'is_default'         => $isDefault,
            'active'             => $this->request->getPost('active') === '0' ? 0 : 1,
        ]);

        return $this->popupOrRedirect('/ventas/configuracion?company_id=' . $companyId, 'Comprobante actualizado.');
    }

    public function setDefaultDocumentType(string $id)
    {
        $model   = new SalesDocumentTypeModel();
        $docType = $model->find($id);

        if (! $docType) {
            $companyId = $this->resolveSalesCompanyId();
            return redirect()->to('/ventas/configuracion?company_id=' . $companyId)->with('error', 'Comprobante no encontrado.');
        }

        $companyId = $docType['company_id'];
        session()->set('active_company_id', $companyId);
        $model->setDefault($id, $companyId);

        return $this->popupOrRedirect('/ventas/configuracion?company_id=' . $companyId, 'Comprobante predeterminado actualizado.');
    }

    public function deleteDocumentType(string $id)
    {
        $model   = new SalesDocumentTypeModel();
        $docType = $model->find($id);

        if (! $docType) {
            $companyId = $this->resolveSalesCompanyId();
            return redirect()->to('/ventas/configuracion?company_id=' . $companyId)->with('error', 'Comprobante no encontrado.');
        }

        $companyId = $docType['company_id'];
        session()->set('active_company_id', $companyId);
        $model->delete($id);

        return $this->popupOrRedirect('/ventas/configuracion?company_id=' . $companyId, 'Comprobante eliminado.');
    }

    public function toggleDocumentType(string $id)
    {
        $model   = new SalesDocumentTypeModel();
        $docType = $model->find($id);

        if (! $docType) {
            $companyId = $this->resolveSalesCompanyId();
            return redirect()->to('/ventas/configuracion?company_id=' . $companyId)->with('error', 'Comprobante no encontrado.');
        }

        $companyId = $docType['company_id'];
        session()->set('active_company_id', $companyId);
        $newActive = $docType['active'] ? 0 : 1;
        $model->update($id, ['active' => $newActive]);

        return $this->popupOrRedirect('/ventas/configuracion?company_id=' . $companyId, 'Estado del comprobante actualizado.');
    }

    private function defaultDocumentType(string $companyId, string $channel = 'standard'): ?array

    {
        // El predeterminado vale solo para su canal: la Factura A predeterminada de la
        // venta común no debe convertirse en el "Ticket" del kiosco.
        $customDefault = (new SalesDocumentTypeModel())
            ->where('company_id', $companyId)
            ->where('channel', $channel)
            ->where('is_default', 1)
            ->where('active', 1)
            ->first();

        if ($customDefault) {
            return $customDefault;
        }

        $defaults = [
            'kiosk' => 'TICKET',
            'standard' => 'FACTURA_B',
        ];

        if (isset($defaults[$channel])) {
            $match = (new SalesDocumentTypeModel())
                ->where('company_id', $companyId)
                ->where('code', $defaults[$channel])
                ->where('active', 1)
                ->first();
            if ($match) {
                return $match;
            }
        }

        return $this->documentTypeOptions($companyId, $channel)[0] ?? null;
    }


    private function defaultPointOfSale(string $companyId, string $channel = 'standard'): ?array
    {
        return $this->pointOfSaleOptions($companyId, $channel)[0] ?? null;
    }

    private function previewDocumentReference(string $companyId, string $channel = 'standard'): string
    {
        $documentType = $this->defaultDocumentType($companyId, $channel);
        if (!$documentType) {
            return '';
        }

        return $this->previewSequenceNumber($companyId, $documentType['sequence_key'], $documentType['default_prefix'] ?: 'DOC');
    }

    private function canConvertDocument(array $sourceSale, array $targetDocument): bool
    {
        if (in_array($sourceSale['status'] ?? '', ['cancelled', 'returned_total'], true)) {
            return false;
        }

        $sourceDocument = !empty($sourceSale['document_type_id']) ? (new SalesDocumentTypeModel())->find($sourceSale['document_type_id']) : null;
        $sourceCategory = (string) ($sourceDocument['category'] ?? '');
        $targetCategory = (string) ($targetDocument['category'] ?? '');

        return in_array($targetCategory, match ($sourceCategory) {
            'quote' => ['order', 'invoice'],
            'order' => ['delivery_note', 'invoice'],
            'delivery_note' => ['invoice'],
            'invoice' => ['credit_note', 'debit_note'],
            'ticket' => ['credit_note', 'debit_note'],
            default => [],
        }, true);
    }

    private function createDraftFromSource(string $companyId, array $sourceSale, array $targetDocument): string
    {
        $pointOfSale = $this->defaultPointOfSale($companyId, $targetDocument['channel'] ?? 'standard');
        $saleNumber = $this->nextSequenceNumber($companyId, $targetDocument['sequence_key'], $targetDocument['default_prefix'] ?: 'DOC', $sourceSale['branch_id'] ?? null);
        $sourceItems = $this->saleItems($sourceSale['id']);
        $sourceDocument = !empty($sourceSale['document_type_id']) ? (new SalesDocumentTypeModel())->find($sourceSale['document_type_id']) : null;

        $saleId = (new SaleModel())->insert([
            'company_id' => $companyId,
            'branch_id' => $sourceSale['branch_id'] ?? ($this->currentUser()['branch_id'] ?? null),
            'customer_id' => $sourceSale['customer_id'] ?: null,
            'warehouse_id' => $sourceSale['warehouse_id'] ?: null,
            'document_type_id' => $targetDocument['id'],
            'point_of_sale_id' => $pointOfSale['id'] ?? null,
            'sales_agent_id' => $sourceSale['sales_agent_id'] ?? null,
            'sales_zone_id' => $sourceSale['sales_zone_id'] ?? null,
            'sales_condition_id' => $sourceSale['sales_condition_id'] ?? null,
            'source_sale_id' => $sourceSale['id'],
            'sale_number' => $saleNumber,
            'document_code' => $targetDocument['code'],
            'issue_date' => date('Y-m-d H:i:s'),
            'due_date' => date('Y-m-d H:i:s', strtotime('+24 hours')),
            'status' => 'draft',
            'reservation_status' => 'none',
            'payment_status' => 'pending',
            'currency_code' => $sourceSale['currency_code'] ?? 'ARS',
            'fiscal_profile' => $sourceSale['fiscal_profile'] ?? null,
            'customer_name_snapshot' => $sourceSale['customer_name_snapshot'] ?? null,
            'customer_document_snapshot' => $sourceSale['customer_document_snapshot'] ?? null,
            'customer_tax_profile' => $sourceSale['customer_tax_profile'] ?? null,
            'price_list_name' => $sourceSale['price_list_name'] ?? null,
            'price_list_id' => $sourceSale['price_list_id'] ?? null,
            'promotion_snapshot' => $sourceSale['promotion_snapshot'] ?? null,
            'pos_mode' => ($targetDocument['channel'] ?? 'standard') === 'kiosk' ? 1 : 0,
            'subtotal' => (float) ($sourceSale['subtotal'] ?? 0),
            'item_discount_total' => (float) ($sourceSale['item_discount_total'] ?? 0),
            'global_discount_total' => (float) ($sourceSale['global_discount_total'] ?? 0),
            'tax_total' => (float) ($sourceSale['tax_total'] ?? 0),
            'margin_total' => (float) ($sourceSale['margin_total'] ?? 0),
            'total' => (float) ($sourceSale['total'] ?? 0),
            'paid_total' => 0,
            'notes' => trim((string) ($sourceSale['notes'] ?? '')) . "\nOrigen: " . trim(($sourceDocument['name'] ?? 'Documento') . ' ' . ($sourceSale['sale_number'] ?? '')),
            'created_by' => $this->currentUser()['id'],
        ], true);

        $items = array_map(static function (array $item): array {
            unset($item['id'], $item['created_at'], $item['updated_at']);
            $item['returned_quantity'] = 0;
            return $item;
        }, $sourceItems);

        $this->persistSaleChildren($saleId, $items, []);

        return $saleId;
    }

    private function salesFilters(): array
    {
        return [
            'status' => trim((string) $this->request->getGet('status')),
            'customer_id' => trim((string) $this->request->getGet('customer_id')),
            'date_from' => trim((string) $this->request->getGet('date_from')),
            'date_to' => trim((string) $this->request->getGet('date_to')),
        ];
    }

    private function reportFilters(): array
    {
        return [
            'date_from' => trim((string) $this->request->getGet('date_from')) ?: date('Y-m-01'),
            'date_to' => trim((string) $this->request->getGet('date_to')) ?: date('Y-m-d'),
            'customer_id' => trim((string) $this->request->getGet('customer_id')),
            'warehouse_id' => trim((string) $this->request->getGet('warehouse_id')),
        ];
    }

    private function salesSummary(string $companyId, array $filters): array
    {
        $rows = $this->salesRows($companyId, $filters);
        $receivables = $this->receivableSummary($companyId);

        return [
            'drafts' => count(array_filter($rows, static fn(array $row): bool => $row['status'] === 'draft')),
            'confirmed' => count(array_filter($rows, static fn(array $row): bool => $row['status'] === 'confirmed')),
            'cancelled' => count(array_filter($rows, static fn(array $row): bool => $row['status'] === 'cancelled')),
            'returned' => count(array_filter($rows, static fn(array $row): bool => in_array($row['status'], ['returned_partial', 'returned_total'], true))),
            'standard' => count(array_filter($rows, static fn(array $row): bool => (int) ($row['pos_mode'] ?? 0) === 0)),
            'kiosk' => count(array_filter($rows, static fn(array $row): bool => (int) ($row['pos_mode'] ?? 0) === 1)),
            'total_amount' => array_sum(array_map(static fn(array $row): float => (float) ($row['total'] ?? 0), $rows)),
            'receivable_balance' => $receivables['balance'],
            'receivable_pending' => $receivables['pending'],
        ];
    }

    private function salesRows(string $companyId, array $filters): array
    {
        $builder = db_connect()->table('sales s')
            ->select('s.*, c.name AS customer_name, dt.name AS document_type_name, dt.code AS document_type_code, dt.category AS document_category, pos.name AS point_of_sale_name, w.name AS warehouse_name, u.name AS created_by_name, src.sale_number AS source_sale_number, src.document_code AS source_document_code, srcdt.name AS source_document_name')
            ->join('customers c', 'c.id = s.customer_id', 'left')
            ->join('sales_document_types dt', 'dt.id = s.document_type_id', 'left')
            ->join('sales_points_of_sale pos', 'pos.id = s.point_of_sale_id', 'left')
            ->join('inventory_warehouses w', 'w.id = s.warehouse_id', 'left')
            ->join('users u', 'u.id = s.created_by', 'left')
            ->join('sales src', 'src.id = s.source_sale_id', 'left')
            ->join('sales_document_types srcdt', 'srcdt.id = src.document_type_id', 'left')
            ->where('s.company_id', $companyId)
            ->groupStart()
                ->where('dt.category IS NULL')
                ->orWhereNotIn('dt.category', ['delivery_note', 'quote', 'order'])
            ->groupEnd()
            ->groupStart()
                ->where('dt.code IS NULL')
                ->orWhereNotIn('dt.code', ['REMITO', 'RTO', 'RM', 'PRESUPUESTO', 'PRE', 'PEDIDO', 'PED'])
            ->groupEnd()
            ->notLike('s.sale_number', 'RTO-', 'after')
            ->notLike('s.sale_number', 'RM-', 'after')
            ->notLike('s.sale_number', 'PRE-', 'after')
            ->notLike('s.sale_number', 'PED-', 'after')
            ->orderBy('s.issue_date', 'DESC');

        if (!empty($filters['status'])) {
            $builder->where('s.status', $filters['status']);
        }
        if (!empty($filters['customer_id'])) {
            $builder->where('s.customer_id', $filters['customer_id']);
        }
        if (!empty($filters['date_from'])) {
            $builder->where('s.issue_date >=', $filters['date_from'] . ' 00:00:00');
        }
        if (!empty($filters['date_to'])) {
            $builder->where('s.issue_date <=', $filters['date_to'] . ' 23:59:59');
        }

        return $builder
            ->join('sales_agents sa', 'sa.id = s.sales_agent_id', 'left')
            ->join('sales_zones sz', 'sz.id = s.sales_zone_id', 'left')
            ->join('sales_conditions sc', 'sc.id = s.sales_condition_id', 'left')
            ->select('sa.name AS sales_agent_name, sz.name AS sales_zone_name, sc.name AS sales_condition_name')
            ->get()
            ->getResultArray();
    }

    private function quoteRows(string $companyId, array $filters = []): array
    {
        // Actualizar automáticamente presupuestos de ciclo vencidos en base de datos
        db_connect()->table('sales_quotes')
            ->where('company_id', $companyId)
            ->where('valid_until IS NOT NULL')
            ->where('valid_until <', date('Y-m-d'))
            ->whereIn('status', ['draft', 'sent', 'approved'])
            ->set(['status' => 'expired'])
            ->update();

        // 1. Presupuestos de ciclo comercial (sales_quotes)
        $builderSq = db_connect()->table('sales_quotes sq')
            ->select('sq.id, sq.company_id, sq.quote_number, sq.quote_date, sq.valid_until, sq.status, sq.currency_code, sq.subtotal, sq.tax_total, sq.discount_total, sq.total, sq.customer_name_snapshot, sq.notes, sq.created_at, sq.approved_at, c.name AS customer_name, u.name AS created_by_name, sa.name AS sales_agent_name, "cycle" AS source_type, NULL AS sale_id')
            ->join('customers c', 'c.id = sq.customer_id', 'left')
            ->join('users u', 'u.id = sq.created_by', 'left')
            ->join('sales_agents sa', 'sa.id = sq.sales_agent_id', 'left')
            ->where('sq.company_id', $companyId);

        if (!empty($filters['status'])) {
            $builderSq->where('sq.status', $filters['status']);
        }
        if (!empty($filters['customer_id'])) {
            $builderSq->where('sq.customer_id', $filters['customer_id']);
        }
        if (!empty($filters['date_from'])) {
            $builderSq->where('sq.quote_date >=', $filters['date_from']);
        }
        if (!empty($filters['date_to'])) {
            $builderSq->where('sq.quote_date <=', $filters['date_to']);
        }
        $cycleQuotes = $builderSq->get()->getResultArray();

        // 2. Presupuestos directos en sales
        $builderSales = db_connect()->table('sales s')
            ->select('s.id, s.company_id, s.sale_number AS quote_number, DATE(s.issue_date) AS quote_date, DATE(s.due_date) AS valid_until, s.status, "ARS" AS currency_code, s.subtotal, s.tax_total, (s.item_discount_total + s.global_discount_total) AS discount_total, s.total, s.customer_name_snapshot, s.notes, s.created_at, NULL AS approved_at, c.name AS customer_name, u.name AS created_by_name, sa.name AS sales_agent_name, "sale" AS source_type, s.id AS sale_id')
            ->join('sales_document_types dt', 'dt.id = s.document_type_id', 'left')
            ->join('customers c', 'c.id = s.customer_id', 'left')
            ->join('users u', 'u.id = s.created_by', 'left')
            ->join('sales_agents sa', 'sa.id = s.sales_agent_id', 'left')
            ->where('s.company_id', $companyId)
            ->groupStart()
                ->where('dt.category', 'quote')
                ->orWhereIn('dt.code', ['PRESUPUESTO', 'PRE'])
                ->orLike('s.sale_number', 'PRE-', 'after')
            ->groupEnd();

        if (!empty($filters['status'])) {
            $builderSales->where('s.status', $filters['status']);
        }
        if (!empty($filters['customer_id'])) {
            $builderSales->where('s.customer_id', $filters['customer_id']);
        }
        if (!empty($filters['date_from'])) {
            $builderSales->where('s.issue_date >=', $filters['date_from'] . ' 00:00:00');
        }
        if (!empty($filters['date_to'])) {
            $builderSales->where('s.issue_date <=', $filters['date_to'] . ' 23:59:59');
        }
        $directQuotes = $builderSales->get()->getResultArray();

        $merged = array_merge($cycleQuotes, $directQuotes);

        $today = date('Y-m-d');
        foreach ($merged as &$row) {
            // Si la fecha de vencimiento ya pasó y no está en estado final (convertido, rechazado o cancelado), marcar vencido
            if (!empty($row['valid_until']) && $row['valid_until'] < $today) {
                if (!in_array($row['status'], ['converted', 'rejected', 'cancelled'], true)) {
                    $row['status'] = 'expired';
                }
            } elseif ($row['source_type'] === 'sale') {
                if ($row['status'] === 'confirmed') {
                    $row['status'] = 'approved';
                } elseif ($row['status'] === 'cancelled') {
                    $row['status'] = 'rejected';
                }
            }
        }
        unset($row);

        usort($merged, static fn($a, $b) => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
        return $merged;
    }

    private function orderRows(string $companyId, array $filters = []): array
    {
        // 1. Pedidos de ciclo comercial (sales_orders)
        $builderSo = db_connect()->table('sales_orders so')
            ->select('so.id, so.company_id, so.order_number, so.order_date, so.expected_delivery_date, so.status, so.currency_code, so.subtotal, so.tax_total, so.discount_total, so.total, so.customer_name_snapshot, so.notes, so.created_at, so.approved_at, c.name AS customer_name, u.name AS created_by_name, sa.name AS sales_agent_name, sq.quote_number, "cycle" AS source_type, NULL AS sale_id')
            ->join('customers c', 'c.id = so.customer_id', 'left')
            ->join('users u', 'u.id = so.created_by', 'left')
            ->join('sales_agents sa', 'sa.id = so.sales_agent_id', 'left')
            ->join('sales_quotes sq', 'sq.id = so.sales_quote_id', 'left')
            ->where('so.company_id', $companyId);

        if (!empty($filters['status'])) {
            $builderSo->where('so.status', $filters['status']);
        }
        if (!empty($filters['customer_id'])) {
            $builderSo->where('so.customer_id', $filters['customer_id']);
        }
        if (!empty($filters['date_from'])) {
            $builderSo->where('so.order_date >=', $filters['date_from']);
        }
        if (!empty($filters['date_to'])) {
            $builderSo->where('so.order_date <=', $filters['date_to']);
        }
        $cycleOrders = $builderSo->get()->getResultArray();

        // 2. Pedidos directos en sales
        $builderSales = db_connect()->table('sales s')
            ->select('s.id, s.company_id, s.sale_number AS order_number, DATE(s.issue_date) AS order_date, NULL AS expected_delivery_date, s.status, "ARS" AS currency_code, s.subtotal, s.tax_total, (s.item_discount_total + s.global_discount_total) AS discount_total, s.total, s.customer_name_snapshot, s.notes, s.created_at, NULL AS approved_at, c.name AS customer_name, u.name AS created_by_name, sa.name AS sales_agent_name, NULL AS quote_number, "sale" AS source_type, s.id AS sale_id')
            ->join('sales_document_types dt', 'dt.id = s.document_type_id', 'left')
            ->join('customers c', 'c.id = s.customer_id', 'left')
            ->join('users u', 'u.id = s.created_by', 'left')
            ->join('sales_agents sa', 'sa.id = s.sales_agent_id', 'left')
            ->where('s.company_id', $companyId)
            ->groupStart()
                ->where('dt.category', 'order')
                ->orWhereIn('dt.code', ['PEDIDO', 'PED'])
                ->orLike('s.sale_number', 'PED-', 'after')
            ->groupEnd();

        if (!empty($filters['status'])) {
            $builderSales->where('s.status', $filters['status']);
        }
        if (!empty($filters['customer_id'])) {
            $builderSales->where('s.customer_id', $filters['customer_id']);
        }
        if (!empty($filters['date_from'])) {
            $builderSales->where('s.issue_date >=', $filters['date_from'] . ' 00:00:00');
        }
        if (!empty($filters['date_to'])) {
            $builderSales->where('s.issue_date <=', $filters['date_to'] . ' 23:59:59');
        }
        $directOrders = $builderSales->get()->getResultArray();

        $merged = array_merge($cycleOrders, $directOrders);
        usort($merged, static fn($a, $b) => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
        return $merged;
    }

    private function deliveryNoteRows(string $companyId, array $filters = []): array
    {
        // 1. Remitos del ciclo de entrega (sales_delivery_notes)
        $builderDn = db_connect()->table('sales_delivery_notes dn')
            ->select('dn.id, dn.company_id, dn.delivery_number, dn.delivery_date, dn.status, dn.warehouse_id, dn.shipping_address, dn.carrier, dn.tracking_number, dn.customer_name_snapshot, dn.dispatched_at, dn.delivered_at, dn.created_at, c.name AS customer_name, w.name AS warehouse_name, u.name AS created_by_name, o.order_number, "cycle" AS source_type, NULL AS sale_id')
            ->join('customers c', 'c.id = dn.customer_id', 'left')
            ->join('inventory_warehouses w', 'w.id = dn.warehouse_id', 'left')
            ->join('users u', 'u.id = dn.created_by', 'left')
            ->join('sales_orders o', 'o.id = dn.sales_order_id', 'left')
            ->where('dn.company_id', $companyId);

        if (!empty($filters['status'])) {
            $builderDn->where('dn.status', $filters['status']);
        }
        if (!empty($filters['customer_id'])) {
            $builderDn->where('dn.customer_id', $filters['customer_id']);
        }
        if (!empty($filters['date_from'])) {
            $builderDn->where('dn.delivery_date >=', $filters['date_from']);
        }
        if (!empty($filters['date_to'])) {
            $builderDn->where('dn.delivery_date <=', $filters['date_to']);
        }
        $cycleNotes = $builderDn->get()->getResultArray();

        // 2. Remitos registrados en la tabla sales
        $builderSales = db_connect()->table('sales s')
            ->select('s.id, s.company_id, s.sale_number AS delivery_number, DATE(s.issue_date) AS delivery_date, s.status, s.warehouse_id, NULL AS shipping_address, NULL AS carrier, NULL AS tracking_number, s.customer_name_snapshot, s.delivered_at AS dispatched_at, s.delivered_at, s.created_at, c.name AS customer_name, w.name AS warehouse_name, u.name AS created_by_name, NULL AS order_number, "sale" AS source_type, s.id AS sale_id')
            ->join('sales_document_types dt', 'dt.id = s.document_type_id', 'left')
            ->join('customers c', 'c.id = s.customer_id', 'left')
            ->join('inventory_warehouses w', 'w.id = s.warehouse_id', 'left')
            ->join('users u', 'u.id = s.created_by', 'left')
            ->where('s.company_id', $companyId)
            ->groupStart()
                ->where('dt.category', 'delivery_note')
                ->orWhereIn('dt.code', ['REMITO', 'RTO', 'RM'])
                ->orLike('s.sale_number', 'RTO-', 'after')
                ->orLike('s.sale_number', 'RM-', 'after')
            ->groupEnd();

        if (!empty($filters['status'])) {
            $builderSales->where('s.status', $filters['status']);
        }
        if (!empty($filters['customer_id'])) {
            $builderSales->where('s.customer_id', $filters['customer_id']);
        }
        if (!empty($filters['date_from'])) {
            $builderSales->where('s.issue_date >=', $filters['date_from'] . ' 00:00:00');
        }
        if (!empty($filters['date_to'])) {
            $builderSales->where('s.issue_date <=', $filters['date_to'] . ' 23:59:59');
        }
        $directSalesNotes = $builderSales->get()->getResultArray();

        $merged = array_merge($cycleNotes, $directSalesNotes);
        usort($merged, static fn($a, $b) => strcmp((string)($b['created_at'] ?? ''), (string)($a['created_at'] ?? '')));
        foreach ($merged as &$note) {
            try { $note = array_merge($note, (new \App\Libraries\DeliveryNoteService())->summary($companyId, $note['source_type'], $note['id'])); }
            catch (\Throwable $e) { $note['billing_status'] = 'Requiere revisión'; $note['invoice_reason'] = $e->getMessage(); $note['cancel_reason'] = $e->getMessage(); }
        }
        unset($note);
        return $merged;
    }

    /**
     * Returns only sales that have been authorized by ARCA
     * (have a CAE assigned and arca_status = 'Autorizado').
     */
    private function salesRowsArca(string $companyId, array $filters): array
    {
        $builder = db_connect()->table('sales s')
            ->select('s.*, c.name AS customer_name, dt.name AS document_type_name, dt.code AS document_type_code, dt.category AS document_category, pos.name AS point_of_sale_name, w.name AS warehouse_name, u.name AS created_by_name, src.sale_number AS source_sale_number, src.document_code AS source_document_code, srcdt.name AS source_document_name')
            ->join('customers c', 'c.id = s.customer_id', 'left')
            ->join('sales_document_types dt', 'dt.id = s.document_type_id', 'left')
            ->join('sales_points_of_sale pos', 'pos.id = s.point_of_sale_id', 'left')
            ->join('inventory_warehouses w', 'w.id = s.warehouse_id', 'left')
            ->join('users u', 'u.id = s.created_by', 'left')
            ->join('sales src', 'src.id = s.source_sale_id', 'left')
            ->join('sales_document_types srcdt', 'srcdt.id = src.document_type_id', 'left')
            ->where('s.company_id', $companyId)
            ->where('s.cae IS NOT NULL')
            ->where('s.cae !=', '')
            ->where('s.arca_status', 'authorized')
            ->orderBy('s.issue_date', 'DESC');

        if (!empty($filters['status'])) {
            $builder->where('s.status', $filters['status']);
        }
        if (!empty($filters['customer_id'])) {
            $builder->where('s.customer_id', $filters['customer_id']);
        }
        if (!empty($filters['date_from'])) {
            $builder->where('s.issue_date >=', $filters['date_from'] . ' 00:00:00');
        }
        if (!empty($filters['date_to'])) {
            $builder->where('s.issue_date <=', $filters['date_to'] . ' 23:59:59');
        }

        return $builder
            ->join('sales_agents sa', 'sa.id = s.sales_agent_id', 'left')
            ->join('sales_zones sz', 'sz.id = s.sales_zone_id', 'left')
            ->join('sales_conditions sc', 'sc.id = s.sales_condition_id', 'left')
            ->select('sa.name AS sales_agent_name, sz.name AS sales_zone_name, sc.name AS sales_condition_name')
            ->get()
            ->getResultArray();
    }

    private function salesReportData(string $companyId, array $filters): array
    {
        $base = db_connect()->table('sales s')
            ->where('s.company_id', $companyId)
            ->whereIn('s.status', ['confirmed', 'returned_partial', 'returned_total']);

        if (!empty($filters['date_from'])) {
            $base->where('s.issue_date >=', $filters['date_from'] . ' 00:00:00');
        }
        if (!empty($filters['date_to'])) {
            $base->where('s.issue_date <=', $filters['date_to'] . ' 23:59:59');
        }
        if (!empty($filters['customer_id'])) {
            $base->where('s.customer_id', $filters['customer_id']);
        }
        if (!empty($filters['warehouse_id'])) {
            $base->where('s.warehouse_id', $filters['warehouse_id']);
        }

        $sales = $base->get()->getResultArray();
        $summary = [
            'sales_count' => count($sales),
            'gross_total' => array_sum(array_map(static fn(array $row): float => (float) ($row['total'] ?? 0), $sales)),
            'paid_total' => array_sum(array_map(static fn(array $row): float => (float) ($row['paid_total'] ?? 0), $sales)),
            'margin_total' => array_sum(array_map(static fn(array $row): float => (float) ($row['margin_total'] ?? 0), $sales)),
            'average_ticket' => count($sales) > 0 ? array_sum(array_map(static fn(array $row): float => (float) ($row['total'] ?? 0), $sales)) / count($sales) : 0,
            'receivable_balance' => $this->receivableSummary($companyId)['balance'],
            'commission_total' => 0.0,
        ];

        $topProducts = db_connect()->table('sale_items si')
            ->select('si.product_id, si.product_name, SUM(si.quantity) AS qty, SUM(si.line_total) AS total')
            ->join('sales s', 's.id = si.sale_id')
            ->where('s.company_id', $companyId)
            ->whereIn('s.status', ['confirmed', 'returned_partial', 'returned_total'])
            ->groupBy('si.product_id, si.product_name')
            ->orderBy('qty', 'DESC')
            ->limit(10);

        if (!empty($filters['date_from'])) {
            $topProducts->where('s.issue_date >=', $filters['date_from'] . ' 00:00:00');
        }
        if (!empty($filters['date_to'])) {
            $topProducts->where('s.issue_date <=', $filters['date_to'] . ' 23:59:59');
        }

        $topCustomers = db_connect()->table('sales s')
            ->select('COALESCE(c.name, "Consumidor Final") AS customer_name, COUNT(s.id) AS orders_count, SUM(s.total) AS total')
            ->join('customers c', 'c.id = s.customer_id', 'left')
            ->where('s.company_id', $companyId)
            ->whereIn('s.status', ['confirmed', 'returned_partial', 'returned_total'])
            ->groupBy('c.name')
            ->orderBy('total', 'DESC')
            ->limit(10);

        if (!empty($filters['date_from'])) {
            $topCustomers->where('s.issue_date >=', $filters['date_from'] . ' 00:00:00');
        }
        if (!empty($filters['date_to'])) {
            $topCustomers->where('s.issue_date <=', $filters['date_to'] . ' 23:59:59');
        }

        $movements = db_connect()->table('inventory_movements im')
            ->select('im.source_document, im.reason, im.occurred_at, p.name AS product_name, im.quantity')
            ->join('inventory_products p', 'p.id = im.product_id')
            ->where('im.company_id', $companyId)
            ->whereIn('im.reason', ['VENTA', 'DEVOLUCION VENTA', 'ANULACION VENTA'])
            ->orderBy('im.occurred_at', 'DESC')
            ->limit(20)
            ->get()
            ->getResultArray();

        $topAgents = db_connect()->table('sales s')
            ->select('COALESCE(sa.name, "Sin vendedor") AS sales_agent_name, COUNT(s.id) AS orders_count, SUM(s.total) AS total, SUM(s.margin_total) AS margin_total', false)
            ->join('sales_agents sa', 'sa.id = s.sales_agent_id', 'left')
            ->where('s.company_id', $companyId)
            ->whereIn('s.status', ['confirmed', 'returned_partial', 'returned_total'])
            ->groupBy('sa.name')
            ->orderBy('total', 'DESC')
            ->limit(10)
            ->get()
            ->getResultArray();

        $topZones = db_connect()->table('sales s')
            ->select('COALESCE(sz.name, "Sin zona") AS sales_zone_name, COUNT(s.id) AS orders_count, SUM(s.total) AS total', false)
            ->join('sales_zones sz', 'sz.id = s.sales_zone_id', 'left')
            ->where('s.company_id', $companyId)
            ->whereIn('s.status', ['confirmed', 'returned_partial', 'returned_total'])
            ->groupBy('sz.name')
            ->orderBy('total', 'DESC')
            ->limit(10)
            ->get()
            ->getResultArray();

        $channelMix = db_connect()->table('sales s')
            ->select('CASE WHEN s.pos_mode = 1 THEN "Kiosco" ELSE "Estandar" END AS channel_name, COUNT(s.id) AS orders_count, SUM(s.total) AS total', false)
            ->where('s.company_id', $companyId)
            ->whereIn('s.status', ['confirmed', 'returned_partial', 'returned_total'])
            ->groupBy('s.pos_mode')
            ->orderBy('total', 'DESC')
            ->get()
            ->getResultArray();

        $dailySeries = db_connect()->table('sales s')
            ->select('DATE(s.issue_date) AS report_date, COUNT(s.id) AS orders_count, SUM(s.total) AS total, SUM(s.margin_total) AS margin_total', false)
            ->where('s.company_id', $companyId)
            ->whereIn('s.status', ['confirmed', 'returned_partial', 'returned_total'])
            ->groupBy('DATE(s.issue_date)', false)
            ->orderBy('DATE(s.issue_date)', 'ASC', false)
            ->get()
            ->getResultArray();

        $auditRows = db_connect()->table('audit_logs al')
            ->select('al.*, u.name AS user_name')
            ->join('users u', 'u.id = al.user_id', 'left')
            ->where('al.company_id', $companyId)
            ->where('al.module', 'sales')
            ->orderBy('al.created_at', 'DESC')
            ->limit(20)
            ->get()
            ->getResultArray();

        $commissions = db_connect()->table('sales_commissions sc')
            ->select('sc.*, sa.name AS sales_agent_name, s.sale_number')
            ->join('sales_agents sa', 'sa.id = sc.sales_agent_id', 'left')
            ->join('sales s', 's.id = sc.sale_id', 'left')
            ->where('sc.company_id', $companyId)
            ->orderBy('sc.created_at', 'DESC')
            ->limit(20)
            ->get()
            ->getResultArray();

        $topCommissions = db_connect()->table('sales_commissions sc')
            ->select('COALESCE(sa.name, "Sin vendedor") AS sales_agent_name, COUNT(sc.id) AS items_count, SUM(sc.commission_amount) AS commission_total', false)
            ->join('sales_agents sa', 'sa.id = sc.sales_agent_id', 'left')
            ->where('sc.company_id', $companyId)
            ->where('sc.status !=', 'void')
            ->groupBy('sa.name')
            ->orderBy('commission_total', 'DESC')
            ->limit(10)
            ->get()
            ->getResultArray();

        $summary['commission_total'] = array_sum(array_map(static fn(array $row): float => (float) ($row['commission_amount'] ?? 0), array_filter($commissions, static fn(array $row): bool => ($row['status'] ?? '') !== 'void')));

        return [
            'summary' => $summary,
            'sales' => $sales,
            'top_products' => $topProducts->get()->getResultArray(),
            'top_customers' => $topCustomers->get()->getResultArray(),
            'top_agents' => $topAgents,
            'top_zones' => $topZones,
            'channel_mix' => $channelMix,
            'daily_series' => $dailySeries,
            'audit_logs' => $auditRows,
            'inventory_movements' => $movements,
            'commissions' => $commissions,
            'top_commissions' => $topCommissions,
        ];
    }

    private function receivableSummary(string $companyId): array
    {
        $db = db_connect();
        $row = $db->table('sales_receivables')
            ->select('COUNT(id) AS pending, COALESCE(SUM(balance_amount), 0) AS balance', false)
            ->where('company_id', $companyId)
            ->whereIn('status', ['pending', 'partial'])
            ->get()
            ->getRowArray();

        $overdueRow = $db->table('sales_receivables')
            ->select('COUNT(id) AS overdue', false)
            ->where('company_id', $companyId)
            ->whereIn('status', ['pending', 'partial'])
            ->where('due_date <', date('Y-m-d'))
            ->where('due_date IS NOT NULL')
            ->get()
            ->getRowArray();

        $receiptsRow = $db->table('sales_receipts')
            ->select('COUNT(id) AS total', false)
            ->where('company_id', $companyId)
            ->get()
            ->getRowArray();

        return [
            'pending' => (int) ($row['pending'] ?? 0),
            'balance' => (float) ($row['balance'] ?? 0),
            'overdue' => (int) ($overdueRow['overdue'] ?? 0),
            'receipts_count' => (int) ($receiptsRow['total'] ?? 0),
        ];
    }

    private function receivableRows(string $companyId): array
    {
        return db_connect()->table('sales_receivables sr')
            ->select('sr.*, c.name AS customer_name, s.payment_status, s.status AS sale_status')
            ->join('customers c', 'c.id = sr.customer_id', 'left')
            ->join('sales s', 's.id = sr.sale_id', 'left')
            ->where('sr.company_id', $companyId)
            ->whereIn('sr.status', ['pending', 'partial'])
            ->orderBy('sr.due_date', 'ASC')
            ->get()
            ->getResultArray();
    }

    private function receiptRows(string $companyId): array
    {
        $rows = db_connect()->table('sales_receipts sr')
            ->select('sr.*, c.name AS customer_name')
            ->join('customers c', 'c.id = sr.customer_id')
            ->where('sr.company_id', $companyId)
            ->orderBy('sr.issue_date', 'DESC')
            ->get()
            ->getResultArray();
        $applied = db_connect()->table('sales_receipt_items i')->select('i.sales_receipt_id, SUM(i.settled_amount) AS amount', false)->join('sales_receipts r', 'r.id=i.sales_receipt_id')->where('r.company_id', $companyId)->groupBy('i.sales_receipt_id')->get()->getResultArray();
        $totals = array_column($applied, 'amount', 'sales_receipt_id');
        foreach ($rows as &$row) $row['available_amount'] = in_array($row['receipt_kind'] ?? '', ['advance', 'return_credit'], true) && $row['status'] !== 'voided' ? max(0, round((float) $row['received_amount'] - (float) ($row['refunded_amount'] ?? 0) - (float) ($totals[$row['id']] ?? 0), 2)) : 0;
        unset($row);
        return $rows;
    }


    private function customerOptions(string $companyId): array
    {
        return (new CustomerModel())->where('company_id', $companyId)->where('active', 1)->orderBy('name', 'ASC')->findAll();
    }

    private function salesAgentOptions(string $companyId): array
    {
        return (new SalesAgentModel())->where('company_id', $companyId)->where('active', 1)->orderBy('name', 'ASC')->findAll();
    }

    private function salesZoneOptions(string $companyId): array
    {
        return (new SalesZoneModel())->where('company_id', $companyId)->where('active', 1)->orderBy('name', 'ASC')->findAll();
    }

    private function salesConditionOptions(string $companyId): array
    {
        return (new SalesConditionModel())->where('company_id', $companyId)->where('active', 1)->orderBy('name', 'ASC')->findAll();
    }

    private function priceListOptions(string $companyId): array
    {
        return (new SalesPriceListModel())->where('company_id', $companyId)->where('active', 1)->orderBy('is_default', 'DESC')->orderBy('name', 'ASC')->findAll();
    }

    private function activePromotions(string $companyId): array
    {
        $now = date('Y-m-d H:i:s');
        return (new SalesPromotionModel())
            ->where('company_id', $companyId)
            ->where('active', 1)
            ->groupStart()->where('start_date IS NULL')->orWhere('start_date <=', $now)->groupEnd()
            ->groupStart()->where('end_date IS NULL')->orWhere('end_date >=', $now)->groupEnd()
            ->orderBy('name', 'ASC')
            ->findAll();
    }

    private function promotionMap(string $companyId): array
    {
        $promotions = $this->activePromotions($companyId);
        $itemRows = db_connect()->table('sales_promotion_items spi')
            ->select('spi.product_id, spi.promotion_id')
            ->join('sales_promotions sp', 'sp.id = spi.promotion_id')
            ->where('sp.company_id', $companyId)
            ->where('sp.active', 1)
            ->get()
            ->getResultArray();

        $productMap = [];
        foreach ($itemRows as $row) {
            $productMap[$row['product_id']][] = $row['promotion_id'];
        }

        return ['promotions' => $promotions, 'product_map' => $productMap];
    }

    private function logAudit(string $companyId, string $module, string $entityType, ?string $entityId, string $action, mixed $before = null, mixed $after = null): void
    {
        (new AuditLogModel())->insert([
            'company_id' => $companyId,
            'module' => $module,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'action' => $action,
            'before_payload' => $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'after_payload' => $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'user_id' => $this->currentUser()['id'] ?? null,
        ]);
    }

    private function logDocumentEvent(string $companyId, string $module, string $documentType, string $documentId, string $eventType, array $payload = []): void
    {
        (new DocumentEventModel())->insert([
            'company_id' => $companyId,
            'module' => $module,
            'document_type' => $documentType,
            'document_id' => $documentId,
            'event_type' => $eventType,
            'payload' => $payload === [] ? null : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'user_id' => $this->currentUser()['id'] ?? null,
        ]);
    }

    private function logIntegration(string $companyId, string $provider, string $service, ?string $referenceType, ?string $referenceId, string $status, mixed $request = null, mixed $response = null, ?string $message = null): void
    {
        (new IntegrationLogModel())->insert([
            'company_id' => $companyId,
            'provider' => $provider,
            'service' => $service,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'status' => $status,
            'request_payload' => $request === null ? null : json_encode($request, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'response_payload' => $response === null ? null : json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'message' => $message,
            'user_id' => $this->currentUser()['id'] ?? null,
        ]);
    }

    private function resolveProductPrice(string $companyId, string $productId, ?string $priceListId, array $promotionMap): array
    {
        $product = (new InventoryProductModel())->find($productId);
        $price = (float) ($product['sale_price'] ?? 0);

        if ($priceListId) {
            $listPrice = (new SalesPriceListItemModel())
                ->where('price_list_id', $priceListId)
                ->where('product_id', $productId)
                ->first();
            if ($listPrice) {
                $price = (float) $listPrice['price'];
            }
        }

        $discountRate = 0.0;
        $promotionalPrice = null;
        $promotions = $promotionMap['promotions'] ?? [];
        $productPromotions = $promotionMap['product_map'][$productId] ?? [];
        foreach ($promotions as $promotion) {
            if (($promotion['scope'] ?? 'selected') === 'all' || in_array($promotion['id'], $productPromotions, true)) {
                if (($promotion['promotion_type'] ?? '') === 'price') $promotionalPrice = (float)$promotion['value'];
                if (($promotion['promotion_type'] ?? 'percent') === 'percent') {
                    $discountRate = max($discountRate, (float) ($promotion['value'] ?? 0));
                } elseif (($promotion['promotion_type'] ?? '') === 'fixed') {
                    $price = max(0, $price - (float) ($promotion['value'] ?? 0));
                }
            }
        }

        return ['unit_price' => $promotionalPrice ?? $price, 'promotion_discount_rate' => $promotionalPrice !== null ? 0 : $discountRate, 'has_promotional_price'=>$promotionalPrice !== null];
    }

    private function promotionSnapshot(string $companyId, array $items): array
    {
        $map = $this->promotionMap($companyId);
        $snapshots = [];
        foreach ($items as $item) {
            $productId = $item['product_id'];
            foreach (($map['promotions'] ?? []) as $promotion) {
                if (($promotion['scope'] ?? 'selected') === 'all' || in_array($promotion['id'], $map['product_map'][$productId] ?? [], true)) {
                    $snapshots[] = [
                        'product_id' => $productId,
                        'promotion_id' => $promotion['id'],
                        'promotion_name' => $promotion['name'],
                        'promotion_type' => $promotion['promotion_type'],
                        'value' => (float) ($promotion['value'] ?? 0),
                    ];
                }
            }
        }
        return $snapshots;
    }

    private function branchOptions(string $companyId): array
    {
        return (new BranchModel())->where('company_id', $companyId)->where('active', 1)->orderBy('name', 'ASC')->findAll();
    }

    private function salesWarehouses(string $companyId): array
    {
        return (new InventoryWarehouseModel())->where('company_id', $companyId)->where('active', 1)->orderBy('name', 'ASC')->findAll();
    }

    private function taxOptions(string $companyId): array
    {
        return (new TaxModel())->where('company_id', $companyId)->where('active', 1)->orderBy('name', 'ASC')->findAll();
    }

    public function productSearch()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) {
            return $this->response->setStatusCode(403)->setJSON(['message' => 'No tienes acceso a los productos de esta empresa.']);
        }
        $products = $this->salesProductCatalog($context['company']['id'], trim((string) $this->request->getGet('q')));
        return $this->response->setHeader('Cache-Control', 'no-store, private')->setJSON([
            'products' => array_map(static fn(array $p): array => [
                'id' => $p['id'], 'sku' => $p['sku'], 'name' => $p['name'],
                'brand' => $p['brand'] ?? '', 'unit' => $p['unit'] ?? 'unidad',
                'regular_price' => (float) ($p['regular_price'] ?? $p['sale_price']), 'sale_price' => (float) $p['sale_price'], 'stocks' => $p['stocks'],
                'image' => $p['image'] ?? null,
                'stock_requirements' => $p['stock_requirements'], 'component_stocks' => $p['component_stocks'], 'pack_units' => $p['pack_units'],
            ], $products),
        ]);
    }

    private function salesProductCatalog(string $companyId, ?string $search = null): array
    {
        $query = (new InventoryProductModel())
            ->where('company_id', $companyId)
            ->where('active', 1);
        if ($search !== null && $search !== '') {
            $query->groupStart()->like('sku', $search)->orLike('name', $search)->orLike('brand', $search)->groupEnd();
            $query->orderBy('CASE WHEN sku = ' . db_connect()->escape($search) . ' THEN 0 ELSE 1 END', 'ASC', false);
        }
        $products = $query->orderBy('name', 'ASC')->findAll($search === null ? 0 : 50);
        if ($products === []) {
            return [];
        }

        $products = (new \App\Libraries\SalesPackAvailability())->catalog($companyId, $products);
        $promotionMap = $this->promotionMap($companyId);
        return array_map(function (array $product) use ($promotionMap): array {
            $product['sale_price'] = (float) ($product['sale_price'] ?? 0);
            $product['regular_price'] = $product['sale_price'];
            foreach ($promotionMap['promotions'] as $promotion) {
                if ($promotion['promotion_type'] === 'price' && in_array($promotion['id'], $promotionMap['product_map'][$product['id']] ?? [], true)) $product['sale_price'] = (float)$promotion['value'];
            }
            $product['cost_price'] = (float) ($product['cost_price'] ?? 0);
            // Stock for kits is derived from components by SalesPackAvailability.
            return $product;
        }, $products);
    }

    private function salePayload(string $companyId, array $overrides = [], string $accessLevel = 'manage', bool $configuredPayments = false, ?string $editingSaleId = null)
    {
        $input = array_replace_recursive((array) $this->request->getPost(), $overrides);
        $customerId = trim((string) ($input['customer_id'] ?? '')) ?: null;
        $warehouseId = trim((string) ($input['warehouse_id'] ?? '')) ?: null;
        $sourceSaleId = trim((string) ($input['source_sale_id'] ?? '')) ?: null;
        $channel = (string) ($input['pos_mode'] ?? '') === '1' ? 'kiosk' : 'standard';
        $strictPaymentAllocation = $configuredPayments || $channel === 'kiosk';
        $configuredPayments = true;
        $documentContext = $this->resolveDocumentContext($companyId, $channel, trim((string) ($input['document_type_id'] ?? '')), trim((string) ($input['point_of_sale_id'] ?? '')));
        if ($documentContext['error'] !== null) {
            return redirect()->back()->withInput()->with('error', $documentContext['error']);
        }
        if ($sourceSaleId && !$this->ownedSale($companyId, $sourceSaleId)) {
            return redirect()->back()->withInput()->with('error', 'El documento origen ya no esta disponible.');
        }
        $currencyCode = trim((string) ($input['currency_code'] ?? '')) ?: 'ARS';
        $salesSettings = $this->salesSettings($companyId);
        if (!$this->isAllowedCurrencyCode($currencyCode, $companyId, $salesSettings['default_currency_code'] ?? null)) {
            return redirect()->back()->withInput()->with('error', 'La moneda seleccionada debe pertenecer a las monedas activas de la empresa.');
        }
        $items = $this->parseSaleItems($companyId, $input);
        if ($channel === 'kiosk') {
            foreach ($items as $item) {
                $quantity = (float) $item['quantity'];
                if (! is_finite($quantity) || $quantity < 1 || floor($quantity) !== $quantity) {
                    return redirect()->back()->withInput()->with('error', 'La cantidad en kiosco debe ser un número entero mayor que cero.');
                }
            }
        }
        try {
            $paymentService = new \App\Libraries\SalesPaymentService();
            $paymentContext = $paymentService->context($companyId, $currencyCode, $this->currentUser()['branch_id'] ?? null, $documentContext['pointOfSale']['id']);
            $payments = $paymentService->prepare($companyId, (array) ($input['company_payments'] ?? $input['kiosk_payments'] ?? $input['payments'] ?? []), $paymentContext, $editingSaleId);
            (new \App\Libraries\PaymentIntegrityService())->validateReferences($companyId, $payments);
        } catch (\Throwable $e) {
            return redirect()->back()->withInput()->with('error', $e->getMessage());
        }

        if ($items === []) {
            return redirect()->back()->withInput()->with('error', 'Debes agregar al menos un producto.');
        }

        if (!$warehouseId || !$this->ownedWarehouse($companyId, $warehouseId)) {
            return redirect()->back()->withInput()->with('error', 'Debes seleccionar un deposito valido.');
        }

        $customer = null;
        if ($customerId && !$customer = (new CustomerModel())->where('company_id', $companyId)->where('id', $customerId)->where('active', 1)->first()) {
            return redirect()->back()->withInput()->with('error', 'Debes seleccionar un cliente valido.');
        }
        if ((int) ($documentContext['documentType']['requires_customer'] ?? 0) === 1 && !$customerId) {
            return redirect()->back()->withInput()->with('error', 'El comprobante seleccionado requiere un cliente.');
        }
        $dueDate = trim((string) ($input['due_date'] ?? ''));
        if ($dueDate === '' && $customer) {
            $paymentTermsDays = (int) ($customer['payment_terms_days'] ?? 0);
            $dueDate = $paymentTermsDays > 0 ? date('Y-m-d H:i:s', strtotime(($input['issue_date'] ?? date('Y-m-d H:i:s')) . ' +' . $paymentTermsDays . ' days')) : null;
        } elseif ($dueDate !== '') {
            $dueDate = str_contains($dueDate, 'T') ? str_replace('T', ' ', $dueDate) . ':00' : $dueDate;
        } else {
            $dueDate = null;
        }

        $priceListId = trim((string) ($input['price_list_id'] ?? '')) ?: null;
        $priceList = $priceListId ? (new SalesPriceListModel())->find($priceListId) : null;
        $salesAgentId = trim((string) ($input['sales_agent_id'] ?? ($customer['sales_agent_id'] ?? ''))) ?: null;
        $salesZoneId = trim((string) ($input['sales_zone_id'] ?? ($customer['sales_zone_id'] ?? ''))) ?: null;
        $salesConditionId = trim((string) ($input['sales_condition_id'] ?? ($customer['sales_condition_id'] ?? ''))) ?: null;
        $promotionSnapshot = $this->promotionSnapshot($companyId, $items);
        $subtotal = array_sum(array_map(static fn(array $row): float => (float) $row['subtotal'], $items));
        $paymentMethodDiscount = $this->paymentMethodDiscount($companyId, $payments, $subtotal);
        $totals = $this->calculateSaleTotals($items, (float) ($input['global_discount_total'] ?? 0) + $paymentMethodDiscount, $payments);
        if ($strictPaymentAllocation) {
            try { \App\Libraries\KioskPayments::assertAllocated($payments, $totals['total']); }
            catch (\RuntimeException $e) { return redirect()->back()->withInput()->with('error', $e->getMessage()); }
        }
        $surcharge = ['rate' => count($payments) === 1 ? ($payments[0]['surcharge_rate'] ?? 0) : 0,
            'amount' => round(array_sum(array_column($payments, 'surcharge_amount')), 2)];
        $totals['total'] = round($totals['total'] + $surcharge['amount'], 2);
        $totals['payment_status'] = $totals['paid_total'] <= 0 ? 'pending' : ($totals['paid_total'] < $totals['total'] ? 'partial' : 'paid');
        if (round(array_sum(array_column($payments, 'amount')), 2) > $totals['total']) {
            return redirect()->back()->withInput()->with('error', 'Los importes aplicados no pueden superar el total de la venta; separa el vuelto.');
        }
        $marginTotal = round(array_sum(array_map(static fn(array $row): float => ((float) ($row['line_total'] ?? 0)) - (((float) ($row['unit_cost'] ?? 0)) * ((float) ($row['quantity'] ?? 0))), $items)), 2);
        $creditSnapshot = $this->customerCreditSnapshot($companyId, $customerId, $totals['total']);

        $isVendedorAccess = $this->roleSlug() === 'vendedor' || $accessLevel === 'vendedor';
        if ($isVendedorAccess) {
            $maxDiscount = (float) ($salesSettings['max_discount_vendedor'] ?? 10.0);

            // Calculate effective discount percentage
            $grossTotal = $totals['subtotal'] + $totals['item_discount_total'] + $totals['global_discount_total'];
            $effectiveDiscountPercent = 0;
            if ($grossTotal > 0) {
                $effectiveDiscountPercent = (($totals['item_discount_total'] + $totals['global_discount_total']) / $grossTotal) * 100;
            }

            if ($effectiveDiscountPercent > $maxDiscount) {
                return redirect()->back()->withInput()->with('error', 'El descuento aplicado supera el maximo permitido para su rol (' . number_format($maxDiscount, 2) . '%). Solicite autorizacion gerencial.');
            }
        }

        $cashRegisterId = trim((string) ($input['cash_register_id'] ?? ''));
        if ($cashRegisterId === '') {
            $cashRegisterId = session()->get('active_cash_register_id') ?? '';
        }

        $cashSession = null;
        if ($cashRegisterId !== '') {
            $cashSession = (new CashService($this->roleSlug() === 'vendedor' ? (string) ($this->currentUser()['id'] ?? '') : null))->activeSessions($companyId, $cashRegisterId)[0] ?? null;
        }
        if (!$cashSession) {
            $cashSession = (new CashService($this->roleSlug() === 'vendedor' ? (string) ($this->currentUser()['id'] ?? '') : null))->activeSessionForChannel($companyId, $channel);
        }

        return [
            'sale' => [
                'customer_id' => $customerId,
                'warehouse_id' => $warehouseId,
                'cash_register_id' => $cashSession['cash_register_id'] ?? null,
                'cash_session_id' => $cashSession['id'] ?? null,

                'document_type_id' => $documentContext['documentType']['id'],
                'point_of_sale_id' => $documentContext['pointOfSale']['id'] ?? null,
                'sales_agent_id' => $salesAgentId,
                'sales_zone_id' => $salesZoneId,
                'sales_condition_id' => $salesConditionId,
                'source_sale_id' => $sourceSaleId,
                'issue_date' => trim((string) ($input['issue_date'] ?? '')) ?: date('Y-m-d H:i:s'),
                'due_date' => $dueDate,
                'status' => 'draft',
                'reservation_status' => 'none',
                'payment_status' => $totals['payment_status'],
                'currency_code' => $currencyCode,
                'fiscal_profile' => $customer['tax_profile'] ?? ($documentContext['documentType']['channel'] === 'kiosk' ? 'consumidor_final' : 'cliente'),
                'customer_name_snapshot' => $customer['billing_name'] ?? $customer['name'] ?? 'Consumidor Final',
                'customer_document_snapshot' => trim(($customer['document_type'] ?? '') . ' ' . ($customer['document_number'] ?? '')),
                'customer_tax_profile' => $customer['vat_condition'] ?? $customer['tax_profile'] ?? 'Consumidor Final',
                'price_list_name' => $priceList['name'] ?? trim((string) ($input['price_list_name'] ?? '')),
                'price_list_id' => $priceListId,
                'promotion_snapshot' => $promotionSnapshot === [] ? null : json_encode($promotionSnapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'pos_mode' => (string) ($input['pos_mode'] ?? '') === '1' ? 1 : 0,
                'subtotal' => $totals['subtotal'],
                'item_discount_total' => $totals['item_discount_total'],
                'global_discount_total' => $totals['global_discount_total'],
                'tax_total' => $totals['tax_total'],
                'margin_total' => $marginTotal,
                'total' => $totals['total'],
                'paid_total' => $totals['paid_total'],
                'payment_method_id' => count($payments) === 1 ? ($payments[0]['payment_method_id'] ?? null) : null,
                'payment_method_code' => count($payments) === 1 ? ($payments[0]['payment_method_code'] ?? null) : null,
                'payment_surcharge_rate' => $surcharge['rate'],
                'payment_surcharge_amount' => $surcharge['amount'],
                'credit_score_snapshot' => $creditSnapshot['score'],
                'authorization_status' => $creditSnapshot['requires_authorization'] ? 'pending' : 'not_required',
                'authorization_reason' => $creditSnapshot['reason'],
                'external_transaction_reference' => $this->firstExternalReference($payments),
                'notes' => trim((string) ($input['notes'] ?? '')),
            ],
            'items' => $items,
            'payments' => $payments,
            'documentType' => $documentContext['documentType'],
            'pointOfSale' => $documentContext['pointOfSale'],
        ];
    }

    private function resolveDocumentContext(string $companyId, string $channel, string $documentTypeId, string $pointOfSaleId): array
    {
        $documentType = $documentTypeId !== '' ? (new SalesDocumentTypeModel())->where('company_id', $companyId)->where('id', $documentTypeId)->where('active', 1)->first() : $this->defaultDocumentType($companyId, $channel);
        if (!$documentType) {
            return ['error' => 'Debes seleccionar un tipo de comprobante valido.', 'documentType' => null, 'pointOfSale' => null];
        }

        $pointOfSale = $pointOfSaleId !== '' ? (new SalesPointOfSaleModel())->where('company_id', $companyId)->where('id', $pointOfSaleId)->where('active', 1)->first() : $this->defaultPointOfSale($companyId, $channel);
        if (!$pointOfSale) {
            return ['error' => 'Debes seleccionar un punto de venta valido.', 'documentType' => null, 'pointOfSale' => null];
        }

        return ['error' => null, 'documentType' => $documentType, 'pointOfSale' => $pointOfSale];
    }

    private function parseSaleItems(string $companyId, ?array $input = null): array
    {
        $input ??= (array) $this->request->getPost();
        $items = (array) ($input['items'] ?? []);
        $priceListId = trim((string) ($input['price_list_id'] ?? '')) ?: null;
        $promotions = $this->promotionMap($companyId);
        $defaultTax = (new TaxModel())->getDefaultTax($companyId);
        $defaultTaxId = $defaultTax['id'] ?? null;

        $taxMap = [];
        foreach ($this->taxOptions($companyId) as $tax) {
            $taxMap[$tax['id']] = (float) $tax['rate'];
        }

        $rows = [];
        foreach ($items as $item) {
            $productId = trim((string) ($item['product_id'] ?? ''));
            if (array_key_exists('enabled', $item) && (string) ($item['enabled'] ?? '') !== '1') {
                continue;
            }
            $quantity = (float) ($item['quantity'] ?? 0);
            if ($productId === '' || $quantity <= 0) {
                continue;
            }

            $product = (new InventoryProductModel())->where('company_id', $companyId)->where('id', $productId)->where('active', 1)->first();
            if (!$product) {
                continue;
            }

            $resolvedPrice = $this->resolveProductPrice($companyId, $productId, $priceListId, $promotions);
            $unitPrice = array_key_exists('unit_price', $item) && $item['unit_price'] !== '' ? (float) $item['unit_price'] : $resolvedPrice['unit_price'];
            if ($resolvedPrice['has_promotional_price'] ?? false) $unitPrice = $resolvedPrice['unit_price'];
            $discountRate = (float) ($item['discount_rate'] ?? 0);
            if ($discountRate <= 0 && $resolvedPrice['promotion_discount_rate'] > 0) {
                $discountRate = $resolvedPrice['promotion_discount_rate'];
            }
            $discountAmount = round(($quantity * $unitPrice) * ($discountRate / 100), 2);
            $taxId = trim((string) ($item['tax_id'] ?? '')) ?: $defaultTaxId;
            $taxRate = $taxId && isset($taxMap[$taxId]) ? $taxMap[$taxId] : 0.0;

            $lineGross = round(($quantity * $unitPrice) - $discountAmount, 2);
            if ($taxRate > 0) {
                $lineSubtotal = round($lineGross / (1 + ($taxRate / 100)), 2);
                $taxTotal = round($lineGross - $lineSubtotal, 2);
            } else {
                $lineSubtotal = $lineGross;
                $taxTotal = 0.0;
            }

            $rows[] = [
                'line_number' => count($rows) + 1,
                'product_id' => $productId,
                'tax_id' => $taxId,
                'sku' => $product['sku'],
                'product_name' => $product['name'],
                'product_type' => $product['product_type'] ?? 'simple',
                'unit' => $product['unit'] ?? 'unidad',
                'quantity' => $quantity,
                'returned_quantity' => 0,
                'available_stock_snapshot' => (float) ($item['available_stock_snapshot'] ?? 0),
                'unit_price' => $unitPrice,
                'unit_cost' => (float) ($product['cost_price'] ?? 0),
                'discount_rate' => $discountRate,
                'discount_amount' => $discountAmount,
                'tax_rate' => $taxRate,
                'subtotal' => $lineSubtotal,
                'tax_total' => $taxTotal,
                'line_total' => $lineGross,
            ];
        }

        // Apply discount policies (quantity_scale, buy_x_pay_y)
        $rows = $this->applyDiscountPolicies($companyId, $rows);

        return $rows;
    }

    private function applyDiscountPolicies(string $companyId, array $items): array
    {
        $policyModel = new SalesDiscountPolicyModel();

        // 1. Get quantity scale policies
        $qtyPolicies = $policyModel->where('company_id', $companyId)
            ->where('policy_type', 'quantity_scale')
            ->where('active', 1)
            ->findAll();

        // 2. Get buy_x_pay_y policies
        $bogoPolicies = $policyModel->where('company_id', $companyId)
            ->where('policy_type', 'buy_x_pay_y')
            ->where('active', 1)
            ->findAll();

        foreach ($items as &$item) {
            $qty = (float)($item['quantity'] ?? 0);
            $unitPrice = (float)($item['unit_price'] ?? 0);

            $itemDiscountRate = 0.0;
            $itemFixedDiscount = 0.0;

            // Apply quantity scale policy if matches
            foreach ($qtyPolicies as $policy) {
                $minQty = (float)($policy['min_quantity'] ?? 0);
                if ($qty >= $minQty) {
                    $itemDiscountRate = max($itemDiscountRate, (float)($policy['discount_rate'] ?? 0));
                }
            }

            // Apply Buy X Pay Y policy if matches
            foreach ($bogoPolicies as $policy) {
                $buyQty = (int)($policy['buy_quantity'] ?? 0);
                $payQty = (int)($policy['pay_quantity'] ?? 0);
                if ($buyQty > 0 && $payQty > 0 && $qty >= $buyQty) {
                    $freeUnits = floor($qty / $buyQty) * ($buyQty - $payQty);
                    $itemFixedDiscount += $freeUnits * $unitPrice;
                }
            }

            // Apply discounts to item totals
            $baseTotal = $qty * $unitPrice;
            $percentDiscountAmt = $baseTotal * ($itemDiscountRate / 100);

            $item['discount_rate'] = max((float)($item['discount_rate'] ?? 0), $itemDiscountRate);
            $item['discount_amount'] = (float)($item['discount_amount'] ?? 0) + $percentDiscountAmt + $itemFixedDiscount;

            $item['discount_amount'] = min($baseTotal, $item['discount_amount']);
            $lineGross = max(0, round(($qty * $unitPrice) - $item['discount_amount'], 2));

            $taxRate = (float)($item['tax_rate'] ?? 0);
            if ($taxRate > 0) {
                $item['subtotal'] = round($lineGross / (1 + ($taxRate / 100)), 2);
                $item['tax_total'] = round($lineGross - $item['subtotal'], 2);
            } else {
                $item['subtotal'] = $lineGross;
                $item['tax_total'] = 0.0;
            }
            $item['line_total'] = $lineGross;
        }
        unset($item);

        return $items;

    }

    private function parseSalePayments(?array $input = null): array
    {
        return (new \App\Libraries\PaymentIntegrityService())->parse((array) (($input ?? (array) $this->request->getPost())['payments'] ?? []));
    }

    private function paymentMethodDiscount(string $companyId, array $payments, float $subtotal = 0.0): float
    {
        $paymentMethods = array_values(array_filter(array_unique(array_map(
            static fn(array $row): string => (string) ($row['payment_method'] ?? ''),
            $payments
        ))));

        if ($paymentMethods === []) {
            return 0.0;
        }

        $policy = (new SalesDiscountPolicyModel())
            ->where('company_id', $companyId)
            ->where('policy_type', 'payment_method_discount')
            ->where('active', 1)
            ->whereIn('payment_method', $paymentMethods)
            ->orderBy('discount_rate', 'DESC')
            ->first();

        if (!$policy) {
            return 0.0;
        }

        $fixed = (float) ($policy['fixed_discount'] ?? 0);
        $rate = (float) ($policy['discount_rate'] ?? 0);

        return $fixed + ($subtotal * ($rate / 100));
    }

    private function customerCreditSnapshot(string $companyId, ?string $customerId, float $documentTotal): array
    {
        if (!$customerId) {
            return ['score' => 100.0, 'requires_authorization' => false, 'reason' => null];
        }

        $customer = (new CustomerModel())->where('company_id', $companyId)->where('id', $customerId)->first();
        if (!$customer) {
            return ['score' => 0.0, 'requires_authorization' => false, 'reason' => null];
        }

        $receivable = (new SalesReceivableModel())
            ->selectSum('balance_amount', 'balance')
            ->where('company_id', $companyId)
            ->where('customer_id', $customerId)
            ->whereIn('status', ['pending', 'partial', 'overdue'])
            ->first();
        $balance = (float) ($receivable['balance'] ?? 0);
        $creditLimit = (float) ($customer['credit_limit'] ?? 0);
        $overdueCount = (new SalesReceivableModel())
            ->where('company_id', $companyId)
            ->where('customer_id', $customerId)
            ->where('status', 'overdue')
            ->countAllResults();

        $score = 100.0;
        if ($creditLimit > 0) {
            $score -= min(70, (($balance + $documentTotal) / $creditLimit) * 70);
        }
        $score -= min(30, $overdueCount * 10);
        $score = max(0, round($score, 2));

        $flagModel = new SalesCreditFlagModel();
        $flagModel->where('company_id', $companyId)->where('customer_id', $customerId)->delete();

        $reason = null;
        $requiresAuthorization = false;
        if ($creditLimit > 0 && ($balance + $documentTotal) > $creditLimit) {
            $flagModel->insert([
                'company_id' => $companyId,
                'customer_id' => $customerId,
                'flag_type' => 'credit_limit',
                'score_value' => $score,
                'status' => 'active',
                'notes' => 'Cliente excede limite de credito.',
            ]);
            $reason = 'El cliente excede su limite de credito.';
            $requiresAuthorization = true;
        } elseif ($overdueCount > 0) {
            $flagModel->insert([
                'company_id' => $companyId,
                'customer_id' => $customerId,
                'flag_type' => 'overdue',
                'score_value' => $score,
                'status' => 'active',
                'notes' => 'Cliente con comprobantes vencidos.',
            ]);
            $reason = 'El cliente tiene deuda vencida.';
            $requiresAuthorization = true;
        }

        return ['score' => $score, 'requires_authorization' => $requiresAuthorization, 'reason' => $reason];
    }

    private function firstExternalReference(array $payments): ?string
    {
        foreach ($payments as $payment) {
            $reference = trim((string) ($payment['external_reference'] ?? ''));
            if ($reference !== '') {
                return $reference;
            }
        }

        return null;
    }

    private function evaluateAuthorizationRequirement(string $companyId, array $sale, array $items)
    {
        if (($sale['authorization_status'] ?? 'not_required') !== 'pending') {
            return true;
        }

        $reason = trim((string) ($sale['authorization_reason'] ?? '')) ?: 'Operacion con autorizacion requerida.';
        $saleId = (string) ($sale['id'] ?? '');
        if ($saleId !== '' && !(new SalesAuthorizationModel())->where('sale_id', $saleId)->where('status', 'pending')->first()) {
            (new SalesAuthorizationModel())->insert([
                'company_id' => $companyId,
                'sale_id' => $saleId,
                'authorization_type' => 'commercial_validation',
                'reason' => $reason,
                'status' => 'pending',
                'requested_by' => $this->currentUser()['id'],
            ]);
        }

        return $reason . ' Se genero una solicitud de autorizacion.';
    }

    private function calculateSaleTotals(array $items, float $globalDiscount, array $payments): array
    {
        $subtotal = array_sum(array_map(static fn(array $item): float => (float) $item['subtotal'], $items));
        $itemDiscountTotal = array_sum(array_map(static fn(array $item): float => (float) $item['discount_amount'], $items));
        $taxTotal = array_sum(array_map(static fn(array $item): float => (float) $item['tax_total'], $items));
        $total = max(0, round($subtotal + $taxTotal - $globalDiscount, 2));
        $paidTotal = \App\Libraries\PaymentIntegrityService::paid($payments);

        return [
            'subtotal' => round($subtotal, 2),
            'item_discount_total' => round($itemDiscountTotal, 2),
            'global_discount_total' => round($globalDiscount, 2),
            'tax_total' => round($taxTotal, 2),
            'total' => $total,
            'paid_total' => $paidTotal,
            'payment_status' => $paidTotal <= 0 ? 'pending' : ($paidTotal < $total ? 'partial' : 'paid'),
        ];
    }

    private function persistSaleChildren(string $saleId, array $items, array $payments): void
    {
        foreach ($items as $item) {
            (new SaleItemModel())->insert(array_merge($item, ['sale_id' => $saleId]));
        }

        foreach ($payments as $payment) {
            (new SalePaymentModel())->insert(array_merge($payment, ['sale_id' => $saleId]));
        }
    }

    private function replaceSaleChildren(string $saleId, array $items, array $payments): void
    {
        (new SaleItemModel())->where('sale_id', $saleId)->delete();
        (new SalePaymentModel())->where('sale_id', $saleId)->delete();
        $this->persistSaleChildren($saleId, $items, $payments);
    }

    private function saleItems(string $saleId): array
    {
        return (new SaleItemModel())
            ->select('sale_items.*, p.brand')
            ->join('inventory_products p', 'p.id = sale_items.product_id', 'left')
            ->where('sale_items.sale_id', $saleId)
            ->orderBy('sale_items.line_number', 'ASC')
            ->findAll();
    }

    private function kitComponentRows(string $productId): array
    {
        return db_connect()->table('inventory_kit_items k')
            ->select('k.component_product_id, k.quantity, p.name AS component_name, p.cost_price AS component_cost_price')
            ->join('inventory_products p', 'p.id = k.component_product_id', 'left')
            ->where('k.product_id', $productId)
            ->get()
            ->getResultArray();
    }

    private function expandSaleItemsToStockRows(array $items): array
    {
        $rows = [];

        foreach ($items as $item) {
            $productId = (string) ($item['product_id'] ?? '');
            $quantity = (float) ($item['quantity'] ?? 0);
            if ($productId === '' || $quantity <= 0) {
                continue;
            }

            $productType = (string) ($item['product_type'] ?? 'simple');
            if ($productType !== 'kit') {
                $rows[] = [
                    'product_id' => $productId,
                    'quantity' => $quantity,
                    'unit_cost' => (float) ($item['unit_cost'] ?? 0),
                    'source_product_name' => (string) ($item['product_name'] ?? ''),
                    'source_product_type' => $productType,
                ];
                continue;
            }

            $components = $this->kitComponentRows($productId);
            if ($components === []) {
                $rows[] = [
                    'product_id' => $productId,
                    'quantity' => $quantity,
                    'unit_cost' => (float) ($item['unit_cost'] ?? 0),
                    'source_product_name' => (string) ($item['product_name'] ?? ''),
                    'source_product_type' => $productType,
                ];
                continue;
            }

            foreach ($components as $component) {
                $componentQty = (float) ($component['quantity'] ?? 0) * $quantity;
                if ($componentQty <= 0) {
                    continue;
                }

                $rows[] = [
                    'product_id' => (string) ($component['component_product_id'] ?? ''),
                    'quantity' => $componentQty,
                    'unit_cost' => (float) ($component['component_cost_price'] ?? 0),
                    'source_product_name' => (string) ($item['product_name'] ?? ''),
                    'source_product_type' => $productType,
                    'component_name' => (string) ($component['component_name'] ?? ''),
                ];
            }
        }

        return $rows;
    }

    private function aggregateStockRows(array $rows): array
    {
        $grouped = [];

        foreach ($rows as $row) {
            $productId = (string) ($row['product_id'] ?? '');
            $quantity = (float) ($row['quantity'] ?? 0);
            if ($productId === '' || $quantity <= 0) {
                continue;
            }

            if (! isset($grouped[$productId])) {
                $grouped[$productId] = $row;
                $grouped[$productId]['quantity'] = 0.0;
            }

            $grouped[$productId]['quantity'] += $quantity;
        }

        return array_values($grouped);
    }

    private function salePayments(string $saleId): array
    {
        return (new SalePaymentModel())
            ->select('sale_payments.*, COALESCE(cpm.show_on_receipt, 1) AS show_on_receipt')
            ->join('sales s', 's.id = sale_payments.sale_id')
            ->join('company_payment_methods cpm', 'cpm.id = sale_payments.payment_method_id AND cpm.company_id = s.company_id', 'left')
            ->where('sale_payments.sale_id', $saleId)->findAll();
    }

    private function saleReturns(string $saleId): array
    {
        return (new SaleReturnModel())->where('sale_id', $saleId)->findAll();
    }

    private function ownedSale(string $companyId, string $saleId): ?array
    {
        $row = (new SaleModel())->where('company_id', $companyId)->where('id', $saleId)->first();
        return $row ?: null;
    }

    private function ownedWarehouse(string $companyId, string $warehouseId): ?array
    {
        $row = (new InventoryWarehouseModel())->where('company_id', $companyId)->where('id', $warehouseId)->first();
        return $row ?: null;
    }

    private function parseReturnItems(string $saleId): array
    {
        $requested = (array) $this->request->getPost('return_items');
        $saleItems = [];
        foreach ($this->saleItems($saleId) as $item) {
            $saleItems[$item['id']] = $item;
        }

        $sale = (new SaleModel())->find($saleId);
        $seen = [];
        $rows = [];
        foreach ($requested as $saleItemId => $data) {
            $quantity = (float) ($data['quantity'] ?? 0);
            if ($quantity <= 0 || !isset($saleItems[$saleItemId])) {
                continue;
            }

            if (isset($seen[$saleItemId])) { throw new \RuntimeException('No se puede repetir un producto de la venta en la devolucion.'); }
            $seen[$saleItemId] = true;
            $item = $saleItems[$saleItemId];
            $availableToReturn = (float) $item['quantity'] - (float) ($item['returned_quantity'] ?? 0);
            if ($quantity > $availableToReturn) {
                continue;
            }

            $rows[] = [
                'sale_item_id' => $saleItemId,
                'product_id' => $item['product_id'],
                'product_type' => $item['product_type'] ?? 'simple',
                'product_name' => $item['product_name'] ?? '',
                'quantity' => $quantity,
                'unit_price' => (new SalesIntegrityService())->returnUnitPrice($sale, $saleItems, $item),
                'unit_cost' => (float) ($item['unit_cost'] ?? 0),
                'already_returned' => (float) ($item['returned_quantity'] ?? 0),
                'reason' => trim((string) ($data['reason'] ?? '')),
            ];
        }

        return $rows;
    }

    private function syncSaleReturnStatus(string $saleId): void
    {
        $items = $this->saleItems($saleId);
        $totalQty = array_sum(array_map(static fn(array $item): float => (float) $item['quantity'], $items));
        $returnedQty = array_sum(array_map(static fn(array $item): float => (float) ($item['returned_quantity'] ?? 0), $items));

        $status = 'confirmed';
        if ($returnedQty > 0 && $returnedQty < $totalQty) {
            $status = 'returned_partial';
        }
        if ($totalQty > 0 && $returnedQty >= $totalQty) {
            $status = 'returned_total';
        }

        (new SaleModel())->update($saleId, ['status' => $status]);
    }

    private function refreshSalePaymentStatus(string $saleId): void
    {
        $sale = (new SaleModel())->find($saleId);
        if (!$sale) {
            return;
        }

        $paidTotal = \App\Libraries\PaymentIntegrityService::paid($this->salePayments($saleId));
        $net = (new SalesIntegrityService())->netReceivableTotal($sale, $this->saleItems($saleId));
        $paymentStatus = $paidTotal >= $net ? 'paid' : ($paidTotal > 0 ? 'partial' : 'pending');

        (new SaleModel())->update($saleId, [
            'paid_total' => $paidTotal,
            'payment_status' => $paymentStatus,
        ]);
    }

    private function syncReceivableForSale(string $saleId): void
    {
        $sale = (new SaleModel())->find($saleId);
        if (!$sale) {
            return;
        }

        $model = new SalesReceivableModel();
        $receivable = $model->where('sale_id', $saleId)->first();
        $documentType = !empty($sale['document_type_id']) ? (new SalesDocumentTypeModel())->find($sale['document_type_id']) : null;
        // La NC no genera deuda propia: su importe se descuenta de la factura de origen.
        if ((int) ($documentType['impacts_receivable'] ?? 0) !== 1 || ($documentType['category'] ?? '') === 'credit_note') {
            if ($receivable) {
                $model->delete($receivable['id']);
            }
            return;
        }

        $total = ($sale['status'] ?? '') === 'cancelled' ? 0.0 : (new SalesIntegrityService())->netReceivableTotal($sale, $this->saleItems($saleId));
        $paid = (float) ($sale['paid_total'] ?? 0);
        $balance = max(0, round($total - $paid, 2));
        $status = ($sale['status'] ?? '') === 'cancelled' || ($sale['status'] ?? '') === 'returned_total'
            ? 'cancelled'
            : ($balance <= 0 ? 'paid' : ($paid > 0 ? 'partial' : 'pending'));

        $payload = [
            'company_id' => $sale['company_id'],
            'sale_id' => $saleId,
            'customer_id' => $sale['customer_id'] ?: null,
            'document_type_id' => $sale['document_type_id'] ?: null,
            'document_number' => $sale['sale_number'],
            'issue_date' => $sale['issue_date'],
            'due_date' => $sale['due_date'] ?: $sale['issue_date'],
            'total_amount' => $total,
            'paid_amount' => $paid,
            'balance_amount' => $balance,
            'status' => $status,
        ];

        if ($receivable) {
            $model->update($receivable['id'], $payload);
            return;
        }

        if (($sale['status'] ?? '') === 'confirmed' || $paid > 0 || $balance > 0) {
            $model->insert($payload);
        }
    }

    private function syncSaleCommission(string $companyId, string $saleId): void
    {
        $sale = (new SaleModel())->find($saleId);
        if (!$sale) {
            return;
        }

        $model = new SalesCommissionModel();
        $existing = $model->where('sale_id', $saleId)->first();

        if (empty($sale['sales_agent_id'])) {
            if ($existing) {
                $model->delete($existing['id']);
            }
            return;
        }

        $agent = (new SalesAgentModel())->where('company_id', $companyId)->find($sale['sales_agent_id']);
        if (!$agent) {
            if ($existing) {
                $model->delete($existing['id']);
            }
            return;
        }

        // Calculate effective discount percentage
        $grossTotal = (float)($sale['subtotal'] ?? 0) + (float)($sale['item_discount_total'] ?? 0) + (float)($sale['global_discount_total'] ?? 0);
        $effectiveDiscountPercent = 0.0;
        if ($grossTotal > 0) {
            $effectiveDiscountPercent = (((float)($sale['item_discount_total'] ?? 0) + (float)($sale['global_discount_total'] ?? 0)) / $grossTotal) * 100;
        }

        // Apply a complex policy decreasing agent rate depending on discount granted
        $factor = 1.0;
        if ($effectiveDiscountPercent > 10.0) {
            $factor = 0.0;
        } elseif ($effectiveDiscountPercent > 5.0) {
            $factor = 0.5;
        } elseif ($effectiveDiscountPercent > 2.0) {
            $factor = 0.8;
        }

        $baseAmount = max(0, (float) ($sale['margin_total'] ?? $sale['total'] ?? 0));
        $baseRate = (float) ($agent['commission_rate'] ?? 0);
        $rate = $baseRate * $factor;
        $status = in_array(($sale['status'] ?? ''), ['cancelled', 'returned_total'], true) ? 'void' : 'pending';

        $notes = 'Comisión sincronizada desde venta. Descuento aplicado: ' . number_format($effectiveDiscountPercent, 2, ',', '.') . '%. Factor comitente: ' . ($factor * 100) . '% (Tasa base: ' . number_format($baseRate, 2, ',', '.') . '%)';

        $payload = [
            'company_id' => $companyId,
            'sale_id' => $saleId,
            'sales_agent_id' => $agent['id'],
            'base_amount' => $baseAmount,
            'rate' => $rate,
            'commission_amount' => round($baseAmount * ($rate / 100), 2),
            'status' => $status,
            'notes' => $notes,
            'liquidated_at' => $status === 'liquidated' ? date('Y-m-d H:i:s') : null,
        ];

        if ($existing) {
            $model->update($existing['id'], $payload);
            return;
        }

        if (in_array(($sale['status'] ?? ''), ['confirmed', 'returned_partial', 'returned_total', 'cancelled'], true)) {
            $model->insert($payload);
        }
    }

    private function lockStockLevel(string $companyId, string $productId, string $warehouseId): void
    {
        (new \App\Libraries\InventoryIntegrityService())->balances($companyId, $productId, $warehouseId);
    }

    private function resolveCashSession(string $companyId, string $channel): ?array
    {
        $service = new CashService($this->roleSlug() === 'vendedor' ? (string) ($this->currentUser()['id'] ?? '') : null);
        $service->ensureDefaults($companyId, $this->currentUser()['branch_id'] ?? null);

        $session = $service->activeSessionForChannel($companyId, $channel);

        // Auto-open kiosk cash session if none is active (not for vendedor)
        if (!$session && $channel === 'kiosk' && $this->roleSlug() !== 'vendedor') {
            $session = $service->autoOpenKioskSession(
                $companyId,
                $this->currentUser()['id'],
                $this->currentUser()['branch_id'] ?? null
            );
        }

        return $session;
    }

    private function syncCashMovementsForSale(string $companyId, string $saleId): void
    {
        $sale = (new SaleModel())->find($saleId);
        if (!$sale || empty($sale['cash_session_id']) || empty($sale['cash_register_id'])) {
            return;
        }

        $service = new CashService($this->roleSlug() === 'vendedor' ? (string) ($this->currentUser()['id'] ?? '') : null);
        foreach ($this->salePayments($saleId) as $payment) {
            if (! \App\Libraries\PaymentIntegrityService::settled($payment)) { continue; }
            $service->registerMovement(\App\Libraries\TreasuryPaymentService::metadata($payment)+[
                'currency_code'=>$sale['currency_code'], 'exchange_rate'=>$sale['exchange_rate'] ?? 1,
                'company_id' => $companyId,
                'cash_register_id' => $sale['cash_register_id'],
                'cash_session_id' => $sale['cash_session_id'],
                'movement_type' => 'sale_income',
                'payment_method' => $payment['payment_method'] ?? null,
                'gateway_id' => $payment['gateway_id'] ?? null,
                'cash_check_id' => $payment['cash_check_id'] ?? null,
                'amount' => (float) ($payment['amount'] ?? 0),
                'reference_type' => 'sale_payment',
                'reference_id' => $payment['id'] ?? null,
                'reference_number' => $sale['sale_number'] ?? null,
                'external_reference' => $payment['external_reference'] ?? ($sale['external_transaction_reference'] ?? null),
                'occurred_at' => $payment['paid_at'] ?: date('Y-m-d H:i:s'),
                'notes' => 'Cobro generado desde venta',
                'created_by' => $this->currentUser()['id'],
            ]);
        }
    }

    private function confirmSaleTransaction(string $companyId, string $saleId, ?array $sale = null)
    {
        try {
            return (new SalesIntegrityService())->locked(db_connect(), 'sales', $companyId, $saleId, ['draft'], function (array $locked) use ($companyId, $saleId) {
                $result = $this->confirmSaleLocked($companyId, $saleId, $locked);
                if ($result !== true) {
                    throw new \RuntimeException($result);
                }
                return true;
            });
        } catch (\Throwable $e) {
            return $e->getMessage();
        }
    }

    private function confirmSaleLocked(string $companyId, string $saleId, ?array $sale = null)
    {
        try {
            $sale ??= $this->ownedSale($companyId, $saleId);
            if (!$sale) {
                return 'Venta no disponible.';
            }

            $items = $this->saleItems($saleId);
            if ($items === []) {
                return 'La venta debe tener productos.';
            }

            (new \App\Libraries\SalesPaymentService())->validatePersisted($companyId, $sale, $this->salePayments($saleId));

            $warehouseId = $sale['warehouse_id'] ?: null;

            $documentType = !empty($sale['document_type_id']) ? (new SalesDocumentTypeModel())->find($sale['document_type_id']) : null;
            if (!$documentType) {
                return 'El comprobante seleccionado ya no esta disponible.';
            }

            $category = (string) ($documentType['category'] ?? 'invoice');
            if ($category === 'credit_note') {
                return 'Las notas de crédito se emiten desde la factura de origen (botón Nota de crédito): así se descuenta la factura, se ajusta el stock y se informa a ARCA.';
            }
            (new \App\Libraries\DeliveryNoteInvoicingService())->validateConfirmation($companyId, $sale, $items);
            if ($category === 'delivery_note') {
                [$sale, $items] = (new \App\Libraries\DeliveryNotePricing())->refresh($companyId, $sale, $items);
            }
            $impactsStock = (int) ($documentType['impacts_stock'] ?? 0) === 1;

            if (!$warehouseId && $impactsStock) {
                return 'La venta debe tener deposito origen.';
            }

            // 1. Credit Limit Check (Strict TANGO-like Control)
            $customerId = $sale['customer_id'] ?? null;
            $isApproved = ($sale['authorization_status'] ?? '') === 'approved';
            if ($customerId && !$isApproved) {
                $customer = (new CustomerModel())->find($customerId);
                $creditLimit = (float) ($customer['credit_limit'] ?? 0);

                if ($creditLimit > 0) {
                    $saleTotal = (float)($sale['total'] ?? 0);
                    $salePaid = (float)($sale['paid_total'] ?? 0);
                    $saleUnpaid = $saleTotal - $salePaid;

                    if ($saleUnpaid > 0) {
                        $currentDebt = (float) db_connect()->table('sales_receivables')
                            ->where('customer_id', $customerId)
                            ->where('company_id', $companyId)
                            ->whereIn('status', ['pending', 'partial'])
                            ->selectSum('balance_amount', 'amount')
                            ->get()->getRowArray()['amount'] ?? 0;

                        if (($currentDebt + $saleUnpaid) > $creditLimit) {
                            return 'Límite de crédito excedido. El cliente tiene una deuda actual de $' . number_format($currentDebt, 2, ',', '.') . ' y su límite es $' . number_format($creditLimit, 2, ',', '.') . '. Solicite autorizacion gerencial.';
                        }
                    }
                }
            }

            $authorizationCheck = $this->evaluateAuthorizationRequirement($companyId, $sale, $items);
            if ($authorizationCheck !== true) {
                return $authorizationCheck;
            }

            $allowNegative = (int) (($this->inventorySettings($companyId)['allow_negative_stock'] ?? 0)) === 1;
            $db = db_connect();


            if ($category === 'order') {
                $result = $this->reserveStockForSale($companyId, $sale, $items);
                if ($result !== true) {

                    return $result;
                }
            } elseif (in_array($category, ['delivery_note', 'invoice', 'ticket'], true) && (int) ($documentType['impacts_stock'] ?? 0) === 1) {
                $result = $this->deliverSaleStock($companyId, $sale, $items, $allowNegative, $category === 'delivery_note' ? 'REMITO' : 'VENTA');
                if ($result !== true) {

                    return $result;
                }
            }
            // Ensure sale is linked to a valid open cash session before confirmation
            $sessionModel = new \App\Models\CashSessionModel();

            $session = null;
            if (!empty($sale['cash_session_id'])) {
                $session = (new CashService($this->roleSlug() === 'vendedor' ? (string) ($this->currentUser()['id'] ?? '') : null))->ownedSession($companyId, $sale['cash_session_id']);
                if (($session['status'] ?? '') !== 'open') $session = null;
            }

            if (!$session) {
                $service = new CashService($this->roleSlug() === 'vendedor' ? (string) ($this->currentUser()['id'] ?? '') : null);
                $regId = $sale['cash_register_id'] ?: session()->get('active_cash_register_id');
                if ($regId) {
                    $session = $service->activeSessions($companyId, $regId)[0] ?? null;
                }
                if (!$session) {
                    $channel = (string) ($sale['pos_mode'] ?? '') === '1' ? 'kiosk' : 'standard';
                    $session = $service->activeSessionForChannel($companyId, $channel);
                }
                if ($session) {
                    $sale['cash_register_id'] = $session['cash_register_id'];
                    $sale['cash_session_id'] = $session['id'];

                    (new SaleModel())->update($saleId, [
                        'cash_register_id' => $session['cash_register_id'],
                        'cash_session_id' => $session['id'],
                    ]);
                } else {

                    return 'No se puede confirmar la venta. Debes abrir primero una sesión de caja operativa.';
                }
            }

            $updateData = [

                'status' => 'confirmed',
                'confirmed_by' => $this->currentUser()['id'],
                'confirmed_at' => date('Y-m-d H:i:s'),
            ];
            if ($category === 'delivery_note') {
                $updateData['delivered_by'] = $this->currentUser()['id'];
                $updateData['delivered_at'] = date('Y-m-d H:i:s');
            }

            (new SaleModel())->update($saleId, $updateData);

            $this->refreshSalePaymentStatus($saleId);
            (new \App\Libraries\DeliveryNoteInvoicingService())->syncOrder($companyId, $saleId);
        $this->syncReceivableForSale($saleId);
            $this->syncCashMovementsForSale($companyId, $saleId);
            $this->syncSaleCommission($companyId, $saleId);
            $accounting = (new AccountingService())->syncSale($companyId, $saleId, $this->currentUser()['id']);
            if (!$accounting['ok']) { throw new \RuntimeException($accounting['error'] ?? 'No se pudo contabilizar la venta.'); }

            // Link to converted order
            $order = $db->table('sales_orders')->where('company_id', $companyId)->where('converted_to_sale_id', $saleId)->get()->getRowArray();
            if ($order) {
                foreach ($items as $item) {
                    if (!empty($item['product_id'])) {
                        $db->query("UPDATE sales_order_items SET quantity_invoiced = quantity_invoiced + ? WHERE sales_order_id = ? AND product_id = ?", [$item['quantity'], $order['id'], $item['product_id']]);
                    }
                }
                $pending = $db->table('sales_order_items')
                    ->where('sales_order_id', $order['id'])
                    ->where('quantity > quantity_invoiced', null, false)
                    ->countAllResults();
                $newStatus = $pending === 0 ? 'fulfilled' : 'partial';
                $db->table('sales_orders')->where('id', $order['id'])->where('company_id', $companyId)->update(['status' => $newStatus, 'updated_at' => date('Y-m-d H:i:s')]);
            }

            \App\Libraries\Core\Events\BusinessEvents::sale($companyId, $saleId, 'confirmed');


            return $db->transStatus() ? true : 'No se pudo confirmar la venta.';
        } catch (\Throwable $e) {
            $db = db_connect();

            return $e->getMessage();
        }
    }

    private function reserveStockForSale(string $companyId, array $sale, array $items)
    {
        $warehouseId = $sale['warehouse_id'] ?: null;
        if (!$warehouseId) {
            return 'La venta debe tener deposito origen.';
        }

        $stockRows = $this->aggregateStockRows($this->expandSaleItemsToStockRows($items));

        foreach ($stockRows as $row) {
            $this->lockStockLevel($companyId, (string) $row['product_id'], $warehouseId);
            if (!$this->canReserve($companyId, (string) $row['product_id'], $warehouseId, (float) $row['quantity'])) {
                return 'Stock insuficiente para reservar el pedido.';
            }
        }

        $reservationModel = new InventoryReservationModel();
        foreach ($stockRows as $row) {
            $reservationModel->insert([
                'company_id' => $companyId,
                'product_id' => (string) $row['product_id'],
                'warehouse_id' => $warehouseId,
                'sale_id' => $sale['id'],
                'quantity' => (float) $row['quantity'],
                'reference' => $sale['sale_number'],
                'notes' => 'Reserva generada desde pedido',
                'status' => 'active',
                'reserved_by' => $this->currentUser()['id'],
                'reserved_at' => date('Y-m-d H:i:s'),
            ]);
            $this->applyReservedDelta($companyId, (string) $row['product_id'], $warehouseId, (float) $row['quantity']);
        }

        (new SaleModel())->update($sale['id'], [
            'reservation_status' => 'active',
            'reserved_at' => date('Y-m-d H:i:s'),
            'reservation_released_at' => null,
        ]);

        return true;
    }

    private function deliverSaleStock(string $companyId, array $sale, array $items, bool $allowNegative, string $reason)
    {
        if ((new \App\Libraries\DeliveryNoteService())->link($companyId, $sale['id'])) return true;
        $warehouseId = $sale['warehouse_id'] ?: null;
        if (!$warehouseId) {
            return 'La venta debe tener deposito origen.';
        }

        $sourceSale = !empty($sale['source_sale_id']) ? $this->ownedSale($companyId, (string) $sale['source_sale_id']) : null;
        $sourceDocumentType = (!empty($sourceSale['document_type_id'])) ? (new SalesDocumentTypeModel())->find($sourceSale['document_type_id']) : null;
        $sourceCategory = (string) ($sourceDocumentType['category'] ?? '');

        if ($sourceCategory === 'delivery_note' && ($sourceSale['status'] ?? '') === 'confirmed') {
            return true;
        }

        $stockRows = $this->aggregateStockRows($this->expandSaleItemsToStockRows($items));

        foreach ($stockRows as $row) {
            $this->lockStockLevel($companyId, (string) $row['product_id'], $warehouseId);
            if (!$this->canWithdraw($companyId, (string) $row['product_id'], $warehouseId, (float) $row['quantity'], $allowNegative, $sale['id'])) {
                return 'Stock insuficiente para confirmar el documento.';
            }
        }

        if ($sourceCategory === 'order' && ($sourceSale['reservation_status'] ?? 'none') === 'active') {
            $this->releaseReservationsForSale($companyId, $sourceSale, $this->saleItems($sourceSale['id']), 'consumed');
        }

        foreach ($stockRows as $row) {
            $notes = $reason === 'REMITO' ? 'Salida por remito' : 'Confirmacion de venta';
            if (($row['source_product_type'] ?? 'simple') === 'kit') {
                $notes .= ': componente de kit ' . ($row['source_product_name'] ?? '');
            }

            $this->applyStockDelta($companyId, (string) $row['product_id'], $warehouseId, ((float) $row['quantity']) * -1);
            $this->registerInventoryMovement([
                'company_id' => $companyId,
                'product_id' => (string) $row['product_id'],
                'movement_type' => 'egreso',
                'quantity' => (float) $row['quantity'],
                'unit_cost' => (float) ($row['unit_cost'] ?? 0),
                'total_cost' => ((float) ($row['unit_cost'] ?? 0)) * ((float) $row['quantity']),
                'source_warehouse_id' => $warehouseId,
                'destination_warehouse_id' => null,
                'performed_by' => $this->currentUser()['id'],
                'occurred_at' => date('Y-m-d H:i:s'),
                'reason' => $reason,
                'source_document' => $sale['sale_number'],
                'notes' => $notes,
            ]);
        }

        return true;
    }

    private function releaseReservationsForSale(string $companyId, array $sale, array $items, string $finalStatus = 'released'): void
    {
        $reservationModel = new InventoryReservationModel();
        $warehouseId = $sale['warehouse_id'] ?: null;
        $stockRows = $this->aggregateStockRows($this->expandSaleItemsToStockRows($items));

        foreach ($stockRows as $row) {
            $quantity = (float) ($row['quantity'] ?? 0);
            if ($quantity <= 0) {
                continue;
            }

                $reservations = $reservationModel
                    ->where('company_id', $companyId)
                    ->where('sale_id', $sale['id'])
                    ->where('product_id', (string) $row['product_id'])
                    ->where('status', 'active')
                    ->findAll();

            foreach ($reservations as $reservation) {
                  $reservationModel->update($reservation['id'], [
                      'status' => $finalStatus,
                      'released_by' => $this->currentUser()['id'],
                      'released_at' => date('Y-m-d H:i:s'),
                  ]);
                  $this->applyReservedDelta($companyId, (string) $row['product_id'], $warehouseId, ((float) $reservation['quantity']) * -1);
              }
          }

        (new SaleModel())->update($sale['id'], [
            'reservation_status' => $finalStatus === 'cancelled' ? 'cancelled' : 'released',
            'reservation_released_at' => date('Y-m-d H:i:s'),
        ]);
    }

    private function restockDeliveredSale(string $companyId, array $sale, array $items, string $reason): void
    {
        if ((new \App\Libraries\DeliveryNoteService())->link($companyId, $sale['id'])) return;
        $items = (new SalesIntegrityService())->remainingItems($items);
        $sourceSale = !empty($sale['source_sale_id']) ? $this->ownedSale($companyId, (string) $sale['source_sale_id']) : null;
        $sourceDocumentType = (!empty($sourceSale['document_type_id'])) ? (new SalesDocumentTypeModel())->find($sourceSale['document_type_id']) : null;
        $sourceCategory = (string) ($sourceDocumentType['category'] ?? '');
        if ($sourceCategory === 'delivery_note' && ($sourceSale['status'] ?? '') === 'confirmed') {
            return;
        }

        foreach ($this->aggregateStockRows($this->expandSaleItemsToStockRows($items)) as $row) {
            $notes = 'Reversion por cancelacion de documento';
            if (($row['source_product_type'] ?? 'simple') === 'kit') {
                $notes .= ': componente de kit ' . ($row['source_product_name'] ?? '');
            }

            $this->applyStockDelta($companyId, (string) $row['product_id'], $sale['warehouse_id'], (float) $row['quantity']);
            $this->registerInventoryMovement([
                'company_id' => $companyId,
                'product_id' => (string) $row['product_id'],
                'movement_type' => 'ingreso',
                'quantity' => (float) $row['quantity'],
                'unit_cost' => (float) ($row['unit_cost'] ?? 0),
                'total_cost' => ((float) ($row['unit_cost'] ?? 0)) * ((float) $row['quantity']),
                'source_warehouse_id' => null,
                'destination_warehouse_id' => $sale['warehouse_id'],
                'performed_by' => $this->currentUser()['id'],
                'occurred_at' => date('Y-m-d H:i:s'),
                'reason' => $reason,
                'source_document' => $sale['sale_number'],
                'notes' => $notes,
            ]);
        }
    }

    private function nextSequenceNumber(string $companyId, string $documentType, string $defaultPrefix, ?string $branchId = null): string
    {
        $user = $this->currentUser();
        $branchId = $branchId ?? (($user['company_id'] ?? null) === $companyId ? ($user['branch_id'] ?? null) : null);
        return (new \App\Libraries\VoucherSequenceService())->next($companyId, $documentType, $defaultPrefix, $branchId, false);
    }

    private function previewSequenceNumber(string $companyId, string $documentType, string $defaultPrefix, ?string $branchId = null): string
    {
        $user = $this->currentUser();
        $branchId = $branchId ?? (($user['company_id'] ?? null) === $companyId ? ($user['branch_id'] ?? null) : null);
        return (new \App\Libraries\VoucherSequenceService())->next($companyId, $documentType, $defaultPrefix, $branchId, true);
    }

    private function ensureConsumerFinalCustomer(string $companyId): array
    {
        $customerModel = new CustomerModel();
        $customer = $customerModel->where('company_id', $companyId)->where('name', 'Consumidor Final')->first();

        if ($customer) {
            return $customer;
        }

        $id = $customerModel->insert([
            'company_id' => $companyId,
            'name' => 'Consumidor Final',
            'document_number' => 'CF',
            'price_list_name' => 'KIOSCO',
            'active' => 1,
        ], true);

        return $customerModel->find($id) ?? [];
    }

    private function inventorySettings(string $companyId): array
    {
        return (new InventorySettingModel())->where('company_id', $companyId)->first() ?? [];
    }

    private function salesSettings(string $companyId): array
    {
        return (new \App\Libraries\CompanyProvisioningService())->salesSettings($companyId);
    }

    private function arcaEventRows(string $companyId, int $limit = 10): array
    {
        return db_connect()->table('sales_arca_events sae')
            ->select('sae.*, s.sale_number, dt.name AS document_type_name, u.name AS performed_by_name')
            ->join('sales s', 's.id = sae.sale_id', 'left')
            ->join('sales_document_types dt', 'dt.id = s.document_type_id', 'left')
            ->join('users u', 'u.id = sae.performed_by', 'left')
            ->where('sae.company_id', $companyId)
            ->orderBy('sae.performed_at', 'DESC')
            ->limit($limit)
            ->get()
            ->getResultArray();
    }

    private function processArcaAfterConfirmation(string $companyId, string $saleId): array
    {
        $settings = $this->salesSettings($companyId);
        if ((int) ($settings['arca_auto_authorize'] ?? 0) !== 1) {
            return [];
        }

        $sale = $this->ownedSale($companyId, $saleId);
        if (!$sale) {
            return [];
        }

        return $this->authorizeSaleInArca($companyId, $sale);
    }

    private function authorizeSaleInArca(string $companyId, array $sale): array
    {
        $documentType = !empty($sale['document_type_id']) ? (new SalesDocumentTypeModel())->find($sale['document_type_id']) : null;
        $pointOfSale = !empty($sale['point_of_sale_id']) ? (new SalesPointOfSaleModel())->find($sale['point_of_sale_id']) : [];
        $company = (new CompanyModel())->find($companyId) ?? [];
        $settings = $this->salesSettings($companyId);
        $items = $this->saleItems($sale['id']);
        $service = new ArcaService();
        $result = $service->authorizeSale($sale, $documentType ?? [], $company, $settings, $items, $pointOfSale ?: []);

        $requestId = $this->recordArcaEvent(
            $companyId,
            $sale['id'],
            $result['service_slug'] ?? 'wsaa',
            'authorize',
            $result,
            $result['request_payload'] ?? []
        );

        $update = [
            'arca_status' => $result['status'] ?? 'error',
            'arca_service' => $result['service_slug'] ?? null,
            'arca_operation_mode' => (int) ($settings['arca_auto_authorize'] ?? 0) === 1 ? 'automatic' : 'manual',
            'arca_result_code' => $result['result_code'] ?? null,
            'arca_result_message' => $result['message'] ?? null,
            'arca_last_checked_at' => date('Y-m-d H:i:s'),
            'arca_request_id' => $requestId,
        ];

        if (!empty($result['cae'])) {
            $update['cae'] = $result['cae'];
            $update['cae_due_date'] = $result['cae_due_date'] ?? null;
            $update['arca_authorized_at'] = $result['authorized_at'] ?? date('Y-m-d H:i:s');
            $update += ArcaService::voucherColumns($result);
        }

        (new SaleModel())->update($sale['id'], $update);
        (new SalesSettingModel())->update($settings['id'], [
            'arca_last_sync_at' => date('Y-m-d H:i:s'),
            'arca_last_error' => in_array(($result['status'] ?? ''), ['Authorizado', 'Ok', 'No Aplica'], true) ? null : ($result['message'] ?? null),
        ]);
        $this->logIntegration($companyId, 'arca', (string) ($result['service_slug'] ?? 'arca'), 'sale', $sale['id'], (string) ($result['status'] ?? 'pending'), $result['request_payload'] ?? null, $result['response_payload'] ?? $result, $result['message'] ?? null);

        return $result;
    }

    private function consultSaleInArca(string $companyId, array $sale): array
    {
        $settings = $this->salesSettings($companyId);
        $result = (new ArcaService())->consultSale($sale, $settings);

        $requestId = $this->recordArcaEvent(
            $companyId,
            $sale['id'],
            $result['service_slug'] ?? 'wsaa',
            'consult',
            $result,
            ['sale_number' => $sale['sale_number'] ?? null]
        );

        (new SaleModel())->update($sale['id'], [
            'arca_status' => $result['status'] ?? ($sale['arca_status'] ?? 'not_requested'),
            'arca_service' => $result['service_slug'] ?? ($sale['arca_service'] ?? null),
            'arca_result_code' => $result['result_code'] ?? ($sale['arca_result_code'] ?? null),
            'arca_result_message' => $result['message'] ?? ($sale['arca_result_message'] ?? null),
            'arca_last_checked_at' => $result['checked_at'] ?? date('Y-m-d H:i:s'),
            'arca_request_id' => $requestId,
        ]);

        return $result;
    }

    private function recordArcaEvent(string $companyId, ?string $saleId, string $serviceSlug, string $eventType, array $result, array $requestPayload = []): string
    {
        $model = new SalesArcaEventModel();
        $id = $model->insert([
            'company_id' => $companyId,
            'sale_id' => $saleId,
            'service_slug' => $serviceSlug,
            'event_type' => $eventType,
            'environment' => $result['environment'] ?? 'homologacion',
            'request_payload' => $requestPayload !== [] ? json_encode($requestPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'response_payload' => json_encode($result['response_payload'] ?? $result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'status' => $result['status'] ?? 'pending',
            'result_code' => $result['result_code'] ?? null,
            'message' => $result['message'] ?? null,
            'performed_by' => $this->currentUser()['id'] ?? null,
            'performed_at' => date('Y-m-d H:i:s'),
        ], true);

        return (string) $id;
    }

    private function recordHardwareEvent(string $companyId, string $channel, string $deviceType, string $eventType, string $status, ?string $referenceType = null, ?string $referenceId = null, array $payload = [], ?string $message = null): void
    {
        (new HardwareLogModel())->insert([
            'company_id' => $companyId,
            'channel' => $channel,
            'device_type' => $deviceType,
            'event_type' => $eventType,
            'status' => $status,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'payload_json' => $payload !== [] ? json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) : null,
            'message' => $message,
        ]);
    }

    private function canReserve(string $companyId, string $productId, ?string $warehouseId, float $quantity): bool
    {
        return $warehouseId !== null && (new \App\Libraries\InventoryIntegrityService())->available($companyId, $productId, $warehouseId) >= $quantity;
    }

    private function canWithdraw(string $companyId, string $productId, ?string $warehouseId, float $quantity, bool $allowNegative, ?string $ignoreSaleId = null): bool
    {
        if ($warehouseId === null) { return false; }
        $available = (new \App\Libraries\InventoryIntegrityService())->available($companyId, $productId, $warehouseId);
        if ($ignoreSaleId) {
            $available += (float) ((new InventoryReservationModel())->selectSum('quantity', 'qty')->where('company_id', $companyId)->where('warehouse_id', $warehouseId)->where('product_id', $productId)->where('sale_id', $ignoreSaleId)->where('status', 'active')->first()['qty'] ?? 0);
        }
        return $allowNegative || $available >= $quantity;
    }

    private function applyStockDelta(string $companyId, string $productId, ?string $warehouseId, float $delta): void
    {
        if ($warehouseId !== null) {
            (new \App\Libraries\InventoryIntegrityService())->changeStock($companyId, $productId, $warehouseId, $delta);
        }
    }

    private function applyReservedDelta(string $companyId, string $productId, ?string $warehouseId, float $delta): void
    {
        if ($warehouseId !== null) {
            (new \App\Libraries\InventoryIntegrityService())->changeReserved($companyId, $productId, $warehouseId, $delta);
        }
    }

    private function registerInventoryMovement(array $payload): void
    {
        (new InventoryMovementModel())->insert([
            'company_id' => $payload['company_id'],
            'product_id' => $payload['product_id'],
            'movement_type' => $payload['movement_type'],
            'quantity' => $payload['quantity'],
            'unit_cost' => $payload['unit_cost'] ?? null,
            'total_cost' => $payload['total_cost'] ?? null,
            'adjustment_mode' => $payload['adjustment_mode'] ?? null,
            'source_warehouse_id' => $payload['source_warehouse_id'] ?? null,
            'destination_warehouse_id' => $payload['destination_warehouse_id'] ?? null,
            'performed_by' => $payload['performed_by'],
            'occurred_at' => $payload['occurred_at'] ?? date('Y-m-d H:i:s'),
            'reason' => $payload['reason'] ?? null,
            'source_document' => $payload['source_document'] ?? null,
            'lot_number' => $payload['lot_number'] ?? null,
            'serial_number' => $payload['serial_number'] ?? null,
            'expiration_date' => $payload['expiration_date'] ?? null,
            'notes' => $payload['notes'] ?? null,
        ]);
    }

    public function commercialDocument(string $kind, string $source, string $id)
    {
        $context = $this->salesContext('view');
        if ($context instanceof RedirectResponse) return $context;
        $map = [
            'presupuesto'=>['sales_quotes','sales_quote_items','sales_quote_id','quote_number','quote_date','Presupuesto'],
            'pedido'=>['sales_orders','sales_order_items','sales_order_id','order_number','order_date','Pedido'],
            'remito'=>['sales_delivery_notes','sales_delivery_note_items','sales_delivery_note_id','delivery_number','delivery_date','Remito'],
        ];
        if (!isset($map[$kind]) || !in_array($source,['sale','cycle'],true)) return $this->response->setStatusCode(404)->setBody('Documento no disponible.');
        [$table,$itemsTable,$foreignKey,$number,$date,$title] = $map[$kind];
        $db = db_connect();
        if ($source === 'sale') {
            $document = $this->ownedSale($context['company']['id'],$id);
            if (!$document) return $this->response->setStatusCode(404)->setBody('Documento no disponible.');
            $type = $db->table('sales_document_types')->where('company_id',$context['company']['id'])->where('id',$document['document_type_id'])->get()->getRowArray();
            $category = $type['category'] ?? '';
            $allowed = ['presupuesto'=>'quote','pedido'=>'order','remito'=>'delivery_note'];
            if ($category !== $allowed[$kind]) return $this->response->setStatusCode(404)->setBody('Documento no disponible.');
            $items = $this->saleItems($id);
            $document['number'] = $document['sale_number']; $document['date'] = $document['issue_date'];
        } else {
            $document = $db->table($table)->where('company_id',$context['company']['id'])->where('id',$id)->get()->getRowArray();
            if (!$document) return $this->response->setStatusCode(404)->setBody('Documento no disponible.');
            $items = $db->table($itemsTable)->where($foreignKey,$id)->orderBy('sort_order')->get()->getResultArray();
            $document['number'] = $document[$number]; $document['date'] = $document[$date];
        }
        $data = ['document'=>$document,'items'=>$items,'company'=>$context['company'],'title'=>$title,'unpriced'=>$kind==='remito'];
        $this->response->setHeader('Cache-Control','private, no-store');
        $filename = $kind.'-'.preg_replace('/[^a-zA-Z0-9_-]/','-', $document['number']).'.pdf';
        $disposition = $this->request->getGet('download') === '1' ? 'attachment' : 'inline';
        return $this->renderPdf('sales/pdf/commercial',$data,$filename)->setHeader('Content-Disposition',$disposition.'; filename="'.$filename.'"');
    }

    private function renderPdf(string $view, array $data, string $filename)
    {
        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'DejaVu Sans');

        $dompdf = new Dompdf($options);
        $dompdf->loadHtml(view($view, $data));
        $dompdf->setPaper(($data['ticketSettings']['ticket_paper_width'] ?? 'A4') === 'letter' ? 'letter' : 'A4', 'portrait');
        $dompdf->render();

        return $this->response
            ->setHeader('Content-Type', 'application/pdf')
            ->setHeader('Content-Disposition', 'inline; filename="' . $filename . '"')
            ->setBody($dompdf->output());
    }

    // ══════════════════════════════════════════════════════
    //  CICLO COMERCIAL: PRESUPUESTOS
    // ══════════════════════════════════════════════════════

    private function validateCommercialReferences(string $companyId): ?string
    {
        $tables = [
            'customer_id' => 'customers', 'sales_agent_id' => 'sales_agents',
            'sales_zone_id' => 'sales_zones', 'sales_condition_id' => 'sales_conditions',
            'price_list_id' => 'sales_price_lists', 'warehouse_id' => 'inventory_warehouses',
            'sales_quote_id' => 'sales_quotes', 'sales_order_id' => 'sales_orders',
        ];
        $db = db_connect();
        foreach ($tables as $field => $table) {
            $id = trim((string) $this->request->getPost($field));
            if ($id !== '' && ! $db->table($table)->where('id', $id)->where('company_id', $companyId)->countAllResults()) {
                return 'Referencia no disponible para esta empresa: ' . $field;
            }
        }
        foreach ((array) $this->request->getPost('items') as $item) {
            $productId = trim((string) ($item['product_id'] ?? ''));
            if ($productId !== '' && ! $db->table('inventory_products')->where('id', $productId)->where('company_id', $companyId)->countAllResults()) {
                return 'Producto no disponible para esta empresa.';
            }
            $orderItemId = trim((string) ($item['sales_order_item_id'] ?? ''));
            if ($orderItemId !== '' && ! $db->table('sales_order_items')->where('id', $orderItemId)->where('sales_order_id', (string) $this->request->getPost('sales_order_id'))->countAllResults()) {
                return 'El renglon no pertenece al pedido seleccionado.';
            }
        }
        return null;
    }

    public function createQuoteForm()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        $companyId = $context['company']['id'];

        return view('sales/forms/quote', [
            'pageTitle'       => 'Nuevo Presupuesto',
            'formAction'      => site_url('ventas/presupuestos'),
            'companyId'       => $companyId,
            'context'         => $context,
            'user'            => $this->currentUser(),
            'isPopup'         => $this->isPopupRequest(),
            'customers'       => (new CustomerModel())->where('company_id', $companyId)->where('active', 1)->orderBy('name')->findAll(),
            'products'        => $this->salesProductCatalog($companyId),
            'agents'          => (new SalesAgentModel())->where('company_id', $companyId)->where('active', 1)->findAll(),
            'zones'           => (new SalesZoneModel())->where('company_id', $companyId)->findAll(),
            'conditions'      => (new SalesConditionModel())->where('company_id', $companyId)->where('active', 1)->findAll(),
            'priceLists'      => (new SalesPriceListModel())->where('company_id', $companyId)->where('active', 1)->findAll(),
            'currencyOptions' => $this->companyCurrencyOptions($companyId, $context['company']['currency_code'] ?? null),
        ]);
    }

    public function storeQuote()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        $companyId = $context['company']['id'];
        $referenceError = $this->validateCommercialReferences($companyId);
        if ($referenceError !== null) { return redirect()->back()->withInput()->with('error', $referenceError); }
        $db = db_connect();

        $quoteNumber = $this->nextSequenceNumber($companyId, 'PRESUPUESTO', 'PRE');

        $customer = null;
        $customerId = trim((string)$this->request->getPost('customer_id')) ?: null;
        if ($customerId) {
            $customer = (new CustomerModel())->find($customerId);
        }

        $quoteId = app_uuid();
        $items = (array)$this->request->getPost('items');
        $subtotal = 0; $taxTotal = 0; $discountTotal = 0;

        foreach ($items as &$item) {
            $qty  = (float)($item['quantity'] ?? 1);
            $price = (float)($item['unit_price'] ?? 0);
            $disc = (float)($item['discount_pct'] ?? 0);
            $taxRate = (float)($item['tax_rate'] ?? 21);
            $base = $qty * $price * (1 - $disc / 100);
            $tax  = $base * ($taxRate / 100);
            $item['line_subtotal'] = round($base, 2);
            $item['line_tax'] = round($tax, 2);
            $item['line_total'] = round($base + $tax, 2);
            $subtotal += $item['line_subtotal'];
            $taxTotal += $item['line_tax'];
            $discountTotal += $qty * $price * ($disc / 100);
        }
        unset($item);

        $db->table('sales_quotes')->insert([
            'id' => $quoteId, 'company_id' => $companyId, 'customer_id' => $customerId,
            'quote_number' => $quoteNumber, 'quote_date' => $this->request->getPost('quote_date') ?: date('Y-m-d'),
            'valid_until' => $this->request->getPost('valid_until') ?: null,
            'status' => 'draft', 'currency_code' => $this->request->getPost('currency_code') ?: 'ARS',
            'subtotal' => round($subtotal, 2), 'tax_total' => round($taxTotal, 2),
            'discount_total' => round($discountTotal, 2), 'total' => round($subtotal + $taxTotal, 2),
            'customer_name_snapshot' => $customer['name'] ?? 'Consumidor Final',
            'customer_document_snapshot' => $customer['document_number'] ?? null,
            'customer_tax_profile' => $customer['tax_profile'] ?? null,
            'sales_agent_id' => $this->request->getPost('sales_agent_id') ?: null,
            'sales_zone_id' => $this->request->getPost('sales_zone_id') ?: null,
            'sales_condition_id' => $this->request->getPost('sales_condition_id') ?: null,
            'price_list_id' => $this->request->getPost('price_list_id') ?: null,
            'notes' => $this->request->getPost('notes') ?: null,
            'internal_notes' => $this->request->getPost('internal_notes') ?: null,
            'created_by' => $this->currentUser()['id'], 'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sortOrder = 0;
        foreach ($items as $item) {
            $productId = trim((string)($item['product_id'] ?? ''));
            $product = $productId ? db_connect()->table('inventory_products')->where('id', $productId)->get()->getRowArray() : null;
            $db->table('sales_quote_items')->insert([
                'id' => app_uuid(), 'sales_quote_id' => $quoteId,
                'product_id' => $productId ?: null,
                'sku' => $product['sku'] ?? null, 'product_name' => $product['name'] ?? ($item['product_name'] ?? 'Producto'),
                'quantity' => (float)($item['quantity'] ?? 1), 'unit_price' => (float)($item['unit_price'] ?? 0),
                'discount_pct' => (float)($item['discount_pct'] ?? 0), 'tax_rate' => (float)($item['tax_rate'] ?? 21),
                'line_subtotal' => $item['line_subtotal'], 'line_tax' => $item['line_tax'], 'line_total' => $item['line_total'],
                'sort_order' => $sortOrder++, 'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        return $this->popupOrRedirect($this->salesRoute('ventas', $companyId), 'Presupuesto ' . $quoteNumber . ' creado.');
    }

    public function approveQuote(string $quoteId)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;

        db_connect()->table('sales_quotes')->where('id', $quoteId)->where('company_id', $context['company']['id'])->where('status', 'draft')
            ->update(['status' => 'approved', 'approved_by' => $this->currentUser()['id'], 'approved_at' => date('Y-m-d H:i:s')]);

        if (db_connect()->affectedRows() !== 1) {
            return redirect()->back()->with('error', 'Presupuesto no disponible o ya aprobado.');
        }

        return redirect()->back()->with('message', 'Presupuesto aprobado.');
    }

    public function rejectQuote(string $quoteId)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        $companyId = $context['company']['id'];

        $updated = db_connect()->table('sales_quotes')
            ->where('id', $quoteId)
            ->where('company_id', $companyId)
            ->whereNotIn('status', ['converted'])
            ->update(['status' => 'rejected', 'updated_at' => date('Y-m-d H:i:s')]);

        if (db_connect()->affectedRows() === 0) {
            // Presupuesto directo en sales
            db_connect()->table('sales')
                ->where('id', $quoteId)
                ->where('company_id', $companyId)
                ->update(['status' => 'cancelled', 'updated_at' => date('Y-m-d H:i:s')]);
        }

        return redirect()->back()->with('message', 'Presupuesto marcado como rechazado.');
    }

    public function quoteToOrder(string $quoteId)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        $companyId = $context['company']['id'];

        $quote = db_connect()->table('sales_quotes')->where('id', $quoteId)->where('company_id', $context['company']['id'])->get()->getRowArray();
        if (!$quote) return redirect()->to(site_url('ventas'))->with('error', 'Presupuesto no encontrado.');

        $quoteItems = db_connect()->table('sales_quote_items')->where('sales_quote_id', $quoteId)->orderBy('sort_order')->get()->getResultArray();

        return view('sales/forms/order', [
            'pageTitle'       => 'Pedido desde Presupuesto',
            'formAction'      => site_url('ventas/pedidos'),
            'companyId'       => $companyId,
            'context'         => $context,
            'user'            => $this->currentUser(),
            'isPopup'         => $this->isPopupRequest(),
            'fromQuote'       => $quote,
            'fromQuoteItems'  => $quoteItems,
            'customers'       => (new CustomerModel())->where('company_id', $companyId)->where('active', 1)->orderBy('name')->findAll(),
            'products'        => $this->salesProductCatalog($companyId),
            'agents'          => (new SalesAgentModel())->where('company_id', $companyId)->where('active', 1)->findAll(),
            'conditions'      => (new SalesConditionModel())->where('company_id', $companyId)->where('active', 1)->findAll(),
            'currencyOptions' => $this->companyCurrencyOptions($companyId, $context['company']['currency_code'] ?? null),
        ]);
    }

    // ══════════════════════════════════════════════════════
    //  CICLO COMERCIAL: PEDIDOS
    // ══════════════════════════════════════════════════════

    public function createOrderForm()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        $companyId = $context['company']['id'];

        return view('sales/forms/order', [
            'pageTitle'       => 'Nuevo Pedido',
            'formAction'      => site_url('ventas/pedidos'),
            'companyId'       => $companyId,
            'context'         => $context,
            'user'            => $this->currentUser(),
            'isPopup'         => $this->isPopupRequest(),
            'fromQuote'       => [],
            'fromQuoteItems'  => [],
            'customers'       => (new CustomerModel())->where('company_id', $companyId)->where('active', 1)->orderBy('name')->findAll(),
            'products'        => $this->salesProductCatalog($companyId),
            'agents'          => (new SalesAgentModel())->where('company_id', $companyId)->where('active', 1)->findAll(),
            'conditions'      => (new SalesConditionModel())->where('company_id', $companyId)->where('active', 1)->findAll(),
            'currencyOptions' => $this->companyCurrencyOptions($companyId, $context['company']['currency_code'] ?? null),
        ]);
    }

    public function storeOrder()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        $companyId = $context['company']['id'];
        $referenceError = $this->validateCommercialReferences($companyId);
        if ($referenceError !== null) { return redirect()->back()->withInput()->with('error', $referenceError); }
        $db = db_connect();

        $orderNumber = $this->nextSequenceNumber($companyId, 'PEDIDO', 'PED');

        $customer = null;
        $customerId = trim((string)$this->request->getPost('customer_id')) ?: null;
        if ($customerId) $customer = (new CustomerModel())->find($customerId);

        $quoteId = trim((string)$this->request->getPost('sales_quote_id')) ?: null;
        $orderId = app_uuid();
        $items = (array)$this->request->getPost('items');
        $subtotal = 0; $taxTotal = 0; $discountTotal = 0;

        foreach ($items as &$item) {
            $qty = (float)($item['quantity'] ?? 1);
            $price = (float)($item['unit_price'] ?? 0);
            $disc = (float)($item['discount_pct'] ?? 0);
            $taxRate = (float)($item['tax_rate'] ?? 21);
            $base = $qty * $price * (1 - $disc / 100);
            $tax = $base * ($taxRate / 100);
            $item['line_subtotal'] = round($base, 2);
            $item['line_tax'] = round($tax, 2);
            $item['line_total'] = round($base + $tax, 2);
            $subtotal += $item['line_subtotal'];
            $taxTotal += $item['line_tax'];
            $discountTotal += $qty * $price * ($disc / 100);
        }
        unset($item);

        $db->table('sales_orders')->insert([
            'id' => $orderId, 'company_id' => $companyId, 'customer_id' => $customerId,
            'sales_quote_id' => $quoteId, 'order_number' => $orderNumber,
            'order_date' => $this->request->getPost('order_date') ?: date('Y-m-d'),
            'expected_delivery_date' => $this->request->getPost('expected_delivery_date') ?: null,
            'status' => 'pending', 'currency_code' => $this->request->getPost('currency_code') ?: 'ARS',
            'subtotal' => round($subtotal, 2), 'tax_total' => round($taxTotal, 2),
            'discount_total' => round($discountTotal, 2), 'total' => round($subtotal + $taxTotal, 2),
            'customer_name_snapshot' => $customer['name'] ?? 'Consumidor Final',
            'customer_document_snapshot' => $customer['document_number'] ?? null,
            'sales_agent_id' => $this->request->getPost('sales_agent_id') ?: null,
            'sales_condition_id' => $this->request->getPost('sales_condition_id') ?: null,
            'notes' => $this->request->getPost('notes') ?: null,
            'internal_notes' => $this->request->getPost('internal_notes') ?: null,
            'created_by' => $this->currentUser()['id'], 'created_at' => date('Y-m-d H:i:s'),
        ]);

        $sortOrder = 0;
        foreach ($items as $item) {
            $productId = trim((string)($item['product_id'] ?? ''));
            $product = $productId ? $db->table('inventory_products')->where('id', $productId)->get()->getRowArray() : null;
            $db->table('sales_order_items')->insert([
                'id' => app_uuid(), 'sales_order_id' => $orderId,
                'product_id' => $productId ?: null,
                'sku' => $product['sku'] ?? null, 'product_name' => $product['name'] ?? 'Producto',
                'quantity' => (float)($item['quantity'] ?? 1), 'quantity_delivered' => 0, 'quantity_invoiced' => 0,
                'unit_price' => (float)($item['unit_price'] ?? 0),
                'discount_pct' => (float)($item['discount_pct'] ?? 0), 'tax_rate' => (float)($item['tax_rate'] ?? 21),
                'line_subtotal' => $item['line_subtotal'], 'line_tax' => $item['line_tax'], 'line_total' => $item['line_total'],
                'sort_order' => $sortOrder++, 'created_at' => date('Y-m-d H:i:s'),
            ]);
        }

        // Mark quote as converted
        if ($quoteId) {
            $db->table('sales_quotes')->where('id', $quoteId)->where('company_id', $context['company']['id'])
                ->update(['status' => 'converted', 'converted_to_order_id' => $orderId, 'updated_at' => date('Y-m-d H:i:s')]);
        }

        return $this->popupOrRedirect($this->salesRoute('ventas', $companyId), 'Pedido ' . $orderNumber . ' creado.');
    }

    public function approveOrder(string $orderId)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;

        db_connect()->table('sales_orders')->where('id', $orderId)->where('company_id', $context['company']['id'])->where('status', 'pending')
            ->update(['status' => 'approved', 'approved_by' => $this->currentUser()['id'], 'approved_at' => date('Y-m-d H:i:s')]);

        if (db_connect()->affectedRows() !== 1) {
            return redirect()->back()->with('error', 'Pedido no disponible o ya aprobado.');
        }

        return redirect()->back()->with('message', 'Pedido aprobado.');
    }

    public function orderToDeliveryNote(string $orderId)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        $companyId = $context['company']['id'];

        $order = db_connect()->table('sales_orders')->where('id', $orderId)->where('company_id', $context['company']['id'])->get()->getRowArray();
        if (!$order) return redirect()->to(site_url('ventas'))->with('error', 'Pedido no encontrado.');

        $orderItems = db_connect()->table('sales_order_items')->where('sales_order_id', $orderId)->orderBy('sort_order')->get()->getResultArray();

        return view('sales/forms/delivery_note', [
            'pageTitle'       => 'Remito desde Pedido',
            'formAction'      => site_url('ventas/remitos'),
            'companyId'       => $companyId,
            'context'         => $context,
            'user'            => $this->currentUser(),
            'isPopup'         => $this->isPopupRequest(),
            'fromOrder'       => $order,
            'fromOrderItems'  => $orderItems,
            'customers'       => (new CustomerModel())->where('company_id', $companyId)->where('active', 1)->orderBy('name')->findAll(),
            'products'        => $this->salesProductCatalog($companyId),
            'warehouses'      => (new InventoryWarehouseModel())->where('company_id', $companyId)->where('active', 1)->findAll(),
        ]);
    }

    public function orderToInvoice(string $orderId)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        $companyId = $context['company']['id'];

        $order = db_connect()->table('sales_orders')->where('id', $orderId)->where('company_id', $context['company']['id'])->get()->getRowArray();
        if (!$order) return redirect()->to(site_url('ventas'))->with('error', 'Pedido no encontrado.');

        if (db_connect()->table('sales_delivery_notes')->where('company_id', $companyId)->where('sales_order_id', $orderId)->where('status !=', 'cancelled')->countAllResults()) {
            return redirect()->to($this->salesRoute('ventas/diarios', $companyId))->with('error', 'El pedido tiene remitos vigentes. Utiliza los botones de facturación de sus remitos.');
        }

        // Redirect to sale creation form with from_order param
        return redirect()->to(site_url('ventas/nueva?from_order=' . $orderId));
    }

    // ══════════════════════════════════════════════════════
    //  CICLO COMERCIAL: REMITOS
    // ══════════════════════════════════════════════════════

    public function createDeliveryNoteForm()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        $companyId = $context['company']['id'];

        return view('sales/forms/delivery_note', [
            'pageTitle'       => 'Nuevo Remito',
            'formAction'      => site_url('ventas/remitos'),
            'companyId'       => $companyId,
            'context'         => $context,
            'user'            => $this->currentUser(),
            'isPopup'         => $this->isPopupRequest(),
            'fromOrder'       => [],
            'fromOrderItems'  => [],
            'customers'       => (new CustomerModel())->where('company_id', $companyId)->where('active', 1)->orderBy('name')->findAll(),
            'products'        => $this->salesProductCatalog($companyId),
            'warehouses'      => (new InventoryWarehouseModel())->where('company_id', $companyId)->where('active', 1)->findAll(),
        ]);
    }

    public function storeDeliveryNote()
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        $companyId = $context['company']['id'];
        $referenceError = $this->validateCommercialReferences($companyId);
        if ($referenceError !== null) { return redirect()->back()->withInput()->with('error', $referenceError); }
        $db = db_connect();

        $deliveryNumber = $this->nextSequenceNumber($companyId, 'REMITO', 'RTO');

        $customer = null;
        $customerId = trim((string)$this->request->getPost('customer_id')) ?: null;
        if ($customerId) $customer = (new CustomerModel())->find($customerId);

        $salesOrderId = trim((string)$this->request->getPost('sales_order_id')) ?: null;
        $noteId = app_uuid();

        $db->table('sales_delivery_notes')->insert([
            'id' => $noteId, 'company_id' => $companyId, 'customer_id' => $customerId,
            'sales_order_id' => $salesOrderId,
            'delivery_number' => $deliveryNumber,
            'delivery_date' => $this->request->getPost('delivery_date') ?: date('Y-m-d'),
            'status' => 'pending',
            'warehouse_id' => $this->request->getPost('warehouse_id') ?: null,
            'shipping_address' => $this->request->getPost('shipping_address') ?: null,
            'carrier' => $this->request->getPost('carrier') ?: null,
            'tracking_number' => $this->request->getPost('tracking_number') ?: null,
            'customer_name_snapshot' => $customer['name'] ?? 'Consumidor Final',
            'customer_document_snapshot' => $customer['document_number'] ?? null,
            'notes' => $this->request->getPost('notes') ?: null,
            'created_by' => $this->currentUser()['id'], 'created_at' => date('Y-m-d H:i:s'),
        ]);

        $items = (array)$this->request->getPost('items');
        $sortOrder = 0;
        foreach ($items as $item) {
            $productId = trim((string)($item['product_id'] ?? ''));
            $product = $productId ? $db->table('inventory_products')->where('id', $productId)->get()->getRowArray() : null;
            $quantity = (float)($item['quantity'] ?? 1);

            $db->table('sales_delivery_note_items')->insert([
                'id' => app_uuid(), 'sales_delivery_note_id' => $noteId,
                'sales_order_item_id' => $item['sales_order_item_id'] ?? null,
                'product_id' => $productId ?: null,
                'sku' => $product['sku'] ?? null, 'product_name' => $product['name'] ?? 'Producto',
                'quantity' => $quantity,
                'warehouse_id' => $this->request->getPost('warehouse_id') ?: null,
                'lot_number' => $item['lot_number'] ?? null, 'serial_number' => $item['serial_number'] ?? null,
                'sort_order' => $sortOrder++, 'created_at' => date('Y-m-d H:i:s'),
            ]);

            // Update order item delivered qty
            if (!empty($item['sales_order_item_id'])) {
                $db->query("UPDATE sales_order_items SET quantity_delivered = quantity_delivered + ? WHERE id = ?", [$quantity, $item['sales_order_item_id']]);
            }
        }

        // Check if order is fully delivered
        if ($salesOrderId) {
            $pending = $db->table('sales_order_items')
                ->where('sales_order_id', $salesOrderId)
                ->where('quantity > quantity_delivered', null, false)
                ->countAllResults();
            if ($pending === 0) {
                $db->table('sales_orders')->where('id', $salesOrderId)->where('company_id', $context['company']['id'])->update(['status' => 'fulfilled', 'updated_at' => date('Y-m-d H:i:s')]);
            } else {
                $db->table('sales_orders')->where('id', $salesOrderId)->where('company_id', $context['company']['id'])->whereNotIn('status', ['fulfilled', 'cancelled'])
                    ->update(['status' => 'partial', 'updated_at' => date('Y-m-d H:i:s')]);
            }
        }

        return $this->popupOrRedirect($this->salesRoute('ventas', $companyId), 'Remito ' . $deliveryNumber . ' creado.');
    }


    public function invoiceDeliveryNote(string $origin, string $id)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        $companyId = $context['company']['id'];
        $input = $this->request->getMethod() === 'post' ? (array) $this->request->getPost() : (array) $this->request->getGet();
        $error = null;
        try {
            $service = new \App\Libraries\DeliveryNoteService();
            $note = $service->summary($companyId, $origin, $id);
            if ($this->request->getMethod() === 'post') {
                $action = $input['operation'] ?? '';
                if (!in_array($action, ['draft', 'confirm'], true)) throw new \RuntimeException('Selecciona guardar borrador o confirmar factura.');
                $result = $service->lock($companyId, $origin, $id, function () use ($companyId, $origin, $id, $input, $action) {
                    $result = (new \App\Libraries\DeliveryNoteInvoicingService())->save($companyId, $origin, $id, $this->currentUser()['id'], $input);
                    if ($action === 'confirm' && !$result['already_confirmed']) {
                        $confirmed = $this->confirmSaleTransaction($companyId, $result['invoice_id']);
                        if ($confirmed !== true) throw new \RuntimeException($confirmed);
                    }
                    if (!$result['already_confirmed']) {
                        $this->logAudit($companyId, 'sales', 'sale', $result['invoice_id'], $action === 'confirm' ? 'invoice_delivery_confirmed' : 'invoice_delivery_draft', null, ['origin' => $origin, 'delivery_id' => $id]);
                        $this->logDocumentEvent($companyId, 'sales', 'sale', $result['invoice_id'], 'delivery_invoiced', ['origin' => $origin, 'delivery_id' => $id, 'mode' => $input['mode'], 'operation' => $action]);
                    }
                    return $result;
                });
                $message = $action === 'confirm' || $result['already_confirmed'] ? 'Factura registrada. Se actualizaron las cantidades pendientes del remito.' : 'Borrador guardado. Las cantidades del remito todavía no se consumieron.';
                if ($action === 'confirm' && !$result['already_confirmed']) {
                    try {
                        $fiscal = $this->processArcaAfterConfirmation($companyId, $result['invoice_id']);
                        if ($fiscal && empty($fiscal['cae'])) $message .= ' Revisa el estado fiscal en el comprobante.';
                    } catch (\Throwable $e) {
                        log_message('error', 'Facturación de remito: error fiscal posterior a confirmación: ' . $e->getMessage());
                        $message .= ' La factura quedó confirmada; revisa su autorización fiscal antes de reintentar.';
                    }
                }
                return $this->popupOrRedirect($this->salesRoute('ventas/diarios', $companyId), $message);
            }
        } catch (\Throwable $e) { $error = $e->getMessage(); }
        if (!isset($note)) return redirect()->to($this->salesRoute('ventas/diarios', $companyId))->with('error', $error ?: 'Remito no disponible.');
        // Refresh after any rolled-back POST; retain the entered quantities and operation key.
        $note = $service->summary($companyId, $origin, $id);
        $draft = null;
        if (!empty($input['draft'])) {
            $link = $service->link($companyId, (string) $input['draft']);
            if (!$link || ($link[$origin === 'sale' ? 'source_sale_id' : 'delivery_note_id'] ?? '') !== $id) return redirect()->back()->with('error', 'Borrador ajeno al remito.');
            $draft = $this->ownedSale($companyId, $link['invoice_id']);
            if (($draft['status'] ?? '') !== 'draft') return redirect()->back()->with('error', 'El comprobante ya no es borrador.');
            if ($this->request->getMethod() !== 'post') {
                $input['request_key'] = $link['request_key']; $input['mode'] = $link['mode'];
                $input['document_type_id'] = $draft['document_type_id']; $input['point_of_sale_id'] = $draft['point_of_sale_id'];
                $input['price_list_id'] = $draft['price_list_id'];
                foreach (db_connect()->table('sales_delivery_invoice_items')->where('delivery_invoice_id', $link['id'])->get()->getResultArray() as $line) $input['quantities'][$line[$origin === 'sale' ? 'source_sale_item_id' : 'delivery_note_item_id']] = $line['quantity'];
                $first = db_connect()->table('sale_items')->where('sale_id', $draft['id'])->get()->getRowArray();
                $input['tax_id'] = $first['tax_id'] ?? null;
            }
        }
        try {
            $note = (new \App\Libraries\DeliveryNoteInvoicingService())->prices($companyId, $note, $input['price_list_id'] ?? null, $input['tax_id'] ?? null);
            (new \App\Libraries\DeliveryNoteInvoicingService())->assertSourceFinancials($companyId, $note);
        } catch (\Throwable $e) { $error = $error ?: $e->getMessage(); }
        return view('sales/forms/delivery_invoice', [
            'pageTitle' => 'Facturar remito', 'companyId' => $companyId, 'context' => $context,
            'note' => $note, 'input' => $input, 'error' => $error, 'draft' => $draft,
            'mode' => in_array($input['mode'] ?? '', ['parcial', 'total'], true) ? $input['mode'] : 'parcial',
            'documentTypes' => db_connect()->table('sales_document_types')->where('company_id', $companyId)->where('active', 1)->where('category', 'invoice')->orderBy('sort_order')->get()->getResultArray(),
            'pointsOfSale' => $this->pointOfSaleOptions($companyId), 'priceLists' => $this->priceListOptions($companyId), 'taxes' => $this->taxOptions($companyId),
            'formAction' => $this->salesRoute('ventas/remitos/' . $origin . '/' . $id . '/facturar', $companyId), 'isPopup' => $this->isPopupRequest(), 'popupWide' => true,
        ]);
    }

    public function cancelDeliveryNote(string $origin, string $id)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        $companyId = $context['company']['id']; $error = null;
        $input = (array) $this->request->getPost();
        try {
            $notes = new \App\Libraries\DeliveryNoteService();
            $note = $notes->summary($companyId, $origin, $id);
            if ($this->request->getMethod() === 'post') {
                $notes->lock($companyId, $origin, $id, function () use ($companyId, $origin, $id, $input) {
                    $before = (new \App\Libraries\DeliveryNoteCancellationService())->cancel($companyId, $origin, $id, $this->currentUser()['id'], (string) ($input['cancellation_reason'] ?? ''), ($input['return_confirmed'] ?? '') === '1');
                    if ($before['status'] !== 'cancelled') {
                        if ($origin === 'sale') { $this->syncReceivableForSale($id); $this->syncSaleCommission($companyId, $id); }
                        $this->logAudit($companyId, 'sales', $origin === 'sale' ? 'sale' : 'delivery_note', $id, 'cancel', $before, ['reason' => $input['cancellation_reason'], 'return_confirmed' => $input['return_confirmed'] ?? '0']);
                        $this->logDocumentEvent($companyId, 'sales', $origin === 'sale' ? 'sale' : 'delivery_note', $id, 'cancelled', ['reason' => $input['cancellation_reason']]);
                    }
                });
                return $this->popupOrRedirect($this->salesRoute('ventas/diarios', $companyId), 'Remito anulado correctamente.');
            }
        } catch (\Throwable $e) { $error = $e->getMessage(); }
        if (!isset($note)) return redirect()->to($this->salesRoute('ventas/diarios', $companyId))->with('error', $error ?: 'Remito no disponible.');
        return view('sales/forms/delivery_cancel', ['pageTitle' => 'Anular remito', 'companyId' => $companyId, 'context' => $context,
            'note' => $notes->summary($companyId, $origin, $id), 'error' => $error, 'input' => $input, 'isPopup' => $this->isPopupRequest(), 'popupWide' => true,
            'formAction' => $this->salesRoute('ventas/remitos/' . $origin . '/' . $id . '/anular', $companyId)]);
    }

    public function dispatchDeliveryNote(string $noteId)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        $companyId = $context['company']['id'];
        $db = db_connect();
        try {
            (new SalesIntegrityService())->locked($db, 'sales_delivery_notes', $companyId, $noteId, ['pending'], function (array $note) use ($db, $companyId, $noteId) {
                $items = $db->table('sales_delivery_note_items')->where('sales_delivery_note_id', $noteId)->get()->getResultArray();
                if ($items === []) {
                    throw new \RuntimeException('El remito debe tener productos.');
                }
                $allowNegative = (int) ($this->inventorySettings($companyId)['allow_negative_stock'] ?? 0) === 1;
                foreach ($items as $item) {
                    $productId = (string) ($item['product_id'] ?? '');
                    $warehouseId = $item['warehouse_id'] ?: ($note['warehouse_id'] ?? null);
                    $quantity = (float) ($item['quantity'] ?? 0);
                    $product = (new InventoryProductModel())->where('company_id', $companyId)->find($productId);
                    if (! $product || ! $warehouseId || ! $this->ownedWarehouse($companyId, $warehouseId) || ! is_finite($quantity) || $quantity <= 0) {
                        throw new \RuntimeException('Producto, deposito o cantidad del remito invalidos.');
                    }
                    $stockItems = [array_merge($item, ['product_type' => $product['product_type'] ?? 'simple'])];
                    foreach ($this->aggregateStockRows($this->expandSaleItemsToStockRows($stockItems)) as $row) {
                        $this->lockStockLevel($companyId, $row['product_id'], $warehouseId);
                        if (! $this->canWithdraw($companyId, $row['product_id'], $warehouseId, (float) $row['quantity'], $allowNegative)) {
                            throw new \RuntimeException('Stock insuficiente para despachar el remito.');
                        }
                        $this->applyStockDelta($companyId, $row['product_id'], $warehouseId, -(float) $row['quantity']);
                        $this->registerInventoryMovement([
                            'company_id' => $companyId,
                            'product_id' => $row['product_id'],
                            'source_warehouse_id' => $warehouseId,
                            'movement_type' => 'egreso',
                            'quantity' => (float) $row['quantity'],
                            'performed_by' => $this->currentUser()['id'],
                            'reason' => 'REMITO',
                            'source_document' => $note['delivery_number'],
                            'notes' => 'Despacho remito ' . $note['delivery_number'],
                        ]);
                    }
                }
                $db->table('sales_delivery_notes')->where('id', $noteId)->where('company_id', $companyId)
                    ->update(['status' => 'dispatched', 'dispatched_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
            });
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
        return redirect()->to($this->salesRoute('ventas', $companyId))->with('message', 'Remito despachado y stock actualizado.');
    }

    public function deliverDeliveryNote(string $noteId)
    {
        $context = $this->salesContext('manage');
        if ($context instanceof RedirectResponse) return $context;
        $companyId = $context['company']['id'];
        try {
            (new SalesIntegrityService())->locked(db_connect(), 'sales_delivery_notes', $companyId, $noteId, ['dispatched'], function () use ($companyId, $noteId) {
                db_connect()->table('sales_delivery_notes')->where('id', $noteId)->where('company_id', $companyId)
                    ->update(['status' => 'delivered', 'delivered_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
            });
        } catch (\Throwable $e) {
            return redirect()->back()->with('error', $e->getMessage());
        }
        return redirect()->to($this->salesRoute('ventas', $companyId))->with('message', 'Remito entregado.');
    }

    public function testSequenceConcurrency()
    {
        $companyId = $this->isSuperadmin() ? ((new CompanyModel())->first()['id'] ?? null) : $this->companyId();
        if (!$companyId) {
            return $this->response->setJSON(['success' => false, 'message' => 'No active company found.']);
        }
        $seq = $this->nextSequenceNumber($companyId, 'CONCURRENCY_TEST', 'TST');
        return $this->response->setJSON([
            'success' => true,
            'sequence' => $seq,
            'time' => date('H:i:s') . ' ' . microtime(true),
        ]);
    }

    public function testStockConcurrency()
    {
        $companyId = $this->isSuperadmin() ? ((new CompanyModel())->first()['id'] ?? null) : $this->companyId();
        if (!$companyId) {
            return $this->response->setJSON(['success' => false, 'message' => 'No active company found.']);
        }
        $db = db_connect();

        $stockLevel = $db->table('inventory_stock_levels')
            ->where('company_id', $companyId)
            ->where('quantity >=', 10)
            ->get()
            ->getRowArray();

        if (!$stockLevel) {
            $product = $db->table('inventory_products')->where('company_id', $companyId)->get()->getRowArray();
            if (!$product) {
                return $this->response->setJSON(['success' => false, 'message' => 'No products found to run test.']);
            }
            $warehouse = $db->table('warehouses')->where('company_id', $companyId)->get()->getRowArray();
            if (!$warehouse) {
                return $this->response->setJSON(['success' => false, 'message' => 'No warehouses found to run test.']);
            }
            $db->table('inventory_stock_levels')->insert([
                'id' => app_uuid(),
                'company_id' => $companyId,
                'product_id' => $product['id'],
                'warehouse_id' => $warehouse['id'],
                'quantity' => 100.0,
                'reserved_quantity' => 0.0,
                'min_stock' => 0.0,
            ]);
            $stockLevel = $db->table('inventory_stock_levels')
                ->where('company_id', $companyId)
                ->where('product_id', $product['id'])
                ->get()
                ->getRowArray();
        }

        $productId = $stockLevel['product_id'];
        $warehouseId = $stockLevel['warehouse_id'];

        $db->transStart();

        $this->lockStockLevel($companyId, $productId, $warehouseId);
        $canReserve = $this->canReserve($companyId, $productId, $warehouseId, 1.0);

        if ($canReserve) {
            $this->applyReservedDelta($companyId, $productId, $warehouseId, 1.0);
            $db->transComplete();
            return $this->response->setJSON([
                'success' => true,
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'message' => 'Stock reserved successfully',
            ]);
        } else {
            $db->transRollback();
            return $this->response->setJSON([
                'success' => false,
                'product_id' => $productId,
                'warehouse_id' => $warehouseId,
                'message' => 'Insufficient stock',
            ]);
        }
    }
}

