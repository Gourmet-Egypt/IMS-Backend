@extends('commit.pdfs.layout')

@section('docTitle', 'Transfer Out Note')

@section('headerTitle', 'Transfer Out Note')

@section('qtyColumns')
    <th>Qty Ordered</th>
    <th>Qty Issued</th>
@endsection

@section('itemRows')
    @include('commit.pdfs.partials.rows_out')
@endsection

@section('details')
    @include('commit.pdfs.partials.transfer_details')
@endsection
