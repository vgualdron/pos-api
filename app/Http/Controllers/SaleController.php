<?php

namespace App\Http\Controllers;

use App\Models\Sale;
use App\Services\PrintJobService;
use App\Services\SaleReturnService;
use App\Services\SaleService;
use App\Support\PlaceScope;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SaleController extends Controller
{
    public function __construct(
        protected SaleService $service,
        protected SaleReturnService $returnService
    ) {
    }

    public function catalog(Request $request): JsonResponse
    {
        try {
            $stationId = $request->query('station_id', $request->input('station_id'));
            $stationId = ($stationId === null || $stationId === '') ? null : (int) $stationId;

            return response()->json($this->service->catalogForUser($request->user(), $stationId));
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al cargar catálogo', 'message' => $e->getMessage()], 400);
        }
    }

    public function byPlace(Request $request, $place): JsonResponse
    {
        try {
            PlaceScope::assert($request->user(), (int) $place, 'sales.allPlaces');

            $data = $request->validate([
                'date_from' => 'nullable|date_format:Y-m-d',
                'date_to' => 'nullable|date_format:Y-m-d',
            ]);

            return response()->json($this->service->recentForPlace(
                (int) $place,
                $data['date_from'] ?? null,
                $data['date_to'] ?? null
            ));
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al listar ventas', 'message' => $e->getMessage()], 400);
        }
    }

    public function show(Request $request, $id): JsonResponse
    {
        try {
            $sale = $this->service->find((int) $id);
            PlaceScope::assert($request->user(), (int) $sale->place_id, 'sales.allPlaces');

            return response()->json($sale);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al consultar la venta', 'message' => $e->getMessage()], 404);
        }
    }

    public function store(Request $request): JsonResponse
    {
        try {
            $data = $request->validate([
                'lines' => 'required|array|min:1',
                'lines.*.product_presentation_id' => 'required|integer|exists:product_presentations,id',
                'lines.*.qty' => 'required|numeric|min:0.0001',
                'lines.*.unit_price' => 'nullable|numeric|min:0',
                'lines.*.tax_id' => 'nullable|integer|exists:taxes,id',
                'lines.*.half_mode' => 'nullable|string|in:whole,half_half',
                'lines.*.half_b_product_id' => 'nullable|integer|exists:products,id',
                'payment_method' => ['nullable', Rule::in(Sale::PAYMENT_METHODS)],
                'amount_received' => 'nullable|numeric|min:0',
                'payments' => 'nullable|array|min:1',
                'payments.*.payment_method' => ['required_with:payments', Rule::in(Sale::PAYMENT_METHODS)],
                'payments.*.amount' => 'required_with:payments|numeric|min:0.01',
                'discount_amount' => 'nullable|numeric|min:0',
                'discount_percent' => 'nullable|numeric|min:0|max:100',
                'tip_amount' => 'nullable|numeric|min:0',
                'tip_percent' => 'nullable|numeric|min:0|max:100',
                'customer_id' => 'nullable|integer|exists:customers,id',
                'station_id' => 'nullable|integer|exists:stations,id',
                'document_type' => ['nullable', Rule::in(Sale::DOCUMENT_TYPES)],
                'print_invoice' => 'nullable|boolean',
            ]);
            $sale = $this->service->create($request->user(), $data);
            $message = 'Venta registrada';
            if (($sale->document_type ?? null) === Sale::DOCUMENT_ELECTRONIC_INVOICE) {
                if (($sale->fe_status ?? null) === 'accepted') {
                    $message = 'Venta registrada y factura electrónica emitida';
                } elseif (($sale->fe_status ?? null) === 'failed') {
                    $message = 'Venta registrada, pero falló la factura electrónica';
                }
            }

            $printTicket = array_key_exists('print_invoice', $data)
                ? (bool) $data['print_invoice']
                : true;
            $printJob = null;
            $printWarning = null;
            if (
                $printTicket
                && ($sale->document_type ?? null) !== Sale::DOCUMENT_NONE
            ) {
                $printResult = app(PrintJobService::class)->enqueueInvoiceForSale($sale);
                $printJob = $printResult['job'] ?? null;
                $printWarning = $printResult['warning'] ?? null;
                if ($printWarning) {
                    $message .= '. '.$printWarning;
                } elseif ($printJob) {
                    $message .= '. Ticket enviado a imprimir';
                }
            }

            return response()->json([
                'message' => $message,
                'data' => $sale->fresh(['lines.product', 'lines.presentation', 'payments', 'customer', 'station', 'user', 'waiter']),
                'print_job' => $printJob,
                'print_warning' => $printWarning,
            ], 201);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al vender', 'message' => $e->getMessage()], 400);
        }
    }

    public function cancel(Request $request, $id): JsonResponse
    {
        try {
            $data = $request->validate([
                'reason' => 'nullable|string|max:255',
            ]);
            $sale = $this->service->cancel($request->user(), (int) $id, $data['reason'] ?? null);
            $message = 'Venta anulada';
            if (($sale->document_type ?? null) === Sale::DOCUMENT_ELECTRONIC_INVOICE && ! empty($sale->fe_number)) {
                if (($sale->nc_status ?? null) === 'accepted' || ! empty($sale->nc_cude)) {
                    $message = 'Venta anulada y nota crédito emitida';
                } elseif (($sale->nc_status ?? null) === 'failed') {
                    $message = 'Venta anulada, pero falló la nota crédito';
                }
            }

            return response()->json(['message' => $message, 'data' => $sale]);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al anular la venta', 'message' => $e->getMessage()], 400);
        }
    }

    public function retryElectronicInvoice(Request $request, $id): JsonResponse
    {
        try {
            $sale = $this->service->find((int) $id);
            PlaceScope::assert($request->user(), (int) $sale->place_id, 'sales.allPlaces');

            $sale = $this->service->retryElectronicInvoice((int) $id);
            $accepted = ($sale->fe_status ?? null) === 'accepted' || ! empty($sale->fe_cufe);
            $message = $accepted
                ? 'Factura electrónica emitida'
                : ('Falló el reintento de factura electrónica'
                    . (! empty($sale->fe_error) ? ': ' . $sale->fe_error : ''));

            return response()->json([
                'message' => $message,
                'data' => $sale,
            ], $accepted ? 200 : 400);
        } catch (Exception $e) {
            return response()->json([
                'error' => 'Error al reintentar la factura electrónica',
                'message' => $e->getMessage(),
            ], 400);
        }
    }

    public function storeReturn(Request $request, $id): JsonResponse
    {
        try {
            $data = $request->validate([
                'reason' => 'nullable|string|max:255',
                'station_id' => 'nullable|integer|exists:stations,id',
                'lines' => 'required|array|min:1',
                'lines.*.sale_line_id' => 'required|integer|exists:sale_lines,id',
                'lines.*.qty' => 'required|numeric|min:0.0001',
                'payments' => 'nullable|array|min:1',
                'payments.*.payment_method' => ['required_with:payments', Rule::in(Sale::PAYMENT_METHODS)],
                'payments.*.amount' => 'required_with:payments|numeric|min:0.01',
            ]);

            $sale = $this->returnService->create($request->user(), (int) $id, $data);
            $message = 'Devolución registrada';
            if (($sale->document_type ?? null) === Sale::DOCUMENT_ELECTRONIC_INVOICE && ! empty($sale->fe_number)) {
                $latestReturn = collect($sale->returns ?? [])->sortByDesc('id')->first();
                $ncStatus = is_array($latestReturn)
                    ? ($latestReturn['dian_status'] ?? null)
                    : ($latestReturn->dian_status ?? null);
                if ($ncStatus === 'accepted') {
                    $message = 'Devolución registrada y nota crédito emitida';
                } elseif ($ncStatus === 'failed') {
                    $message = 'Devolución registrada, pero falló la nota crédito';
                }
            }

            return response()->json(['message' => $message, 'data' => $sale], 201);
        } catch (Exception $e) {
            return response()->json(['error' => 'Error al devolver', 'message' => $e->getMessage()], 400);
        }
    }

    public function retryCreditNote(Request $request, $id): JsonResponse
    {
        try {
            $sale = $this->service->find((int) $id);
            PlaceScope::assert($request->user(), (int) $sale->place_id, 'sales.allPlaces');

            $data = $request->validate([
                'sale_return_id' => 'nullable|integer|exists:sale_returns,id',
            ]);

            if (! empty($data['sale_return_id'])) {
                $sale = $this->returnService->retryCreditNote(
                    $request->user(),
                    (int) $id,
                    (int) $data['sale_return_id']
                );
                $latestReturn = collect($sale->returns ?? [])->firstWhere('id', (int) $data['sale_return_id']);
                $ncStatus = is_array($latestReturn)
                    ? ($latestReturn['dian_status'] ?? null)
                    : ($latestReturn->dian_status ?? null);
                $ncError = is_array($latestReturn)
                    ? ($latestReturn['nc_error'] ?? null)
                    : ($latestReturn->nc_error ?? null);
                $ncCude = is_array($latestReturn)
                    ? ($latestReturn['nc_cude'] ?? null)
                    : ($latestReturn->nc_cude ?? null);
                $accepted = $ncStatus === 'accepted' || ! empty($ncCude);
                $message = $accepted
                    ? 'Nota crédito emitida'
                    : ('Falló el reintento de nota crédito' . (! empty($ncError) ? ': ' . $ncError : ''));

                return response()->json(['message' => $message, 'data' => $sale], $accepted ? 200 : 400);
            }

            $sale = $this->service->retryCreditNote((int) $id);
            $accepted = ($sale->nc_status ?? null) === 'accepted' || ! empty($sale->nc_cude);
            $message = $accepted
                ? 'Nota crédito emitida'
                : ('Falló el reintento de nota crédito'
                    . (! empty($sale->nc_error) ? ': ' . $sale->nc_error : ''));

            return response()->json(['message' => $message, 'data' => $sale], $accepted ? 200 : 400);
        } catch (Exception $e) {
            return response()->json([
                'error' => 'Error al reintentar la nota crédito',
                'message' => $e->getMessage(),
            ], 400);
        }
    }
}
