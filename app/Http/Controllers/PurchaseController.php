<?php

namespace App\Http\Controllers;

use App\Http\Requests\PurchaseRequest;
use App\Models\Purchase;
use App\Services\Trade\PurchaseDesk;
use DomainException;
use Illuminate\Http\Request;

class PurchaseController extends Controller
{
    public function __construct(private PurchaseDesk $desk) {}

    public function store(PurchaseRequest $r)
    {
        try {
            $p = $this->desk->create($r->validated() + ['branch_id' => $r->user()->branch_id], $r->validated()['lines']);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['id' => $p->id, 'doc_no' => $p->doc_no, 'status' => $p->status->value], 201);
    }

    public function approve(Purchase $purchase)
    {
        $this->authorize('purchase.approve');
        try {
            $this->desk->approve($purchase);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['ok' => true]);
    }

    public function cancel(Request $r, Purchase $purchase)
    {
        $this->authorize('purchase.cancel');
        $r->validate(['reason' => 'required|string|max:200']);
        try {
            $this->desk->cancel($purchase, $r->reason);
        } catch (DomainException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        return response()->json(['ok' => true]);
    }
}
