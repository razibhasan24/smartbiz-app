<!doctype html><html><head><meta charset="utf-8"><title>{{ $title }}</title>
<link href="https://cdn.jsdelivr.net/npm/bootstrap@5.3.3/dist/css/bootstrap.min.css" rel="stylesheet"></head>
<body class="p-3"><h4>{{ $title }}</h4>
<form class="row g-2 mb-3"><div class="col-auto"><input type="date" name="from" value="{{ $from }}" class="form-control"></div>
<div class="col-auto"><input type="date" name="to" value="{{ $to }}" class="form-control"></div><div class="col-auto"><button class="btn btn-primary">Run</button></div></form>
@php $rows = is_array($data) ? ($data['rows'] ?? $data['lines'] ?? null) : $data; @endphp
@if($rows instanceof \Illuminate\Support\Collection && $rows->isNotEmpty())
<table class="table table-sm table-striped"><thead><tr>@foreach((array) $rows->first() as $k => $_)<th>{{ ucfirst(str_replace('_',' ',$k)) }}</th>@endforeach</tr></thead>
<tbody>@foreach($rows as $row)<tr>@foreach((array) $row as $cell)<td>{{ is_numeric($cell) ? number_format($cell,2) : $cell }}</td>@endforeach</tr>@endforeach</tbody></table>
@endif
@if(is_array($data))<pre class="small text-muted">{{ json_encode(collect($data)->except(['rows','lines'])->all(), JSON_PRETTY_PRINT) }}</pre>@endif
</body></html>
