<!doctype html><html><head><meta charset="utf-8"><title>Labels</title>
<script src="https://cdn.jsdelivr.net/npm/jsbarcode@3.11.6/dist/JsBarcode.all.min.js"></script>
<style>.grid{display:flex;flex-wrap:wrap}.lb{width:50mm;height:25mm;border:1px dotted #aaa;padding:1mm;text-align:center;font:10px sans-serif;box-sizing:border-box;overflow:hidden}svg{width:46mm;height:13mm}</style></head>
<body onload="document.querySelectorAll('svg.bc').forEach(s=>JsBarcode(s,'{{ $code }}',{height:30,fontSize:10,margin:0}));window.print()">
<div class="grid">@for($i=0;$i<$copies;$i++)
<div class="lb">{{ \Illuminate\Support\Str::limit($variation->product->name,28) }}<br><svg class="bc"></svg><br>{{ number_format($variation->retail_price,2) }}</div>
@endfor</div></body></html>
