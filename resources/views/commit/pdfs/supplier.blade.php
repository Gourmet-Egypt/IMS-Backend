@extends('commit.pdfs.layout')

@section('docTitle', 'Goods Receipt Note (GRN)')

@section('headerTitle', 'Goods Receipt Note (GRN)')

@section('details')
    @include('commit.pdfs.partials.supplier_details')
@endsection

@section('qtyColumns')
    <th>Qty Ordered</th>
    @if($partialSupplier ?? false)
        <th>Last Received</th>
        <th>Total Received</th>
        <th>Remaining</th>
    @else
    @if($showReceivedNow ?? false)
        <th>Received Now</th>
    @endif
    <th>Total Received</th>
    @if($showReceipts ?? false)
        <th>Receipt Qty</th>
        <th>Receipt Time</th>
    @endif
    @endif
@endsection

@section('itemRows')
    @include('commit.pdfs.partials.rows_supplier')
@endsection

@section('footer')
    @include('commit.pdfs.partials.supplier_footer')
@endsection
