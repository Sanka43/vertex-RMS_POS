<?php

namespace App\Modules\Customers;

use App\Core\Audit\Audit;
use App\Core\Http\ApiResponse;
use App\Core\Http\RuleViolation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Preferences and notes on a customer: allergies, favourite items, seating, tags, free text (docs/m12-spec.md §a). */
class CustomerNoteController
{
    public function __construct(private CustomerService $customers) {}

    private function present(CustomerNote $n): array
    {
        return ['id' => $n->id, 'kind' => $n->kind, 'body' => $n->body, 'created_by' => $n->created_by, 'created_at' => $n->created_at?->toIso8601String()];
    }

    public function index(Request $request, string $customer): JsonResponse
    {
        $c = $this->customers->find($request->user(), 'customers.view', $customer);

        return ApiResponse::ok(CustomerNote::query()->where('customer_id', $c->id)->orderBy('kind')->orderBy('created_at')->get()
            ->map(fn (CustomerNote $n) => $this->present($n))->all());
    }

    public function store(Request $request, string $customer): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', 'in:'.implode(',', CustomerNote::KINDS)], 'body' => ['required', 'string', 'max:500', 'regex:/\S/']]);
        $n = DB::connection('tenant')->transaction(function () use ($request, $customer, $data) {
            $c = $this->customers->find($request->user(), 'customers.manage', $customer, true);
            if ($c->isAnonymised()) {
                throw new RuleViolation('customer_anonymised', 'This customer was anonymised and cannot be changed.', 409);
            }
            $n = CustomerNote::create(['business_id' => $c->business_id, 'customer_id' => $c->id, 'kind' => $data['kind'],
                'body' => trim($data['body']), 'created_by' => $request->user()->id]);
            Audit::record('customer.note_added', $c, null, ['note_id' => $n->id, 'kind' => $n->kind]); // body stays out of the log

            return $n;
        });

        return ApiResponse::ok($this->present($n), 'Note added', 201);
    }

    public function destroy(Request $request, string $customer, string $note): JsonResponse
    {
        DB::connection('tenant')->transaction(function () use ($request, $customer, $note) {
            $c = $this->customers->find($request->user(), 'customers.manage', $customer, true);
            $n = CustomerNote::query()->where('customer_id', $c->id)->findOrFail($note);
            $n->delete();
            Audit::record('customer.note_removed', $c, ['note_id' => $n->id, 'kind' => $n->kind], null);
        });

        return ApiResponse::ok(null, 'Note removed');
    }
}
