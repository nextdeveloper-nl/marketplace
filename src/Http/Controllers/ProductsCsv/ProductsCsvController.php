<?php

namespace NextDeveloper\Marketplace\Http\Controllers\ProductsCsv;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use NextDeveloper\Marketplace\Helpers\ProductCsv;
use NextDeveloper\Marketplace\Http\Controllers\AbstractController;
use NextDeveloper\Marketplace\Http\Requests\ProductsCsv\ProductsCsvImportRequest;
use NextDeveloper\Marketplace\Services\ProductCsvImportService;
use Symfony\Component\HttpFoundation\Response;

/**
 * leo4#1479: product import / export as CSV. The format is described in ProductCsv; the work is done by
 * ProductCsvImportService.
 */
class ProductsCsvController extends AbstractController
{
    /** GET /marketplace/products/csv/template  The header and one example row. */
    public function template(): Response
    {
        return $this->csv(ProductCsv::template(), 'products-template.csv');
    }

    /** GET /marketplace/products/csv/columns  The columns and what each one means. */
    public function columns(): JsonResponse
    {
        return response()->json(['data' => [
            'columns' => array_map(fn (string $name) => [
                'name' => $name,
                'required' => in_array($name, ProductCsv::REQUIRED_COLUMNS, true),
                'description' => ProductCsv::DESCRIPTIONS[$name],
            ], ProductCsv::COLUMNS),
            'max_rows' => ProductCsv::MAX_ROWS,
            'max_kb' => ProductsCsvImportRequest::MAX_KB,
        ]]);
    }

    /** GET /marketplace/products/csv/export?marketplace_market_id=  The market's products in the import format. */
    public function export(Request $request): Response
    {
        $data = $request->validate(['marketplace_market_id' => 'required|uuid']);

        return $this->csv(
            ProductCsvImportService::export($data['marketplace_market_id']),
            'products-'.now()->format('Y-m-d').'.csv'
        );
    }

    /**
     * POST /marketplace/products/csv/import  (multipart)
     * Body: file, marketplace_market_id, dry_run (default false), on_existing (update | skip, default update).
     * 200 with the per-row result, or 202 with {import_id, state, total} when the file is queued.
     */
    public function import(ProductsCsvImportRequest $request): JsonResponse
    {
        $data = $request->validated();

        $result = ProductCsvImportService::import(
            $data['marketplace_market_id'],
            (string) file_get_contents($request->file('file')->getRealPath()),
            filter_var($data['dry_run'] ?? false, FILTER_VALIDATE_BOOLEAN),
            $data['on_existing'] ?? 'update',
        );

        return response()->json(['data' => $result], isset($result['import_id']) ? 202 : 200);
    }

    /** GET /marketplace/products/csv/imports/{id}  State of a queued import. */
    public function status(string $importId): JsonResponse
    {
        return response()->json(['data' => ProductCsvImportService::status($importId)]);
    }

    private function csv(string $contents, string $fileName): Response
    {
        //  A UTF-8 byte order mark, so Excel shows non-ASCII letters correctly when the file is opened directly.
        return response("\xEF\xBB\xBF".$contents, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$fileName.'"',
            'Cache-Control' => 'no-store',
        ]);
    }
}
