{{-- Conteo físico (solo Azur y superadmin). Usa ingresoPedir() e ingEsc() de _ingreso_mercaderia --}}
<style>
    #vista-tipos .btn-contar { display: none !important; }
    body.modo-conteo #vista-tipos .btn-contar { display: inline-flex !important; }
        body.modo-ingreso #vista-tipos .btn-contar { display: none !important; }
    .con-barra { display: flex; justify-content: flex-end; margin-bottom: 12px; }
    .con-panel { border: 1px solid var(--borde); border-radius: 10px; padding: 12px; margin-bottom: 12px; }
    .con-acciones { display: flex; gap: 8px; justify-content: flex-end; flex-wrap: wrap; margin-top: 8px; }
    .con-talla { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 5px 0; text-align: left; }
    .con-talla input { width: 90px; padding: 8px; border: 1px solid var(--borde); border-radius: 8px; font-size: 16px; }
    .con-reporte { text-align: left; max-height: 240px; overflow-y: auto; }
    @media (max-width: 767px) { .con-barra .btn { width: 100%; } }
</style>

<div class="con-barra" id="con-barra" style="display:none;">
    <button type="button" class="btn btn-primario" onclick="conteoAbrir()">Hacer inventario</button>
</div>

<div class="con-panel" id="con-panel" style="display:none;">
    <strong>Conteo en curso</strong> · <span id="con-avance"></span>
    <div>Tocá "Contar" en cada tipo y escribí lo que hay (0 también vale). Tenés que contar todo. El stock cambia solo al finalizar.</div>
    <div class="con-acciones">
        <button type="button" class="btn btn-secundario" onclick="conteoCancelar()">Cancelar conteo</button>
        <button type="button" class="btn btn-primario" onclick="conteoFinalizar()">Finalizar conteo</button>
    </div>
</div>

<script>
    let conteoLineas = [];
    let conteoPendientes = 0;

    async function conteoCargar() {
        try {
            const datos = await ingresoPedir(`{{ route('inventario.conteo.estado') }}`);
            const abierto = !!datos.conteo;
            conteoLineas = datos.lineas;
            conteoPendientes = datos.total - datos.contadas;

            document.body.classList.toggle('modo-conteo', abierto);
            document.getElementById('con-barra').style.display = (!abierto && datos.puede_abrir) ? 'flex' : 'none';
            document.getElementById('con-panel').style.display = abierto ? 'block' : 'none';
            document.getElementById('con-avance').textContent = `${datos.contadas} de ${datos.total}`;
        } catch (e) {
            console.error(e);
        }
    }

    async function conteoAccion(url, metodo) {
        try {
            return await ingresoPedir(url, metodo);
        } catch (e) {
            await Swal.fire({ icon: 'error', title: 'No se pudo', text: e.message });
            return null;
        } finally {
            await conteoCargar();
        }
    }

    async function conteoAbrir() {
        if (await conteoAccion(`{{ route('inventario.conteo.abrir') }}`, 'POST')) {
            cambiarVista('tipos');
        }
    }

    async function conteoContar(subcategoriaId) {
        const tipo = tiposCargados.find(t => t.id == subcategoriaId);
        if (!tipo) return;

        const lineas = conteoLineas.filter(l => l.subcategoria_id == subcategoriaId);
        if (!lineas.length) {
            Swal.fire({ icon: 'info', title: 'Sin tallas para contar', text: 'Este tipo no tiene artículos activos con tallas.' });
            return;
        }

        await Swal.fire({
            titleText: `${tipo.subcategoria} · ${tipo.categoria}`,
            html: lineas.map((l, i) => `
                <label class="con-talla">
                    <span>Talla <b>${ingEsc(l.talla)}</b></span>
                    <input type="number" min="0" step="1" inputmode="numeric" data-i="${i}" value="${l.contada === null ? '' : l.contada}">
                </label>`).join(''),
            showCancelButton: true,
            confirmButtonText: 'Guardar conteo',
            cancelButtonText: 'Cerrar',
            showLoaderOnConfirm: true,
            allowOutsideClick: () => false,
            preConfirm: async () => {
                const inputs = [...Swal.getHtmlContainer().querySelectorAll('input[data-i]')];
                const llenos = inputs.filter(c => c.value !== '' || c.validity.badInput);
                const malos = llenos.some(c => !Number.isInteger(Number(c.value)) || Number(c.value) < 0);

                if (!llenos.length || malos) {
                    Swal.showValidationMessage('Escribí números enteros (0 o más) en las tallas que contaste.');
                    return false;
                }

                for (const campo of llenos) {
                    try {
                        await ingresoPedir(
                            `{{ route('inventario.conteo.contar', ['linea' => '__ID__']) }}`.replace('__ID__', lineas[campo.dataset.i].id),
                            'POST',
                            { cantidad: Number(campo.value) }
                        );
                    } catch (e) {
                        Swal.showValidationMessage(ingEsc(e.message) + ' Revisá el avance antes de reintentar.');
                        await conteoCargar();
                        return false;
                    }
                }
                return true;
            }
        });

        await conteoCargar();
    }

    async function conteoCancelar() {
        const r = await Swal.fire({
            icon: 'warning',
            title: '¿Cancelar el conteo?',
            text: 'Se descarta todo lo contado. El stock no cambia.',
            showCancelButton: true,
            confirmButtonText: 'Sí, cancelar',
            cancelButtonText: 'Volver'
        });
        if (r.isConfirmed) await conteoAccion(`{{ route('inventario.conteo.cancelar') }}`, 'POST');
    }

    async function conteoFinalizar() {
        if (conteoPendientes > 0) {
            Swal.fire({ icon: 'info', title: 'Falta contar', text: `Faltan ${conteoPendientes} filas por contar.` });
            return;
        }

        const r = await Swal.fire({
            icon: 'question',
            title: '¿Finalizar el conteo?',
            text: 'Se ajusta el stock real con las diferencias contadas.',
            showCancelButton: true,
            confirmButtonText: 'Finalizar',
            cancelButtonText: 'Volver'
        });
        if (!r.isConfirmed) return;

        const res = await conteoAccion(`{{ route('inventario.conteo.finalizar') }}`, 'POST');
        if (!res) return;

        await cargarTipos();

        const difs = res.diferencias.length
            ? res.diferencias.map(d => `<div>${ingEsc(d.nombre)}: <b>${d.diferencia > 0 ? '+' : ''}${d.diferencia}</b></div>`).join('')
            : '<div>Sin diferencias.</div>';
        const avisos = res.avisos.length
            ? `<hr>${res.avisos.map(a => `<div>${ingEsc(a)}</div>`).join('')}`
            : '';

        Swal.fire({
            icon: 'success',
            title: 'Conteo finalizado',
            html: `<div>Faltantes: <b>${res.faltantes}</b> · Sobrantes: <b>${res.sobrantes}</b></div><hr><div class="con-reporte">${difs}${avisos}</div>`
        });
    }

    conteoCargar();
</script>