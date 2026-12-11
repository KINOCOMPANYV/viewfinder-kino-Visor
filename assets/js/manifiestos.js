// v2 · Manifiestos (KINO TRACE). El servidor llama la API con la clave; aquí solo se muestra el resultado.
const PDFJS = '/assets/vendor/pdfjs/pdf.min.js';
const WORKER = '/assets/vendor/pdfjs/pdf.worker.min.js';
const $ = (id) => document.getElementById(id);
const esc = (s) => String(s ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
const proxy = (u) => '/manifiestos/pdf?u=' + encodeURIComponent(u);
let pdfjs = null;
let busy = false;

async function api(action) {
    const r = await fetch('/manifiestos/buscar', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-Token': window.MF_CSRF },
        body: JSON.stringify({ action, codigos: $('mfCodes').value }),
    });
    let j = null;
    try { j = await r.json(); } catch (e) { j = null; }
    return j || { ok: false, error: 'Respuesta no válida del servidor (' + r.status + ').' };
}

function chips(list, color) {
    return list.map((c) => `<span style="display:inline-block;margin:.15rem;padding:.1rem .45rem;border-radius:6px;font-family:ui-monospace,monospace;font-size:.85rem;background:${color};">${esc(c)}</span>`).join('');
}

function missingBox(list, title) {
    if (!list || !list.length) return '';
    return `<div class="card" style="padding:1rem 1.25rem;margin-top:.75rem;"><strong>${esc(title)} (${list.length})</strong><div style="margin-top:.4rem;">${chips(list, 'rgba(185,31,49,.12)')}</div></div>`;
}

async function run(action) {
    if (busy) return;
    if (!$('mfCodes').value.trim()) { $('mfStatus').textContent = 'Escribe al menos un código.'; return; }
    busy = true;
    $('mfStatus').textContent = action === 'unificado' ? 'Armando el PDF… (puede tardar)' : 'Buscando…';
    try {
        const j = await api(action);
        if (!j.ok) { $('mfStatus').textContent = '⚠️ ' + (j.error || 'Error'); return; }
        $('mfStatus').textContent = '';
        if (action === 'voraz') showDocs(j); else await showUnified(j);
    } catch (e) {
        $('mfStatus').textContent = '⚠️ No se pudo conectar. Intenta de nuevo.';
    } finally { busy = false; }
}

function showDocs(j) {
    $('mfViewer').innerHTML = '';
    const docs = j.documentos || [];
    const rows = docs.map((d) => `<tr>
        <td>${esc(d.tipo)}</td><td><strong>${esc(d.numero)}</strong></td><td>${esc(d.fecha || '')}</td><td>${esc(d.proveedor || '')}</td>
        <td>${chips(d.codigos || [], 'rgba(255,235,0,.35)')}</td>
        <td>${d.pdf_url ? `<a class="btn btn-sm" href="${esc(proxy(d.pdf_url))}" target="_blank" rel="noopener">Abrir PDF</a>` : '<span class="cell-muted">Sin PDF</span>'}</td></tr>`).join('');
    $('mfResult').innerHTML = `<div class="card" style="padding:1rem 1.25rem;overflow:auto;">
        <strong>${docs.length} documento(s) cubren los códigos</strong>
        <p class="cell-muted" style="margin:.25rem 0 .6rem;">Los enlaces de PDF vencen en 1 a 2 horas; si uno no abre, busca de nuevo.</p>
        ${docs.length ? `<table class="table" style="width:100%;"><thead><tr><th>Tipo</th><th>Número</th><th>Fecha</th><th>Proveedor</th><th>Códigos</th><th></th></tr></thead><tbody>${rows}</tbody></table>` : ''}
    </div>` + missingBox(j.no_encontrados, 'Sin documento');
}

