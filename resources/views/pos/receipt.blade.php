<!doctype html>
<html lang="en"><head><meta charset="utf-8"><title>{{ $sale->doc_no }}</title>
<style>
  @page { margin: 0 }
  body { font: 12px/1.35 monospace; width: {{ (int) $width === 58 ? '54mm' : '76mm' }}; margin: 2mm; color:#000 }
  .c { text-align:center } .r { text-align:right } hr { border:0; border-top:1px dashed #000 }
  table { width:100%; border-collapse:collapse } td { padding:1px 0; vertical-align:top }
</style></head><body onload="window.print()">
<div class="c">@if($brand['logo_path'])<img src="{{ asset('storage/'.$brand['logo_path']) }}" style="max-width:30mm"><br>@endif<b>{{ $brand['app_name'] }}</b><br>{{ $sale->branch?->name }}</div>
@if($duplicate)<div class="c"><b>** DUPLICATE COPY **</b></div>@endif
<hr>{{ $sale->doc_no }}<br>{{ $sale->doc_date->format($brand['date_format']) }}<hr>
<table>
@foreach($sale->lines as $l)
  <tr><td colspan="3">{{ $l->variation->product->name }}</td></tr>
  <tr><td>{{ rtrim(rtrim($l->qty,'0'),'.') }} x {{ number_format($l->unit_price,2) }}</td><td></td><td class="r">{{ number_format($l->line_total,2) }}</td></tr>
@endforeach
</table><hr>
<table>
  <tr><td>Subtotal</td><td class="r">{{ number_format($sale->gross,2) }}</td></tr>
  <tr><td>Discount</td><td class="r">-{{ number_format($sale->discount,2) }}</td></tr>
  <tr><td>VAT</td><td class="r">{{ number_format($sale->tax,2) }}</td></tr>
  <tr><td><b>Total</b></td><td class="r"><b>{{ number_format($sale->net_total,(int)$brand['decimals']) }}</b></td></tr>
  <tr><td>Paid</td><td class="r">{{ number_format($sale->settled,2) }}</td></tr>
  <tr><td>Due</td><td class="r">{{ number_format($sale->balance_due,2) }}</td></tr>
</table>
<hr><div class="c">{{ $brand['receipt_footer'] }}</div>
</body></html>
