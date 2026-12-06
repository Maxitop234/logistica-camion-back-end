<!DOCTYPE html>
<html lang="es">
<head>
    <meta charset="UTF-8">
    <title>Exportación — EcoRuta Temuco</title>
    <style>
        body { font-family: "DejaVu Sans", sans-serif; font-size: 8.5px; color: #1f2933; margin: 14px; }
        h1 { font-size: 15px; color: #1b5e20; margin: 0 0 4px 0; }
        h2 { font-size: 11px; color: #1b5e20; border-bottom: 1.5px solid #2e7d32; padding-bottom: 3px; margin: 12px 0 6px 0; }
        .sub { color: #52606d; margin-bottom: 10px; }
        table { width: 100%; border-collapse: collapse; margin-bottom: 8px; }
        th, td { border: 1px solid #d9e2ec; padding: 3px 4px; text-align: left; vertical-align: top; word-wrap: break-word; }
        th { background-color: #edf7ed; color: #1b5e20; }
    </style>
</head>
<body>
    <h1>EcoRuta Temuco · Exportación de datos</h1>
    <div class="sub">Período: <strong>{{ $periodo[0] }}</strong> al <strong>{{ $periodo[1] }}</strong> · Generado: {{ $generadoEn }}</div>
    @if (($filtros ?? []) !== [])
        <div class="sub">Filtros: @foreach ($filtros as [$etiqueta, $valor]){{ $etiqueta }}: <strong>{{ $valor }}</strong>@if (! $loop->last) · @endif @endforeach</div>
    @endif

    @if ($dashboard !== null)
        <h2>Indicadores</h2>
        <table>
            <tr><th>KPI</th><th>Indicador</th><th>Valor</th><th>Meta</th><th>Interpretación</th></tr>
            @foreach ($dashboard['kpis'] as $kpi)
                <tr>
                    <td>{{ $kpi['id'] }}</td>
                    <td>{{ $kpi['titulo'] }}</td>
                    <td>{{ $kpi['sin_datos_suficientes'] ? $kpi['mensaje_sin_datos'] : $kpi['valor_formateado'] }}</td>
                    <td>{{ $kpi['meta'] }}</td>
                    <td>{{ $kpi['interpretacion'] }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    @foreach ($listados as $listado)
        <h2>{{ $listado['nombre'] }} ({{ $listado['total'] }})</h2>
        @if ($listado['total'] === 0)
            <p>Sin datos en el período.</p>
        @else
            <table>
                <thead>
                    <tr>@foreach ($listado['columnas'] as $columna)<th>{{ $columna }}</th>@endforeach</tr>
                </thead>
                <tbody>
                    @foreach ($listado['filas'] as $fila)
                        <tr>@foreach ($fila as $celda)<td>{{ $celda }}</td>@endforeach</tr>
                    @endforeach
                </tbody>
            </table>
            @if ($listado['total'] > count($listado['filas']))
                <p>Se muestran las primeras {{ count($listado['filas']) }} filas; exporta en Excel o CSV para el total.</p>
            @endif
        @endif
    @endforeach
</body>
</html>
