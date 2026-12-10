@extends('layouts.app')
@section('title', 'Invoice Based Report')
@section('content')

@php
    $exportQuery = array_filter([
        'from' => $filters['from'],
        'to'   => $filters['to'],
        'sort' => $filters['sort'],
    ], fn ($v) => $v !== null);
@endphp

<div class="flex items-center gap-3 mb-7">
    <a href="{{ route('reports.index') }}" class="text-[#0066CC] hover:underline text-sm">Reports</a>
    <span class="text-[#86868B]">/</span>
    <span class="text-[#1D1D1F] text-sm font-medium">Invoice Based Report</span>
</div>

<div class="flex flex-col sm:flex-row sm:items-start sm:justify-between gap-4 mb-6">
    <div>
        <h1 class="text-2xl font-semibold tracking-tight text-[#1D1D1F]">Invoice Based Report</h1>
        <p class="text-[#6E6E73] text-sm mt-1">All catalogues · every order by order number, with quantity, rate and total bill</p>
    </div>
    <div class="flex items-center gap-2">
        <a href="{{ route('reports.invoice-based.excel', $exportQuery) }}"
           class="flex items-center gap-2 px-4 py-2 rounded-full bg-green-600 hover:bg-green-700 text-white text-sm font-medium transition-colors">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                <path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/>
            </svg>
            Download Excel
        </a>
        <a href="{{ route('reports.invoice-based.pdf', $exportQuery) }}"
           class="btn-secondary flex items-center gap-2">
            <svg class="w-4 h-4" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="1.5">
                <path stroke-linecap="round" stroke-linejoin="round" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/>
            </svg>
            Download PDF
        </a>
    </div>
</div>

{{-- Filters --}}
<form method="GET" action="{{ route('reports.invoice-based') }}" class="card p-4 mb-6">
    <div class="flex flex-wrap items-end gap-3">
        <div>
            <label for="from" class="block text-xs font-medium text-[#6E6E73] mb-1">From Order #</label>
            <input type="number" id="from" name="from" min="0" value="{{ $filters['from'] }}" placeholder="e.g. 1005700"
                   class="apple-input text-sm rounded-lg border border-[#D2D2D7] px-3 py-2 w-44 focus:outline-none focus:ring-2 focus:ring-[#0071E3]">
        </div>
        <div>
            <label for="to" class="block text-xs font-medium text-[#6E6E73] mb-1">To Order #</label>
            <input type="number" id="to" name="to" min="0" value="{{ $filters['to'] }}" placeholder="e.g. 1005850"
                   class="apple-input text-sm rounded-lg border border-[#D2D2D7] px-3 py-2 w-44 focus:outline-none focus:ring-2 focus:ring-[#0071E3]">
        </div>
        <div>
            <label for="sort" class="block text-xs font-medium text-[#6E6E73] mb-1">Sort</label>
            <select id="sort" name="sort"
                    class="apple-input text-sm rounded-lg border border-[#D2D2D7] px-3 py-2 focus:outline-none focus:ring-2 focus:ring-[#0071E3]">
                <option value="asc"  {{ $filters['sort'] === 'asc'  ? 'selected' : '' }}>Ascending</option>
                <option value="desc" {{ $filters['sort'] === 'desc' ? 'selected' : '' }}>Descending</option>
            </select>
        </div>
        <div class="flex items-center gap-2">
            <button type="submit" class="btn-primary">Apply</button>
            <a href="{{ route('reports.invoice-based') }}" class="btn-secondary">Reset</a>
        </div>
    </div>
    @if($errors->any())
        <p class="text-red-600 text-xs mt-3">{{ $errors->first() }}</p>
    @endif
</form>

<div class="card overflow-hidden">
    <div class="px-5 py-4 border-b border-[#E8E8ED] flex items-center justify-between">
        <h2 class="font-semibold text-[#1D1D1F]">
            All catalogues
            @if($filters['from'] !== null || $filters['to'] !== null)
                <span class="text-[#6E6E73] font-normal text-sm">
                    · Order # {{ $filters['from'] ?? 'start' }} to {{ $filters['to'] ?? 'latest' }}
                </span>
            @endif
        </h2>
        <span class="text-[#6E6E73] text-sm">
            @if($rows->total())
                Showing {{ $rows->firstItem() }}–{{ $rows->lastItem() }} of {{ $rows->total() }}
            @endif
        </span>
    </div>
    <div class="overflow-x-auto">
        <table class="w-full apple-table">
            <thead>
                <tr>
                    <th class="text-left">Sr#</th>
                    <th class="text-left">Order #</th>
                    <th class="text-left">Order Date</th>
                    <th class="text-left">Volume Name</th>
                    <th class="text-left">Customer</th>
                    <th class="text-left">City</th>
                    <th class="text-right">Total Qty Suits</th>
                    <th class="text-right">Rate</th>
                    <th class="text-right">Total Bill</th>
                </tr>
            </thead>
            <tbody>
                @forelse($rows as $row)
                <tr class="{{ $row->cancelled ? 'bg-red-50/40' : '' }}">
                    <td class="text-[#86868B] text-xs">{{ $rows->firstItem() + $loop->index }}</td>
                    <td class="font-medium whitespace-nowrap">
                        <a href="{{ route('orders.show', $row->id) }}" class="text-[#0066CC] hover:underline">{{ $row->order_number }}</a>
                        @if($row->cancelled)
                            <span class="badge bg-red-100 text-red-700 ml-1">Cancelled</span>
                        @endif
                    </td>
                    <td class="text-[#6E6E73] whitespace-nowrap">{{ $row->order_date->format('d M Y') }}</td>
                    <td class="text-[#6E6E73]">{{ $row->catalogue_name }}</td>
                    <td class="font-medium">{{ $row->customer_name }}</td>
                    <td class="text-[#6E6E73]">{{ $row->city }}</td>
                    <td class="text-right">{{ number_format($row->qty) }}</td>
                    <td class="text-right text-[#6E6E73]">{{ $row->rate !== null ? number_format($row->rate) : '—' }}</td>
                    <td class="text-right font-medium">{{ number_format($row->bill, 0) }}</td>
                </tr>
                @empty
                <tr><td colspan="9" class="text-center text-[#86868B] py-12">No orders found for this range.</td></tr>
                @endforelse
            </tbody>
            @if($rows->total())
            <tfoot>
                <tr class="border-t-2 border-[#E8E8ED] bg-[#F5F5F7]">
                    <td class="px-5 py-3 font-semibold text-sm" colspan="6">
                        {{ 'TOTAL (' . number_format($totals->orders) . ' ' . Str::plural('order', $totals->orders) . ($totals->cancelled ? ', ' . $totals->cancelled . ' cancelled' : '') . ')' }}
                    </td>
                    <td class="px-5 py-3 text-right font-bold text-sm">{{ number_format($totals->qty) }}</td>
                    <td class="px-5 py-3"></td>
                    <td class="px-5 py-3 text-right font-bold text-sm">Rs. {{ number_format($totals->bill, 0) }}</td>
                </tr>
            </tfoot>
            @endif
        </table>
    </div>
</div>

@if($rows->hasPages())
    <div class="mt-5">{{ $rows->links() }}</div>
@endif

@endsection
