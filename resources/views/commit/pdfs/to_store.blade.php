@extends('commit.pdfs.layout')

@section('docTitle', 'Transfer In Note - ' . ((int) $purchaseOrder->Status === 2 ? 'Complete' : 'Partial'))

@section('headerTitle', 'Transfer In Note - ' . ((int) $purchaseOrder->Status === 2 ? 'Complete' : 'Partial'))

@section('qtyColumns')
    <th>Qty Ordered</th>
    <th>Qty Issued</th>
    @if($showReceivedNow ?? false)
        <th>Received Now</th>
    @endif
    @if($showReceipts ?? false)
        <th>Receipt Qty</th>
    @endif
    <th>Total Received</th>
    @if($showReceipts ?? false)
        <th>Receipt Time</th>
    @endif
    <th>Diff / Remaining</th>
@endsection

@section('itemRows')
    @include('commit.pdfs.partials.rows_in')
@endsection

@section('details')
    @include('commit.pdfs.partials.transfer_details')
@endsection
