<!doctype html>
<html lang="en"><head>
<meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="csrf-token" content="{{ csrf_token() }}"><title>{{ $brand['app_name'] }} POS</title>
<link rel="manifest" href="/manifest.webmanifest"><meta name="theme-color" content="{{ $brand['primary'] }}">
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet">
@brandcss
<style>#results .list-group-item{cursor:pointer}.unsynced{background:#fff3cd}</style></head>
<body >
<div class="container-fluid py-2">
 <div class="d-flex justify-content-between align-items-center mb-2">
  <h5 class="m-0">{{ $brand['app_name'] }} POS <span id="net" class="badge bg-success">online</span></h5>
  <div><button class="btn btn-sm btn-outline-secondary" id="hold">Hold</button>
       <button class="btn btn-sm btn-outline-secondary" id="resume">Resume</button>
       <a class="btn btn-sm btn-outline-warning" href="#" id="syncBtn">Unsynced: <span id="pending">0</span></a></div>
 </div>
 <div class="row g-3">
  <div class="col-lg-5">
   <input id="q" class="form-control form-control-lg" placeholder="Scan barcode or type product name" autofocus autocomplete="off">
   <div id="results" class="list-group mt-1"></div>
  </div>
  <div class="col-lg-7">
   <table class="table table-sm bg-white" id="cart"><thead><tr><th>Item</th><th width="90">Qty</th><th width="110">Price</th><th>Total</th><th>Service</th><th></th></tr></thead><tbody></tbody></table>
   <div class="row g-2">
    <div class="col-md-6"><select id="customer" class="form-select"><option value="">Walk-in customer</option></select></div>
    <div class="col-md-3"><input id="discount" type="number" min="0" step="0.01" class="form-control" placeholder="Discount"></div>
    <div class="col-md-3"><input id="advance" type="number" min="0" step="0.01" class="form-control" placeholder="Use advance"></div>
   </div>
   <div id="pays" class="mt-2"></div>
   <button class="btn btn-sm btn-link" id="addPay">+ add payment</button>
   <div class="border rounded p-2 mt-2 bg-white">
    <div class="form-check form-switch"><input class="form-check-input" type="checkbox" id="emiOn"><label class="form-check-label" for="emiOn">Pay the due by EMI (installments)</label></div>
    <div id="emiBox" class="row g-2 mt-1 d-none">
     <div class="col-md-2"><label class="form-label small mb-0">Installments</label><input id="emiN" type="number" min="2" max="120" value="6" class="form-control form-control-sm"></div>
     <div class="col-md-2"><label class="form-label small mb-0">Interest % / year</label><input id="emiRate" type="number" min="0" step="0.01" value="0" class="form-control form-control-sm"></div>
     <div class="col-md-2"><label class="form-label small mb-0">Interest type</label><select id="emiType" class="form-select form-select-sm"><option value="flat">Flat</option><option value="reducing">Reducing balance</option></select></div>
     <div class="col-md-2"><label class="form-label small mb-0">Every (months)</label><input id="emiGap" type="number" min="1" max="12" value="1" class="form-control form-control-sm"></div>
     <div class="col-md-2"><label class="form-label small mb-0">First due date</label><input id="emiFirst" type="date" class="form-control form-control-sm"></div>
     <div class="col-md-2"><label class="form-label small mb-0">Bank / account</label><select id="emiBank" class="form-select form-select-sm"></select></div>
     <div class="col-12"><button type="button" class="btn btn-sm btn-outline-primary" id="emiPreview">Show schedule &amp; interest</button> <span id="emiSummary" class="small ms-2"></span></div>
     <div class="col-12"><div id="emiTable" class="small"></div></div>
    </div>
   </div>
   <div class="d-flex justify-content-between align-items-center mt-2">
    <h4>Total: <span id="grand">0.00</span></h4><button class="btn btn-primary btn-lg" id="pay">Complete sale</button>
   </div>
   <div id="msg" class="text-danger small"></div>
  </div>
 </div>
</div>
<script>window.POS = {accounts: @json(\App\Models\Account::where('is_cash_or_bank', true)->get(['id','name'])),
  customers: @json(\App\Models\Customer::where('is_active', true)->get(['id','name','phone'])),
  warehouse_id: {{ (int) (\App\Models\Warehouse::where('branch_id', auth()->user()->branch_id)->value('id') ?? 0) }}};</script>
<script src="https://cdn.jsdelivr.net/npm/jquery@3.7.1/dist/jquery.min.js"></script>
<script src="/js/pos.js"></script>
</body></html>
