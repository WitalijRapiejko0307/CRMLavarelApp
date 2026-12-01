<?php

namespace App\Http\Controllers;

use App\Models\PrintedDocument;
use App\Services\TransportDocService;
use App\Support\TransportDocs\TransportDocSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

/**
 * Печать ТН-2 / ТТН-1 на бланках строгой отчётности (admin и manager магазина).
 */
class TransportDocController extends Controller
{
    /** @var TransportDocService */
    private $service;

    public function __construct(TransportDocService $service)
    {
        $this->service = $service;
        $this->middleware(['auth', 'tenant', 'tenant.writable']);
    }

    /**
     * POST /transport-docs/check
     * Проверка заказов перед печатью: что можно печатать, какие предупреждения, что уже печаталось.
     */
    public function check(Request $request): JsonResponse
    {
        Gate::authorize('print-transport-docs');

        $data = $request->validate([
            'type'  => ['required', 'in:tn,ttn'],
            'ids'   => ['required', 'array', 'min:1'],
            'ids.*' => ['integer'],
        ]);

        $type     = $data['type'];
        $settings = TransportDocSettings::load((int) Auth::user()->tenant_id)[$type];
        $prepared = $this->service->prepare($type, $data['ids'], $settings);

        $okIds   = array_map(function ($doc) {
            return $doc['order_id'];
        }, $prepared['docs']);
        $printed = $this->service->lastPrinted($okIds);

        return response()->json([
            'type'     => $type,
            'copies'   => TransportDocService::copies($type),
            'errors'   => $prepared['errors'],
            'problems' => $prepared['problems'],
            'warnings' => $prepared['warnings'],
            'orders'   => array_map(function ($doc) use ($printed, $type) {
                return [
                    'id'      => $doc['order_id'],
                    'label'   => $doc['label'],
                    'printed' => $printed[$doc['order_id']][$type] ?? null,
                    'sheets'  => \App\Support\TransportDocs\FormRenderer::appendixSheetsNeeded($type, count($doc['lines'])),
                ];
            }, $prepared['docs']),
            'defaults' => [
                'car'     => $settings['car'] ?? '',
                'trailer' => $settings['trailer'] ?? '',
                'driver'  => $settings['driver'] ?? '',
                'waybill' => $settings['waybill'] ?? '',
                'places'  => 1,
            ],
        ]);
    }

    /**
     * GET /transport-docs/print.pdf?type=tn&ids=1,2,3[&car=&trailer=&driver=&waybill=&places=&weight_kg=]
     */
    public function pdf(Request $request): HttpResponse
    {
        Gate::authorize('print-transport-docs');

        $data = $request->validate([
            'type'      => ['required', 'in:tn,ttn'],
            'ids'       => ['required', 'string', 'max:2000'],
            'car'       => ['nullable', 'string', 'max:200'],
            'trailer'   => ['nullable', 'string', 'max:200'],
            'driver'    => ['nullable', 'string', 'max:200'],
            'waybill'   => ['nullable', 'string', 'max:100'],
            'places'    => ['nullable', 'integer', 'min:1', 'max:999'],
            'weight_kg' => ['nullable', 'string', 'max:20'],
        ]);

        $type     = $data['type'];
        $tenantId = (int) Auth::user()->tenant_id;
        $settings = TransportDocSettings::load($tenantId)[$type];
        $ids      = array_filter(array_map('intval', explode(',', $data['ids'])));

        $prepared = $this->service->prepare($type, $ids, $settings, $data);

        if ($prepared['errors'] !== [] || $prepared['docs'] === []) {
            $msg = $prepared['errors'] !== []
                ? implode(' ', $prepared['errors'])
                : 'Нет заказов, подходящих для печати. ' . $this->firstReasons($prepared['problems']);

            return response($msg, 422)->header('Content-Type', 'text/plain; charset=UTF-8');
        }

        $binary = $this->service->render($type, $prepared['docs'], $settings);
        $this->service->log($type, $prepared['docs'], $settings, $tenantId, Auth::id());

        return $this->pdfResponse($binary, strtoupper($type) . '-' . date('Ymd-His') . '.pdf');
    }

    /**
     * GET /transport-docs/sample.pdf?type=tn[&frames=1]
     * Калибровочная печать без заказа: данные-образец, по желанию с рамками полей.
     */
    public function sample(Request $request): HttpResponse
    {
        Gate::authorize('print-transport-docs');

        $data = $request->validate([
            'type'   => ['required', 'in:tn,ttn'],
            'frames' => ['nullable', 'boolean'],
        ]);

        $type     = $data['type'];
        $settings = TransportDocSettings::load((int) Auth::user()->tenant_id)[$type];
        $doc      = $this->service->sampleDoc($type, $settings);

        $binary = $this->service->render($type, [$doc], $settings, $request->boolean('frames'));

        return $this->pdfResponse($binary, strtoupper($type) . '-sample.pdf');
    }

    /**
     * POST /settings/transport-docs
     * Сохранение постоянных данных ТН/ТТН (admin). Пустые значения сохраняются.
     */
    public function saveSettings(Request $request): RedirectResponse
    {
        Gate::authorize('manage-settings');

        $input = $request->validate(TransportDocSettings::rules(), [], TransportDocSettings::labels());

        TransportDocSettings::save((int) Auth::user()->tenant_id, $input);

        return back()->with('message', 'Настройки ТН и ТТН сохранены.');
    }

    /**
     * GET /transport-docs/orders/{orderId}/history — журнал печати заказа (для карточки заказа).
     * Параметр назван не {order}, чтобы не срабатывала привязка модели Order.
     */
    public function history(int $orderId): JsonResponse
    {
        Gate::authorize('print-transport-docs');

        $rows = PrintedDocument::query()
            ->with('user:id,name')
            ->where('order_id', $orderId)
            ->orderByDesc('printed_at')
            ->limit(50)
            ->get();

        return response()->json($rows->map(function (PrintedDocument $r) {
            return [
                'type'   => $r->doc_type,
                'label'  => PrintedDocument::typeLabel($r->doc_type),
                'copies' => (int) $r->copies,
                'at'     => $r->printed_at ? $r->printed_at->timezone('Europe/Minsk')->format('d.m.Y H:i') : '',
                'by'     => $r->user ? $r->user->name : null,
            ];
        })->values());
    }

    private function pdfResponse(string $binary, string $filename): HttpResponse
    {
        return response($binary, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => 'inline; filename="' . $filename . '"',
            'Cache-Control'       => 'private, no-store',
        ]);
    }

    /**
     * @param  array<int, array{id: int, label: string, reasons: array<int, string>}>  $problems
     */
    private function firstReasons(array $problems): string
    {
        $out = [];
        foreach (array_slice($problems, 0, 3) as $p) {
            $out[] = $p['label'] . ': ' . implode(' ', $p['reasons']);
        }

        return implode(' ', $out);
    }
}
