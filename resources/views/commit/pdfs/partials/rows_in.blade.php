{{-- Transfer IN (to_store) / default item rows: Ordered, Issued, [Received Now], Total Received, Diff. --}}
@foreach($items as $item)
    <tr>
        <td>{{ $item->lookupcode }}</td>
        <td>{{ $item->description }}</td>
        <td>{{ $item->quantity_requested !== null ? number_format($item->quantity_requested, 1) : '' }}</td>
        <td>{{ $item->quantity_issued !== null ? number_format($item->quantity_issued, 1) : '' }}</td>
        @if($showReceivedNow ?? false)
            <td>{{ $item->quantity_received_now !== null ? number_format($item->quantity_received_now, 1) : '' }}</td>
        @endif
        @if($showReceipts ?? false)
            <td>{{ isset($item->receipt) ? number_format($item->receipt['qty'], 1) : '' }}</td>
        @endif
        <td>{{ $item->quantity_received_to_date !== null ? number_format($item->quantity_received_to_date, 1) : '' }}</td>
        @if($showReceipts ?? false)
            <td>{{ isset($item->receipt) ? \Carbon\Carbon::parse($item->receipt['at'])->format('d/m/Y H:i') : '' }}</td>
        @endif
        <td>{{ $item->diff !== null ? ($item->diff > 0 ? '+' : '') . number_format($item->diff, 1) : '' }}</td>
        <td>{{ $item->production_date ? \Carbon\Carbon::parse($item->production_date)->format('d/m/Y') : '' }}</td>
        <td>{{ $item->expire_date ? \Carbon\Carbon::parse($item->expire_date)->format('d/m/Y') : '' }}</td>
    </tr>
@endforeach
