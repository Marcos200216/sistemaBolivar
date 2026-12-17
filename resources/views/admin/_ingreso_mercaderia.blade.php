{{-- Ingreso de mercadería (solo Azur y superadmin) --}}
<style>
    #vista-tipos .btn-sumar { display: none !important; }
    body.modo-ingreso #vista-tipos .btn-sumar { display: inline-flex !important; }
    .ing-barra { display: flex; justify-content: flex-end; margin-bottom: 12px; }
    .ing-panel { border: 1px solid var(--borde); border-radius: 10px; padding: 12px; margin-bottom: 12px; }
    .ing-linea { display: flex; justify-content: space-between; align-items: center; gap: 8px; padding: 6px 0; border-bottom: 1px solid var(--borde); }
    .ing-lineas { max-height: 220px; overflow-y: auto; margin: 8px 0; }
    .ing-acciones { display: flex; gap: 8px; justify-content: flex-end; flex-wrap: wrap; }
    .ing-talla { display: flex; justify-content: space-between; align-items: center; gap: 10px; padding: 5px 0; text-align: left; }
    .ing-talla input { width: 90px; padding: 8px; border: 1px solid var(--borde); border-radius: 8px; font-size: 16px; }
    @media (max-width: 767px) { .ing-barra .btn { width: 100%; } }
</style>

<div class="ing-barra" id="ing-barra" style="display:none;">
    <button type="button" class="btn btn-primario" onclick="ingresoAbrir()">Ingresar mercadería</button>
</div>

<div class="ing-panel" id="ing-panel" style="display:none;">
    <strong>Ingreso en curso</strong> · <span id="ing-total"></span>
    <div>Tocá "Sumar" en cada tipo que llegó. El stock cambia solo al finalizar.</div>
    <div class="ing-lineas" id="ing-lineas"></div>
    <div class="ing-acciones">
        <button type="button" class="btn btn-secundario" onclick="ingresoCancelar()">Cancelar ingreso</button>
        <button type="button" class="btn btn-primario" onclick="ingresoFinalizar()">Finalizar ingreso</button>
    </div>
</div>

