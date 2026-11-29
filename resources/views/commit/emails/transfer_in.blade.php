@extends('commit.emails.layout')

@section('headline')
    🔄 Transfer In Note
@endsection

@section('intro')
    <p>A new <strong>Transfer In Note</strong> has been created from <strong>{{ $fromStore }}</strong> to
        <strong>{{ $toStore }}</strong>.</p>
@endsection
