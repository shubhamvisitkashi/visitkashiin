{{-- Label / value grid, two pairs per row (tour confirmation document). Expects $kv: [label => value]. --}}
@php $tcdRows = array_chunk($kv, 2, true); @endphp
<table class="tcd-kv" cellpadding="0" cellspacing="0">
  @foreach($tcdRows as $tcdRow)
  <tr>
    @foreach($tcdRow as $tcdLabel => $tcdValue)
      <th>{{ $tcdLabel }}</th>
      <td @if(count($tcdRow) === 1) colspan="3" @endif>{{ $tcdValue }}</td>
    @endforeach
  </tr>
  @endforeach
</table>
