@php
    $marcaNombre = $nombreCanal ?? ($negocio ?? 'Distribuidora Bolívar');
    $logoSrc = !empty($logo) ? ($paraPdf ? public_path('images/' . $logo) : asset('images/' . $logo)) : null;
@endphp
<div class="banda {{ $paraPdf ? 'cab-fijo' : '' }}">
    <table class="cab">
        <tr>
            <td class="cab-izq">
                @if ($logoSrc)
                    <div class="logo-caja"><img src="{{ $logoSrc }}" alt="{{ $marcaNombre }}"></div>
                    <div class="marca-sub">{{ $marcaNombre }}</div>
                @else
                    <div class="marca-txt">{{ $marcaNombre }}</div>
                @endif
            </td>
            <td class="cab-der">
                <div class="tipo-doc">{{ $titulo }}</div>
                <div class="num-doc">{{ '#' . $operacion->numero }}</div>
                @if ($operacion->fecha)
                    <div class="fecha-doc">{{ optional($operacion->fecha)->format('d/m/Y H:i') }}</div>
                @endif
            </td>
        </tr>
    </table>
</div>