async function showUnified(j) {
    const docs = (j.documentos || []).map((d) => `${esc(d.tipo)} <strong>${esc(d.numero)}</strong>`).join(' · ');
    $('mfResult').innerHTML = `<div class="card" style="padding:1rem 1.25rem;">
        <strong>PDF único: ${j.paginas || 0} hoja(s)</strong> <span class="cell-muted">de ${j.hojas_originales || 0} originales</span>
        ${j.pdf_url ? ` · <a href="${esc(proxy(j.pdf_url))}" target="_blank" rel="noopener">Abrir / descargar sin resaltado</a>` : ''}
        <div class="cell-muted" style="margin-top:.35rem;">${docs}</div>
        ${j.resaltado_completo === false ? '<p style="margin:.4rem 0 0;">⚠️ Algunas hojas escaneadas quedaron sin resaltar (el OCR tardó demasiado).</p>' : ''}
    </div>` + missingBox(j.sin_cubrir, 'Sin cubrir');
    $('mfViewer').innerHTML = '';
    if (!j.pdf_url) return;
    $('mfStatus').textContent = 'Cargando hojas…';
    if (!pdfjs) { pdfjs = await import(PDFJS); pdfjs.GlobalWorkerOptions.workerSrc = WORKER; }
    const pdf = await pdfjs.getDocument({ url: proxy(j.pdf_url), verbosity: 0 }).promise;
    const marks = new Map((j.resaltado || []).map((p) => [p.pagina, p]));
    const width = Math.min($('mfViewer').clientWidth || 900, 1000);
    for (let n = 1; n <= pdf.numPages; n++) {
        const page = await pdf.getPage(n);
        const base = page.getViewport({ scale: 1 });
        const vp = page.getViewport({ scale: width / base.width });
        const ratio = window.devicePixelRatio || 1;
        const wrap = document.createElement('div');
        wrap.style.cssText = `position:relative;width:${vp.width}px;height:${vp.height}px;margin:0 auto 1rem;box-shadow:0 2px 12px rgba(0,0,0,.15);background:#fff;`;
        const canvas = document.createElement('canvas');
        canvas.width = Math.floor(vp.width * ratio); canvas.height = Math.floor(vp.height * ratio);
        canvas.style.cssText = `width:${vp.width}px;height:${vp.height}px;display:block;`;
        wrap.appendChild(canvas);
        const p = marks.get(n);
        if (p && p.ancho && p.alto) {
            for (const c of p.cajas || []) {
                const d = document.createElement('div');
                const alt = c.via || c.otro;
                d.title = c.codigo + (c.via ? ' (como ' + c.via + ')' : '') + (c.otro ? ' (otro ítem ' + c.otro + ')' : '');
                d.style.cssText = 'position:absolute;pointer-events:auto;'
                    + (alt ? 'background:rgba(255,160,0,.25);border:1.5px dashed #e08a00;' : 'background:rgba(255,235,0,.4);')
                    + `left:${c.x / p.ancho * vp.width}px;top:${c.y / p.alto * vp.height}px;`
                    + `width:${c.w / p.ancho * vp.width}px;height:${c.h / p.alto * vp.height}px;`;
                wrap.appendChild(d);
            }
        }
        $('mfViewer').appendChild(wrap);
        await page.render({ canvasContext: canvas.getContext('2d'), viewport: vp, transform: ratio !== 1 ? [ratio, 0, 0, ratio, 0, 0] : null }).promise;
    }
    $('mfStatus').textContent = '';
}

$('mfSearch').addEventListener('click', () => run('voraz'));
$('mfUnified').addEventListener('click', () => run('unificado'));

// Viene de un pedido (botón «Traer manifiestos»): rellena los códigos y busca solo.
try {
    const pre = sessionStorage.getItem('kinoManifiestosCodes');
    if (pre) {
        const from = sessionStorage.getItem('kinoManifiestosFrom') || '';
        sessionStorage.removeItem('kinoManifiestosCodes'); sessionStorage.removeItem('kinoManifiestosFrom');
        $('mfCodes').value = pre;
        $('mfStatus').textContent = from ? 'Códigos del pedido ' + from + '.' : '';
        const mode = sessionStorage.getItem('kinoManifiestosMode') === 'unificado' ? 'unificado' : 'voraz';
        sessionStorage.removeItem('kinoManifiestosMode');
        run(mode);
    }
} catch (e) { /* sin sessionStorage: se pega a mano */ }