<script>
    let ingresoTotal = 0;

    function ingEsc(texto) {
        const d = document.createElement('div');
        d.textContent = texto ?? '';
        return d.innerHTML;
    }

    async function ingresoPedir(url, metodo = 'GET', cuerpo = null) {
        const resp = await fetch(url, {
            method: metodo,
            headers: {
                'Accept': 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': '{{ csrf_token() }}'
            },
            body: cuerpo ? JSON.stringify(cuerpo) : null
        });
        const datos = await resp.json();
        if (!resp.ok) throw new Error(datos.message || 'No se pudo completar.');
        return datos;
    }

    async function ingresoCargar() {
        try {
            const datos = await ingresoPedir(`{{ route('inventario.ingreso.estado') }}`);
            const abierto = !!datos.ingreso;
            ingresoTotal = datos.total;

            document.body.classList.toggle('modo-ingreso', abierto);
            document.getElementById('ing-barra').style.display = abierto ? 'none' : 'flex';
            document.getElementById('ing-panel').style.display = abierto ? 'block' : 'none';
            document.getElementById('ing-total').textContent = `${datos.total} und.`;
            document.getElementById('ing-lineas').innerHTML = datos.lineas.length
                ? datos.lineas.map(l => `
                    <div class="ing-linea">
                        <span>${ingEsc(l.tipo)} · ${ingEsc(l.categoria)}, talla ${ingEsc(l.talla)} <b>+${l.cantidad}</b></span>
                        <button type="button" class="btn btn-secundario" onclick="ingresoQuitar(${l.id})">Quitar</button>
                    </div>`).join('')
                : 'Todavía no sumaste nada.';
        } catch (e) {
            console.error(e);
        }
    }

    async function ingresoAccion(url, metodo) {
        try {
            await ingresoPedir(url, metodo);
            return true;
        } catch (e) {
            await Swal.fire({ icon: 'error', title: 'No se pudo', text: e.message });
            return false;
        } finally {
            await ingresoCargar();
        }
    }

    async function ingresoAbrir() {
        if (await ingresoAccion(`{{ route('inventario.ingreso.abrir') }}`, 'POST')) {
            cambiarVista('tipos');
        }
    }

    async function ingresoSumar(subcategoriaId) {
        const tipo = tiposCargados.find(t => t.id == subcategoriaId);
        if (!tipo) return;

        let tallas;
        try {
            tallas = await ingresoPedir(`{{ route('inventario.tipos.tallas', ['subcategoria' => '__ID__']) }}`.replace('__ID__', subcategoriaId));
        } catch (e) {
            Swal.fire({ icon: 'error', title: 'No se pudieron cargar las tallas' });
            return;
        }
        if (!tallas.length) {
            Swal.fire({ icon: 'info', title: 'Sin artículos activos', text: 'Primero hay que crear el artículo en el catálogo.' });
            return;
        }

        await Swal.fire({
            titleText: `${tipo.subcategoria} · ${tipo.categoria}`,
            html: tallas.map((x, i) => `
                <label class="ing-talla">
                    <span>Talla <b>${x.talla === '.' ? 'Única' : ingEsc(x.talla)}</b> (hay ${x.stock})</span>
                    <input type="number" min="1" step="1" inputmode="numeric" data-i="${i}">
                </label>`).join(''),
            showCancelButton: true,
            confirmButtonText: 'Agregar al ingreso',
            cancelButtonText: 'Cerrar',
            showLoaderOnConfirm: true,
            allowOutsideClick: () => false,
            preConfirm: async () => {
                const inputs = [...Swal.getHtmlContainer().querySelectorAll('input[data-i]')];
                const llenos = inputs.filter(c => c.value !== '' || c.validity.badInput);
                const malos = llenos.some(c => !Number.isInteger(Number(c.value)) || Number(c.value) < 1);

                if (!llenos.length || malos) {
                    Swal.showValidationMessage('Escribí números enteros mayores a 0 en las tallas que llegaron.');
                    return false;
                }

                for (const campo of llenos) {
                    try {
                        await ingresoPedir(`{{ route('inventario.ingreso.sumar') }}`, 'POST', {
                            subcategoria_id: subcategoriaId,
                            talla: tallas[campo.dataset.i].talla,
                            cantidad: Number(campo.value)
                        });
                        campo.value = '';
                        campo.disabled = true;
                        campo.placeholder = 'Listo';
                    } catch (e) {
                        Swal.showValidationMessage(ingEsc(e.message) + ' Revisá el resumen antes de reintentar.');
                        await ingresoCargar();
                        return false;
                    }
                }
                return true;
            }
        });

        await ingresoCargar();
    }

    async function ingresoQuitar(linea) {
        await ingresoAccion(`{{ route('inventario.ingreso.quitar', ['linea' => '__ID__']) }}`.replace('__ID__', linea), 'DELETE');
    }

    async function ingresoCancelar() {
        const r = await Swal.fire({
            icon: 'warning',
            title: '¿Cancelar el ingreso?',
            text: 'Se descarta todo lo sumado. El stock no cambia.',
            showCancelButton: true,
            confirmButtonText: 'Sí, cancelar',
            cancelButtonText: 'Volver'
        });
        if (r.isConfirmed) await ingresoAccion(`{{ route('inventario.ingreso.cancelar') }}`, 'POST');
    }

    async function ingresoFinalizar() {
        const r = await Swal.fire({
            icon: 'question',
            title: '¿Finalizar el ingreso?',
            text: `Se van a sumar ${ingresoTotal} unidades al stock.`,
            showCancelButton: true,
            confirmButtonText: 'Finalizar',
            cancelButtonText: 'Volver'
        });
        if (!r.isConfirmed) return;

        if (await ingresoAccion(`{{ route('inventario.ingreso.finalizar') }}`, 'POST')) {
            await cargarTipos();
            Swal.fire({ icon: 'success', title: 'Ingreso finalizado', timer: 2000, showConfirmButton: false });
        }
    }

    ingresoCargar();
</script>