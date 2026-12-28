@extends('commit.pdfs.layout')

@section('docTitle', 'Transfer Note')

@section('headerTitle', 'Transfer Note')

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
    <th>Diff</th>
@endsection

@section('itemRows')
    @include('commit.pdfs.partials.rows_in')
@endsection

@section('details')
    @include('commit.pdfs.partials.transfer_details')
@endsection
