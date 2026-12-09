<?php

namespace App\Http\Controllers;

use App\Models\Service;
use Illuminate\Http\Request;

class ServiceBoardController extends Controller
{
    public function summary()
    {
        $this->authorize('service.manage');
        return [
            'active' => Service::where('status', 'active')->count(),
            'expiring_soon' => Service::expiringWithin(30)->count(),
            'expired' => Service::where('status', 'expired')->count(),
            'pending' => Service::where('status', 'pending')->count(),
            'completed' => Service::where('status', 'completed')->count(),
        ];
    }

    /** Search by invoice, customer name, phone or serial. */
    public function search(Request $r)
    {
        $this->authorize('service.manage');
        $q = trim((string) $r->query('q'));
        return Service::with(['sale:id,doc_no', 'customer:id,name,phone'])
            ->when($q, fn ($s) => $s->where(fn ($w) => $w->where('serial_no', 'like', "%{$q}%")
                ->orWhereHas('sale', fn ($x) => $x->where('doc_no', 'like', "%{$q}%"))
                ->orWhereHas('customer', fn ($x) => $x->where('name', 'like', "%{$q}%")->orWhere('phone', 'like', "%{$q}%"))))
            ->latest('expires_on')->paginate(25);
    }
}
