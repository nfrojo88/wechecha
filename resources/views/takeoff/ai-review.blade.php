@extends('layouts.app')

@section('title', 'Review AI Takeoff — ' . $takeoff->title)

@push('styles')
<style>
    .ai-table { font-size: 12px; }
    .ai-table th { background: #1e293b; color: #fff; font-weight: 600; white-space: nowrap; font-size: 11px; }
    .ai-table td { vertical-align: middle; padding: 3px 4px; }
    .ai-table input, .ai-table select {
        border: 1px solid #d1d5db; border-radius: 4px; padding: 3px 5px; font-size: 12px; width: 100%; background: #fff;
    }
    .ai-table input.num { text-align: right; }
    .ai-table tr.excluded td { opacity: .4; }
    .ai-table tr.is-header td { background: #eff6ff; }
    .ai-sec-hdr td { background: linear-gradient(90deg,#1e293b 0%,#1e3a5f 100%); color: #fff; }
    .ai-sec-hdr input { background: rgba(255,255,255,.1); color: #fff; border-color: #475569; font-weight: 700; }
    .ai-note { color: #b45309; font-size: 11px; }
    .sec-total { color: #7dd3fc; font-weight: 700; }
</style>
@endpush

@section('content')
<div class="container-fluid">

    <div class="d-sm-flex align-items-center justify-content-between mb-3">
        <div>
            <h1 class="h4 mb-0 fw-bold">
                <i class="fa-solid fa-wand-magic-sparkles text-primary me-2"></i>Review AI Takeoff
            </h1>
            <p class="text-muted small mb-0 mt-1">
                Sheet: <strong>{{ $takeoff->title }}</strong>
                &nbsp;|&nbsp; Drawing: <strong>{{ $result['file_name'] ?? '—' }}</strong>
            </p>
        </div>
        <a href="{{ route('takeoff.show', $takeoff) }}" class="btn btn-secondary btn-sm shadow-sm mt-2 mt-sm-0">
            <i class="fa-solid fa-arrow-left me-1"></i> Cancel
        </a>
    </div>

    @if(session('error'))
        <div class="alert alert-danger py-2">{{ session('error') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger py-2 small">
            @foreach($errors->all() as $e)<div>{{ $e }}</div>@endforeach
        </div>
    @endif

    <div class="alert alert-warning small py-2">
        <i class="fa-solid fa-triangle-exclamation me-1"></i>
        AI quantities are a <strong>first draft</strong>. Check every row against the drawing before importing.
        Rows with a note in orange are estimates. Untick a row to skip it.
    </div>

    <div class="row g-3 mb-3">
        <div class="col-lg-6">
            <div class="card shadow-sm h-100">
                <div class="card-header py-2 small fw-bold">What Claude read</div>
                <div class="card-body small">
                    <p class="mb-2">{{ $result['drawing_summary'] }}</p>
                    @if($result['scale_notes'])
                        <p class="mb-0 text-muted"><strong>Scale / units:</strong> {{ $result['scale_notes'] }}</p>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card shadow-sm h-100">
                <div class="card-header py-2 small fw-bold">Assumptions ({{ count($result['assumptions']) }})</div>
                <div class="card-body small" style="max-height:180px; overflow:auto;">
                    @forelse($result['assumptions'] as $a)
                        <div class="ai-note mb-1">• {{ $a }}</div>
                    @empty
                        <span class="text-muted">None.</span>
                    @endforelse
                </div>
            </div>
        </div>
    </div>

    <form method="POST" action="{{ route('takeoff.ai.import', [$takeoff, $token]) }}" id="aiImportForm">
        @csrf
        <input type="hidden" name="payload" id="aiPayload">

        <div class="card shadow-sm">
            <div class="table-responsive">
                <table class="table table-bordered table-sm mb-0 ai-table" id="aiTable">
                    <thead>
                        <tr>
                            <th style="width:28px;"><input type="checkbox" id="toggleAll" checked title="Select all"></th>
                            <th style="width:28px;" title="Header row">H</th>
                            <th style="min-width:220px;">Element / Location</th>
                            @if($isRebar)
                                <th style="width:70px;">Dia (mm)</th>
                                <th style="width:90px;">Bar Length (m)</th>
                                <th style="width:75px;">No. of Bars</th>
                                <th style="width:75px;">Members</th>
                            @else
                                <th style="width:95px;">Length (m)</th>
                                <th style="width:95px;">Width (m)</th>
                                <th style="width:95px;">Height (m)</th>
                                <th style="width:75px;">Count</th>
                            @endif
                            <th style="width:100px;">Quantity</th>
                            <th style="width:70px;">Unit</th>
                            <th style="width:90px;">Unit Rate</th>
                            <th style="min-width:160px;">AI Note</th>
                        </tr>
                    </thead>
                    <tbody>
                    @foreach($result['sections'] as $si => $section)
                        <tr class="ai-sec-hdr" data-section="{{ $si }}">
                            <td colspan="7">
                                <input type="text" class="sec-name" value="{{ $section['name'] }}" required>
                            </td>
                            <td class="text-end sec-total" data-sec-total="{{ $si }}"></td>
                            <td colspan="3"></td>
                        </tr>
                        @foreach($section['items'] as $item)
                            <tr class="ai-row {{ $item['is_header'] ? 'is-header' : '' }}" data-section="{{ $si }}">
                                <td class="text-center"><input type="checkbox" class="f-include" checked></td>
                                <td class="text-center"><input type="checkbox" class="f-header" @checked($item['is_header'])></td>
                                <td><input type="text" class="f-element" value="{{ $item['element'] }}" required></td>
                                @if($isRebar)
                                    <td>
                                        <select class="f-bar_dia">
                                            @foreach([6,8,10,12,14,16,20,22,25,28,32,36,40] as $d)
                                                <option value="{{ $d }}" @selected((int) $item['bar_dia'] === $d)>Ø{{ $d }}</option>
                                            @endforeach
                                        </select>
                                    </td>
                                    <td><input type="number" step="0.001" min="0" class="num f-bar_length calc" value="{{ $item['bar_length'] }}"></td>
                                    <td><input type="number" step="1" min="0" class="num f-no_of_bar calc" value="{{ $item['no_of_bar'] }}"></td>
                                    <td><input type="text" class="num f-count calc" value="{{ $item['count'] }}"></td>
                                @else
                                    <td><input type="text" class="num f-length calc" value="{{ $item['length'] }}"></td>
                                    <td><input type="text" class="num f-width calc" value="{{ $item['width'] }}"></td>
                                    <td><input type="text" class="num f-height calc" value="{{ $item['height'] }}"></td>
                                    <td><input type="text" class="num f-count calc" value="{{ $item['count'] }}"></td>
                                @endif
                                <td><input type="number" step="0.001" min="0" class="num f-quantity fw-bold" value="{{ $item['quantity'] }}"></td>
                                <td>
                                    <select class="f-unit">
                                        @foreach($units as $u)
                                            <option value="{{ $u }}" @selected($item['unit'] === $u)>{{ $u }}</option>
                                        @endforeach
                                    </select>
                                </td>
                                <td><input type="number" step="0.01" min="0" class="num f-unit_rate" placeholder="—"></td>
                                <td class="ai-note">{{ $item['notes'] }}</td>
                            </tr>
                        @endforeach
                    @endforeach
                    </tbody>
                </table>
            </div>
            <div class="card-footer d-flex justify-content-between align-items-center">
                <span class="small text-muted"><span id="selCount"></span> row(s) selected</span>
                <button type="submit" class="btn btn-success btn-sm">
                    <i class="fa-solid fa-file-import me-1"></i> Import into Takeoff Sheet
                </button>
            </div>
        </div>
    </form>
</div>
@endsection

@push('scripts')
<script>
(function () {
    const isRebar = @json($isRebar);
    const table = document.getElementById('aiTable');

    // Safe arithmetic evaluator (numbers, + - * / and parentheses).
    function evalExpr(s) {
        s = String(s ?? '').replace(/\s+/g, '');
        if (s === '') return null;
        if (!/^[0-9.+\-*\/()]+$/.test(s)) return null;
        try { const v = Function('"use strict";return (' + s + ')')(); return isFinite(v) ? v : null; }
        catch (e) { return null; }
    }
    const val = (row, cls) => row.querySelector('.' + cls)?.value ?? '';

    function recalc(row) {
        if (row.querySelector('.f-header').checked) return;
        const count = evalExpr(val(row, 'f-count')) ?? 1;
        let q = null;
        if (isRebar) {
            const d = parseFloat(val(row, 'f-bar_dia')) || 0;
            const L = parseFloat(val(row, 'f-bar_length')) || 0;
            const n = parseFloat(val(row, 'f-no_of_bar')) || 0;
            if (d && L && n) q = L * n * count * d * d / 162;
        } else {
            const f = ['f-length', 'f-width', 'f-height'].map(c => evalExpr(val(row, c))).filter(v => v !== null);
            if (f.length) q = f.reduce((a, b) => a * b, 1) * count;
        }
        if (q !== null) row.querySelector('.f-quantity').value = q.toFixed(3);
    }

    function totals() {
        const sums = {}, units = {};
        let sel = 0;
        table.querySelectorAll('tr.ai-row').forEach(r => {
            const inc = r.querySelector('.f-include').checked;
            r.classList.toggle('excluded', !inc);
            r.classList.toggle('is-header', r.querySelector('.f-header').checked);
            if (!inc) return;
            sel++;
            if (r.querySelector('.f-header').checked) return;
            const s = r.dataset.section, u = val(r, 'f-unit');
            sums[s] = sums[s] || {};
            sums[s][u] = (sums[s][u] || 0) + (parseFloat(val(r, 'f-quantity')) || 0);
        });
        table.querySelectorAll('[data-sec-total]').forEach(td => {
            const s = sums[td.dataset.secTotal] || {};
            td.textContent = Object.entries(s).map(([u, v]) => v.toFixed(2) + ' ' + u).join(' + ');
        });
        document.getElementById('selCount').textContent = sel;
    }

    table.addEventListener('input', e => {
        if (e.target.classList.contains('calc') || e.target.classList.contains('f-bar_dia')) recalc(e.target.closest('tr'));
        totals();
    });
    table.addEventListener('change', e => {
        if (e.target.classList.contains('f-bar_dia')) recalc(e.target.closest('tr'));
        totals();
    });
    document.getElementById('toggleAll').addEventListener('change', e => {
        table.querySelectorAll('.f-include').forEach(c => c.checked = e.target.checked);
        totals();
    });

    document.getElementById('aiImportForm').addEventListener('submit', e => {
        const sections = [];
        table.querySelectorAll('tr.ai-sec-hdr').forEach(h => {
            const si = h.dataset.section;
            const items = [];
            table.querySelectorAll('tr.ai-row[data-section="' + si + '"]').forEach(r => {
                items.push({
                    include: r.querySelector('.f-include').checked ? 1 : 0,
                    is_header: r.querySelector('.f-header').checked ? 1 : 0,
                    element: val(r, 'f-element'),
                    length: val(r, 'f-length'),
                    width: val(r, 'f-width'),
                    height: val(r, 'f-height'),
                    count: val(r, 'f-count'),
                    bar_dia: val(r, 'f-bar_dia') || null,
                    bar_length: val(r, 'f-bar_length') || null,
                    no_of_bar: val(r, 'f-no_of_bar') || null,
                    quantity: val(r, 'f-quantity') || 0,
                    unit: val(r, 'f-unit'),
                    unit_rate: val(r, 'f-unit_rate') || null,
                });
            });
            sections.push({ name: h.querySelector('.sec-name').value, items });
        });
        if (!sections.some(s => s.items.some(i => i.include))) {
            e.preventDefault();
            alert('Select at least one row to import.');
            return;
        }
        document.getElementById('aiPayload').value = JSON.stringify(sections);
    });

    totals();
})();
</script>
@endpush
