{{-- Closing receipt: count and list of the items not fully received. --}}
@if(isset($missingItems))
    {{-- A short list moves to the next page whole; a long one may split. --}}
    <div style="page-break-inside: {{ $missingItems->count() <= 10 ? 'avoid' : 'auto' }};">
    <div class="section-title">Total count of Missing items: {{ $missingItems->count() }}</div>
    @if($missingItems->isNotEmpty())
        <table class="items">
            <thead>
            <tr>
                <th>ITEM</th>
                <th>DESCRIPTION</th>
                <th>Qty Ordered</th>
                <th>Total Received</th>
                <th>Missing Qty</th>
            </tr>
            </thead>
            <tbody>
            @foreach($missingItems as $item)
                <tr>
                    <td>{{ $item->lookupcode }}</td>
                    <td>{{ $item->description }}</td>
                    <td>{{ number_format($item->quantity_requested, 1) }}</td>
                    <td>{{ number_format($item->quantity_received_to_date, 1) }}</td>
                    <td>{{ number_format($item->remaining, 1) }}</td>
                </tr>
            @endforeach
            </tbody>
        </table>
    @endif
    </div>
@endif
