<?php

namespace App\Modules\Pos;

use App\Core\Http\ApiResponse;
use App\Modules\Business\Branch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Split bill by item or by seat (docs/m10c-spec.md §c2), and line seats. */
class SplitController
{
    public function __construct(private PosService $pos, private Presenter $present, private SplitService $splits) {}

    /** POST /branches/{branch}/bills/{bill}/split {version, mode: item|seat, parts?} */
    public function store(Request $request, Branch $branch, string $bill): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.manage', $branch);
        $data = $request->validate([
            'version' => ['required', 'integer'],
            'mode' => ['required', Rule::in(['item', 'seat'])],
            'parts' => ['required_if:mode,item', 'prohibited_unless:mode,item', 'array', 'min:2', 'max:'.SplitService::MAX_PARTS],
            'parts.*.label' => ['nullable', 'string', 'max:40'],
            'parts.*.lines' => ['required_with:parts', 'array', 'min:1', 'max:500'],
            'parts.*.lines.*.bill_line_id' => ['required', 'uuid'],
            'parts.*.lines.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999', 'decimal:0,3'],
        ]);

        $model = PosService::db()->transaction(function () use ($request, $branch, $bill, $data) {
            // Lock order before bill, the same order every other bill write uses.
            $order = $this->pos->lockOrder($branch, BillController::findBill($branch, $bill)->order_id, $data['version']);
            $model = BillController::findBill($branch, $bill, true);
            $data['mode'] === 'seat'
                ? $this->splits->bySeat($model, $order, $request->user())
                : $this->splits->byItem($model, $order, $data['parts'], $request->user());

            return $model;
        });

        return ApiResponse::ok($this->present->bill($model->refresh()), 'Bill split', 201);
    }

    /** DELETE /branches/{branch}/bills/{bill}/split {version}: undo a split with no payments. */
    public function destroy(Request $request, Branch $branch, string $bill): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.manage', $branch);
        $data = $request->validate(['version' => ['required', 'integer']]);

        $model = PosService::db()->transaction(function () use ($request, $branch, $bill, $data) {
            $order = $this->pos->lockOrder($branch, BillController::findBill($branch, $bill)->order_id, $data['version']);
            $model = BillController::findBill($branch, $bill, true);
            $this->splits->undo($model, $order, $request->user());

            return $model;
        });

        return ApiResponse::ok($this->present->bill($model->refresh()), 'Split undone');
    }

    /** PATCH /branches/{branch}/orders/{order}/lines/{line}/seat {version, seat_no|null}: open orders only. */
    public function seat(Request $request, Branch $branch, string $order, string $line): JsonResponse
    {
        $this->pos->authorize($request->user(), 'orders.manage', $branch);
        $data = $request->validate(['version' => ['required', 'integer'], 'seat_no' => ['present', 'nullable', 'integer', 'between:1,99']]);

        $model = PosService::db()->transaction(function () use ($branch, $order, $line, $data) {
            $model = $this->pos->lockOrder($branch, $order, $data['version']);
            $this->pos->requireStatus($model, ['open'], 'order_not_open', 'Seats can only be changed on an open order.');
            $row = $model->lines()->lockForUpdate()->findOrFail($line);
            $row->seat_no = $data['seat_no'];
            $row->save();
            $this->pos->saveOrder($model, 'line_seat_changed');

            return $model;
        });

        return ApiResponse::ok($this->present->order($model->refresh()), 'Seat updated');
    }
}
