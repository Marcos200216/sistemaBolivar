{{-- Historial de inventario por cortes (solo Azur y superadmin) --}}
<style>
    .his-barra { display: flex; justify-content: flex-end; margin-bottom: 12px; }
    .his-filtros { display: flex; gap: 8px; flex-wrap: wrap; justify-content: center; margin-bottom: 10px; }
    .his-filtros input { padding: 8px; border: 1px solid var(--borde); border-radius: 8px; font-size: 16px; }
    .his-lista { max-height: 380px; overflow-y: auto; text-align: left; }
    .his-fila { display: flex; justify-content: space-between; align-items: center; gap: 8px; padding: 10px; border-bottom: 1px solid var(--borde); cursor: pointer; }
    .his-fila:hover { background: rgba(0,0,0,.04); }
    .his-der { text-align: right; }
    .his-chip { display: inline-block; padding: 2px 8px; border-radius: 999px; font-size: 12px; font-weight: 600; background: #dbeafe; color: #1e40af; }
    .his-chip.en-curso { background: #fef3c7; color: #92400e; }
    .his-sub { font-size: 12px; opacity: .7; }
    .his-tabla { width: 100%; border-collapse: collapse; font-size: 14px; text-align: left; }
    .his-tabla th, .his-tabla td { padding: 6px; border-bottom: 1px solid var(--borde); }
    .his-scroll { max-height: 420px; overflow-y: auto; text-align: left; }
    .his-bloque { margin-bottom: 16px; }
    .his-bloque h4 { margin: 0 0 6px; }
    .his-pos { color: #166534; font-weight: 600; }
    .his-neg { color: #b91c1c; font-weight: 600; }

    @media (max-width: 767px) {
        .his-barra .btn { width: 100%; }

        .his-popup { padding: 12px 10px !important; }
        .his-popup .swal2-title { font-size: 20px; padding: 0 28px; margin: 0; }
        .his-popup .swal2-html-container { margin: 8px 0 0; padding: 0; }
        .his-popup .swal2-close { top: 4px; right: 4px; width: 32px; height: 32px; font-size: 28px; }

        .his-filtros input { flex: 1 1 130px; min-width: 0; }
        .his-filtros .btn { flex: 1 1 100%; }

        .his-lista { max-height: 60vh; }
        .his-scroll { max-height: 60vh; overflow-x: hidden; padding-right: 10px; box-sizing: border-box; }

        .his-fila { flex-direction: column; align-items: stretch; gap: 4px; }
        .his-der { text-align: left; }

        .his-tabla thead { display: none; }
        .his-tabla, .his-tabla tbody { display: block; min-width: 0 !important; width: 100%; }
        .his-tabla td { display: block; padding: 0; border: 0; min-width: 0; white-space: normal !important; }
        .his-tabla tr { display: grid; gap: 1px 6px; padding: 6px 0; border-bottom: 1px solid var(--borde); }
        .his-tabla tr.f4 { grid-template-columns: repeat(4, 1fr); }
        .his-tabla tr.f5 { grid-template-columns: repeat(5, 1fr); }
        .his-tabla td[data-label]::before { content: attr(data-label); display: block; font-size: 11px; opacity: .6; font-weight: 400; }
        .his-tabla .c-cat { grid-column: 1 / -1; font-size: 11px; opacity: .7; }
        .his-tabla .c-tipo { grid-column: 1 / -1; font-weight: 600; }
        .his-tabla .c-talla { font-weight: 700; }
    }
</style>

<div class="his-barra">
    <button type="button" class="btn btn-secundario" onclick="historialAbrir()">Historial</button>
</div>

<script>
    function hisDia(f) {
        if (!f) return '—';
        const d = new Date(String(f).replace(' ', 'T'));
        if (isNaN(d)) return ingEsc(f);
        return d.toLocaleDateString('es-CR', { day: '2-digit', month: '2-digit', year: 'numeric' });
    }

    async function historialAbrir() {
        await Swal.fire({
            title: 'Historial de cortes',
            width: 720,
            showConfirmButton: false,
            showCloseButton: true,
            customClass: { popup: 'his-popup' },
            html: `
                <div class="his-filtros">
                    <input type="date" id="his-desde">
                    <input type="date" id="his-hasta">
                    <button type="button" class="btn btn-primario" onclick="historialCargar()">Filtrar</button>
                </div>
                <div class="his-lista" id="his-lista">Cargando...</div>`,
            didOpen: () => historialCargar()
        });
    }

    async function historialCargar() {
        const cont = document.getElementById('his-lista');
        const p = new URLSearchParams({
            desde: document.getElementById('his-desde').value,
            hasta: document.getElementById('his-hasta').value
        });
        cont.textContent = 'Cargando...';
        try {
            const datos = await ingresoPedir(`{{ route('inventario.historial.lista') }}?` + p.toString());
            cont.innerHTML = datos.items.length
                ? datos.items.map(it => `
                    <div class="his-fila" onclick="historialDetalle('${it.corte}')">
                        <div>
                            <span class="his-chip ${it.en_curso ? 'en-curso' : ''}">${it.en_curso ? 'Corte en curso' : 'Corte #' + it.corte}</span>
                            <div class="his-sub">${it.en_curso ? hisDia(it.inicio) : hisDia(it.inicio) + ' → ' + hisDia(it.fin)}</div>
                        </div>
                        <div class="his-der">
                            <div>Ingresó <b>+${it.unidades}</b> und. <span class="his-sub">(${it.ingresos} ${it.ingresos === 1 ? 'ingreso' : 'ingresos'})</span></div>
                            <div class="his-sub">${it.en_curso ? 'Pendiente de conteo' : `Faltan ${it.faltantes} · Sobran ${it.sobrantes}`}</div>
                        </div>
                    </div>`).join('')
                : 'No hay cortes con ese filtro.';
        } catch (e) {
            cont.textContent = e.message;
        }
    }

    async function historialDetalle(corte) {
        try {
            const d = await ingresoPedir(`{{ url('/inventario/historial') }}/${corte}`);

            const bloquesIng = d.ingresos.length ? d.ingresos.map(i => `
                <div class="his-bloque">
                    <h4>Ingreso #${i.id} · +${i.total_unidades ?? 0} und.</h4>
                    <div class="his-sub">Iniciado ${hisDia(i.abierto_at)} · Finalizado ${hisDia(i.cerrado_at)}</div>
                    <table class="his-tabla">
                        <thead><tr><th>Categoría</th><th>Tipo</th><th>Talla</th><th>Stock antes</th><th>Cantidad</th><th>Stock después</th></tr></thead>
                        <tbody>${i.lineas.map(l => `
                            <tr class="f4">
                                <td class="c-cat">${ingEsc(l.categoria)}</td>
                                <td class="c-tipo">${ingEsc(l.tipo)}</td>
                                <td class="c-talla" data-label="Talla">${ingEsc(l.talla)}</td>
                                <td data-label="Antes">${l.stock_despues != null ? l.stock_despues - l.cantidad : '—'}</td>
                                <td data-label="Cantidad">+${l.cantidad}</td>
                                <td data-label="Después">${l.stock_despues ?? '—'}</td>
                            </tr>`).join('')}
                        </tbody>
                    </table>
                </div>`).join('') : '<div class="his-bloque">Sin ingresos en este corte.</div>';

            let bloqueConteo = '<div class="his-bloque"><h4>Conteo</h4><div>Todavía no se ha hecho el conteo de este corte.</div></div>';
            if (d.conteo) {
                const c = d.conteo;
                bloqueConteo = `
                <div class="his-bloque">
                    <h4>Conteo #${c.id} · Faltan ${c.total_faltantes ?? 0} · Sobran ${c.total_sobrantes ?? 0}</h4>
                    <div class="his-sub">Iniciado ${hisDia(c.abierto_at)} · Finalizado ${hisDia(c.cerrado_at)}</div>
                    <table class="his-tabla">
                        <thead><tr><th>Categoría</th><th>Tipo</th><th>Talla</th><th>Esperado</th><th>Contado</th><th>Diferencia</th><th>Stock después</th></tr></thead>
                        <tbody>${d.conteo_lineas.map(l => `
                            <tr class="f5">
                                <td class="c-cat">${ingEsc(l.categoria)}</td>
                                <td class="c-tipo">${ingEsc(l.tipo)}</td>
                                <td class="c-talla" data-label="Talla">${ingEsc(l.talla)}</td>
                                <td data-label="Esperado">${l.stock_esperado ?? '—'}</td>
                                <td data-label="Contado">${l.cantidad_contada ?? '—'}</td>
                                <td class="${l.diferencia > 0 ? 'his-pos' : (l.diferencia < 0 ? 'his-neg' : '')}" data-label="Dif.">${l.diferencia > 0 ? '+' : ''}${l.diferencia ?? '—'}</td>
                                <td data-label="Después">${l.stock_despues ?? '—'}</td>
                            </tr>`).join('')}
                        </tbody>
                    </table>
                </div>`;
            }

            await Swal.fire({
                title: d.corte === 'actual' ? 'Corte en curso' : `Corte #${d.corte}`,
                width: 860,
                showConfirmButton: false,
                showCloseButton: true,
                customClass: { popup: 'his-popup' },
                html: `
                    <div class="his-scroll">${bloquesIng}${bloqueConteo}</div>
                    <div style="margin-top:12px;">
                        <button type="button" class="btn btn-secundario" onclick="historialAbrir()">Volver a la lista</button>
                    </div>`
            });
        } catch (e) {
            Swal.fire('Error', e.message, 'error');
        }
    }
</script>