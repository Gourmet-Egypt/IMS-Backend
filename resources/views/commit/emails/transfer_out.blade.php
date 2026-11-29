@extends('commit.emails.layout')

@section('headline')
    📤 Transfer Out Note
@endsection

@section('intro')
    <p>A new <strong>Transfer Out Note</strong> has been created from <strong>{{ $fromStore }}</strong> to
        <strong>{{ $toStore }}</strong>.</p>
@endsection
