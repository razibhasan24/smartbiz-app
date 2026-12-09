@extends('layouts.app')
@section('title', 'Branding & Configuration')
@section('content')
<h4>Branding &amp; Configuration</h4>
@if(session('ok'))<div class="alert alert-success py-2">{{ session('ok') }}</div>@endif
@if($errors->any())<div class="alert alert-danger py-2">{{ $errors->first() }}</div>@endif
<form method="post" action="{{ route('settings.brand.update') }}" enctype="multipart/form-data" class="row g-3" id="brandForm">@csrf
  <div class="col-md-4"><label class="form-label">Software / project name</label><input name="app_name" class="form-control" value="{{ old('app_name', $values['app_name']) }}" required></div>
  <div class="col-md-4"><label class="form-label">Tagline</label><input name="tagline" class="form-control" value="{{ old('tagline', $values['tagline']) }}"></div>
  <div class="col-md-4"><label class="form-label">Logo</label><input type="file" name="logo" accept="image/*" class="form-control"></div>
  @foreach(['primary'=>'Primary color','secondary'=>'Secondary','accent'=>'Accent (success)','sidebar_bg'=>'Top bar / sidebar','body_bg'=>'Page background','text'=>'Text color'] as $k=>$label)
  <div class="col-6 col-md-2"><label class="form-label">{{ $label }}</label><input type="color" name="{{ $k }}" class="form-control form-control-color w-100 live" data-var="{{ $k }}" value="{{ old($k, $values[$k]) }}"></div>
  @endforeach
  <div class="col-md-4"><label class="form-label">Font family</label><input name="font" class="form-control" value="{{ old('font', $values['font']) }}"></div>
  <div class="col-md-2"><label class="form-label">Corner radius</label><input name="radius" class="form-control" value="{{ old('radius', $values['radius']) }}"></div>
  <div class="col-md-2"><label class="form-label">Currency symbol</label><input name="currency_symbol" class="form-control" value="{{ old('currency_symbol', $values['currency_symbol']) }}"></div>
  <div class="col-md-2"><label class="form-label">Currency code</label><input name="currency_code" class="form-control" value="{{ old('currency_code', $values['currency_code']) }}"></div>
  <div class="col-md-2"><label class="form-label">Decimals</label><select name="decimals" class="form-select">@foreach([0,1,2,3,4] as $d)<option @selected($values['decimals']==$d)>{{ $d }}</option>@endforeach</select></div>
  <div class="col-md-3"><label class="form-label">Date format</label><select name="date_format" class="form-select">@foreach(['d-m-Y','Y-m-d','m/d/Y','d M Y'] as $f)<option @selected($values['date_format']==$f)>{{ $f }}</option>@endforeach</select></div>
  <div class="col-md-3"><label class="form-label">Sale invoice prefix</label><input name="invoice_prefix_sale" class="form-control" value="{{ old('invoice_prefix_sale', $values['invoice_prefix_sale']) }}"></div>
  <div class="col-md-3"><label class="form-label">Purchase prefix</label><input name="invoice_prefix_purchase" class="form-control" value="{{ old('invoice_prefix_purchase', $values['invoice_prefix_purchase']) }}"></div>
  <div class="col-md-3"><label class="form-label">Receipt footer</label><input name="receipt_footer" class="form-control" value="{{ old('receipt_footer', $values['receipt_footer']) }}"></div>
  <div class="col-12"><button class="btn btn-primary">Save</button>
    <button class="btn btn-outline-secondary" form="resetForm">Restore defaults</button></div>
</form>
<form id="resetForm" method="post" action="{{ route('settings.brand.reset') }}">@csrf</form>
@push('scripts')
<script>/* live preview while picking colors */
const map={primary:'--brand-primary',secondary:'--brand-secondary',accent:'--brand-accent',sidebar_bg:'--brand-sidebar',body_bg:'--brand-bg',text:'--brand-text'};
document.querySelectorAll('.live').forEach(i=>i.addEventListener('input',()=>{document.documentElement.style.setProperty(map[i.dataset.var],i.value);
 if(i.dataset.var==='body_bg')document.documentElement.style.setProperty('--bs-body-bg',i.value);}));</script>
@endpush
@endsection
